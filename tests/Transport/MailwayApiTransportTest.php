<?php

namespace Mailway\Mailer\Tests\Transport;

use Mailway\Mailer\Transport\MailwayApiTransport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\HttpTransportException;
use Symfony\Component\Mailer\Exception\InvalidArgumentException;
use Symfony\Component\Mailer\Header\MetadataHeader;
use Symfony\Component\Mailer\Header\TagHeader;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Part\DataPart;
use Symfony\Contracts\HttpClient\ResponseInterface;

class MailwayApiTransportTest extends TestCase
{
    private const LIVE_KEY = 'mw_live_0123456789abcdefghijABCDEFGHIJ0123456789';
    private const TEST_KEY = 'mw_test_0123456789abcdefghijABCDEFGHIJ0123456789';
    private const MAIL_UID = 'm.01kx0q6v8b5q2c7m3n4p5r6s7t';

    #[DataProvider('getTransportData')]
    public function testToString(MailwayApiTransport $transport, string $expected): void
    {
        $this->assertSame($expected, (string) $transport);
    }

    /**
     * @return iterable<string, array{MailwayApiTransport, string}>
     */
    public static function getTransportData(): iterable
    {
        yield 'live key' => [new MailwayApiTransport(self::LIVE_KEY), 'mailway+api://api.mailway.net'];
        yield 'test key picks the sandbox' => [new MailwayApiTransport(self::TEST_KEY), 'mailway+api://api.mailway.dev'];
        yield 'host' => [(new MailwayApiTransport(self::LIVE_KEY))->setHost('example.com'), 'mailway+api://example.com'];
        yield 'host and port' => [(new MailwayApiTransport(self::LIVE_KEY))->setHost('example.com')->setPort(8443), 'mailway+api://example.com:8443'];
    }

    public function testSend(): void
    {
        $email = (new Email())
            ->from(new Address('billing@example.com', 'Acme Billing'))
            ->to(new Address('customer@example.org', 'Ada Customer'), 'second@example.org')
            ->cc('accounts@example.org')
            ->bcc('archive@example.com')
            ->replyTo(new Address('support@example.com', 'Acme Support'))
            ->subject('Invoice INV-2041')
            ->text('Your invoice is attached.')
            ->html('<p>Your invoice is attached.</p><img src="cid:logo.png">')
            ->attach('%PDF-1.7 invoice', 'INV-2041.pdf', 'application/pdf')
            ->embed('PNGDATA', 'logo.png', 'image/png');

        $headers = $email->getHeaders();
        $headers->addTextHeader('List-Unsubscribe', '<https://example.com/unsubscribe>');
        $headers->add(new TagHeader('invoice'));
        $headers->add(new TagHeader('billing'));
        $headers->add(new MetadataHeader('order_id', '84412'));
        $headers->addTextHeader(MailwayApiTransport::HEADER_CATEGORY, 'Invoices');
        $headers->addTextHeader(MailwayApiTransport::HEADER_IDEMPOTENCY_KEY, 'inv-2041-first-send');
        $headers->addTextHeader(MailwayApiTransport::HEADER_SCHEDULED_AT, '2026-11-02T09:00:00Z');
        $headers->addTextHeader(MailwayApiTransport::HEADER_PAUSED, 'false');
        $headers->addTextHeader(MailwayApiTransport::HEADER_PROVIDER, 'amazon-ses, postmark');
        $headers->addTextHeader(MailwayApiTransport::HEADER_STRATEGY, 'fallback');

        $client = new MockHttpClient(function (string $method, string $url, array $options): ResponseInterface {
            $this->assertSame('POST', $method);
            $this->assertSame('https://api.mailway.net/v1/send', $url);
            $this->assertContains('Authorization: Bearer '.self::LIVE_KEY, $options['headers']);
            $this->assertContains('Idempotency-Key: inv-2041-first-send', $options['headers']);

            $this->assertSame([
                'from' => ['email' => 'billing@example.com', 'name' => 'Acme Billing'],
                'to' => [['email' => 'customer@example.org', 'name' => 'Ada Customer'], 'second@example.org'],
                'subject' => 'Invoice INV-2041',
                'cc' => ['accounts@example.org'],
                'bcc' => ['archive@example.com'],
                'reply_to' => [['email' => 'support@example.com', 'name' => 'Acme Support']],
                'html' => '<p>Your invoice is attached.</p><img src="cid:logo.png">',
                'text' => 'Your invoice is attached.',
                'attachments' => [
                    [
                        'filename' => 'INV-2041.pdf',
                        'content' => base64_encode('%PDF-1.7 invoice'),
                        'content_type' => 'application/pdf',
                    ],
                    [
                        'filename' => 'logo.png',
                        'content' => base64_encode('PNGDATA'),
                        'content_type' => 'image/png',
                        'disposition' => 'inline',
                        'content_id' => 'logo.png',
                    ],
                ],
                'headers' => ['List-Unsubscribe' => '<https://example.com/unsubscribe>'],
                'tags' => ['invoice', 'billing'],
                'metadata' => ['order_id' => '84412'],
                'category' => 'Invoices',
                'scheduled_at' => '2026-11-02T09:00:00Z',
                'paused' => false,
                'routing' => ['provider' => ['amazon-ses', 'postmark'], 'strategy' => 'fallback'],
            ], json_decode($options['body'], true));

            return $this->accepted();
        });

        $sentMessage = (new MailwayApiTransport(self::LIVE_KEY, $client))->send($email);

        $this->assertNotNull($sentMessage);
        $this->assertSame(self::MAIL_UID, $sentMessage->getMessageId());
    }

    public function testSandboxKeySendsToTheSandboxHost(): void
    {
        $client = new MockHttpClient(function (string $method, string $url): ResponseInterface {
            $this->assertSame('https://api.mailway.dev/v1/send', $url);

            return $this->accepted('captured');
        });

        (new MailwayApiTransport(self::TEST_KEY, $client))->send($this->minimalEmail());
    }

    public function testMinimalPayloadCarriesNoOptionalKeys(): void
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options): ResponseInterface {
            $this->assertSame([
                'from' => 'billing@example.com',
                'to' => ['customer@example.org'],
                'subject' => 'Hello',
                'text' => 'Hi.',
            ], json_decode($options['body'], true));
            $this->assertStringNotContainsString('Idempotency-Key', implode("\n", $options['headers']));

            return $this->accepted();
        });

        (new MailwayApiTransport(self::LIVE_KEY, $client))->send($this->minimalEmail());
    }

    public function testEnvelopeRecipientsDecideTo(): void
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options): ResponseInterface {
            $body = json_decode($options['body'], true);
            $this->assertSame(['redirected@example.com'], $body['to']);

            return $this->accepted();
        });

        $envelope = new Envelope(new Address('billing@example.com'), [new Address('redirected@example.com')]);
        (new MailwayApiTransport(self::LIVE_KEY, $client))->send($this->minimalEmail(), $envelope);
    }

    public function testSingleProviderIsSentAsAString(): void
    {
        $email = $this->minimalEmail();
        $email->getHeaders()->addTextHeader(MailwayApiTransport::HEADER_PROVIDER, 'mailtrap');

        $client = new MockHttpClient(function (string $method, string $url, array $options): ResponseInterface {
            $this->assertSame(['provider' => 'mailtrap'], json_decode($options['body'], true)['routing']);

            return $this->accepted();
        });

        (new MailwayApiTransport(self::LIVE_KEY, $client))->send($email);
    }

    public function testScheduledAtTakesADateHeader(): void
    {
        $email = $this->minimalEmail();
        $email->getHeaders()->addDateHeader(MailwayApiTransport::HEADER_SCHEDULED_AT, new \DateTimeImmutable('2026-11-02 10:00:00', new \DateTimeZone('Europe/Budapest')));

        $client = new MockHttpClient(function (string $method, string $url, array $options): ResponseInterface {
            $this->assertSame('2026-11-02T10:00:00+01:00', json_decode($options['body'], true)['scheduled_at']);

            return $this->accepted();
        });

        (new MailwayApiTransport(self::LIVE_KEY, $client))->send($email);
    }

    public function testExplicitContentIdOfAnInlinePart(): void
    {
        $email = $this->minimalEmail()->html('<img src="cid:brand-logo@example.com">');
        $email->addPart((new DataPart('PNGDATA', 'logo.png', 'image/png'))->asInline()->setContentId('brand-logo@example.com'));

        $client = new MockHttpClient(function (string $method, string $url, array $options): ResponseInterface {
            $attachment = json_decode($options['body'], true)['attachments'][0];
            $this->assertSame('inline', $attachment['disposition']);
            $this->assertSame('brand-logo@example.com', $attachment['content_id']);

            return $this->accepted();
        });

        (new MailwayApiTransport(self::LIVE_KEY, $client))->send($email);
    }

    public function testAContentIdMayUseAnyAtextAndHyphensInsideADomainLabel(): void
    {
        $email = $this->minimalEmail()->html('<img src="cid:a+b=c@mail--1.example.com">');
        $email->addPart((new DataPart('PNGDATA', 'logo.png', 'image/png'))->asInline()->setContentId('a+b=c@mail--1.example.com'));

        $client = new MockHttpClient(function (string $method, string $url, array $options): ResponseInterface {
            $this->assertSame('a+b=c@mail--1.example.com', json_decode($options['body'], true)['attachments'][0]['content_id']);

            return $this->accepted();
        });

        (new MailwayApiTransport(self::LIVE_KEY, $client))->send($email);
    }

    public function testARejectedMailIsLoggedAndInTheDebugLog(): void
    {
        // A project rule refused the mail on arrival: Mailway stored it and
        // won't send it. Not a transport failure (a retry replays the same
        // answer), so the send succeeds, and the application's log says so.
        $logger = new class extends \Psr\Log\AbstractLogger {
            /** @var list<array{mixed, string|\Stringable, array<mixed>}> */
            public array $records = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->records[] = [$level, $message, $context];
            }
        };

        $sentMessage = (new MailwayApiTransport(self::LIVE_KEY, new MockHttpClient($this->accepted('rejected')), null, $logger))->send($this->minimalEmail());

        $this->assertNotNull($sentMessage);
        $this->assertSame(self::MAIL_UID, $sentMessage->getMessageId());
        $this->assertStringContainsString('Mailway answered status "rejected"', $sentMessage->getDebug());

        $warnings = array_values(array_filter($logger->records, static fn (array $record): bool => 'warning' === $record[0]));
        $this->assertCount(1, $warnings);
        $this->assertStringContainsString('won\'t send', (string) $warnings[0][1]);
        $this->assertSame(['mail_id' => self::MAIL_UID], $warnings[0][2]);
    }

    public function testAnAcceptedMailLogsNoWarning(): void
    {
        $logger = new class extends \Psr\Log\AbstractLogger {
            public int $warnings = 0;

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->warnings += 'warning' === $level ? 1 : 0;
            }
        };

        $sentMessage = (new MailwayApiTransport(self::LIVE_KEY, new MockHttpClient($this->accepted()), null, $logger))->send($this->minimalEmail());

        $this->assertSame(0, $logger->warnings);
        $this->assertStringContainsString('Mailway answered status "queued"', (string) $sentMessage?->getDebug());
    }

    public function testBodiesAreSentAsUtf8(): void
    {
        $email = (new Email())
            ->from('billing@example.com')
            ->to('customer@example.org')
            ->subject('Számla')
            ->text(mb_convert_encoding('Köszönjük!', 'ISO-8859-2', 'UTF-8'), 'iso-8859-2');

        $stream = fopen('php://memory', 'r+');
        $this->assertIsResource($stream);
        fwrite($stream, '<p>Árvíztűrő tükörfúrógép</p>');
        $email->html($stream);

        $client = new MockHttpClient(function (string $method, string $url, array $options): ResponseInterface {
            $body = json_decode($options['body'], true);
            $this->assertSame('Köszönjük!', $body['text']);
            $this->assertSame('<p>Árvíztűrő tükörfúrógép</p>', $body['html']);

            return $this->accepted();
        });

        (new MailwayApiTransport(self::LIVE_KEY, $client))->send($email);
    }

    public function testHeaderValuesAreSentAsPlainUtf8(): void
    {
        $longValue = 'Őszi akció – novemberi hírlevél a legjobb ajánlatokkal minden kedves ügyfelünknek';

        $email = $this->minimalEmail();
        $email->getHeaders()
            ->addTextHeader(MailwayApiTransport::HEADER_CATEGORY, 'Jelszó-visszaállítás')
            ->addTextHeader('X-Campaign', $longValue)
            // A mailbox header the API doesn't reserve (Sender is).
            ->addMailboxHeader('X-Original-Sender', new Address('ops@example.com', 'Ügyfélszolgálat'));

        $client = new MockHttpClient(function (string $method, string $url, array $options) use ($longValue): ResponseInterface {
            $body = json_decode($options['body'], true);
            $this->assertSame('Jelszó-visszaállítás', $body['category']);
            $this->assertSame($longValue, $body['headers']['X-Campaign']);
            $this->assertSame('"Ügyfélszolgálat" <ops@example.com>', $body['headers']['X-Original-Sender']);

            return $this->accepted();
        });

        (new MailwayApiTransport(self::LIVE_KEY, $client))->send($email);
    }

    public function testValidationErrorNamesTheFields(): void
    {
        $client = new MockHttpClient(new JsonMockResponse([
            'error' => [
                'type' => 'validation_error',
                'code' => 'subject:required',
                'message' => 'The request is invalid.',
                'details' => [
                    ['field' => 'subject', 'code' => 'subject:required'],
                    ['field' => 'to.1', 'code' => 'to:invalid'],
                ],
            ],
        ], ['http_code' => 422]));

        $this->expectException(HttpTransportException::class);
        $this->expectExceptionMessage('Unable to send an email: The request is invalid. [subject:required] (subject: subject:required, to.1: to:invalid) (code 422).');

        (new MailwayApiTransport(self::LIVE_KEY, $client))->send($this->minimalEmail());
    }

    public function testAuthenticationError(): void
    {
        $client = new MockHttpClient(new JsonMockResponse([
            'error' => ['type' => 'authentication_error', 'code' => 'mode_mismatch', 'message' => 'This key works on api.mailway.dev only.'],
        ], ['http_code' => 401]));

        $this->expectException(HttpTransportException::class);
        $this->expectExceptionMessage('Unable to send an email: This key works on api.mailway.dev only. [mode_mismatch] (code 401).');

        (new MailwayApiTransport(self::LIVE_KEY, $client))->send($this->minimalEmail());
    }

    public function testNonJsonError(): void
    {
        $client = new MockHttpClient(new MockResponse('Bad Gateway', ['http_code' => 502]));

        $this->expectException(HttpTransportException::class);
        $this->expectExceptionMessage('Unable to send an email: Bad Gateway (code 502).');

        (new MailwayApiTransport(self::LIVE_KEY, $client))->send($this->minimalEmail());
    }

    public function testAcceptedWithoutIdIsAnError(): void
    {
        $client = new MockHttpClient(new JsonMockResponse(['status' => 'queued'], ['http_code' => 202]));

        $this->expectException(HttpTransportException::class);
        $this->expectExceptionMessage('answered 202 but returned no mail ID');

        (new MailwayApiTransport(self::LIVE_KEY, $client))->send($this->minimalEmail());
    }

    #[DataProvider('getRefusedMessages')]
    public function testRefusesWhatTheApiCannotCarry(Email $email, string $message): void
    {
        $client = new MockHttpClient(function (): ResponseInterface {
            $this->fail('Nothing may be sent.');
        });

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        (new MailwayApiTransport(self::LIVE_KEY, $client))->send($email);
    }

    /**
     * @return iterable<string, array{Email, string}>
     */
    public static function getRefusedMessages(): iterable
    {
        $email = self::minimalEmail();
        $email->getHeaders()->addIdHeader('Message-ID', 'own-id@example.com');
        yield 'custom Message-ID' => [$email, 'can\'t carry a "Message-ID" header'];

        $email = self::minimalEmail();
        $email->date(new \DateTimeImmutable('2026-11-01 10:00:00'));
        yield 'custom Date' => [$email, 'can\'t carry a "Date" header'];

        // Laravel sets this on every message when mail.return_path is configured.
        yield 'Return-Path' => [self::minimalEmail()->returnPath('bounces@example.com'), 'in Laravel, the mail.return_path setting'];

        // The API reserves Sender.
        yield 'Sender' => [self::minimalEmail()->sender('robot@example.com'), 'can\'t carry a "Sender" header'];

        // Without an explicit content id the file name is one, and a name
        // with a space isn't a content id the API accepts.
        yield 'inline part named like a file' => [self::minimalEmail()->html('<img src="cid:our logo.png">')->addPart((new DataPart('png-bytes', 'our logo.png', 'image/png'))->asInline()), 'would be sent with the content id "our logo.png"'];

        // A domain label can't start or end with a hyphen: the API's check
        // (Symfony's Address) refuses both. An explicit content id gets that
        // check from Symfony already; a file name used as one gets it here.
        yield 'content id domain label starting with a hyphen' => [self::minimalEmail()->addPart((new DataPart('png-bytes', 'logo@-acme.example', 'image/png'))->asInline()), 'with the content id "logo@-acme.example", which the Mailway API can\'t use: a content id is made of letters, digits and the symbols'];
        yield 'content id domain label ending with a hyphen' => [self::minimalEmail()->addPart((new DataPart('png-bytes', 'logo@acme-.example', 'image/png'))->asInline()), 'with the content id "logo@acme-.example"'];

        $email = self::minimalEmail();
        $email->getHeaders()->addParameterizedHeader('X-Report', 'abuse', ['ref' => '2041']);
        yield 'header with parameters' => [$email, 'the "X-Report" header has some'];

        $email = self::minimalEmail();
        $email->getHeaders()->addTextHeader('X-Campaign', 'a')->addTextHeader('X-Campaign', 'b');
        yield 'repeated header' => [$email, 'more than one "X-Campaign" header'];

        // Header names are case-insensitive, and the API refuses one named
        // twice in different case (headers:invalid).
        $email = self::minimalEmail();
        $email->getHeaders()->addTextHeader('X-Tag', 'a')->addTextHeader('x-tag', 'b');
        yield 'header repeated in another case' => [$email, 'more than one "x-tag" header'];

        $email = self::minimalEmail();
        $email->getHeaders()->addTextHeader('X-Mailway-Priority', 'high');
        yield 'unknown Mailway option' => [$email, 'The "X-Mailway-Priority" header is not a Mailway option.'];

        $email = self::minimalEmail();
        $email->getHeaders()->addTextHeader(MailwayApiTransport::HEADER_PAUSED, 'maybe');
        yield 'paused that is not a boolean' => [$email, 'must be "true" or "false", got "maybe"'];

        yield 'two From addresses' => [self::minimalEmail()->from('a@example.com', 'b@example.com'), 'exactly one From address'];
    }

    /**
     * @return iterable<string, array{Email, array<string, mixed>}>
     */
    public static function getNoToData(): iterable
    {
        yield 'only Bcc' => [
            (new Email())->from('billing@example.com')->bcc('archive@example.com', 'audit@example.com')->subject('Hello')->text('Hi.'),
            ['from' => 'billing@example.com', 'subject' => 'Hello', 'bcc' => ['archive@example.com', 'audit@example.com'], 'text' => 'Hi.'],
        ];
        yield 'only Cc' => [
            (new Email())->from('alerts@example.com')->cc('chair@example.com', new Address('cfo@example.com', 'Jane Roe'))->subject('Weekly report')->text('Attached.'),
            ['from' => 'alerts@example.com', 'subject' => 'Weekly report', 'cc' => ['chair@example.com', ['email' => 'cfo@example.com', 'name' => 'Jane Roe']], 'text' => 'Attached.'],
        ];
    }

    /**
     * @param array<string, mixed> $expected
     */
    #[DataProvider('getNoToData')]
    public function testSendsAMessageWithNoTo(Email $email, array $expected): void
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options) use ($expected): ResponseInterface {
            $this->assertSame($expected, json_decode($options['body'], true));

            return $this->accepted();
        });

        $sent = (new MailwayApiTransport(self::LIVE_KEY, $client))->send($email);

        $this->assertSame(self::MAIL_UID, $sent?->getMessageId());
    }

    public function testAnInternationalizedDomainIsSentAsPunycode(): void
    {
        $payload = $this->payloadOf((new Email())->from('info@kältetechnik-acme.de')->to(new Address('kunde@münchen.example', 'Kunde'))->subject('Hallo')->text('Hi.'));

        $this->assertSame('info@xn--kltetechnik-acme-vnb.de', $payload['from']);
        $this->assertSame([['email' => 'kunde@xn--mnchen-3ya.example', 'name' => 'Kunde']], $payload['to']);
    }

    public function testABccHeaderInAnyCaseIsABccRecipientNotAHeader(): void
    {
        $email = self::minimalEmail();
        $email->getHeaders()->addMailboxListHeader('BCC', ['archive@example.com']);

        $payload = $this->payloadOf($email);

        $this->assertSame(['archive@example.com'], $payload['bcc']);
        $this->assertArrayNotHasKey('headers', $payload);
    }

    public function testEveryReplyToAddressIsSent(): void
    {
        $payload = $this->payloadOf(self::minimalEmail()->replyTo('support@example.com', new Address('billing@example.com', 'Billing')));

        $this->assertSame(['support@example.com', ['email' => 'billing@example.com', 'name' => 'Billing']], $payload['reply_to']);
    }

    public function testANetworkFailureIsATransportException(): void
    {
        $client = new MockHttpClient(new MockResponse('', ['error' => 'Connection refused']));

        $this->expectException(HttpTransportException::class);
        $this->expectExceptionMessage('Could not reach the remote Mailway server.');

        (new MailwayApiTransport(self::LIVE_KEY, $client))->send(self::minimalEmail());
    }

    /*
     * Symfony 8.2's address groups (RFC 5322): a group's members are sent as
     * recipients of their field; an API carries no group name, as Symfony's
     * other API transports don't.
     */
    public function testAddressGroupsSendTheirMembers(): void
    {
        if (!class_exists(\Symfony\Component\Mime\Group::class)) {
            $this->markTestSkipped('Address groups arrived in Symfony 8.2.');
        }

        $email = (new Email())->from('newsletter@example.com')->bcc('alice@example.com')->subject('Weekly digest')->text('...');
        $email->getHeaders()->addMailboxListHeader('To', [new \Symfony\Component\Mime\Group('undisclosed-recipients')]);
        $email->getHeaders()->addMailboxListHeader('Cc', [
            new \Symfony\Component\Mime\Group('Board', ['chair@example.com', new Address('cfo@example.com', 'Jane Roe')]),
            'observer@example.com',
        ]);

        $payload = $this->payloadOf($email);

        $this->assertArrayNotHasKey('to', $payload);
        $this->assertSame(['chair@example.com', ['email' => 'cfo@example.com', 'name' => 'Jane Roe'], 'observer@example.com'], $payload['cc']);
        $this->assertSame(['alice@example.com'], $payload['bcc']);
    }

    /**
     * The JSON body the transport posts for a message.
     *
     * @return array<string, mixed>
     */
    private function payloadOf(Email $email): array
    {
        $payload = [];
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$payload): ResponseInterface {
            $payload = json_decode($options['body'], true);

            return $this->accepted();
        });

        (new MailwayApiTransport(self::LIVE_KEY, $client))->send($email);
        $this->assertIsArray($payload);

        return $payload;
    }

    private static function minimalEmail(): Email
    {
        return (new Email())
            ->from('billing@example.com')
            ->to('customer@example.org')
            ->subject('Hello')
            ->text('Hi.');
    }

    private function accepted(string $status = 'queued'): JsonMockResponse
    {
        return new JsonMockResponse([
            'id' => self::MAIL_UID,
            'status' => $status,
            'scheduled_at' => null,
            'paused' => false,
            'category' => null,
            'project_id' => 'p.01kx0p2a3b4c5d6e7f8g9h0j1k',
            'routing' => ['provider' => null, 'strategy' => null],
        ], ['http_code' => 202]);
    }
}
