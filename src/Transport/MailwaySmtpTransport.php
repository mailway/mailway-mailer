<?php

namespace Mailway\Mailer\Transport;

use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\InvalidArgumentException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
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
 * Mailway's SMTP relay doesn't read the X-Mailway-* options of the API
 * transport, so a message carrying one is refused rather than sent without
 * it: a paused or scheduled mail would otherwise go out at once.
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
                if ($message->getHeaders()->has($name)) {
                    throw new InvalidArgumentException(\sprintf('Mailway\'s SMTP relay doesn\'t read the "%s" header, so the option would be ignored. Send this message with "mailway+https" or "mailway+api", or remove the header.', $name));
                }
            }
        }

        return parent::send($message, $envelope);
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
