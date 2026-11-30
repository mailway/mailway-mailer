<?php

namespace Mailway\Mailer\Transport;

use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\InvalidArgumentException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractHttpTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Message;
use Symfony\Component\Mime\Part\DataPart;
use Symfony\Component\Mime\Part\Multipart\FormDataPart;
use Symfony\Component\Mime\RawMessage;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Sends the message itself, as Symfony serialised it, over HTTPS
 * (POST /v1/send/mime). Mailway relays it the way its SMTP relay does:
 * byte-for-byte, apart from the changes listed at
 * https://mailway.net/docs/smtp#what-happens-to-your-message.
 *
 * The envelope (sender and recipients, Bcc included) travels beside the
 * message, as on SMTP. Mailway's own options (TagHeader, MetadataHeader and
 * the X-Mailway-* headers) are read into the request and removed from the
 * message, so they never reach a recipient. Scheduling and routing aren't
 * taken on this endpoint yet; a message asking for either is refused, and
 * "mailway+api" takes them.
 */
final class MailwayHttpsTransport extends AbstractHttpTransport
{
    use MailwayHttpTrait;

    private const NOT_YET = ['scheduled_at' => MailwayApiTransport::HEADER_SCHEDULED_AT, 'routing' => MailwayApiTransport::HEADER_PROVIDER.' and '.MailwayApiTransport::HEADER_STRATEGY];

    /**
     * The options of each send in progress, innermost last: a MessageEvent
     * listener may send another message through this transport.
     *
     * @var list<MailwayOptions>
     */
    private array $options = [];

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
        return \sprintf('mailway+https://%s', $this->getEndpoint());
    }

    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        if (!$message instanceof Message) {
            return parent::send($message, $envelope);
        }

        $options = MailwayOptions::fromHeaders($message->getHeaders(), 'Remove the parameters from the header.');

        foreach (self::NOT_YET as $field => $headers) {
            if (isset($options->fields[$field])) {
                throw new InvalidArgumentException(\sprintf('"mailway+https" doesn\'t take %s yet. Send this message with "mailway+api".', $headers));
            }
        }

        $this->refuseASignatureOverOptions($message, $options);

        // The message as it goes out: without the option headers.
        $message = clone $message;
        foreach ($options->headers as $name) {
            $message->getHeaders()->remove($name);
        }

        $this->options[] = $options;

        try {
            return parent::send($message, $envelope);
        } finally {
            array_pop($this->options);
        }
    }

    protected function doSendHttp(SentMessage $sentMessage): ResponseInterface
    {
        $options = end($this->options) ?: null;

        // A MessageEvent listener runs after send() read and removed the
        // options: one it added now would reach the recipients as a header.
        $original = $sentMessage->getOriginalMessage();
        if ($original instanceof Message) {
            foreach ($original->getHeaders()->all() as $header) {
                if (MailwayOptions::isOption($header)) {
                    throw new InvalidArgumentException(\sprintf('The "%s" header was added after "mailway+https" read the Mailway options (by a listener), so it would reach the recipients. Set it on the message before sending it.', $header->getName()));
                }
            }
        }

        $envelope = $sentMessage->getEnvelope();

        $meta = [
            'recipients' => array_values(array_map(static fn (Address $address): string => $address->getEncodedAddress(), $envelope->getRecipients())),
            'sender' => $envelope->getSender()->getEncodedAddress(),
        ] + ($options->fields ?? []);

        $form = new FormDataPart([
            'message' => new DataPart($sentMessage->toString(), 'message.eml', 'message/rfc822'),
            'meta' => json_encode($meta, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE),
        ]);

        $response = $this->httpClient()->request('POST', 'https://'.$this->getEndpoint().'/v1/send/mime', [
            'headers' => $this->requestHeaders($options?->idempotencyKey) + $form->getPreparedHeaders()->toArray(),
            'body' => $form->bodyToIterable(),
        ]);

        $this->handleResponse($response, $sentMessage);

        return $response;
    }

    /**
     * A DKIM signature made before sending covers the headers its h= tag
     * names. Removing an option header it covers would make it fail, at
     * Mailway's check and at the recipient's.
     */
    private function refuseASignatureOverOptions(Message $message, MailwayOptions $options): void
    {
        if (!$options->headers) {
            return;
        }

        $removed = array_map('strtolower', $options->headers);

        foreach ($message->getHeaders()->all('dkim-signature') as $signature) {
            if (!preg_match('/(?:^|;)\s*h\s*=\s*([^;]+)/i', $signature->getBodyAsString(), $match)) {
                continue;
            }

            $signed = array_map(static fn (string $name): string => strtolower(trim($name)), explode(':', $match[1]));

            foreach (array_intersect($removed, $signed) as $name) {
                throw new InvalidArgumentException(\sprintf('The message\'s DKIM signature covers the "%s" header, which "mailway+https" removes, so the signature would fail. Leave Mailway\'s option headers out of the signature (the "headers_to_ignore" option of Symfony\'s DkimSigner).', $name));
            }
        }
    }
}
