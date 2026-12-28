<?php

namespace Mailway\Mailer\Laravel;

use Illuminate\Mail\MailManager;
use Illuminate\Support\ServiceProvider;
use Mailway\Mailer\Transport\MailwayTransportFactory;
use Symfony\Component\Mailer\Exception\InvalidArgumentException;
use Symfony\Component\Mailer\Transport\Dsn;
use Symfony\Component\Mailer\Transport\TransportInterface;

/**
 * Registers the "mailway" mail transport. Auto-discovered by Laravel.
 *
 * config/mail.php:
 *
 *     'mailway' => [
 *         'transport' => 'mailway',
 *         'key' => env('MAILWAY_API_KEY'),   // or: 'dsn' => env('MAILWAY_DSN'),
 *     ],
 *
 * "key" sends each message as Laravel built it, over HTTPS, as mailway://
 * does, picking the sandbox for a mw_test_ key. "region" and "sandbox" beside
 * it are the options of the DSN. "dsn" takes any Mailway DSN,
 * e.g. mailway://API_KEY@default?region=eu or
 * mailway+smtp://USERNAME:PASSWORD@default.
 * Without either, the key is read from config('services.mailway.key').
 */
final class MailwayServiceProvider extends ServiceProvider
{
    /**
     * Defaults for an application that sets only MAIL_MAILER=mailway and
     * MAILWAY_API_KEY (and MAILWAY_WEBHOOK_SECRET for the middleware). Each
     * value the application sets itself wins, and config:cache keeps them.
     */
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/config/services.php', 'services.mailway');
        $this->mergeConfigFrom(__DIR__.'/config/mailer.php', 'mail.mailers.mailway');
    }

    public function boot(): void
    {
        $this->callAfterResolving('mail.manager', static function (MailManager $manager): void {
            $manager->extend('mailway', static fn (array $config): TransportInterface => self::createTransport($config));
        });
    }

    /**
     * @param array<string, mixed> $config
     */
    public static function createTransport(array $config): TransportInterface
    {
        // An option left out, or null as env() gives for a missing variable, is not set.
        $options = array_filter(['region' => $config['region'] ?? null, 'sandbox' => $config['sandbox'] ?? null], static fn (mixed $option): bool => null !== $option);

        if (\is_string($config['dsn'] ?? null) && '' !== $config['dsn']) {
            if ($options) {
                throw new InvalidArgumentException('The "mailway" mailer has a "dsn", so set "region" and "sandbox" in it, for example "?region=eu".');
            }

            return (new MailwayTransportFactory())->create(Dsn::fromString($config['dsn']));
        }

        $key = $config['key'] ?? config('services.mailway.key');
        if (!\is_string($key) || '' === $key) {
            throw new InvalidArgumentException('The "mailway" mailer needs an API key: set "key" (or "dsn") on the mailer in config/mail.php, or "key" in config/services.php under "mailway".');
        }

        return (new MailwayTransportFactory())->create(new Dsn('mailway', 'default', $key, null, null, $options));
    }
}
