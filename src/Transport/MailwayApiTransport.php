<?php

namespace Mailway\Mailer\Transport;

use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\InvalidArgumentException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractApiTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Sends through Mailway's HTTP API (POST /v1/send).
 *
 * The API takes the message as fields, not as MIME, so a few things a
 * message can carry have no place in the request: a custom Message-ID,
 * Date or Return-Path, the MIME structure headers, and repeated headers.
 * Those are refused with an exception rather than dropped. Send such
 * messages with "mailway+https" or "mailway+smtp", which send them
 * byte-for-byte apart from the documented changes.
 *
 * Mailway's own options travel as X-Mailway-* headers on the message, read
 * here and never sent on as headers. "mailway+smtp" sends only
 * X-Mailway-Scheduled-At, the one Mailway's SMTP relay reads, and refuses
 * the others.
 */
final class MailwayApiTransport extends AbstractApiTransport
{
    use MailwayHttpTrait;

    /** The reporting category of the mail. */
    public const HEADER_CATEGORY = 'X-Mailway-Category';
    /** Sent as the Idempotency-Key request header: a retry with the same key is not sent twice. */
    public const HEADER_IDEMPOTENCY_KEY = 'X-Mailway-Idempotency-Key';
    /** An ISO 8601 instant, or a date header; at most 30 days ahead. */
    public const HEADER_SCHEDULED_AT = 'X-Mailway-Scheduled-At';
    /** "true" holds the mail until it is released in the console. */
    public const HEADER_PAUSED = 'X-Mailway-Paused';
    /** A provider family, or a comma-separated preference list (e.g. "amazon-ses, postmark"). */
    public const HEADER_PROVIDER = 'X-Mailway-Provider';
    /** fallback, round-robin, random or free-first. */
    public const HEADER_STRATEGY = 'X-Mailway-Strategy';

    /** Every Mailway option header, as above. */
    public const OPTION_HEADERS = [self::HEADER_CATEGORY, self::HEADER_IDEMPOTENCY_KEY, self::HEADER_SCHEDULED_AT, self::HEADER_PAUSED, self::HEADER_PROVIDER, self::HEADER_STRATEGY];

    /** Built from the message's own fields. */
    private const FIELD_HEADERS = ['from', 'to', 'cc', 'bcc', 'subject', 'reply-to'];

    /**
     * Headers the API can't carry: its validator reserves each of them
     * (headers:reserved). Refusing them here gives a clear error before
     * anything is sent.
     */
    private const UNSUPPORTED_HEADERS = ['message-id', 'received', 'dkim-signature', 'content-type', 'content-transfer-encoding', 'mime-version', 'date', 'sender', 'return-path'];

    /**
     * A content id the API accepts: printable ASCII that makes a valid message
     * id (attachments.content_id:invalid otherwise). RFC 5322 atext with
     * single dots between, then optionally @ and a domain whose labels don't
     * start or end with a hyphen.
     */
    private const CONTENT_ID = '/^[A-Za-z0-9!#$%&\'*+\/=?^_`{|}~-]+(\.[A-Za-z0-9!#$%&\'*+\/=?^_`{|}~-]+)*(@[A-Za-z0-9]([A-Za-z0-9-]*[A-Za-z0-9])?(\.[A-Za-z0-9]([A-Za-z0-9-]*[A-Za-z0-9])?)*)?$/D';

    private const BYTE_FOR_BYTE = '"mailway+https" or "mailway+smtp", which send it byte-for-byte apart from the changes listed at https://mailway.net/docs/smtp#what-happens-to-your-message';

    public function __construct(
        #[\SensitiveParameter] private readonly string $apiKey,
        ?HttpClientInterface $client = null,
        ?EventDispatcherInterface $dispatcher = null,
        ?LoggerInterface $logger = null,
    ) {
        parent::__construct($client, $dispatcher, $logger);
    }

    public function __toString(): string
    {
        return \sprintf('mailway+api://%s', $this->getEndpoint());
    }

    protected function doSendApi(SentMessage $sentMessage, Email $email, Envelope $envelope): ResponseInterface
    {
        [$payload, $idempotencyKey] = $this->getPayload($email, $envelope);

        $response = $this->httpClient()->request('POST', 'https://'.$this->getEndpoint().'/v1/send', [
            'json' => $payload,
            'headers' => $this->requestHeaders($idempotencyKey),
        ]);

        $this->handleResponse($response, $sentMessage);

        return $response;
    }

    /**
     * @return array{array<string, mixed>, ?string}
     */
    private function getPayload(Email $email, Envelope $envelope): array
    {
        $from = $email->getFrom() ?: [$envelope->getSender()];
        if (1 !== \count($from)) {
            throw new InvalidArgumentException('The Mailway API takes exactly one From address.');
        }

        // A message may have only Cc or Bcc recipients: no "to" then, and
        // Mailway sends it through an account that can carry one.
        $to = $this->getRecipients($email, $envelope);
        $payload = ['from' => $this->formatAddress($from[0])]
            + ($to ? ['to' => $this->formatAddresses($to)] : [])
            + ['subject' => $email->getSubject() ?? ''];
        if ($addresses = $email->getCc()) {
            $payload['cc'] = $this->formatAddresses($addresses);
        }
        if ($addresses = $email->getBcc()) {
            $payload['bcc'] = $this->formatAddresses($addresses);
        }
        if ($addresses = $email->getReplyTo()) {
            $payload['reply_to'] = $this->formatAddresses($addresses);
        }
        if (null !== $html = $email->getHtmlBody()) {
            $payload['html'] = $this->bodyToString($html, $email->getHtmlCharset());
        }
        if (null !== $text = $email->getTextBody()) {
            $payload['text'] = $this->bodyToString($text, $email->getTextCharset());
        }
        if ($attachments = $this->prepareAttachments($email)) {
            $payload['attachments'] = $attachments;
        }

        $fallback = 'Send this message with '.self::BYTE_FOR_BYTE.'.';
        // The other transports refuse an option header with parameters too.
        $options = MailwayOptions::fromHeaders($email->getHeaders(), 'Remove the parameters from the header.');

        // Header names are case-insensitive: all() keys them in lowercase,
        // while getName() keeps each spelling, so X-Tag and x-tag are one name.
        $seen = [];

        foreach ($email->getHeaders()->all() as $name => $header) {
            if (\in_array($name, self::FIELD_HEADERS, true) || MailwayOptions::isOption($header)) {
                continue;
            }

            if ('return-path' === $name) {
                throw new InvalidArgumentException('Mailway sets the bounce address through your provider, so the Mailway API can\'t carry a "Return-Path" header. Remove it (in Laravel, the mail.return_path setting), or send this message with '.self::BYTE_FOR_BYTE.'.');
            }

            if (\in_array($name, self::UNSUPPORTED_HEADERS, true)) {
                throw new InvalidArgumentException(\sprintf('The Mailway API builds the message from its fields, so it can\'t carry a "%s" header. Send this message with %s.', $header->getName(), self::BYTE_FOR_BYTE));
            }

            if (isset($seen[$name])) {
                throw new InvalidArgumentException(\sprintf('The Mailway API takes each header once, and the message has more than one "%s" header. Send this message with %s.', $header->getName(), self::BYTE_FOR_BYTE));
            }

            $seen[$name] = true;
            $payload['headers'][$header->getName()] = HeaderText::of($header, $fallback);
        }

        return [$payload + $options->fields, $options->idempotencyKey];
    }

    /**
     * @return list<array{filename: string, content: string, content_type: string, disposition?: string, content_id?: string}>
     */
    private function prepareAttachments(Email $email): array
    {
        $attachments = [];
        foreach ($email->getAttachments() as $attachment) {
            $headers = $attachment->getPreparedHeaders();
            $filename = (string) $headers->getHeaderParameter('Content-Disposition', 'filename');

            $item = [
                'filename' => $filename,
                'content' => base64_encode($attachment->getBody()),
                'content_type' => $attachment->getMediaType().'/'.$attachment->getMediaSubtype(),
            ];

            if ('inline' === $headers->getHeaderBody('Content-Disposition')) {
                // The HTML references an inline part as cid:<name> unless the
                // part was given an explicit Content-ID.
                $item['disposition'] = 'inline';
                $item['content_id'] = $attachment->hasContentId() ? $attachment->getContentId() : $filename;

                // A file name with a space, brackets or accents is a fine
                // name and not a content id: the API refuses it, so say so
                // here, where the part can still be given one.
                if (1 !== preg_match(self::CONTENT_ID, $item['content_id'])) {
                    throw new InvalidArgumentException(\sprintf('The inline attachment "%s" would be sent with the content id "%s", which the Mailway API can\'t use: a content id is made of letters, digits and the symbols !#$%%&\'*+/=?^_`{|}~-, with single dots between them, and may end in @ and a domain (letters, digits and hyphens, a hyphen never first or last in a label). Give the part one with DataPart::setContentId() and reference it as cid:<that id> in the HTML, or send this message with %s.', $filename, $item['content_id'], self::BYTE_FOR_BYTE));
                }
            }

            $attachments[] = $item;
        }

        return $attachments;
    }

    /**
     * @param resource|string $body
     */
    private function bodyToString($body, ?string $charset): string
    {
        if (\is_string($body)) {
            $contents = $body;
        } else {
            if (stream_get_meta_data($body)['seekable']) {
                rewind($body);
            }
            $contents = stream_get_contents($body);
            if (false === $contents) {
                throw new InvalidArgumentException('Unable to read the message body stream.');
            }
        }

        if (null === $charset || 'utf-8' === strtolower($charset)) {
            return $contents;
        }

        $converted = mb_convert_encoding($contents, 'UTF-8', $charset);
        if (false === $converted) {
            throw new InvalidArgumentException(\sprintf('Unable to convert the message body from "%s" to UTF-8.', $charset));
        }

        return $converted;
    }

    /**
     * @param Address[] $addresses
     *
     * @return list<string|array{email: string, name: string}>
     */
    private function formatAddresses(array $addresses): array
    {
        return array_values(array_map($this->formatAddress(...), $addresses));
    }

    /**
     * @return string|array{email: string, name: string}
     */
    private function formatAddress(Address $address): string|array
    {
        if ('' === $address->getName()) {
            return $address->getEncodedAddress();
        }

        return ['email' => $address->getEncodedAddress(), 'name' => $address->getName()];
    }
}
