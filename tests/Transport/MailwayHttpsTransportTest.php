<?php

namespace Mailway\Mailer\Tests\Transport;

use Mailway\Mailer\Transport\MailwayApiTransport;
use Mailway\Mailer\Transport\MailwayHttpsTransport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Mailer\Event\MessageEvent;
use Symfony\Component\Mailer\Exception\HttpTransportException;
use Symfony\Component\Mailer\Exception\InvalidArgumentException;
use Symfony\Component\Mailer\Header\MetadataHeader;
use Symfony\Component\Mailer\Header\TagHeader;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Crypto\DkimSigner;
use Symfony\Component\Mime\Email;
use Symfony\Contracts\HttpClient\ResponseInterface;

class MailwayHttpsTransportTest extends TestCase
{
    private const LIVE_KEY = 'mw_live_0123456789abcdefghijABCDEFGHIJ0123456789';
    private const TEST_KEY = 'mw_test_0123456789abcdefghijABCDEFGHIJ0123456789';
    private const MAIL_UID = 'm.01kx0q6v8b5q2c7m3n4p5r6s7t';

    #[DataProvider('getTransportData')]
    public function testToString(MailwayHttpsTransport $transport, string $expected): void
    {
        $this->assertSame($expected, (string) $transport);
    }

    /**
     * @return iterable<string, array{MailwayHttpsTransport, string}>
     */
    public static function getTransportData(): iterable
    {
        yield 'live key' => [new MailwayHttpsTransport(self::LIVE_KEY), 'mailway+https://api.mailway.net'];
        yield 'test key picks the sandbox' => [new MailwayHttpsTransport(self::TEST_KEY), 'mailway+https://api.mailway.dev'];
        yield 'host and port' => [(new MailwayHttpsTransport(self::LIVE_KEY))->setHost('example.com')->setPort(8443), 'mailway+https://example.com:8443'];
    }

    public function testSendsTheMessageItselfWithItsEnvelopeAndOptions(): void
    {
        $email = (new Email())
            ->from(new Address('billing@example.com', 'Acme Billing'))
            ->to(new Address('ada@example.org', 'Ada'))
            ->cc('accounts@example.org')
            ->bcc('archive@example.com')
            ->subject('Invoice INV-2041')
            ->text('Your invoice is attached.')
            ->attach('%PDF-1.7 invoice', 'INV-2041.pdf', 'application/pdf');

        $email->getHeaders()
            ->addTextHeader('List-Unsubscribe', '<https://example.com/unsubscribe>')
            ->addTextHeader(MailwayApiTransport::HEADER_CATEGORY, 'Invoices')
            ->addTextHeader(MailwayApiTransport::HEADER_IDEMPOTENCY_KEY, 'inv-2041-first-send')
            ->addTextHeader(MailwayApiTransport::HEADER_PAUSED, 'true')
            ->add(new TagHeader('invoice'))
            ->add(new MetadataHeader('order_id', '84412'));

        $parts = [];
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$parts): ResponseInterface {
            $this->assertSame('POST', $method);
            $this->assertSame('https://api.mailway.net/v1/send/mime', $url);
            $this->assertContains('Authorization: Bearer '.self::LIVE_KEY, $options['headers']);
            $this->assertContains('Idempotency-Key: inv-2041-first-send', $options['headers']);

            $parts = $this->parts($options);

            return new JsonMockResponse(['id' => self::MAIL_UID, 'status' => 'paused'], ['http_code' => 202]);
        });

        $sentMessage = (new MailwayHttpsTransport(self::LIVE_KEY, $client))->send($email);

        $this->assertNotNull($sentMessage);
        $this->assertSame(self::MAIL_UID, $sentMessage->getMessageId());

        // The message part is exactly what Symfony serialised.
        $this->assertSame($sentMessage->toString(), $parts['message']);
        $this->assertStringContainsString('List-Unsubscribe: <https://example.com/unsubscribe>', $parts['message']);
        $this->assertStringContainsString('Message-ID: <', $parts['message']);
        $this->assertStringContainsString('filename=INV-2041.pdf', $parts['message']);

        // Options are request fields, never message headers; Bcc is in the envelope only.
        foreach (['X-Mailway-', 'X-Tag', 'X-Metadata-', 'Bcc:'] as $absent) {
            $this->assertStringNotContainsString($absent, $parts['message']);
        }

        // Field order follows the message's header order; JSON doesn't care.
        $this->assertEquals([
            'recipients' => ['ada@example.org', 'accounts@example.org', 'archive@example.com'],
            'sender' => 'billing@example.com',
            'tags' => ['invoice'],
            'metadata' => ['order_id' => '84412'],
            'category' => 'Invoices',
            'paused' => true,
        ], json_decode($parts['meta'], true));

        // The caller's own message keeps its headers.
        $this->assertTrue($email->getHeaders()->has(MailwayApiTransport::HEADER_CATEGORY));
    }

    public function testSandboxKeySendsToTheSandboxHost(): void
    {
        $client = new MockHttpClient(function (string $method, string $url): ResponseInterface {
            $this->assertSame('https://api.mailway.dev/v1/send/mime', $url);

            return new JsonMockResponse(['id' => self::MAIL_UID, 'status' => 'captured'], ['http_code' => 202]);
        });

        (new MailwayHttpsTransport(self::TEST_KEY, $client))->send($this->minimalEmail());
    }

    public function testAnErrorNamesItsCode(): void
    {
        $client = new MockHttpClient(new JsonMockResponse([
            'error' => ['type' => 'permission_error', 'code' => 'no_raw_mime_provider', 'message' => 'None of this project\'s providers can send a raw message.'],
        ], ['http_code' => 422]));

        $this->expectException(HttpTransportException::class);
        $this->expectExceptionMessage('Unable to send an email: None of this project\'s providers can send a raw message. [no_raw_mime_provider] (code 422).');

        (new MailwayHttpsTransport(self::LIVE_KEY, $client))->send($this->minimalEmail());
    }

    public function testSchedulingAndRoutingAreRequestFields(): void
    {
        $email = $this->minimalEmail();
        $email->getHeaders()
            ->addDateHeader(MailwayApiTransport::HEADER_SCHEDULED_AT, new \DateTimeImmutable('2026-11-03T11:00:00+02:00'))
            ->addTextHeader(MailwayApiTransport::HEADER_PROVIDER, 'amazon-ses, mailgun')
            ->addTextHeader(MailwayApiTransport::HEADER_STRATEGY, 'fallback');

        $parts = [];
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$parts): ResponseInterface {
            $parts = $this->parts($options);

            return new JsonMockResponse(['id' => self::MAIL_UID, 'status' => 'scheduled'], ['http_code' => 202]);
        });

        (new MailwayHttpsTransport(self::LIVE_KEY, $client))->send($email);

        $meta = json_decode($parts['meta'], true);
        $this->assertSame('2026-11-03T11:00:00+02:00', $meta['scheduled_at']);
        $this->assertSame(['provider' => ['amazon-ses', 'mailgun'], 'strategy' => 'fallback'], $meta['routing']);
        $this->assertStringNotContainsString('X-Mailway-', $parts['message']);
    }

    public function testASignatureOverAnOptionHeaderIsRefused(): void
    {
        $email = $this->minimalEmail();
        $email->getHeaders()->addTextHeader(MailwayApiTransport::HEADER_CATEGORY, 'Invoices');
        $signed = (new DkimSigner($this->privateKey(), 'example.com', 'mw'))->sign($email);

        $client = new MockHttpClient(function (): ResponseInterface {
            $this->fail('Nothing may be sent.');
        });

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('DKIM signature covers the "x-mailway-category" header');

        (new MailwayHttpsTransport(self::LIVE_KEY, $client))->send($signed);
    }

    public function testASignatureThatLeavesTheOptionsOutGoesThroughIntact(): void
    {
        $email = $this->minimalEmail();
        $email->getHeaders()->addTextHeader(MailwayApiTransport::HEADER_CATEGORY, 'Invoices');
        $signed = (new DkimSigner($this->privateKey(), 'example.com', 'mw'))->sign($email, [
            'headers_to_ignore' => [strtolower(MailwayApiTransport::HEADER_CATEGORY)],
        ]);

        $parts = [];
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$parts): ResponseInterface {
            $parts = $this->parts($options);

            return new JsonMockResponse(['id' => self::MAIL_UID, 'status' => 'queued'], ['http_code' => 202]);
        });

        (new MailwayHttpsTransport(self::LIVE_KEY, $client))->send($signed);

        $this->assertStringContainsString('DKIM-Signature: ', $parts['message']);
        $this->assertStringNotContainsString('X-Mailway-Category', $parts['message']);
        $this->assertSame('Invoices', json_decode($parts['meta'], true)['category']);
    }

    public function testAnOptionHeaderAListenerAddsIsRefused(): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(MessageEvent::class, static function (MessageEvent $event): void {
            $message = $event->getMessage();
            if ($message instanceof Email) {
                $message->getHeaders()->add(new TagHeader('late'));
            }
        });

        $client = new MockHttpClient(function (): ResponseInterface {
            $this->fail('Nothing may be sent.');
        });

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('was added after "mailway+https" read the Mailway options');

        (new MailwayHttpsTransport(self::LIVE_KEY, $client, $dispatcher))->send($this->minimalEmail());
    }

    public function testASendFromAListenerKeepsTheOuterMailsOptions(): void
    {
        $metas = [];
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$metas): ResponseInterface {
            $metas[] = json_decode($this->parts($options)['meta'], true);

            return new JsonMockResponse(['id' => self::MAIL_UID, 'status' => 'queued'], ['http_code' => 202]);
        });

        $dispatcher = new EventDispatcher();
        $transport = new MailwayHttpsTransport(self::LIVE_KEY, $client, $dispatcher);
        $dispatcher->addListener(MessageEvent::class, function (MessageEvent $event) use ($transport): void {
            $message = $event->getMessage();
            if ($message instanceof Email && 'Outer' === $message->getSubject()) {
                $transport->send($this->minimalEmail()->subject('Inner'));
            }
        });

        $outer = $this->minimalEmail()->subject('Outer');
        $outer->getHeaders()->add(new TagHeader('outer'));
        $transport->send($outer);

        $this->assertCount(2, $metas);
        $this->assertArrayNotHasKey('tags', $metas[0]);
        $this->assertSame(['outer'], $metas[1]['tags']);
    }

    private function privateKey(): string
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => \OPENSSL_KEYTYPE_RSA]);
        $this->assertNotFalse($key);
        $this->assertTrue(openssl_pkey_export($key, $pem));

        return $pem;
    }

    public function testANetworkFailureIsATransportException(): void
    {
        $client = new MockHttpClient(new MockResponse('', ['error' => 'Connection refused']));

        $this->expectException(HttpTransportException::class);
        $this->expectExceptionMessage('Could not reach the remote Mailway server.');

        (new MailwayHttpsTransport(self::LIVE_KEY, $client))->send($this->minimalEmail());
    }

    /*
     * Symfony 8.2's address groups (RFC 5322) reach the recipients as written,
     * group names included: the message goes as Symfony serialized it. The
     * envelope lists every member, and an empty group none.
     */
    public function testAddressGroupsAreSentAsWritten(): void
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

        $parts = [];
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$parts): ResponseInterface {
            $parts = $this->parts($options);

            return new JsonMockResponse(['id' => self::MAIL_UID, 'status' => 'queued'], ['http_code' => 202]);
        });

        (new MailwayHttpsTransport(self::LIVE_KEY, $client))->send($email);

        $this->assertStringContainsString("To: undisclosed-recipients:;\r\n", $parts['message']);
        // Folded as Symfony folds it.
        $this->assertStringContainsString("Cc: Board: chair@example.com, Jane Roe <cfo@example.com>;,\r\n observer@example.com\r\n", $parts['message']);
        $this->assertStringNotContainsString('alice@example.com', $parts['message']);
        $this->assertSame(
            ['chair@example.com', 'cfo@example.com', 'observer@example.com', 'alice@example.com'],
            json_decode($parts['meta'], true)['recipients'],
        );
    }

    private function minimalEmail(): Email
    {
        return (new Email())->from('billing@example.com')->to('ada@example.org')->subject('Hello')->text('Hi.');
    }

    /**
     * The form fields of a multipart/form-data request body.
     *
     * @param array<string, mixed> $options
     *
     * @return array<string, string>
     */
    private function parts(array $options): array
    {
        $contentType = '';
        foreach ($options['headers'] as $header) {
            if (str_starts_with(strtolower($header), 'content-type: multipart/form-data')) {
                $contentType = $header;
            }
        }
        $this->assertSame(1, preg_match('/boundary=(\S+)/', $contentType, $match), 'The request is multipart/form-data.');

        $body = '';
        while ('' !== $chunk = $options['body']()) {
            $body .= $chunk;
        }

        $parts = [];
        foreach (explode('--'.$match[1], $body) as $part) {
            if (!preg_match('/name="?([a-z]+)"?/', $part, $name)) {
                continue;
            }
            [, $content] = explode("\r\n\r\n", $part, 2);
            $parts[$name[1]] = substr($content, 0, -2);
        }

        return $parts;
    }
}
