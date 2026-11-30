<?php

namespace Mailway\Mailer\Webhook;

use Mailway\Mailer\Exception\InvalidSignatureException;

/**
 * Verifies the X-Mailway-Signature header of a Mailway webhook delivery.
 *
 * The header is "t=<unix time>,v1=<hex HMAC-SHA256 of "<t>.<raw body>">",
 * keyed with the endpoint's signing secret (whsec_…, used as given). Works
 * without the Symfony Webhook component, e.g. in a Laravel controller.
 */
final class MailwaySignature
{
    public const HEADER = 'X-Mailway-Signature';

    /** Seconds a delivery's timestamp may differ from the clock, either way. */
    public const TOLERANCE = 300;

    /**
     * @throws InvalidSignatureException when the header is malformed, stale, or doesn't match
     */
    public static function verify(string $payload, string $header, #[\SensitiveParameter] string $secret, ?int $now = null, int $tolerance = self::TOLERANCE): void
    {
        if ('' === $secret) {
            throw new \InvalidArgumentException('A non-empty secret is required.');
        }

        $timestamp = null;
        $signatures = [];
        foreach (explode(',', $header) as $part) {
            [$key, $value] = array_map('trim', explode('=', $part, 2)) + [1 => ''];
            if ('t' === $key) {
                $timestamp = $value;
            } elseif ('v1' === $key && '' !== $value) {
                $signatures[] = $value;
            }
        }

        if (null === $timestamp || !ctype_digit($timestamp) || !$signatures) {
            throw new InvalidSignatureException('The X-Mailway-Signature header is malformed: expected "t=<timestamp>,v1=<signature>".');
        }

        if (abs(($now ?? time()) - (int) $timestamp) > $tolerance) {
            throw new InvalidSignatureException(\sprintf('The signature timestamp differs from this server\'s clock by more than %d seconds.', $tolerance));
        }

        $expected = hash_hmac('sha256', $timestamp.'.'.$payload, $secret);
        foreach ($signatures as $signature) {
            if (hash_equals($expected, $signature)) {
                return;
            }
        }

        throw new InvalidSignatureException('The signature does not match. Check that the secret is this endpoint\'s current signing secret (whsec_…) and that the raw request body is verified.');
    }

    /**
     * Builds the header Mailway sends, e.g. to test a webhook handler.
     */
    public static function sign(string $payload, #[\SensitiveParameter] string $secret, int $timestamp): string
    {
        return 't='.$timestamp.',v1='.hash_hmac('sha256', $timestamp.'.'.$payload, $secret);
    }
}
