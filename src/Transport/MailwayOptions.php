<?php

namespace Mailway\Mailer\Transport;

use Symfony\Component\Mailer\Exception\InvalidArgumentException;
use Symfony\Component\Mailer\Header\MetadataHeader;
use Symfony\Component\Mailer\Header\TagHeader;
use Symfony\Component\Mime\Header\DateHeader;
use Symfony\Component\Mime\Header\HeaderInterface;
use Symfony\Component\Mime\Header\Headers;

/**
 * Mailway's send options, read from a message's headers: Symfony's TagHeader
 * and MetadataHeader, and the X-Mailway-* option headers. The HTTP transports
 * send them as request fields (and the idempotency key as a request header),
 * never as message headers.
 *
 * @internal
 */
final class MailwayOptions
{
    /**
     * @param array<string, mixed> $fields  the request fields: tags, metadata, category, scheduled_at, paused, routing
     * @param list<string>         $headers the names of the headers they came from
     */
    private function __construct(
        public readonly array $fields,
        public readonly ?string $idempotencyKey,
        public readonly array $headers,
    ) {
    }

    /**
     * @param string $fallback what to suggest when an option can't be read
     */
    public static function fromHeaders(Headers $headers, string $fallback): self
    {
        $fields = [];
        $routing = [];
        $idempotencyKey = null;
        $names = [];

        foreach ($headers->all() as $name => $header) {
            if ($header instanceof TagHeader) {
                $fields['tags'][] = $header->getValue();
            } elseif ($header instanceof MetadataHeader) {
                $fields['metadata'][$header->getKey()] = $header->getValue();
            } elseif (str_starts_with($name, 'x-mailway-')) {
                match ($name) {
                    'x-mailway-category' => $fields['category'] = HeaderText::of($header, $fallback),
                    'x-mailway-idempotency-key' => $idempotencyKey = HeaderText::of($header, $fallback),
                    'x-mailway-scheduled-at' => $fields['scheduled_at'] = self::scheduledAt($header, $fallback),
                    'x-mailway-paused' => $fields['paused'] = self::paused($header, $fallback),
                    'x-mailway-provider' => $routing['provider'] = self::providers($header, $fallback),
                    'x-mailway-strategy' => $routing['strategy'] = HeaderText::of($header, $fallback),
                    default => throw new InvalidArgumentException(\sprintf('The "%s" header is not a Mailway option. Supported: %s.', $header->getName(), implode(', ', MailwayApiTransport::OPTION_HEADERS))),
                };
            } else {
                continue;
            }

            $names[] = $header->getName();
        }

        if ($routing) {
            $fields['routing'] = $routing;
        }

        return new self($fields, $idempotencyKey, array_values(array_unique($names)));
    }

    public static function isOption(HeaderInterface $header): bool
    {
        return $header instanceof TagHeader
            || $header instanceof MetadataHeader
            || str_starts_with(strtolower($header->getName()), 'x-mailway-');
    }

    private static function scheduledAt(HeaderInterface $header, string $fallback): string
    {
        if ($header instanceof DateHeader) {
            return $header->getDateTime()->format(\DATE_ATOM);
        }

        return HeaderText::of($header, $fallback);
    }

    private static function paused(HeaderInterface $header, string $fallback): bool
    {
        $value = HeaderText::of($header, $fallback);
        $paused = filter_var($value, \FILTER_VALIDATE_BOOL, \FILTER_NULL_ON_FAILURE);
        if (null === $paused) {
            throw new InvalidArgumentException(\sprintf('The "%s" header must be "true" or "false", got "%s".', MailwayApiTransport::HEADER_PAUSED, $value));
        }

        return $paused;
    }

    /**
     * @return string|list<string>
     */
    private static function providers(HeaderInterface $header, string $fallback): string|array
    {
        $providers = array_values(array_filter(array_map('trim', explode(',', HeaderText::of($header, $fallback))), static fn (string $p): bool => '' !== $p));

        return 1 === \count($providers) ? $providers[0] : $providers;
    }
}
