<?php

namespace Mailway\Mailer\Transport;

use Symfony\Component\Mailer\Exception\InvalidArgumentException;
use Symfony\Component\Mime\Header\HeaderInterface;
use Symfony\Component\Mime\Header\MailboxHeader;
use Symfony\Component\Mime\Header\ParameterizedHeader;
use Symfony\Component\Mime\Header\UnstructuredHeader;

/**
 * A header's value as plain UTF-8 text, for a JSON field.
 *
 * getBodyAsString() would encode non-ASCII text as RFC 2047 encoded-words and
 * fold long values with CRLF, which the API refuses or stores encoded. A
 * header with parameters ("value; name=value") is refused: getValue() would
 * drop the parameters, and a JSON field takes a plain value.
 *
 * @internal
 */
final class HeaderText
{
    public static function of(HeaderInterface $header, string $fallback): string
    {
        return match (true) {
            $header instanceof ParameterizedHeader => throw new InvalidArgumentException(\sprintf('The Mailway API takes header values without parameters, and the "%s" header has some. %s', $header->getName(), $fallback)),
            $header instanceof UnstructuredHeader => $header->getValue(),
            $header instanceof MailboxHeader => $header->getAddress()->toString(),
            default => $header->getBodyAsString(),
        };
    }
}
