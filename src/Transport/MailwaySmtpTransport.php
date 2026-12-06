<?php

namespace Mailway\Mailer\Transport;

use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\InvalidArgumentException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mime\Header\DateHeader;
use Symfony\Component\Mime\Message;
use Symfony\Component\Mime\RawMessage;

/**
 * Submits to Mailway's SMTP relay, which relays the message byte-for-byte
 * apart from the changes listed at
 * https://mailway.net/docs/smtp#what-happens-to-your-message.
 *
 * Port 465 (and the 2465 alternate) is TLS from the first byte. Every other
 * Mailway port upgrades with STARTTLS, which this transport requires where
 * Symfony Mailer supports requiring it (7.4 and 8; 6.4 can't), so a connection that
 * doesn't offer it is refused before the credential is sent.
 *
 * Of the X-Mailway-* options, Mailway's SMTP relay reads only
 * X-Mailway-Scheduled-At (https://mailway.net/docs/smtp#sending-later), and it
 * removes every X-Mailway-* header before the provider gets the message. So
 * the schedule goes through, written as the RFC 3339 date-time the relay
 * reads, and a message carrying any other option is refused rather than sent
 * without it: a paused or routed mail would otherwise go out at once.
 */
final class MailwaySmtpTransport extends EsmtpTransport
{
    public const DEFAULT_HOST = 'smtp.mailway.net';
    public const DEFAULT_PORT = 465;

    private const IMPLICIT_TLS_PORTS = [465, 2465];

    public function __construct(
        string $username,
        #[\SensitiveParameter] string $password,
        ?string $host = null,
        ?int $port = null,
        ?EventDispatcherInterface $dispatcher = null,
        ?LoggerInterface $logger = null,
    ) {
        $port ??= self::DEFAULT_PORT;
        $implicitTls = \in_array($port, self::IMPLICIT_TLS_PORTS, true);

        parent::__construct($host ?? self::DEFAULT_HOST, $port, $implicitTls, $dispatcher, $logger);

        if (!$implicitTls && method_exists($this, 'setRequireTls')) {
            $this->setRequireTls(true);
        }

        $this->setUsername($username);
        $this->setPassword($password);
    }

    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        if ($message instanceof Message) {
            foreach (MailwayApiTransport::OPTION_HEADERS as $name) {
                if (MailwayApiTransport::HEADER_SCHEDULED_AT !== $name && $message->getHeaders()->has($name)) {
                    throw new InvalidArgumentException(\sprintf('Over SMTP this package doesn\'t send Mailway\'s option headers such as "%s": the relay would ignore it. Send this message with "mailway://", or remove the header.', $name));
                }
            }

            $message = $this->withScheduleAsRfc3339($message);
        }

        return parent::send($message, $envelope);
    }

    /**
     * The relay reads X-Mailway-Scheduled-At as an RFC 3339 date-time and
     * refuses anything else with a 554 before accepting the mail. A schedule
     * set as a date header (addDateHeader()) renders as an RFC 5322 date, so
     * it is rewritten, on a copy: the caller's message is left as it was. A
     * text value goes as it is, and the relay checks it.
     */
    private function withScheduleAsRfc3339(Message $message): Message
    {
        $header = $message->getHeaders()->get(MailwayApiTransport::HEADER_SCHEDULED_AT);

        if (!$header instanceof DateHeader) {
            return $message;
        }

        $message = clone $message;
        $message->getHeaders()->remove(MailwayApiTransport::HEADER_SCHEDULED_AT);
        $message->getHeaders()->addTextHeader(MailwayApiTransport::HEADER_SCHEDULED_AT, $header->getDateTime()->format(\DATE_RFC3339));

        return $message;
    }

    /**
     * Mailway's 250 names the mail's uid ("250 2.0.0 Received as m.<ulid>,
     * safe with Mailway"), the same id mailway+api returns, so the sent
     * message's id is the Mailway mail uid on both transports. An older reply
     * ("Received as <session>.<n>") yields no id, and the sent message keeps
     * its Message-ID, as Symfony's own parser would.
     */
    protected function parseMessageId(string $mtaResult): string
    {
        return preg_match('/^250 \d\.\d\.\d Received as (?P<id>m\.[0-9a-hjkmnp-tv-z]{26})\b/m', $mtaResult, $matches) ? $matches['id'] : '';
    }
}
