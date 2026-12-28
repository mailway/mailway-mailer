<?php

namespace Mailway\Mailer\Tests\Webhook;

use Mailway\Mailer\RemoteEvent\MailwayPayloadConverter;
use Mailway\Mailer\Webhook\MailwayRequestParser;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Mailer\Exception\InvalidArgumentException;
use Symfony\Component\Webhook\Client\RequestParserInterface;
use Symfony\Component\Webhook\Exception\RejectWebhookException;
use Symfony\Component\Webhook\Test\AbstractRequestParserTestCase;

class MailwayRequestParserTest extends AbstractRequestParserTestCase
{
    private const SECRET = 'whsec_4f1c2b7e9a3d5c6b8e0f1a2b3c4d5e6f';
    private const TIMESTAMP = 1793567116;

    #[DataProvider('getStaleClockOffsets')]
    public function testStaleTimestampIsRejected(int $offset): void
    {
        $request = $this->createRequest($this->getPayload());

        $this->expectException(RejectWebhookException::class);
        $this->expectExceptionMessage('Timestamp is outside the allowed time window.');

        $this->createRequestParser($offset)->parse($request, self::SECRET);
    }

    public static function getStaleClockOffsets(): iterable
    {
        yield 'too old' => [301];
        yield 'too far in the future' => [-301];
    }

    #[DataProvider('getToleratedClockOffsets')]
    public function testTimestampWithinTheToleranceIsAccepted(int $offset): void
    {
        $request = $this->createRequest($this->getPayload());

        $this->assertNotNull($this->createRequestParser($offset)->parse($request, self::SECRET));
    }

    public static function getToleratedClockOffsets(): iterable
    {
        yield 'at the past edge' => [300];
        yield 'at the future edge' => [-300];
    }

    public function testTheTimestampIsCheckedAgainstTheSystemTimeWithoutAClock(): void
    {
        $this->expectException(RejectWebhookException::class);
        $this->expectExceptionMessage('Timestamp is outside the allowed time window.');

        (new MailwayRequestParser(new MailwayPayloadConverter()))->parse($this->createRequest($this->getPayload(), 1), self::SECRET);
    }

    #[DataProvider('getSignaturePositions')]
    public function testAnyMatchingSignatureIsAccepted(string $format): void
    {
        $request = $this->createRequest($this->getPayload());
        [$timestamp, $signature] = explode(',', $request->headers->get('X-Mailway-Signature'));
        $request->headers->set('X-Mailway-Signature', \sprintf($format, $timestamp, $signature, 'v1='.str_repeat('0', 64)));

        $this->assertNotNull($this->createRequestParser()->parse($request, self::SECRET));
    }

    public static function getSignaturePositions(): iterable
    {
        yield 'first' => ['%1$s,%2$s,%3$s'];
        yield 'last' => ['%1$s,%3$s,%2$s'];
        yield 'after a space' => ['%1$s, %2$s'];
    }

    public function testAnotherSecretIsRejected(): void
    {
        $this->expectException(RejectWebhookException::class);
        $this->expectExceptionMessage('Invalid signature.');

        $this->createRequestParser()->parse($this->createRequest($this->getPayload()), 'whsec_00000000000000000000000000000000');
    }

    public function testAChangedBodyIsRejected(): void
    {
        $headers = $this->createRequest($this->getPayload())->headers;
        $request = $this->createRequest(str_replace('customer@', 'attacker@', $this->getPayload()));
        $request->headers->replace($headers->all());

        $this->expectException(RejectWebhookException::class);
        $this->expectExceptionMessage('Invalid signature.');

        $this->createRequestParser()->parse($request, self::SECRET);
    }

    #[DataProvider('getMalformedSignatures')]
    public function testMalformedSignatureIsRejected(string $signature): void
    {
        $request = $this->createRequest($this->getPayload());
        $request->headers->set('X-Mailway-Signature', $signature);

        $this->expectException(RejectWebhookException::class);
        $this->expectExceptionMessage('Invalid signature.');

        $this->createRequestParser()->parse($request, self::SECRET);
    }

    public static function getMalformedSignatures(): iterable
    {
        yield 'empty' => [''];
        yield 'no timestamp' => ['v1=5257a869e7'];
        yield 'timestamp is not a number' => ['t=now,v1=5257a869e7'];
        yield 'no signature' => ['t='.self::TIMESTAMP];
        yield 'empty signature' => ['t='.self::TIMESTAMP.',v1='];
    }

    #[DataProvider('getOtherRequests')]
    public function testOtherRequestIsRejected(\Closure $change): void
    {
        $request = $this->createRequest($this->getPayload());
        $change($request);

        $this->expectException(RejectWebhookException::class);
        $this->expectExceptionMessage('Request does not match.');

        $this->createRequestParser()->parse($request, self::SECRET);
    }

    public static function getOtherRequests(): iterable
    {
        yield 'no signature' => [static fn (Request $request) => $request->headers->remove('X-Mailway-Signature')];
        yield 'not a POST' => [static fn (Request $request) => $request->setMethod('PUT')];
    }

    public function testABodyThatIsNotJsonIsRejected(): void
    {
        $this->expectException(RejectWebhookException::class);
        $this->expectExceptionMessage('Request does not match.');

        $this->createRequestParser()->parse($this->createRequest('mail.delivered'), self::SECRET);
    }

    public function testMalformedPayloadIsRejected(): void
    {
        $this->expectException(RejectWebhookException::class);
        $this->expectExceptionMessage('Payload is malformed.');

        $this->createRequestParser()->parse($this->createRequest('{"id":"we.01kx0q8d2e3f4g5h6j7k8m9n0r"}'), self::SECRET);
    }

    public function testEmptySecretIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A non-empty secret is required.');

        $this->createRequestParser()->parse($this->createRequest($this->getPayload()), '');
    }

    protected function createRequestParser(int $offset = 0): RequestParserInterface
    {
        return new MailwayRequestParser(new MailwayPayloadConverter(), new MockClock('@'.(self::TIMESTAMP + $offset)));
    }

    protected function getSecret(): string
    {
        return self::SECRET;
    }

    protected function createRequest(string $payload, int $timestamp = self::TIMESTAMP): Request
    {
        return Request::create('/', 'POST', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_MAILWAY_SIGNATURE' => 't='.$timestamp.',v1='.hash_hmac('sha256', $timestamp.'.'.$payload, self::SECRET),
        ], $payload);
    }

    private function getPayload(): string
    {
        return file_get_contents(__DIR__.'/Fixtures/delivered.json');
    }
}
