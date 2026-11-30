<?php

namespace Mailway\Mailer\Webhook;

use Mailway\Mailer\Exception\InvalidSignatureException;
use Mailway\Mailer\RemoteEvent\MailwayPayloadConverter;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\ChainRequestMatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestMatcher\IsJsonRequestMatcher;
use Symfony\Component\HttpFoundation\RequestMatcher\MethodRequestMatcher;
use Symfony\Component\HttpFoundation\RequestMatcherInterface;
use Symfony\Component\Mailer\Exception\InvalidArgumentException;
use Symfony\Component\RemoteEvent\Exception\ParseException;
use Symfony\Component\RemoteEvent\RemoteEvent;
use Symfony\Component\Webhook\Client\AbstractRequestParser;
use Symfony\Component\Webhook\Exception\RejectWebhookException;

/**
 * Parses a signed Mailway webhook delivery into a RemoteEvent.
 *
 * Every authentic delivery becomes an event, including event types this
 * version doesn't know yet: Symfony answers a null parse with 406, and Mailway
 * retries a non-2xx answer and disables an endpoint that keeps failing.
 */
final class MailwayRequestParser extends AbstractRequestParser
{
    public function __construct(
        private readonly MailwayPayloadConverter $converter = new MailwayPayloadConverter(),
        private readonly ?ClockInterface $clock = null,
    ) {
    }

    protected function getRequestMatcher(): RequestMatcherInterface
    {
        // The signature header is checked in doParse(): HeaderRequestMatcher
        // only exists from HttpFoundation 7.1.
        return new ChainRequestMatcher([
            new MethodRequestMatcher('POST'),
            new IsJsonRequestMatcher(),
        ]);
    }

    protected function doParse(Request $request, #[\SensitiveParameter] string $secret): RemoteEvent
    {
        if (!$secret) {
            throw new InvalidArgumentException('A non-empty secret is required.');
        }

        $signature = $request->headers->get(MailwaySignature::HEADER);
        if (null === $signature || '' === $signature) {
            throw new RejectWebhookException(406, \sprintf('The %s header is missing.', MailwaySignature::HEADER));
        }

        try {
            MailwaySignature::verify(
                $request->getContent(),
                $signature,
                $secret,
                $this->clock?->now()->getTimestamp(),
            );
        } catch (InvalidSignatureException $e) {
            throw new RejectWebhookException(406, $e->getMessage(), $e);
        }

        $payload = $request->toArray();
        if (!\is_string($payload['id'] ?? null) || !\is_string($payload['type'] ?? null) || !\is_array($payload['data'] ?? null)) {
            throw new RejectWebhookException(406, 'Payload is malformed.');
        }

        try {
            return $this->converter->convert($payload);
        } catch (ParseException $e) {
            throw new RejectWebhookException(406, $e->getMessage(), $e);
        }
    }
}
