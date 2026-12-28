<?php

namespace Mailway\Mailer\Transport;

use Symfony\Component\Mailer\Exception\InvalidArgumentException;
use Symfony\Component\Mailer\Exception\UnsupportedSchemeException;
use Symfony\Component\Mailer\Transport\AbstractTransportFactory;
use Symfony\Component\Mailer\Transport\Dsn;
use Symfony\Component\Mailer\Transport\TransportInterface;

final class MailwayTransportFactory extends AbstractTransportFactory
{
    public function create(Dsn $dsn): TransportInterface
    {
        $host = 'default' === $dsn->getHost() ? null : $dsn->getHost();
        $region = $dsn->getOption('region');
        $sandbox = $dsn->getOption('sandbox', 'false');

        // a typing error or an empty variable would otherwise send real emails, or send them outside the region
        if ('' === $region) {
            throw new InvalidArgumentException('The "region" option of a Mailway DSN must not be empty.');
        }
        if ('' === $sandbox || null === $sandbox = filter_var($sandbox, \FILTER_VALIDATE_BOOL, \FILTER_NULL_ON_FAILURE)) {
            throw new InvalidArgumentException('The "sandbox" option of a Mailway DSN must be "true" or "false".');
        }

        // the host would win, and the emails would leave the region or the sandbox without a sign of it
        if ($host && ($region || $sandbox)) {
            throw new InvalidArgumentException('The "region" and "sandbox" options of a Mailway DSN require the "default" host.');
        }

        return match ($dsn->getScheme()) {
            'mailway', 'mailway+https' => (new MailwayHttpTransport($this->getUser($dsn), $this->client, $this->dispatcher, $this->logger, $region, $sandbox))
                ->setHost($host)
                ->setPort($dsn->getPort()),
            'mailway+smtp' => (new MailwaySmtpTransport($this->getUser($dsn), $this->getPassword($dsn), $host, $dsn->getPort(), $this->dispatcher, $this->logger, $region, $sandbox))
                ->setRequireTls($dsn->getBooleanOption('require_tls', true)),
            default => throw new UnsupportedSchemeException($dsn, 'mailway', $this->getSupportedSchemes()),
        };
    }

    protected function getSupportedSchemes(): array
    {
        return ['mailway', 'mailway+https', 'mailway+smtp'];
    }
}
