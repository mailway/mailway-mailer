<?php

namespace Mailway\Mailer\Laravel;

use Illuminate\Http\Request;
use Mailway\Mailer\Exception\InvalidSignatureException;
use Mailway\Mailer\Webhook\MailwaySignature;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Route middleware for a Mailway webhook endpoint: lets a request through
 * only when its X-Mailway-Signature matches the endpoint's signing secret,
 * read from config('services.mailway.webhook_secret').
 *
 *     Route::post('/webhooks/mailway', MailwayWebhookController::class)
 *         ->middleware(VerifyMailwaySignature::class);
 *
 * Exclude the route from CSRF verification. A refused request gets a 403,
 * which Mailway retries; answer 2xx quickly and do the work in a job.
 */
final class VerifyMailwaySignature
{
    public function handle(Request $request, \Closure $next): Response
    {
        $secret = config('services.mailway.webhook_secret');
        if (!\is_string($secret) || '' === $secret) {
            throw new \RuntimeException('Set "webhook_secret" in config/services.php under "mailway" to verify Mailway webhooks.');
        }

        try {
            MailwaySignature::verify((string) $request->getContent(), (string) $request->headers->get(MailwaySignature::HEADER), $secret);
        } catch (InvalidSignatureException $e) {
            throw new AccessDeniedHttpException($e->getMessage(), $e);
        }

        return $next($request);
    }
}
