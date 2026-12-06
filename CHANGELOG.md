# Changelog

## 1.2.0 (2026-12-06)

Scheduling over SMTP, and further ahead.

- `mailway+smtp` sends `X-Mailway-Scheduled-At`, which it used to refuse: Mailway's SMTP relay reads it and sends the mail at that time. A schedule set as a date header (`addDateHeader()`) is written as an RFC 3339 date-time on a copy of the message; the message you passed is left as it was. The other five option headers are still refused over SMTP.
- A schedule can be up to 30 days ahead on every transport (it was 72 hours). The limit is Mailway's, so it applies once Mailway's own release with it is live.

## 1.1.0 (2026-11-30)

One way to send: `mailway://` sends the message your app built, as it built it, and now takes every option the package supports.

- `mailway://` (and its other name, `mailway+https`) takes `X-Mailway-Scheduled-At`, `X-Mailway-Provider` and `X-Mailway-Strategy`, which it used to refuse. Mailway's `POST /v1/send/mime` accepts scheduling and routing since 2026-11-30.
- Laravel: the `mailway` mailer's key now sends each message as Laravel built it, as `mailway://` does, instead of as fields (`mailway+api`). Laravel's `mail.return_path` no longer needs to be left unset.
- The README shows one DSN for each framework. `mailway+api` keeps working, described under "Sending fields instead".

### Upgrading

A Laravel app that relied on the old default keeps it with `'dsn' => 'mailway+api://'.env('MAILWAY_API_KEY').'@default'` on the `mailway` mailer. The new default needs a provider account that can carry the message your app built. Most accounts can: see "How your mail is sent" in the README. A project with none gets `422 no_raw_mime_provider`.

## 1.0.0 (2026-11-30)

First release.

### Transports

- `mailway+https` (also plain `mailway`): sends the message itself, as Symfony serialized it, to `POST /v1/send/mime`. Mailway relays it the way its SMTP relay does. The envelope (sender and recipients, Bcc included) goes next to the message. TagHeader, MetadataHeader and the `X-Mailway-*` options become request fields and are removed from the message; a DKIM signature that covers one of them is refused. Scheduling and routing aren't available there yet and are refused.
- `mailway+api`: sends the message as fields to `POST /v1/send`. TagHeader and MetadataHeader become tags and metadata, and `X-Mailway-*` headers set the category, idempotency key, scheduling, pausing and routing. A message the API can't carry (a custom `Message-ID`, `Date` or `Return-Path`, MIME structure headers, a repeated header) is refused with an exception that names `mailway+https` and `mailway+smtp`. A message with only Cc or Bcc recipients is sent without a `to`.
- `mailway+smtp`: Mailway's SMTP relay. It requires STARTTLS on the ports without implicit TLS on Symfony Mailer 7.4 and 8 (6.4 can't require it, so use port 465 there), and refuses `X-Mailway-*` options, which the relay doesn't read.
- A `mw_test_` key sends to the sandbox (`api.mailway.dev`) on its own.
- `getMessageId()` after sending is the Mailway mail ID (`m.…`) on all three transports.
- When Mailway answers `202` with `status: rejected` (one of the project's rules refused the mail), the send still succeeds and the transport logs a warning with the mail ID.
- Symfony 8.2's address groups: `mailway+https` and `mailway+smtp` send them as written; `mailway+api` sends a group's members.

### Webhooks

- `MailwayRequestParser` and `MailwayPayloadConverter` for Symfony's Webhook component: the signature and its timestamp are verified, and each Mailway event becomes a Symfony mailer event where Symfony has one (a plain `RemoteEvent` otherwise, so an event type added later still parses).
- `MailwaySignature` verifies deliveries without the Webhook component.

### Symfony

- `MailwayMailerBundle`, which Symfony Flex enables on install. It registers the transport factory, so `MAILER_DSN=mailway://…` needs no `services.yaml` entry, and, with symfony/webhook installed, the webhook parser as `mailer.webhook.request_parser.mailway`.

### Laravel

- An auto-discovered service provider registers the `mailway` mail transport. `MAIL_MAILER=mailway` and `MAILWAY_API_KEY` are enough: it adds the `mailway` mailer and `services.mailway` (`key`, and `webhook_secret` from `MAILWAY_WEBHOOK_SECRET`), and the application's own values win.
- The `VerifyMailwaySignature` route middleware.

### Requirements

- PHP 8.2 or later; Laravel 11 or later for the Laravel integration.
- symfony/mailer and symfony/http-client 6.4.51 or later in 6.4, 7.4.24 or later in 7.4, or 8.1.12 or later, for Symfony's security fixes of 25 November 2026: in symfony/mailer 7.4 and 8.1, CVE-2026-133751 (`require_tls` bypass) and CVE-2026-133755 (replies injected after STARTTLS); in symfony/http-client, CVE-2026-134792 (a request's proxy header chooses the proxy), among others.
