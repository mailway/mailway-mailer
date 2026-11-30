<?php

namespace Mailway\Mailer\Transport;

use Symfony\Component\Mailer\Exception\HttpTransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Contracts\HttpClient\Exception\DecodingExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * What both HTTP transports share: the host (a mw_test_ key picks the
 * sandbox), the request headers, and reading Mailway's answer.
 *
 * @internal
 */
trait MailwayHttpTrait
{
    private function getEndpoint(): string
    {
        $host = $this->host ?: (str_starts_with($this->apiKey, 'mw_test_') ? 'api.mailway.dev' : 'api.mailway.net');

        return $host.($this->port ? ':'.$this->port : '');
    }

    /**
     * @return array<string, string>
     */
    private function requestHeaders(?string $idempotencyKey): array
    {
        $headers = [
            'Authorization' => 'Bearer '.$this->apiKey,
            'Accept' => 'application/json',
        ];
        if (null !== $idempotencyKey) {
            $headers['Idempotency-Key'] = $idempotencyKey;
        }

        return $headers;
    }

    private function httpClient(): HttpClientInterface
    {
        return $this->client ?? throw new \LogicException('The HTTP client is not set.');
    }

    /**
     * Mailway answers 202 with the mail ID, which becomes the sent message's
     * id; anything else is an error in the API's envelope.
     */
    private function handleResponse(ResponseInterface $response, SentMessage $sentMessage): void
    {
        try {
            $statusCode = $response->getStatusCode();
            $result = $response->toArray(false);
        } catch (DecodingExceptionInterface) {
            throw new HttpTransportException('Unable to send an email: '.$response->getContent(false).\sprintf(' (code %d).', $response->getStatusCode()), $response);
        } catch (TransportExceptionInterface $e) {
            throw new HttpTransportException('Could not reach the remote Mailway server.', $response, 0, $e);
        }

        if (202 !== $statusCode) {
            throw new HttpTransportException('Unable to send an email: '.$this->describeError($result).\sprintf(' (code %d).', $statusCode), $response);
        }

        if (!\is_string($result['id'] ?? null)) {
            throw new HttpTransportException('Unable to send an email: the Mailway API answered 202 but returned no mail ID. Mailway may have received the mail, so check Mails in the console before sending it again.', $response);
        }

        $sentMessage->setMessageId($result['id']);

        // `rejected`: Mailway stored the mail, and one of the project's rules
        // refused it, so it won't be sent. Not a transport failure (a retry
        // with the same Idempotency-Key replays this answer), so the send
        // succeeds; the application's log says it, and the debug log has
        // every status.
        $status = \is_string($result['status'] ?? null) ? $result['status'] : null;
        if (null !== $status) {
            $sentMessage->appendDebug(\sprintf('Mailway answered status "%s".', $status));
        }
        if ('rejected' === $status) {
            $this->getLogger()->warning('Mailway stored the mail but won\'t send it: one of the project\'s rules rejected it. The mail in the console, or its mail.failed webhook event, names the rule.', ['mail_id' => $result['id']]);
        }
    }

    /**
     * @param array<mixed> $result
     */
    private function describeError(array $result): string
    {
        $error = $result['error'] ?? null;
        if (!\is_array($error) || !\is_string($error['message'] ?? null)) {
            return json_encode($result) ?: 'unknown error';
        }

        $description = $error['message'];
        if (\is_string($error['code'] ?? null)) {
            $description .= ' ['.$error['code'].']';
        }

        $fields = [];
        foreach (\is_array($error['details'] ?? null) ? $error['details'] : [] as $detail) {
            if (\is_array($detail) && \is_string($detail['field'] ?? null) && \is_string($detail['code'] ?? null)) {
                $fields[] = $detail['field'].': '.$detail['code'];
            }
        }
        if ($fields) {
            $description .= ' ('.implode(', ', $fields).')';
        }

        return $description;
    }
}
