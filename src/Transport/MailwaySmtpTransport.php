<?php

namespace Mailway\Mailer\Transport;

use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\Exception\InvalidArgumentException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mime\Message;

/**
 * @see https://mailway.net/docs/smtp
 */
final class MailwaySmtpTransport extends EsmtpTransport
{
    /**
     * Ports 465 (the default) and 2465 use TLS from the start. Any other port uses STARTTLS.
     */
    public function __construct(string $username, #[\SensitiveParameter] string $password, ?string $host = null, ?int $port = null, ?EventDispatcherInterface $dispatcher = null, ?LoggerInterface $logger = null, ?string $region = null, bool $sandbox = false)
    {
        $host ??= \sprintf('smtp.%smailway.%s', $region ? $region.'.' : '', $sandbox ? 'dev' : 'net');
        $port ??= 465;

        parent::__construct($host, $port, \in_array($port, [465, 2465], true), $dispatcher, $logger);

        $this->setRequireTls(true);
        $this->setUsername($username);
        $this->setPassword($password);
    }

    protected function doSend(SentMessage $message): void
    {
        $original = $message->getOriginalMessage();
        if ($original instanceof Message) {
            foreach ($original->getHeaders()->all() as $name => $header) {
                // The relay ignores the other options, so an email to hold back, for example, would be sent at once
                if (str_starts_with($name, 'x-mailway-') && 'x-mailway-scheduled-at' !== $name) {
                    throw new InvalidArgumentException(\sprintf('The SMTP relay of Mailway does not support the "%s" header, use the "mailway+https" scheme instead.', $header->getName()));
                }
            }
        }

        parent::doSend($message);
    }

    protected function parseMessageId(string $mtaResult): string
    {
        return preg_match('/^250 2\.0\.0 Received as (m\.[0-9a-z]{26})\b/m', $mtaResult, $matches) ? $matches[1] : '';
    }
}
