<?php

namespace Mailway\Mailer\Tests\Symfony;

use Mailway\Mailer\MailwayMailerBundle;
use Mailway\Mailer\Transport\MailwayApiTransport;
use Mailway\Mailer\Transport\MailwayHttpsTransport;
use Mailway\Mailer\Transport\MailwaySmtpTransport;
use Mailway\Mailer\Webhook\MailwayRequestParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Mailer\Transport;
use Symfony\Component\Mailer\Transport\TransportInterface;

/**
 * A Symfony application with FrameworkBundle and this bundle, configured only
 * through MAILER_DSN, as Flex leaves it: no services.yaml entry.
 */
class MailwayMailerBundleTest extends TestCase
{
    private const KEY = 'mw_live_0123456789abcdefghijABCDEFGHIJ0123456789';

    /**
     * @return iterable<string, array{string, class-string<TransportInterface>, non-empty-string}>
     */
    public static function getDsns(): iterable
    {
        yield 'plain mailway' => ['mailway://'.self::KEY.'@default', MailwayHttpsTransport::class, 'mailway+https://api.mailway.net'];
        yield 'https' => ['mailway+https://'.self::KEY.'@default', MailwayHttpsTransport::class, 'mailway+https://api.mailway.net'];
        yield 'api' => ['mailway+api://'.self::KEY.'@default', MailwayApiTransport::class, 'mailway+api://api.mailway.net'];
        yield 'smtp' => ['mailway+smtp://mw_user_01kx0q6v8b5q2c7m3n4p5r6s7t:mw_pass_0123456789abcdefghijABCDEFGHIJ0123456789@default', MailwaySmtpTransport::class, 'smtps://smtp.mailway.net'];
    }

    /**
     * @param class-string<TransportInterface> $class
     * @param non-empty-string                 $name
     */
    #[DataProvider('getDsns')]
    public function testMailerDsnAloneSelectsTheTransport(string $dsn, string $class, string $name): void
    {
        $container = $this->boot($dsn);

        // Symfony's DSN parser, fed by every tagged transport factory: the one
        // MAILER_DSN goes through.
        $factory = $container->get('mailer.transport_factory');
        $this->assertInstanceOf(Transport::class, $factory);

        $transport = $factory->fromString($dsn);
        $this->assertInstanceOf($class, $transport);
        $this->assertStringStartsWith($name, (string) $transport);
    }

    public function testTheWebhookParserIsRegisteredUnderSymfonysName(): void
    {
        $container = $this->boot('mailway://'.self::KEY.'@default');

        $this->assertInstanceOf(MailwayRequestParser::class, $container->get('mailer.webhook.request_parser.mailway'));
    }

    private ?string $cacheDir = null;
    private ?Kernel $kernel = null;
    /** @var callable|null */
    private $exceptionHandler;

    protected function tearDown(): void
    {
        $this->kernel?->shutdown();

        // FrameworkBundle 7.0 installs Symfony's error handler when it boots
        // and leaves it there: put PHP's exception handler back as the test
        // found it.
        for ($i = 0; $i < 10 && $this->currentExceptionHandler() !== $this->exceptionHandler; ++$i) {
            restore_exception_handler();
        }

        if (null !== $this->cacheDir) {
            (new Filesystem())->remove($this->cacheDir);
        }
    }

    private function currentExceptionHandler(): ?callable
    {
        $handler = set_exception_handler(null);
        restore_exception_handler();

        return $handler;
    }

    private function boot(string $dsn): \Symfony\Component\DependencyInjection\ContainerInterface
    {
        // A container of its own for each test: with debug off, Symfony
        // reuses a compiled container without checking whether it's stale.
        $this->cacheDir = sys_get_temp_dir().'/mailway-mailer-tests/'.Kernel::VERSION.'-'.bin2hex(random_bytes(8));
        $this->exceptionHandler = $this->currentExceptionHandler();

        $kernel = $this->kernel = new MailwayTestKernel($dsn, $this->cacheDir);
        $kernel->boot();

        $container = $kernel->getContainer()->get('test.service_container');
        $this->assertInstanceOf(\Symfony\Component\DependencyInjection\ContainerInterface::class, $container);

        return $container;
    }
}

final class MailwayTestKernel extends Kernel
{
    public function __construct(
        private readonly string $dsn,
        private readonly string $dir,
    ) {
        parent::__construct('test', false);
    }

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new MailwayMailerBundle();
    }

    public function registerContainerConfiguration(LoaderInterface $loader): void
    {
        $loader->load(function (ContainerBuilder $container): void {
            $container->loadFromExtension('framework', [
                'test' => true,
                'secret' => 'test',
                'http_method_override' => false,
                'handle_all_throwables' => true,
                'php_errors' => ['log' => true],
                'http_client' => ['enabled' => true],
                'mailer' => ['dsn' => $this->dsn],
                'webhook' => [
                    'enabled' => true,
                    'routing' => ['mailway' => ['service' => 'mailer.webhook.request_parser.mailway', 'secret' => 'whsec_5f0c2e9a7b1d43e8a6c2f19d0b7e4a31']],
                ],
            ]);
        });
    }

    public function getCacheDir(): string
    {
        return $this->dir.'/cache';
    }

    public function getLogDir(): string
    {
        return $this->dir.'/logs';
    }
}
