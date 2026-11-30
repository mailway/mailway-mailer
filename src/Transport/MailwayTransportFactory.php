<?php

namespace Mailway\Mailer\Transport;

use Symfony\Component\Mailer\Exception\UnsupportedSchemeException;
use Symfony\Component\Mailer\Transport\AbstractTransportFactory;
use Symfony\Component\Mailer\Transport\Dsn;
use Symfony\Component\Mailer\Transport\TransportInterface;

/**
 * mailway+https://API_KEY@default (the message itself, over HTTPS; also "mailway://")
 * mailway+api://API_KEY@default (the message as fields)
 * mailway+smtp://USERNAME:PASSWORD@default.
 *
 * "default" picks Mailway's production host; a mw_test_ API key picks the
 * sandbox (api.mailway.dev) on its own. Any other host, and a port, override.
 */
final class MailwayTransportFactory extends AbstractTransportFactory
{
    public function create(Dsn $dsn): TransportInterface
    {
        $host = 'default' === $dsn->getHost() ? null : $dsn->getHost();

        return match ($dsn->getScheme()) {
            'mailway+smtp' => new MailwaySmtpTransport($this->getUser($dsn), $this->getPassword($dsn), $host, $dsn->getPort(), $this->dispatcher, $this->logger),
            'mailway+api' => (new MailwayApiTransport($this->getUser($dsn), $this->client, $this->dispatcher, $this->logger))
                ->setHost($host)
                ->setPort($dsn->getPort()),
            'mailway', 'mailway+https' => (new MailwayHttpsTransport($this->getUser($dsn), $this->client, $this->dispatcher, $this->logger))
                ->setHost($host)
                ->setPort($dsn->getPort()),
            default => throw new UnsupportedSchemeException($dsn, 'mailway', $this->getSupportedSchemes()),
        };
    }

    /**
     * @return list<string>
     */
    protected function getSupportedSchemes(): array
    {
        return ['mailway', 'mailway+api', 'mailway+https', 'mailway+smtp'];
    }
}
