<picture>
  <source media="(prefers-color-scheme: dark)" srcset="https://raw.githubusercontent.com/mailway/mailway-mailer/main/.github/art/mailway-mailer-banner-dark.svg">
  <img src="https://raw.githubusercontent.com/mailway/mailway-mailer/main/.github/art/mailway-mailer-banner-light.svg" alt="Mailway: Keep every email your PHP app sends." width="100%">
</picture>

# Mailway Mailer

[![Latest version](https://img.shields.io/packagist/v/mailway/mailway-mailer)](https://packagist.org/packages/mailway/mailway-mailer)
[![CI](https://github.com/mailway/mailway-mailer/actions/workflows/ci.yml/badge.svg)](https://github.com/mailway/mailway-mailer/actions/workflows/ci.yml)
[![PHP](https://img.shields.io/packagist/dependency-v/mailway/mailway-mailer/php)](composer.json)
[![License: MIT](https://img.shields.io/packagist/l/mailway/mailway-mailer)](LICENSE)

[Mailway](https://mailway.net) transport for [Symfony Mailer](https://symfony.com/doc/current/mailer.html) and Laravel.

Mailway sits between your app and the email providers you already use. It keeps every email as it received it and shows what happened to each one, and if a provider refuses a mail, it sends it through the next.

- **`mailway://`**: sends the message your app built, as it built it, over Mailway's [HTTP API](https://mailway.net/docs/api/send#send-a-raw-message).
- **`mailway+smtp://`**: the same, over Mailway's [SMTP relay](https://mailway.net/docs/smtp).
- **Webhooks**: verifies Mailway's signed [webhook](https://mailway.net/docs/webhooks) deliveries and turns them into Symfony Remote Events (a mailer event where Symfony has one).

```bash
composer require mailway/mailway-mailer -W
```

`-W` lets Composer update Symfony Mailer and HttpClient to their patched releases if your app is locked to older ones.

Requires PHP 8.2 or later, and Symfony Mailer and HttpClient 7.4 (7.4.24 or later) or 8.1.12 or later. Earlier releases have known security issues. Two of them ([CVE-2026-133751](https://symfony.com/cve-2026-133751), [CVE-2026-133755](https://symfony.com/cve-2026-133755)) are in the STARTTLS upgrade that `mailway+smtp` relies on. The Laravel integration needs Laravel 11 or later. On Symfony 6.4, Composer installs version 1.2 of this package, which has none of the `region` and `sandbox` options below.

In a Symfony application, Symfony Flex enables the package's bundle when you install it. In Laravel, the service provider is discovered automatically. So setting the DSN or the mailer is all the setup there is.

Other frameworks built on Symfony Mailer, such as Drupal or Craft CMS, can use the transport if they register its factory (`Mailway\Mailer\Transport\MailwayTransportFactory`). This package doesn't do that for them, and it isn't tested with them.

## How your mail is sent

Mailway sends the message your app built, as it built it: its own `Message-ID`, MIME structure and DKIM signature reach your provider, apart from a few [documented changes](https://mailway.net/docs/smtp#what-happens-to-your-message), such as removing the `Bcc` field. Mailway keeps a copy of each message as it received it.

It sends through your provider's SMTP server, or through the raw-message API of Amazon SES or Mailgun. Most provider accounts can already do this with the credentials you gave Mailway: their API key also works over SMTP, or their API takes a raw message. Brevo, MailerSend, and SMTP2GO need their own SMTP username and password, which you add to the account in the Mailway console. An account set to **Send via: API only** can't, unless it is Amazon SES or Mailgun. If none of the project's provider accounts can carry the message, Mailway answers `422` (`no_raw_mime_provider`) and the transport throws an `HttpTransportException` with Mailway's message, which says how to fix it.

The mail ID Mailway gives each mail (`m.…`) becomes the sent message's `getMessageId()`, which webhook events carry too.

## Symfony

```env
# .env
MAILER_DSN=mailway://${MAILWAY_API_KEY}@default
```

```env
# .env.local
MAILWAY_API_KEY=mw_live_...
```

Symfony commits `.env` to git, so put the key in `.env.local` or the server's environment.

That is the whole setup: Symfony Flex adds `Mailway\Mailer\MailwayMailerBundle` to `config/bundles.php`, and the bundle registers the transport factory, as FrameworkBundle does for Symfony's own bridges. Without Flex, add that line to `config/bundles.php` yourself:

```php
Mailway\Mailer\MailwayMailerBundle::class => ['all' => true],
```

Check the setup with Symfony's own command: `php bin/console mailer:test you@example.com`.

To send over Mailway's SMTP relay instead, with an SMTP credential:

```env
MAILER_DSN=mailway+smtp://SMTP_USERNAME:SMTP_PASSWORD@default
```

SMTP takes longer: a send is a series of round trips (connect, TLS, login, envelope, message) where HTTPS makes one request. Timed from a PHP app about 25 ms from Mailway, the median wait until Mailway received a small mail was 134 ms over `mailway://` and 446 ms over `mailway+smtp://` (port 465) with a new connection per mail, and 66 ms against 132 ms on one connection reused for many mails.

Port 465 (the default) and its alternate 2465 use TLS from the first byte. Every other Mailway port, such as `…@default:587`, upgrades with STARTTLS, and the transport requires the upgrade before it sends your password. Symfony's `require_tls=false` option turns that off. Don't use it outside local tests.

## Sandbox and region

Two options of the DSN choose where Mailway receives your mail. They work the same in Symfony and in a Laravel mailer's `dsn`, and with each other:

```env
MAILER_DSN=mailway+smtp://SMTP_USERNAME:SMTP_PASSWORD@default?sandbox=true
MAILER_DSN=mailway://API_KEY@default?region=eu
```

- **`sandbox=true`** uses the [sandbox](https://mailway.net/docs/sandbox). There, Mailway keeps each mail as Captured and sends nothing to a provider unless you release it. Over HTTPS the sandbox takes only a test API key (`mw_test_…`), and such a key uses it on its own, without the option. Over SMTP, the username and password are the same as for real mail.
- **`region=eu`** makes Mailway always receive your mail in the European Union. The provider that delivers it can still run elsewhere.

Both need the host `default`. With another host, an empty value, or a `sandbox` that isn't `true` or `false`, the transport refuses the DSN: ignoring the option would send real mail.

## Laravel

```env
MAIL_MAILER=mailway
MAILWAY_API_KEY=mw_live_...
```

That is the whole setup. The service provider is discovered automatically, and it adds a `mailway` mailer and `services.mailway.key` (from `MAILWAY_API_KEY`) to your configuration. Anything you set yourself in `config/mail.php` or `config/services.php` wins, and `php artisan config:cache` keeps it all.

The mailer sends each message as Laravel built it, as `mailway://` does. It takes `'region' => 'eu'` and `'sandbox' => true` beside its `key`. To send over Mailway's SMTP relay instead, give the mailer a DSN in `config/mail.php`:

```php
'mailers' => [
    'mailway' => [
        'transport' => 'mailway',
        'dsn' => 'mailway+smtp://'.env('MAILWAY_SMTP_USERNAME').':'.env('MAILWAY_SMTP_PASSWORD').'@default',
    ],
    // ...
],
```

Laravel's `tag()` and `metadata()` on a mailable become Mailway tags and metadata.

## Mailway options

On `mailway://`, these headers set Mailway's send options. The transport reads them and removes them from the message, so they never reach a recipient. One exception: a header that a DKIM signature of the message covers stays in it, **and the recipient can read it**, because removing it would break the signature. By default, Symfony's DKIM signing covers every one of these headers. If your app signs its mail, with `framework.mailer.dkim_signer` or with `DkimSigner` itself, list each header you use in `headers_to_ignore`:

```yaml
framework:
    mailer:
        dkim_signer:
            # ...
            options:
                headers_to_ignore: ['X-Tag', 'X-Metadata-user_id', 'X-Mailway-Category', 'X-Mailway-Idempotency-Key']
```

| Header | Becomes | Example |
|---|---|---|
| `X-Mailway-Category` | `category` | `Password reset` |
| `X-Mailway-Idempotency-Key` | the `Idempotency-Key` request header (12–40 characters of letters, digits, `-`, and `_`): a retry with the same key is not sent twice | `order-84412-receipt` |
| `X-Mailway-Scheduled-At` | `scheduled_at`: a date and time at most 30 days ahead, as an RFC 3339 date-time with a UTC offset or `Z` (set it as text; a relative value such as `+1 hour` is refused). Scheduled sends aren't on every plan. On a plan without them the API answers `402` (`scheduling_unavailable`), see [Plans & add-ons](https://mailway.net/docs/plans) | `2026-11-02T09:00:00Z` |
| `X-Mailway-Paused` | `paused`: hold the mail until it's released in the console | `true` |
| `X-Mailway-Provider` | `routing.provider`: a provider family, or a comma-separated list in order of preference. The project needs a provider account of that family attached | `amazon-ses, postmark` |
| `X-Mailway-Strategy` | `routing.strategy` | `fallback` |
| Symfony `TagHeader` | `tags` | `password-reset` |
| Symfony `MetadataHeader` | `metadata` | `order_id: 84412` |

An `X-Mailway-…` header not in this table is refused with an exception. The [send endpoint reference](https://mailway.net/docs/api/send) has the limits for each field.

If your app retries failed sends (Symfony Messenger and Laravel queues both do), set `X-Mailway-Idempotency-Key`. Otherwise, a mail whose request timed out after Mailway received it is sent a second time when your app retries.

Symfony:

```php
use Symfony\Component\Mailer\Header\MetadataHeader;
use Symfony\Component\Mailer\Header\TagHeader;

$email->getHeaders()
    ->addTextHeader('X-Mailway-Category', 'Password reset')
    ->addTextHeader('X-Mailway-Idempotency-Key', 'password-reset-'.$token->id)
    ->add(new TagHeader('password-reset'))
    ->add(new MetadataHeader('user_id', (string) $user->id));
```

Laravel:

```php
public function headers(): Headers
{
    return new Headers(text: ['X-Mailway-Category' => 'Password reset']);
}

public function envelope(): Envelope
{
    return new Envelope(subject: 'Reset your password', tags: ['password-reset'], metadata: ['user_id' => $this->user->id]);
}
```

`mailway+smtp` takes the tags, the metadata, `X-Mailway-Category` and `X-Mailway-Scheduled-At` ([Sending later](https://mailway.net/docs/smtp#sending-later)). It refuses a message that carries any of the other four, instead of sending a paused or routed mail at once. This also applies when `mailway+smtp` is the second mailer in a Laravel `failover` setup: a mail with one of those four headers fails there instead of falling back. Mailway leaves out a tag, category or metadata entry outside the limits and still sends the mail, where `mailway://` gets an error. It removes every `X-Mailway-…` header before your provider gets the mail, except from a message your app signed with DKIM: there they stay, and the recipient can read them.

## Open and click tracking

Mailway doesn't track opens or clicks, but the provider that sends your mail may. To turn that on or off for one mail, use Symfony's `TrackingHeader` (Symfony 8.2) or the header it writes, on either scheme:

```php
$email->getHeaders()->addTextHeader('X-Track', 'opens=false; clicks=false');
```

Not every provider can switch tracking for a single mail: see [which ones can](https://mailway.net/docs/providers/what-providers-change#open-and-click-tracking-for-one-mail). With the others, the setting of your account there applies.

## Webhooks

Each Mailway webhook endpoint has a signing secret (`whsec_…`). The console shows it once, when you create the endpoint under **Webhooks**. If you lose it, rotate it there.

### Symfony

Install Symfony's Webhook component first: `composer require symfony/webhook`. The bundle registers the parser only when it is installed.

```yaml
# config/packages/webhook.yaml
framework:
    webhook:
        routing:
            mailway:
                service: mailer.webhook.request_parser.mailway
                secret: '%env(MAILWAY_WEBHOOK_SECRET)%'
```

The bundle registers the parser under that name, as FrameworkBundle names the parsers of Symfony's own bridges (`mailer.webhook.request_parser.postmark`, …).

Point the endpoint at `https://yourapp.com/webhook/mailway` and consume the events:

```php
use Symfony\Component\RemoteEvent\Attribute\AsRemoteEventConsumer;
use Symfony\Component\RemoteEvent\Consumer\ConsumerInterface;
use Symfony\Component\RemoteEvent\Event\Mailer\MailerDeliveryEvent;
use Symfony\Component\RemoteEvent\RemoteEvent;

#[AsRemoteEventConsumer('mailway')]
final class MailwayEventConsumer implements ConsumerInterface
{
    public function consume(RemoteEvent $event): void
    {
        if ($event instanceof MailerDeliveryEvent && MailerDeliveryEvent::BOUNCE === $event->getName()) {
            // $event->getId() is the Mailway mail ID (m.…), the one getMessageId() returned after sending.
            // $event->getRecipientEmail(), $event->getReason(), $event->getMetadata(), $event->getPayload() ...
        }
    }
}
```

When Mailway reports several recipients at once, the consumer gets one event for each of them, with that recipient's own reason. The recipient is empty when the event doesn't name one, for example when a provider refuses a mail that only has a Bcc recipient.

The event names predate Mailway's state names: `mail.accepted` means Mailway **received** the mail, and `mail.sent` means a provider **accepted** it.

| Mailway event | Means | Symfony event |
|---|---|---|
| `mail.accepted` | Mailway received the mail from your app | `MailerDeliveryEvent::RECEIVED` |
| `mail.sent` | a provider accepted the mail | a plain `RemoteEvent` named `mail.sent` (Symfony has no matching event) |
| `mail.delivered` | the provider's delivery event confirmed it | `MailerDeliveryEvent::DELIVERED` |
| `mail.bounced` | a recipient's server refused it, permanently or for now | `MailerDeliveryEvent::BOUNCE`, or `DEFERRED` when it bounced for now (`data.bounce` is `transient`) |
| `mail.delayed` | the mail is late: the provider, or Mailway itself, is still trying | `MailerDeliveryEvent::DEFERRED` |
| `mail.failed` | rejected (by a rule, a person, …), or every attempt failed | `MailerDeliveryEvent::BOUNCE` when a provider refused the address for good (`data.reason` is `provider_refused`), `DROPPED` otherwise |
| `mail.suppressed` | the project's suppression list blocked the mail. Only the suppressed addresses get an event, and nobody else gets the mail either | `MailerDeliveryEvent::DROPPED`, reason `suppressed` |
| `mail.complained` | the recipient marked it as spam | `MailerEngagementEvent::SPAM` |
| `webhook.test`, and types added later | | a plain `RemoteEvent` named after the Mailway type, with the full payload |

Every delivery with a valid signature becomes an event, so the console's **Send test** succeeds, and an event type added later reaches your consumer instead of failing the request.

Deliveries are at-least-once, so the same event can arrive more than once. Deduplicate on the payload's `data.event_id` (`$event->getPayload()['data']['event_id']`), which is the same on every delivery of one event. Add the recipient to the key: the events of one report share the ID. The name and the mail ID aren't enough, because one mail can get several events with the same name. `$event->getDate()` is when the event happened (`data.occurred_at`). See [Delivery semantics](https://mailway.net/docs/webhooks#delivery-semantics).

### Laravel

Set `MAILWAY_WEBHOOK_SECRET` in `.env` (it becomes `services.mailway.webhook_secret`), and route the endpoint through the middleware:

```php
// routes/web.php (exclude the path from CSRF verification)
use Mailway\Mailer\Laravel\VerifyMailwaySignature;

Route::post('/webhooks/mailway', MailwayWebhookController::class)
    ->middleware(VerifyMailwaySignature::class);
```

The middleware answers 403 when the signature doesn't match, or when its timestamp is more than 5 minutes from your server's clock. Mailway retries a refused delivery and turns the endpoint off after 24 hours of failures, so check the secret if deliveries keep failing. Answer a verified request with a 2xx within 10 seconds, and do the work in a queued job.

### Anything else

```php
use Mailway\Mailer\Webhook\MailwaySignature;

MailwaySignature::verify($rawBody, $request->getHeaderLine('X-Mailway-Signature'), $secret);
// throws Mailway\Mailer\Exception\InvalidSignatureException when it doesn't match
```

Verify the raw request body, before any JSON decoding.

## Development

```bash
composer install
composer test   # PHPUnit
composer lint   # php-cs-fixer (dry run) + PHPStan
```

The code follows Symfony's coding standard. The transports, the payload converter and the webhook parser are the code of the bridge we propose to Symfony itself, under another namespace: change both together.

## Security

Report vulnerabilities to [security@mailway.net](mailto:security@mailway.net), not in a public issue. See [mailway.net/trust](https://mailway.net/trust).

## License

MIT. See [LICENSE](LICENSE).
