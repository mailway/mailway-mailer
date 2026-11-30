<?php

namespace Mailway\Mailer\Tests\RemoteEvent;

use Mailway\Mailer\RemoteEvent\MailwayPayloadConverter;
use PHPUnit\Framework\TestCase;
use Symfony\Component\RemoteEvent\Event\Mailer\MailerDeliveryEvent;
use Symfony\Component\RemoteEvent\Exception\ParseException;

class MailwayPayloadConverterTest extends TestCase
{
    public function testNullMetadataAndNoRecipientsAreEmpty(): void
    {
        $event = (new MailwayPayloadConverter())->convert([
            'id' => 'we.01kx0q8d2e3f4g5h6j7k8m9n0r',
            'type' => 'mail.delivered',
            'created_at' => '2026-11-01T21:05:15.004Z',
            'data' => ['mail' => ['uid' => 'm.01kx0q6v8b5q2c7m3n4p5r6s7t', 'to' => [], 'tags' => [], 'metadata' => null]],
        ]);

        $this->assertInstanceOf(MailerDeliveryEvent::class, $event);
        $this->assertSame([], $event->getMetadata());
        $this->assertSame('', $event->getRecipientEmail());
        $this->assertSame('', $event->getReason());
    }

    public function testBounceWithoutRecipientDetailFallsBackToTheSubtype(): void
    {
        $event = (new MailwayPayloadConverter())->convert([
            'id' => 'we.01kx0q8d2e3f4g5h6j7k8m9n0s',
            'type' => 'mail.bounced',
            'created_at' => '2026-11-01T21:05:16.500Z',
            'data' => [
                'mail' => ['uid' => 'm.01kx0q6v8b5q2c7m3n4p5r6s7t', 'to' => ['customer@example.org']],
                'bounce' => 'permanent',
                'diagnostic' => ['kind' => 'bounce', 'bounce_subtype' => 'NoEmail', 'recipients' => []],
            ],
        ]);

        $this->assertInstanceOf(MailerDeliveryEvent::class, $event);
        $this->assertSame(MailerDeliveryEvent::BOUNCE, $event->getName());
        $this->assertSame('customer@example.org', $event->getRecipientEmail());
        $this->assertSame('NoEmail', $event->getReason());
    }

    /**
     * Version 1 of the payload names a bounce's kind in data.bounce
     * ("transient" or "permanent").
     */
    public function testATransientBounceIsDeferred(): void
    {
        $event = (new MailwayPayloadConverter())->convert([
            'id' => 'we.01kx0q8d2e3f4g5h6j7k8m9n0s',
            'type' => 'mail.bounced',
            'created_at' => '2026-11-01T21:05:16.500Z',
            'data' => [
                'occurred_at' => '2026-11-01T21:05:16.000Z',
                'mail' => ['uid' => 'm.01kx0q6v8b5q2c7m3n4p5r6s7t', 'to' => ['customer@example.org']],
                'recipients' => ['customer@example.org'],
                'bounce' => 'transient',
            ],
        ]);

        $this->assertSame(MailerDeliveryEvent::DEFERRED, $event->getName());
    }

    /**
     * The event's date is when it happened, not when the delivery was built.
     */
    public function testTheDateIsOccurredAt(): void
    {
        $event = (new MailwayPayloadConverter())->convert([
            'id' => 'we.x',
            'type' => 'mail.accepted',
            'created_at' => '2026-11-01T21:05:12.345Z',
            'data' => ['occurred_at' => '2026-11-01T21:05:12.101Z', 'mail' => ['uid' => 'm.01kx0q6v8b5q2c7m3n4p5r6s7t']],
        ]);

        $this->assertInstanceOf(MailerDeliveryEvent::class, $event);
        $this->assertEquals(new \DateTimeImmutable('2026-11-01T21:05:12.101Z'), $event->getDate());
    }

    public function testAnInvalidOccurredAtIsNamed(): void
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('The payload\'s "data.occurred_at" is not a valid date: "".');

        (new MailwayPayloadConverter())->convert([
            'id' => 'we.x',
            'type' => 'mail.accepted',
            'created_at' => '2026-11-01T21:05:12.345Z',
            'data' => ['occurred_at' => null, 'mail' => ['uid' => 'm.01kx0q6v8b5q2c7m3n4p5r6s7t']],
        ]);
    }

    public function testInvalidDate(): void
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('The payload\'s "created_at" is not a valid date: "yesterday-ish".');

        (new MailwayPayloadConverter())->convert([
            'id' => 'we.x',
            'type' => 'mail.accepted',
            'created_at' => 'yesterday-ish',
            'data' => ['mail' => ['uid' => 'm.01kx0q6v8b5q2c7m3n4p5r6s7t']],
        ]);
    }

    public function testMissingDateIsNotNow(): void
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('is not a valid date: ""');

        (new MailwayPayloadConverter())->convert([
            'id' => 'we.x',
            'type' => 'mail.accepted',
            'data' => ['mail' => ['uid' => 'm.01kx0q6v8b5q2c7m3n4p5r6s7t']],
        ]);
    }

    public function testMissingType(): void
    {
        $this->expectException(ParseException::class);

        (new MailwayPayloadConverter())->convert(['id' => 'we.x', 'data' => []]);
    }
}
