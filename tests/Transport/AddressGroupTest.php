<?php

namespace Mailway\Mailer\Tests\Transport;

use Mailway\Mailer\Transport\MailwayHttpTransport;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Group;

class AddressGroupTest extends TestCase
{
    // The message keeps the groups as written. The envelope has every member, and none for an empty group.
    public function testAddressGroupsAreSentAsWritten(): void
    {
        if (!class_exists(Group::class)) {
            $this->markTestSkipped('Address groups arrived in Symfony 8.2.');
        }

        $email = (new Email())->from('newsletter@example.com')->bcc('alice@example.com')->subject('Weekly digest')->text('...');
        $email->getHeaders()->addMailboxListHeader('To', [new Group('undisclosed-recipients')]);
        $email->getHeaders()->addMailboxListHeader('Cc', [
            new Group('Board', ['chair@example.com', new Address('cfo@example.com', 'Jane Roe')]),
            'observer@example.com',
        ]);

        $body = '';
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$body): JsonMockResponse {
            while ('' !== $chunk = $options['body']()) {
                $body .= $chunk;
            }

            return new JsonMockResponse(['id' => 'm.01kx0q6v8b5q2c7m3n4p5r6s7t', 'status' => 'queued'], ['http_code' => 202]);
        });

        (new MailwayHttpTransport('mw_live_KEY', $client))->send($email);

        $this->assertStringContainsString("To: undisclosed-recipients:;\r\n", $body);
        $this->assertStringContainsString("Cc: Board: chair@example.com, Jane Roe <cfo@example.com>;,\r\n observer@example.com\r\n", $body);
        $this->assertStringContainsString('"recipients":["chair@example.com","cfo@example.com","observer@example.com","alice@example.com"]', $body);
    }
}
