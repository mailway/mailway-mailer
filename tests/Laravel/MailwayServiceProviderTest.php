<?php

namespace Mailway\Mailer\Tests\Laravel;

use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Mail\Mailer;
use Illuminate\Support\Facades\Mail;
use Mailway\Mailer\Laravel\MailwayServiceProvider;
use Mailway\Mailer\Laravel\VerifyMailwaySignature;
use Mailway\Mailer\Transport\MailwayHttpTransport;
use Mailway\Mailer\Transport\MailwaySmtpTransport;
use Mailway\Mailer\Webhook\MailwaySignature;
use Orchestra\Testbench\TestCase;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Mailer\Exception\InvalidArgumentException;
use Symfony\Component\Mailer\Transport\TransportInterface;

class MailwayServiceProviderTest extends TestCase
{
    private const KEY = 'mw_test_0123456789abcdefghijABCDEFGHIJ0123456789';
    private const SECRET = 'whsec_5f0c2e9a7b1d43e8a6c2f19d0b7e4a31';

    /**
     * @param Application $app
     *
     * @return list<class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [MailwayServiceProvider::class];
    }

    /*
     * A fresh application: MAIL_MAILER=mailway and MAILWAY_API_KEY in .env,
     * config/mail.php and config/services.php untouched.
     */
    public function testTheEnvironmentAloneIsEnough(): void
    {
        $this->refreshWithEnvironment(['MAILWAY_API_KEY' => self::KEY, 'MAILWAY_WEBHOOK_SECRET' => self::SECRET]);

        $this->assertSame(['transport' => 'mailway'], config('mail.mailers.mailway'));
        $this->assertSame(self::SECRET, config('services.mailway.webhook_secret'));
        $this->assertInstanceOf(MailwayHttpTransport::class, $this->mailwayTransport());
    }

    public function testTheApplicationsOwnConfigWins(): void
    {
        config([
            'services.mailway' => ['key' => 'mw_live_ownkey000000000000000000000000000000000'],
            'mail.mailers.mailway' => ['transport' => 'mailway', 'dsn' => 'mailway+https://'.self::KEY.'@default'],
        ]);
        $this->assertNotNull($this->app);
        (new MailwayServiceProvider($this->app))->register();

        $this->assertSame('mw_live_ownkey000000000000000000000000000000000', config('services.mailway.key'));
        $this->assertSame('mailway+https://'.self::KEY.'@default', config('mail.mailers.mailway.dsn'));
    }

    /**
     * @param array<string, string> $env
     */
    private function refreshWithEnvironment(array $env): void
    {
        foreach ($env as $name => $value) {
            putenv($name.'='.$value);
            $_ENV[$name] = $_SERVER[$name] = $value;
        }

        try {
            $this->refreshApplication();
        } finally {
            foreach (array_keys($env) as $name) {
                putenv($name);
                unset($_ENV[$name], $_SERVER[$name]);
            }
        }
    }

    // ADR 058: the key sends the message as Laravel built it, as mailway:// does.
    public function testKeyBuildsTheHttpsTransport(): void
    {
        config(['mail.mailers.mailway' => ['transport' => 'mailway', 'key' => self::KEY]]);

        $transport = $this->mailwayTransport();

        $this->assertInstanceOf(MailwayHttpTransport::class, $transport);
        $this->assertSame('mailway+https://api.mailway.dev', (string) $transport);
    }

    public function testKeyFallsBackToServicesConfig(): void
    {
        config([
            'mail.mailers.mailway' => ['transport' => 'mailway'],
            'services.mailway.key' => self::KEY,
        ]);

        $this->assertInstanceOf(MailwayHttpTransport::class, $this->mailwayTransport());
    }

    public function testDsnBuildsAnyMailwayTransport(): void
    {
        config(['mail.mailers.mailway' => ['transport' => 'mailway', 'dsn' => 'mailway+smtp://mw_user_01kx0q6v8b5q2c7m3n4p5r6s7t:mw_pass_secret@default']]);

        $transport = $this->mailwayTransport();

        $this->assertInstanceOf(MailwaySmtpTransport::class, $transport);
        $this->assertSame('smtps://smtp.mailway.net', (string) $transport);
    }

    public function testTheDsnTakesTheRegionAndTheSandbox(): void
    {
        config(['mail.mailers.mailway' => ['transport' => 'mailway', 'dsn' => 'mailway+smtp://USERNAME:PASSWORD@default?region=eu&sandbox=true']]);

        $this->assertSame('smtps://smtp.eu.mailway.dev', (string) $this->mailwayTransport());
    }

    public function testTheKeyTakesTheRegionAndTheSandbox(): void
    {
        config(['mail.mailers.mailway' => ['transport' => 'mailway', 'key' => 'mw_live_KEY', 'region' => 'eu', 'sandbox' => true]]);

        $this->assertSame('mailway+https://api.eu.mailway.dev', (string) $this->mailwayTransport());
    }

    public function testOptionsThatAreNotSetAreIgnored(): void
    {
        config(['mail.mailers.mailway' => ['transport' => 'mailway', 'key' => 'mw_live_KEY', 'region' => null, 'sandbox' => false]]);

        $this->assertSame('mailway+https://api.mailway.net', (string) $this->mailwayTransport());
    }

    public function testAnInvalidSandboxIsRefused(): void
    {
        config(['mail.mailers.mailway' => ['transport' => 'mailway', 'key' => 'mw_live_KEY', 'sandbox' => 'ture']]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The "sandbox" option of a Mailway DSN must be "true" or "false".');

        $this->mailwayTransport();
    }

    public function testOptionsBesideADsnAreRefused(): void
    {
        config(['mail.mailers.mailway' => ['transport' => 'mailway', 'dsn' => 'mailway+smtp://USERNAME:PASSWORD@default', 'sandbox' => true]]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The "mailway" mailer has a "dsn", so set "region" and "sandbox" in it');

        $this->mailwayTransport();
    }

    public function testMissingKeyIsAClearError(): void
    {
        config(['mail.mailers.mailway' => ['transport' => 'mailway']]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The "mailway" mailer needs an API key');

        $this->mailwayTransport();
    }

    private function mailwayTransport(): TransportInterface
    {
        $mailer = Mail::mailer('mailway');
        $this->assertInstanceOf(Mailer::class, $mailer);

        return $mailer->getSymfonyTransport();
    }

    public function testMiddlewareLetsASignedRequestThrough(): void
    {
        config(['services.mailway.webhook_secret' => self::SECRET]);
        $body = '{"id":"we.01kx0q8d2e3f4g5h6j7k8m9n0y","type":"webhook.test","data":{}}';

        $request = Request::create('/webhooks/mailway', 'POST', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_MAILWAY_SIGNATURE' => MailwaySignature::sign($body, self::SECRET, time()),
        ], $body);

        $response = (new VerifyMailwaySignature())->handle($request, static fn (): Response => new Response('', 202));

        $this->assertSame(202, $response->getStatusCode());
    }

    public function testMiddlewareRefusesAForgedRequest(): void
    {
        config(['services.mailway.webhook_secret' => self::SECRET]);
        $body = '{"id":"we.01kx0q8d2e3f4g5h6j7k8m9n0y","type":"webhook.test","data":{}}';

        $request = Request::create('/webhooks/mailway', 'POST', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_MAILWAY_SIGNATURE' => MailwaySignature::sign($body, 'whsec_forged', time()),
        ], $body);

        $this->expectException(AccessDeniedHttpException::class);

        (new VerifyMailwaySignature())->handle($request, fn (): Response => $this->fail('A forged request may not pass.'));
    }

    public function testMiddlewareNeedsTheSecret(): void
    {
        config(['services.mailway.webhook_secret' => null]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Set "webhook_secret" in config/services.php');

        (new VerifyMailwaySignature())->handle(Request::create('/', 'POST'), static fn (): Response => new Response());
    }
}
