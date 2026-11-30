<?php

namespace Mailway\Mailer\Tests\Transport;

use Mailway\Mailer\Transport\MailwayApiTransport;
use Mailway\Mailer\Transport\MailwayHttpsTransport;
use Mailway\Mailer\Transport\MailwaySmtpTransport;
use Mailway\Mailer\Transport\MailwayTransportFactory;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\Mailer\Test\AbstractTransportFactoryTestCase;
use Symfony\Component\Mailer\Test\IncompleteDsnTestTrait;
use Symfony\Component\Mailer\Transport\Dsn;
use Symfony\Component\Mailer\Transport\TransportFactoryInterface;

class MailwayTransportFactoryTest extends AbstractTransportFactoryTestCase
{
    use IncompleteDsnTestTrait;

    private const KEY = 'mw_live_0123456789abcdefghijABCDEFGHIJ0123456789';
    private const SMTP_USER = 'mw_user_01kx0q6v8b5q2c7m3n4p5r6s7t';
    private const SMTP_PASSWORD = 'mw_pass_0123456789abcdefghijABCDEFGHIJ0123456789';

    // Not $client / $logger: Symfony 6.4's TransportFactoryTestCase has
    // instance properties by those names.
    private static ?MockHttpClient $mockClient = null;
    private static ?NullLogger $nullLogger = null;

    public function getFactory(): TransportFactoryInterface
    {
        return new MailwayTransportFactory(null, self::client(), self::logger());
    }

    public static function supportsProvider(): iterable
    {
        yield [new Dsn('mailway', 'default'), true];
        yield [new Dsn('mailway+api', 'default'), true];
        yield [new Dsn('mailway+smtp', 'default'), true];
        yield [new Dsn('mailway+api', 'example.com'), true];
        yield [new Dsn('mailway+https', 'default'), true];
        yield [new Dsn('mailway+http', 'default'), false];
        yield [new Dsn('resend+api', 'default'), false];
    }

    public static function createProvider(): iterable
    {
        $client = self::client();
        $logger = self::logger();

        yield 'api' => [
            new Dsn('mailway+api', 'default', self::KEY),
            new MailwayApiTransport(self::KEY, $client, null, $logger),
        ];

        yield 'api with host and port' => [
            new Dsn('mailway+api', 'example.com', self::KEY, null, 8443),
            (new MailwayApiTransport(self::KEY, $client, null, $logger))->setHost('example.com')->setPort(8443),
        ];

        yield 'https' => [
            new Dsn('mailway+https', 'default', self::KEY),
            new MailwayHttpsTransport(self::KEY, $client, null, $logger),
        ];

        yield 'https with host and port' => [
            new Dsn('mailway+https', 'example.com', self::KEY, null, 8443),
            (new MailwayHttpsTransport(self::KEY, $client, null, $logger))->setHost('example.com')->setPort(8443),
        ];

        yield 'mailway is https' => [
            new Dsn('mailway', 'default', self::KEY),
            new MailwayHttpsTransport(self::KEY, $client, null, $logger),
        ];

        yield 'mailway with host and port' => [
            new Dsn('mailway', 'example.com', self::KEY, null, 8443),
            (new MailwayHttpsTransport(self::KEY, $client, null, $logger))->setHost('example.com')->setPort(8443),
        ];

        yield 'smtp' => [
            new Dsn('mailway+smtp', 'default', self::SMTP_USER, self::SMTP_PASSWORD),
            new MailwaySmtpTransport(self::SMTP_USER, self::SMTP_PASSWORD, null, null, null, $logger),
        ];

        yield 'smtp sandbox on 587' => [
            new Dsn('mailway+smtp', 'smtp.mailway.dev', self::SMTP_USER, self::SMTP_PASSWORD, 587),
            new MailwaySmtpTransport(self::SMTP_USER, self::SMTP_PASSWORD, 'smtp.mailway.dev', 587, null, $logger),
        ];
    }

    public static function unsupportedSchemeProvider(): iterable
    {
        yield [
            new Dsn('mailway+foo', 'default', self::KEY),
            'The "mailway+foo" scheme is not supported; supported schemes for mailer "mailway" are: "mailway", "mailway+api", "mailway+https", "mailway+smtp".',
        ];
    }

    /**
     * @return iterable<string, array{Dsn}>
     */
    public static function incompleteDsnProvider(): iterable
    {
        yield 'api without a key' => [new Dsn('mailway+api', 'default')];
        yield 'https without a key' => [new Dsn('mailway+https', 'default')];
        yield 'smtp without a password' => [new Dsn('mailway+smtp', 'default', self::SMTP_USER)];
        yield 'mailway without a key' => [new Dsn('mailway', 'default')];
    }

    private static function client(): MockHttpClient
    {
        return self::$mockClient ??= new MockHttpClient();
    }

    private static function logger(): NullLogger
    {
        return self::$nullLogger ??= new NullLogger();
    }
}
