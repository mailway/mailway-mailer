<?php

namespace Mailway\Mailer\Tests\Webhook;

use Mailway\Mailer\Exception\InvalidSignatureException;
use Mailway\Mailer\Webhook\MailwaySignature;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class MailwaySignatureTest extends TestCase
{
    private const SECRET = 'whsec_5f0c2e9a7b1d43e8a6c2f19d0b7e4a31';
    private const PAYLOAD = '{"id":"we.01kx0q8d2e3f4g5h6j7k8m9n0y","type":"webhook.test"}';
    private const TIMESTAMP = 1793567112;

    public function testSignMatchesMailwaysConstruction(): void
    {
        // DeliverWebhook: hash_hmac('sha256', $timestamp.'.'.$body, $secret), the secret used as given.
        $expected = 't=1793567112,v1='.hash_hmac('sha256', '1793567112.'.self::PAYLOAD, self::SECRET);

        $this->assertSame($expected, MailwaySignature::sign(self::PAYLOAD, self::SECRET, self::TIMESTAMP));
    }

    public function testVerifyAcceptsAValidSignature(): void
    {
        $this->expectNotToPerformAssertions();

        MailwaySignature::verify(self::PAYLOAD, MailwaySignature::sign(self::PAYLOAD, self::SECRET, self::TIMESTAMP), self::SECRET, self::TIMESTAMP);
    }

    public function testVerifyAcceptsAnyMatchingV1(): void
    {
        $this->expectNotToPerformAssertions();

        $header = 't='.self::TIMESTAMP.',v1=0000,v1='.self::hmac(self::TIMESTAMP, self::PAYLOAD);

        MailwaySignature::verify(self::PAYLOAD, $header, self::SECRET, self::TIMESTAMP);
    }

    /**
     * A rotation grace window sends the new secret's signature and the old
     * one's: the matching one may come first, so keeping only the last v1
     * would refuse an authentic delivery.
     */
    public function testVerifyAcceptsTheMatchingV1BeforeAnotherOne(): void
    {
        $this->expectNotToPerformAssertions();

        $header = 't='.self::TIMESTAMP.',v1='.self::hmac(self::TIMESTAMP, self::PAYLOAD).',v1=0000';

        MailwaySignature::verify(self::PAYLOAD, $header, self::SECRET, self::TIMESTAMP);
    }

    /**
     * @return iterable<string, array{string, string, int, string}>
     */
    public static function getInvalidCases(): iterable
    {
        $valid = MailwaySignature::sign(self::PAYLOAD, self::SECRET, self::TIMESTAMP);

        $malformed = 'The X-Mailway-Signature header is malformed: expected "t=<timestamp>,v1=<signature>".';
        $window = 'The signature timestamp differs from this server\'s clock by more than 300 seconds.';
        $mismatch = 'The signature does not match.';

        yield 'empty header' => ['', self::PAYLOAD, self::TIMESTAMP, $malformed];
        yield 'no timestamp' => ['v1='.self::hmac(self::TIMESTAMP, self::PAYLOAD), self::PAYLOAD, self::TIMESTAMP, $malformed];
        yield 'no signature' => ['t='.self::TIMESTAMP, self::PAYLOAD, self::TIMESTAMP, $malformed];
        yield 'timestamp not a number' => ['t=yesterday,v1=abc', self::PAYLOAD, self::TIMESTAMP, $malformed];
        yield 'stale' => [$valid, self::PAYLOAD, self::TIMESTAMP + 301, $window];
        yield 'from the future' => [$valid, self::PAYLOAD, self::TIMESTAMP - 301, $window];
        yield 'body changed' => [$valid, self::PAYLOAD.' ', self::TIMESTAMP, $mismatch];
        yield 'timestamp changed' => [str_replace('t='.self::TIMESTAMP, 't='.(self::TIMESTAMP + 1), $valid), self::PAYLOAD, self::TIMESTAMP, $mismatch];
    }

    #[DataProvider('getInvalidCases')]
    public function testVerifyRejects(string $header, string $payload, int $now, string $message): void
    {
        $this->expectException(InvalidSignatureException::class);
        $this->expectExceptionMessage($message);

        MailwaySignature::verify($payload, $header, self::SECRET, $now);
    }

    public function testEmptySecretIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        MailwaySignature::verify(self::PAYLOAD, MailwaySignature::sign(self::PAYLOAD, '', self::TIMESTAMP), '', self::TIMESTAMP);
    }

    private static function hmac(int $timestamp, string $payload): string
    {
        return hash_hmac('sha256', $timestamp.'.'.$payload, self::SECRET);
    }
}
