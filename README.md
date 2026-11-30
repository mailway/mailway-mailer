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

- **`mailway+https`** (or plain `mailway`): sends the message itself, as Symfony built it, over Mailway's [HTTP API](https://mailway.net/docs/api/send) (`POST /v1/send/mime`).
- **`mailway+api`**: sends the message as fields over the HTTP API (`POST /v1/send`).
- **`mailway+smtp`**: submits to Mailway's [SMTP relay](https://mailway.net/docs/smtp).
- **Webhooks**: verifies Mailway's signed [webhook](https://mailway.net/docs/webhooks) deliveries and turns them into Symfony Remote Events (a mailer event where Symfony has one).

```bash
composer require mailway/mailway-mailer -W
```

`-W` lets Composer update Symfony Mailer and HttpClient to their patched releases if your app is locked to older ones.

Requires PHP 8.2 or later, and Symfony Mailer and HttpClient 6.4 (6.4.51 or later), 7.4 (7.4.24 or later), or 8.1.12 or later. Earlier releases have known security issues. Two of them ([CVE-2026-133751](https://symfony.com/cve-2026-133751), [CVE-2026-133755](https://symfony.com/cve-2026-133755)) are in the STARTTLS upgrade that `mailway+smtp` relies on with Symfony Mailer 7.4 and 8. The Laravel integration needs Laravel 11 or later.

In a Symfony application, Symfony Flex enables the package's bundle when you install it. In Laravel, the service provider is discovered automatically. So setting the DSN or the mailer is all the setup there is.

Other frameworks built on Symfony Mailer, such as Drupal or Craft CMS, can use the transport if they register its factory (`Mailway\Mailer\Transport\MailwayTransportFactory`). This package doesn't do that for them, and it isn't tested with them.

## Which transport

| | `mailway+https` | `mailway+api` | `mailway+smtp` |
|---|---|---|---|
| Credential | an API key (`mw_live_…`, or `mw_test_…` for the sandbox) | an API key | an SMTP credential (`mw_user_…` + `mw_pass_…`) |
| The message | relayed byte-for-byte, apart from the [documented changes](https://mailway.net/docs/smtp#what-happens-to-your-message) | sent as fields (from, to, subject, html, text, attachments, headers) and built again by Mailway | relayed byte-for-byte, apart from the documented changes |
| Mailway options | category, tags, metadata, pausing, idempotency | all of them, scheduling and routing included, see [Mailway options](#mailway-options) | none |
| `getMessageId()` after sending | the Mailway mail ID (`m.…`), which webhook events carry too | the Mailway mail ID | the Mailway mail ID, read from the relay's `250` reply |
| Providers it can use | a provider account that sends over SMTP, an Amazon SES or Mailgun account (a raw-capable API), or one an admin enabled re-encoding on | any; a message with only Cc or Bcc recipients needs an account that can send over SMTP, or an Amazon SES or Mailgun account | the same as `mailway+https` |

**`mailway+https`** is the HTTPS counterpart of the SMTP relay. Your message reaches your provider with its own `Message-ID`, MIME structure, and DKIM signature, apart from the [documented changes](https://mailway.net/docs/smtp#what-happens-to-your-message). Mailway's archive keeps the message as Mailway received it, with the documented header fixes and line endings applied. It doesn't take scheduling or routing yet: a message asking for either is refused with an exception, so use `mailway+api` for those.

**`mailway+api`** builds the message from its fields, so it can't carry everything a MIME message can. A custom `Message-ID`, `Date` or `Return-Path`, MIME structure headers (`Content-Type`, `MIME-Version`, …), and a header that appears twice are refused with an exception before anything is sent. Send such messages with `mailway+https` or `mailway+smtp`. A message with only Cc or Bcc recipients is sent too. Mailway sends it only through a provider account of the project that can send it: one that can send over SMTP, or an Amazon SES or Mailgun account. Mailway doesn't add a To header, so the mail goes out with none. If the project has none, or the message's routing pins only accounts that can't, Mailway answers `422` (`no_provider_without_to`) and the transport throws an `HttpTransportException`.

In Laravel, the `mail.return_path` setting puts a `Return-Path` on every message. Over `mailway+api`, Mailway sets the bounce address through your provider, so leave it unset for the `mailway` mailer.

## Symfony

```env
# .env
MAILER_DSN=mailway+https://MAILWAY_API_KEY@default
# or
MAILER_DSN=mailway+api://MAILWAY_API_KEY@default
# or
MAILER_DSN=mailway+smtp://SMTP_USERNAME:SMTP_PASSWORD@default
```

A plain `mailway://MAILWAY_API_KEY@default` is the same as `mailway+https://`. That follows Symfony's own bridges: where a bridge can post the raw message over HTTPS (Amazon SES, Mailgun, Mandrill), its plain scheme does that. For the SMTP relay, write `mailway+smtp://`.

Nothing else to configure: Symfony Flex adds `Mailway\Mailer\MailwayMailerBundle` to `config/bundles.php`, and the bundle registers the transport factory, as FrameworkBundle does for Symfony's own bridges. Without Flex, add that line to `config/bundles.php` yourself:

```php
Mailway\Mailer\MailwayMailerBundle::class => ['all' => true],
```

Check the setup with Symfony's own command: `php bin/console mailer:test you@example.com`.

`default` picks Mailway's production host. A `mw_test_…` API key sends to the [sandbox](https://mailway.net/docs/sandbox) (`api.mailway.dev`) automatically. There, Mailway keeps each mail as Captured and sends nothing to a provider unless you release it. For the SMTP sandbox, name the host: `mailway+smtp://SMTP_USERNAME:SMTP_PASSWORD@smtp.mailway.dev`.

Port 465 (the default) and its alternate 2465 use TLS from the first byte. Every other Mailway port, such as `…@default:587`, upgrades with STARTTLS. On Symfony Mailer 7.4 and 8 the transport requires the upgrade, so it never sends your password over a connection that wasn't upgraded. Symfony Mailer 6.4 can't require it, so keep the default port 465 there.

## Laravel

```env
MAIL_MAILER=mailway
MAILWAY_API_KEY=mw_live_...
```

That is the whole setup. The service provider is discovered automatically, and it adds a `mailway` mailer and `services.mailway.key` (from `MAILWAY_API_KEY`) to your configuration. Anything you set yourself in `config/mail.php` or `config/services.php` wins, and `php artisan config:cache` keeps it all.

The key sends with `mailway+api`, which works with every provider account. To send each message as Laravel built it, give the mailer a DSN in `config/mail.php`:

```php
'mailers' => [
    'mailway' => [
        'transport' => 'mailway',
        'dsn' => 'mailway+https://'.env('MAILWAY_API_KEY').'@default',
        // or the SMTP relay: 'mailway+smtp://'.env('MAILWAY_SMTP_USERNAME').':'.env('MAILWAY_SMTP_PASSWORD').'@default'
    ],
    // ...
],
```

On `mailway+https` and `mailway+api`, Laravel's `tag()` and `metadata()` on a mailable become Mailway tags and metadata. On `mailway+smtp` they stay ordinary `X-Tag` and `X-Metadata-…` headers.

## Mailway options

On `mailway+api` and `mailway+https`, these headers set Mailway's send options. The transport reads them and removes them from the message, so they never reach a recipient. If you sign the message with DKIM before sending it over `mailway+https`, leave these headers out of the signature (the `headers_to_ignore` option of Symfony's `DkimSigner`); a signature that covers one is refused with an exception, because removing the header would break it. `mailway+https` doesn't take `X-Mailway-Scheduled-At`, `X-Mailway-Provider`, or `X-Mailway-Strategy` yet, and refuses a message that carries one.

| Header | Becomes | Example |
|---|---|---|
| `X-Mailway-Category` | `category` | `Password reset` |
| `X-Mailway-Idempotency-Key` | the `Idempotency-Key` request header (12–40 characters of letters, digits, `-`, and `_`): a retry with the same key is not sent twice | `order-84412-receipt` |
| `X-Mailway-Scheduled-At` | `scheduled_at`: a date and time at most 72 hours ahead, as an RFC 3339 date-time with a UTC offset or `Z` (a date header works too; a relative value such as `+1 hour` is refused). Scheduled sends aren't on every plan. On a plan without them the API answers `402` (`scheduling_unavailable`), see [Plans & add-ons](https://mailway.net/docs/plans) | `2026-11-02T09:00:00Z` |
| `X-Mailway-Paused` | `paused`: hold the mail until it's released in the console | `true` |
| `X-Mailway-Provider` | `routing.provider`: a provider family, or a comma-separated list in order of preference. The project needs a provider account of that family attached | `amazon-ses, postmark` |
| `X-Mailway-Strategy` | `routing.strategy` | `fallback` |
| Symfony `TagHeader` | `tags` | `password-reset` |
| Symfony `MetadataHeader` | `metadata` | `order_id: 84412` |

An `X-Mailway-…` header not in this table is refused with an exception. The [send endpoint reference](https://mailway.net/docs/api/send) has the limits for each field.

If your app retries failed sends (Symfony Messenger and Laravel queues both do), set `X-Mailway-Idempotency-Key`. Otherwise, a mail whose request timed out after Mailway received it is sent a second time when your app retries.

Symfony:

```php
use Mailway\Mailer\Transport\MailwayApiTransport;
use Symfony\Component\Mailer\Header\MetadataHeader;
use Symfony\Component\Mailer\Header\TagHeader;

$email->getHeaders()
    ->addTextHeader(MailwayApiTransport::HEADER_CATEGORY, 'Password reset')
    ->addTextHeader(MailwayApiTransport::HEADER_IDEMPOTENCY_KEY, 'password-reset-'.$token->id)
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

Mailway's SMTP relay doesn't read these headers, so `mailway+smtp` refuses a message that carries one, instead of sending a paused or scheduled mail at once. This also applies when `mailway+smtp` is the second mailer in a Laravel `failover` setup: a mail with an `X-Mailway-…` header fails there instead of falling back.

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
            // $event->getId() is the Mailway mail ID (m.…), the ID mailway+api set on the sent message.
            // getRecipientEmail() is the first address the provider's report names, or the first To address.
            // A report can name several: read $event->getPayload()['data']['recipients'] for all of them.
            // $event->getReason(), $event->getMetadata(), $event->getPayload() ...
        }
    }
}
```

The event names predate Mailway's state names: `mail.accepted` means Mailway **received** the mail, and `mail.sent` means a provider **accepted** it.

| Mailway event | Means | Symfony event |
|---|---|---|
| `mail.accepted` | Mailway received the mail from your app | `MailerDeliveryEvent::RECEIVED` |
| `mail.sent` | a provider accepted the mail | a plain `RemoteEvent` named `mail.sent` (Symfony has no matching event) |
| `mail.delivered` | the provider's delivery event confirmed it | `MailerDeliveryEvent::DELIVERED` |
| `mail.bounced` | a recipient's server refused it, permanently or for now | `MailerDeliveryEvent::BOUNCE`, or `DEFERRED` when it bounced for now (`data.bounce` is `transient`) |
| `mail.delayed` | the provider reported a delay and is still trying | `MailerDeliveryEvent::DEFERRED` |
| `mail.failed` | rejected (by a rule, a person, …), or every attempt failed | `MailerDeliveryEvent::DROPPED`, with Mailway's reason (`rule`, `exhausted`, …) |
| `mail.suppressed` | the project's suppression list blocked it | `MailerDeliveryEvent::DROPPED`, reason `suppressed` |
| `mail.complained` | the recipient marked it as spam | `MailerEngagementEvent::SPAM` |
| `webhook.test`, and types added later | | a plain `RemoteEvent` named after the Mailway type, with the full payload |

Every delivery with a valid signature becomes an event, so the console's **Send test** succeeds, and an event type added later reaches your consumer instead of failing the request.

Deliveries are at-least-once, so the same event can arrive more than once. Deduplicate on the payload's `data.event_id` (`$event->getPayload()['data']['event_id']`), which is the same on every delivery of one event. Not on the name and the mail ID: one mail gets several events with the same name, for example a bounce for each recipient. `$event->getDate()` is when the event happened (`data.occurred_at`). See [Delivery semantics](https://mailway.net/docs/webhooks#delivery-semantics).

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

The code follows Symfony's coding standard, so it can be proposed upstream as a Symfony Mailer bridge.

## Security

Report vulnerabilities to [security@mailway.net](mailto:security@mailway.net), not in a public issue. See [mailway.net/trust](https://mailway.net/trust).

## License

MIT. See [LICENSE](LICENSE).
