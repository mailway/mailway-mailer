<?php

namespace Mailway\Mailer\Tests\Webhook;

use Mailway\Mailer\RemoteEvent\MailwayPayloadConverter;
use Mailway\Mailer\Webhook\MailwayRequestParser;
use Mailway\Mailer\Webhook\MailwaySignature;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Mailer\Exception\InvalidArgumentException;
use Symfony\Component\RemoteEvent\RemoteEvent;
use Symfony\Component\Webhook\Client\RequestParserInterface;
use Symfony\Component\Webhook\Exception\RejectWebhookException;
use Symfony\Component\Webhook\Test\AbstractRequestParserTestCase;

/**
 * Symfony's AbstractRequestParserTestCase parses each Fixtures/*.json, signed
 * as Mailway signs it, and compares it with the RemoteEvent in the .php file
 * of the same name (testParse).
 */
class MailwayRequestParserTest extends AbstractRequestParserTestCase
{
    private const SECRET = 'whsec_5f0c2e9a7b1d43e8a6c2f19d0b7e4a31';
    private const TIMESTAMP = 1793567112;

    public function testEveryMailwayEventTypeHasAFixture(): void
    {
        $types = array_map(static fn (string $file): string => json_decode((string) file_get_contents($file), true)['type'], glob(__DIR__.'/Fixtures/*.json') ?: []);

        foreach (['mail.accepted', 'mail.sent', 'mail.delivered', 'mail.bounced', 'mail.delayed', 'mail.complained', 'mail.failed', 'mail.suppressed', 'webhook.test'] as $type) {
            $this->assertContains($type, $types);
        }
    }

    public function testAnEventTypeAddedLaterStillParses(): void
    {
        $payload = '{"id":"we.01kx0q8d2e3f4g5h6j7k8m9n0z","type":"mail.opened","created_at":"2026-11-01T21:05:12.345Z","data":{"mail":{"uid":"m.01kx0q6v8b5q2c7m3n4p5r6s7t"}}}';

        $event = $this->createParser()->parse($this->createRequest($payload), self::SECRET);

        $this->assertInstanceOf(RemoteEvent::class, $event);
        $this->assertSame('mail.opened', $event->getName());
        $this->assertSame('m.01kx0q6v8b5q2c7m3n4p5r6s7t', $event->getId());
    }

    /**
     * @return iterable<string, array{int, bool}>
     */
    public static function getClockOffsets(): iterable
    {
        yield 'at the past edge' => [300, true];
        yield 'at the future edge' => [-300, true];
        yield 'too old' => [301, false];
        yield 'too far in the future' => [-301, false];
    }

    #[DataProvider('getClockOffsets')]
    public function testTimestampWindow(int $offset, bool $accepted): void
    {
        $request = $this->createRequest($this->fixture('delivered'));
        $parser = new MailwayRequestParser(new MailwayPayloadConverter(), new MockClock('@'.(self::TIMESTAMP + $offset)));

        if (!$accepted) {
            $this->expectException(RejectWebhookException::class);
            $this->expectExceptionMessage('The signature timestamp differs from this server\'s clock by more than 300 seconds.');
        }

        $this->assertNotNull($parser->parse($request, self::SECRET));
    }

    public function testWrongSecretIsRejected(): void
    {
        $this->expectException(RejectWebhookException::class);
        $this->expectExceptionMessage('The signature does not match.');

        $this->createParser()->parse($this->createRequest($this->fixture('delivered')), 'whsec_00000000000000000000000000000000');
    }

    public function testTamperedBodyIsRejectedBeforeItIsParsed(): void
    {
        $request = $this->createRequest($this->fixture('delivered'));
        $tampered = Request::create('/', 'POST', [], [], [], $request->server->all(), '{"id":"we.x","type":"mail.delivered","data":{}}');

        $this->expectException(RejectWebhookException::class);
        $this->expectExceptionMessage('The signature does not match.');

        $this->createParser()->parse($tampered, self::SECRET);
    }

    public function testMissingSignatureHeaderIsRejected(): void
    {
        $request = Request::create('/', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], $this->fixture('delivered'));

        $this->expectException(RejectWebhookException::class);
        $this->expectExceptionMessage('The X-Mailway-Signature header is missing.');

        $this->createParser()->parse($request, self::SECRET);
    }

    public function testANonJsonBodyDoesNotMatch(): void
    {
        $request = Request::create('/', 'POST', [], [], [], [
            'HTTP_X_MAILWAY_SIGNATURE' => MailwaySignature::sign('event=delivered', self::SECRET, self::TIMESTAMP),
        ], 'event=delivered');

        $this->expectException(RejectWebhookException::class);
        $this->expectExceptionMessage('Request does not match.');

        $this->createParser()->parse($request, self::SECRET);
    }

    public function testMalformedSignatureHeaderIsRejected(): void
    {
        $request = $this->createRequest($this->fixture('delivered'));
        $request->headers->set(MailwaySignature::HEADER, 'v1=abc');

        $this->expectException(RejectWebhookException::class);
        $this->expectExceptionMessage('The X-Mailway-Signature header is malformed');

        $this->createParser()->parse($request, self::SECRET);
    }

    public function testSignedButMalformedPayloadIsRejected(): void
    {
        $this->expectException(RejectWebhookException::class);
        $this->expectExceptionMessage('Payload is malformed.');

        $this->createParser()->parse($this->createRequest('{"type":"mail.delivered"}'), self::SECRET);
    }

    public function testDeliveryEventWithoutAMailUidIsRejected(): void
    {
        $this->expectException(RejectWebhookException::class);
        $this->expectExceptionMessage('Payload is missing "data.mail.uid".');

        $this->createParser()->parse($this->createRequest('{"id":"we.x","type":"mail.delivered","created_at":"2026-11-01T21:05:12.345Z","data":{}}'), self::SECRET);
    }

    public function testEmptySecretIsAConfigurationError(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A non-empty secret is required.');

        $this->createParser()->parse($this->createRequest($this->fixture('delivered')), '');
    }

    protected function createRequestParser(): RequestParserInterface
    {
        return $this->createParser();
    }

    protected function getSecret(): string
    {
        return self::SECRET;
    }

    private function createParser(): MailwayRequestParser
    {
        return new MailwayRequestParser(new MailwayPayloadConverter(), new MockClock('@'.self::TIMESTAMP));
    }

    /**
     * The request Mailway's DeliverWebhook job sends: the raw JSON body,
     * signed over "<t>.<body>" with the endpoint's secret.
     */
    protected function createRequest(string $payload): Request
    {
        $payload = rtrim($payload, "\n");

        return Request::create('/', 'POST', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_USER_AGENT' => 'Mailway-Webhooks/1.0',
            'HTTP_X_MAILWAY_EVENT' => json_decode($payload, true)['type'] ?? '',
            'HTTP_X_MAILWAY_DELIVERY' => json_decode($payload, true)['id'] ?? '',
            'HTTP_X_MAILWAY_SIGNATURE' => MailwaySignature::sign($payload, self::SECRET, self::TIMESTAMP),
        ], $payload);
    }

    private function fixture(string $name): string
    {
        return (string) file_get_contents(__DIR__.'/Fixtures/'.$name.'.json');
    }
}
