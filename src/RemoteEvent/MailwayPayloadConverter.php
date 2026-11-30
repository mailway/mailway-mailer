<?php

namespace Mailway\Mailer\RemoteEvent;

use Symfony\Component\RemoteEvent\Event\Mailer\AbstractMailerEvent;
use Symfony\Component\RemoteEvent\Event\Mailer\MailerDeliveryEvent;
use Symfony\Component\RemoteEvent\Event\Mailer\MailerEngagementEvent;
use Symfony\Component\RemoteEvent\Exception\ParseException;
use Symfony\Component\RemoteEvent\PayloadConverterInterface;
use Symfony\Component\RemoteEvent\RemoteEvent;

/**
 * Maps a Mailway webhook payload onto Symfony's mailer events.
 *
 * The event id is the mail's uid (m.…), the id the API transport sets as the
 * sent message's id, so an event finds its message. To deduplicate, use the
 * payload's data.event_id (ev.…): one mail gets several events.
 *
 *  mail.accepted   → MailerDeliveryEvent "received" (Mailway has the mail)
 *  mail.delivered  → MailerDeliveryEvent "delivered"
 *  mail.bounced    → MailerDeliveryEvent "bounce", or "deferred" when data.bounce is "transient"
 *  mail.delayed    → MailerDeliveryEvent "deferred" (the provider is still trying)
 *  mail.failed     → MailerDeliveryEvent "dropped", the reason being Mailway's (rule, exhausted, …)
 *  mail.suppressed → MailerDeliveryEvent "dropped", reason "suppressed"
 *  mail.complained → MailerEngagementEvent "spam"
 *
 * The event's date is data.occurred_at (when it happened), or the envelope's
 * created_at for a payload without one. Its recipient is the first of
 * data.recipients on a delivery event.
 *
 * mail.sent (a provider accepted the handoff) has no Symfony counterpart, and
 * webhook.test isn't about a mail: both, and any type added later, come back
 * as a plain RemoteEvent named after the Mailway type, with the full payload.
 */
final class MailwayPayloadConverter implements PayloadConverterInterface
{
    /**
     * @param array<mixed> $payload
     */
    public function convert(array $payload): RemoteEvent
    {
        $type = $payload['type'] ?? null;
        $deliveryId = $payload['id'] ?? null;
        if (!\is_string($type) || !\is_string($deliveryId)) {
            throw new ParseException('Payload is missing its "id" or "type".');
        }

        $data = \is_array($payload['data'] ?? null) ? $payload['data'] : [];
        $mail = \is_array($data['mail'] ?? null) ? $data['mail'] : null;

        $event = match ($type) {
            'mail.accepted' => new MailerDeliveryEvent(MailerDeliveryEvent::RECEIVED, $this->mailUid($mail), $payload),
            'mail.delivered' => new MailerDeliveryEvent(MailerDeliveryEvent::DELIVERED, $this->mailUid($mail), $payload),
            'mail.bounced' => new MailerDeliveryEvent('transient' === ($data['bounce'] ?? null) ? MailerDeliveryEvent::DEFERRED : MailerDeliveryEvent::BOUNCE, $this->mailUid($mail), $payload),
            'mail.delayed' => new MailerDeliveryEvent(MailerDeliveryEvent::DEFERRED, $this->mailUid($mail), $payload),
            'mail.failed', 'mail.suppressed' => new MailerDeliveryEvent(MailerDeliveryEvent::DROPPED, $this->mailUid($mail), $payload),
            'mail.complained' => new MailerEngagementEvent(MailerEngagementEvent::SPAM, $this->mailUid($mail), $payload),
            default => null,
        };

        if (null === $event) {
            $id = \is_string($mail['uid'] ?? null) ? $mail['uid'] : $deliveryId;

            return new RemoteEvent($type, $id, $payload);
        }

        $this->fill($event, $type, $payload, $data, $mail ?? []);

        return $event;
    }

    /**
     * @param array<mixed> $payload
     * @param array<mixed> $data
     * @param array<mixed> $mail
     */
    private function fill(AbstractMailerEvent $event, string $type, array $payload, array $data, array $mail): void
    {
        // When the event happened; a payload without occurred_at falls back to
        // when the delivery was built. An empty string would parse as "now", so
        // it is refused like any other bad date.
        [$field, $date] = \array_key_exists('occurred_at', $data)
            ? ['data.occurred_at', $data['occurred_at']]
            : ['created_at', $payload['created_at'] ?? null];
        $date = \is_string($date) ? $date : '';
        try {
            if ('' === $date) {
                throw new \InvalidArgumentException('empty');
            }
            $event->setDate(new \DateTimeImmutable($date));
        } catch (\Exception $e) {
            throw new ParseException(\sprintf('The payload\'s "%s" is not a valid date: "%s".', $field, $date), 0, $e);
        }

        $diagnostic = \is_array($data['diagnostic'] ?? null) ? $data['diagnostic'] : [];
        $firstDiagnostic = \is_array($diagnostic['recipients'][0] ?? null) ? $diagnostic['recipients'][0] : [];

        $recipient = match (true) {
            'mail.suppressed' === $type && \is_string($data['suppressed'][0] ?? null) => $data['suppressed'][0],
            \is_string($data['recipients'][0] ?? null) => $data['recipients'][0],
            \is_string($firstDiagnostic['email'] ?? null) => $firstDiagnostic['email'],
            \is_string($mail['to'][0] ?? null) => $mail['to'][0],
            default => '',
        };
        $event->setRecipientEmail($recipient);

        $event->setTags(array_values(array_filter(\is_array($mail['tags'] ?? null) ? $mail['tags'] : [], 'is_string')));
        $event->setMetadata(\is_array($mail['metadata'] ?? null) ? $mail['metadata'] : []);

        if ($event instanceof MailerDeliveryEvent) {
            $reason = match ($type) {
                'mail.bounced' => $firstDiagnostic['diagnostic_code'] ?? $diagnostic['bounce_subtype'] ?? null,
                'mail.delayed' => $firstDiagnostic['diagnostic_code'] ?? $diagnostic['delay_type'] ?? null,
                'mail.failed' => $data['reason'] ?? null,
                'mail.suppressed' => 'suppressed',
                default => null,
            };
            if (\is_string($reason)) {
                $event->setReason($reason);
            }
        }
    }

    /**
     * @param array<mixed>|null $mail
     */
    private function mailUid(?array $mail): string
    {
        $uid = $mail['uid'] ?? null;
        if (!\is_string($uid)) {
            throw new ParseException('Payload is missing "data.mail.uid".');
        }

        return $uid;
    }
}
