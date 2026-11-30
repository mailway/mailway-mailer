<?php

namespace Mailway\Mailer;

use Mailway\Mailer\RemoteEvent\MailwayPayloadConverter;
use Mailway\Mailer\Transport\MailwayTransportFactory;
use Mailway\Mailer\Webhook\MailwayRequestParser;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;
use Symfony\Component\Webhook\Client\AbstractRequestParser;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/**
 * Registers Mailway in a Symfony application, as FrameworkBundle registers
 * its own mailer bridges: the transport factory, so a "mailway://",
 * "mailway+api://", "mailway+https://" or "mailway+smtp://" MAILER_DSN works,
 * and, with symfony/webhook installed, the webhook parser as
 * "mailer.webhook.request_parser.mailway". Symfony Flex enables the bundle
 * when the package is installed.
 */
final class MailwayMailerBundle extends AbstractBundle
{
    /**
     * @param array<array-key, mixed> $config
     */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $services = $container->services();

        $services->set('mailer.transport_factory.mailway', MailwayTransportFactory::class)
            ->args([
                service('event_dispatcher')->nullOnInvalid(),
                service('http_client')->nullOnInvalid(),
                service('logger')->nullOnInvalid(),
            ])
            ->tag('mailer.transport_factory')
            // The channel Symfony's own transport factories log to.
            ->tag('monolog.logger', ['channel' => 'mailer']);

        if (!class_exists(AbstractRequestParser::class)) {
            return;
        }

        $services->set('mailer.payload_converter.mailway', MailwayPayloadConverter::class);
        $services->set('mailer.webhook.request_parser.mailway', MailwayRequestParser::class)
            ->args([
                service('mailer.payload_converter.mailway'),
                service('clock')->nullOnInvalid(),
            ]);
        $services->alias(MailwayRequestParser::class, 'mailer.webhook.request_parser.mailway');
    }
}
