<?php

namespace Mailway\Mailer\Tests\Transport;

use Mailway\Mailer\Transport\MailwayApiTransport;
use Mailway\Mailer\Transport\MailwaySmtpTransport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mailer\Exception\InvalidArgumentException;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;
use Symfony\Component\Mime\Email;

class MailwaySmtpTransportTest extends TestCase
{
    #[DataProvider('getTransportData')]
    public function testConnectionSettings(MailwaySmtpTransport $transport, string $host, int $port, bool $implicitTls): void
    {
        /** @var SocketStream $stream */
        $stream = $transport->getStream();

        $this->assertSame($host, $stream->getHost());
        $this->assertSame($port, $stream->getPort());
        $this->assertSame($implicitTls, $stream->isTLS());
        $this->assertSame('mw_user_01kx0q6v8b5q2c7m3n4p5r6s7t', $transport->getUsername());
        $this->assertSame('mw_pass_secret', $transport->getPassword());
    }

    /**
     * @return iterable<string, array{MailwaySmtpTransport, string, int, bool}>
     */
    public static function getTransportData(): iterable
    {
        $user = 'mw_user_01kx0q6v8b5q2c7m3n4p5r6s7t';

        yield 'default: smtp.mailway.net:465, TLS from the first byte' => [new MailwaySmtpTransport($user, 'mw_pass_secret'), 'smtp.mailway.net', 465, true];
        yield '587 upgrades with STARTTLS' => [new MailwaySmtpTransport($user, 'mw_pass_secret', null, 587), 'smtp.mailway.net', 587, false];
        yield '2465 is the implicit-TLS alternate' => [new MailwaySmtpTransport($user, 'mw_pass_secret', null, 2465), 'smtp.mailway.net', 2465, true];
        yield 'sandbox host' => [new MailwaySmtpTransport($user, 'mw_pass_secret', 'smtp.mailway.dev'), 'smtp.mailway.dev', 465, true];
    }

    public function testToString(): void
    {
        $this->assertSame('smtps://smtp.mailway.net', (string) new MailwaySmtpTransport('u', 'p'));
        $this->assertSame('smtp://smtp.mailway.net:587', (string) new MailwaySmtpTransport('u', 'p', null, 587));
    }

    public function testStarttlsPortsRequireTls(): void
    {
        if (!method_exists(EsmtpTransport::class, 'setRequireTls')) {
            $this->markTestSkipped('Symfony Mailer before 7.3 cannot require STARTTLS.');
        }

        $this->assertTrue((new MailwaySmtpTransport('u', 'p', null, 587))->isTlsRequired());
        $this->assertFalse((new MailwaySmtpTransport('u', 'p'))->isTlsRequired(), 'Port 465 is TLS from the first byte; there is no STARTTLS to require.');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function getMtaResults(): iterable
    {
        yield 'the mail uid' => ["250 2.0.0 Received as m.01kx0q6v8b5q2c7m3n4p5r6s7t, safe with Mailway\r\n", 'm.01kx0q6v8b5q2c7m3n4p5r6s7t'];
        yield 'an older relay reply without the mail uid' => ["250 2.0.0 Received as 7fq2kx9c4m1d8p3v.0, safe with Mailway\r\n", ''];
        yield 'Postfix-style reply' => ["250 2.0.0 Ok: queued as 4ABCDEF\r\n", ''];
        yield 'not a uid (uppercase, wrong length)' => ["250 2.0.0 Received as m.01KX0Q6V8B5Q2C7M3N4P5R6S7T, safe with Mailway\r\n", ''];
    }

    #[DataProvider('getMtaResults')]
    public function testTheMailUidFromThe250IsTheMessageId(string $mtaResult, string $expected): void
    {
        $parse = new \ReflectionMethod(MailwaySmtpTransport::class, 'parseMessageId');

        $this->assertSame($expected, $parse->invoke(new MailwaySmtpTransport('u', 'p'), $mtaResult));
    }

    public function testMailwayOptionsAreRefusedBecauseTheRelayDoesNotReadThem(): void
    {
        $email = (new Email())->from('billing@example.com')->to('customer@example.org')->subject('Hello')->text('Hi.');
        $email->getHeaders()->addTextHeader(MailwayApiTransport::HEADER_PAUSED, 'true');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Mailway\'s SMTP relay doesn\'t read the "X-Mailway-Paused" header');

        // Refused before any connection is opened: the host doesn't resolve.
        (new MailwaySmtpTransport('u', 'p', 'smtp.invalid'))->send($email);
    }
}
