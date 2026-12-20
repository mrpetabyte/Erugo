<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Services\EmailConfigService;
use App\Services\SettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;
use Tests\TestCase;

class EmailConfigServiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    private function setMailSettings(array $overrides): void
    {
        $defaults = [
            'smtp_host' => 'smtp.example.com',
            'smtp_port' => '587',
            'smtp_encryption' => 'tls',
            'smtp_username' => 'user@example.com',
            'smtp_password' => 'secret',
            'smtp_sender_address' => 'noreply@example.com',
            'smtp_sender_name' => 'Erugo',
        ];

        foreach (array_merge($defaults, $overrides) as $key => $value) {
            Setting::where('key', $key)->update(['value' => $value]);
        }

        app(SettingsService::class)->clearCache();
    }

    private function buildTransport(array $overrides): EsmtpTransport
    {
        $this->setMailSettings($overrides);
        $transport = (new EmailConfigService())->configureMailer()->getSymfonyTransport();

        $this->assertInstanceOf(EsmtpTransport::class, $transport);

        return $transport;
    }

    public function test_ssl_enables_implicit_tls_on_standard_and_custom_ports(): void
    {
        foreach (['465', '2465'] as $port) {
            $transport = $this->buildTransport([
                'smtp_encryption' => 'ssl',
                'smtp_port' => $port,
            ]);

            /** @var SocketStream $stream */
            $stream = $transport->getStream();
            $this->assertTrue($stream->isTLS(), "Expected implicit TLS for ssl on port {$port}");
            $this->assertSame((int) $port, $stream->getPort());
        }
    }

    public function test_tls_uses_starttls_scheme_without_implicit_tls(): void
    {
        $transport = $this->buildTransport([
            'smtp_encryption' => 'tls',
            'smtp_port' => '587',
        ]);

        /** @var SocketStream $stream */
        $stream = $transport->getStream();
        $this->assertFalse($stream->isTLS());
        $this->assertSame(587, $stream->getPort());
        $this->assertTrue($transport->isAutoTls());
    }

    public function test_none_and_empty_encryption_disable_tls_and_auto_tls(): void
    {
        foreach (['none', ''] as $encryption) {
            $transport = $this->buildTransport([
                'smtp_encryption' => $encryption,
                'smtp_port' => '25',
            ]);

            /** @var SocketStream $stream */
            $stream = $transport->getStream();
            $this->assertFalse($stream->isTLS());
            $this->assertFalse($transport->isAutoTls());
            $this->assertSame(25, $stream->getPort());
        }
    }

    public function test_empty_port_and_null_host_do_not_throw_type_error(): void
    {
        $emptyPortTransport = $this->buildTransport([
            'smtp_port' => '',
            'smtp_encryption' => 'tls',
        ]);
        $this->assertSame(465, $emptyPortTransport->getStream()->getPort());

        $nullHostTransport = $this->buildTransport([
            'smtp_host' => null,
            'smtp_port' => '587',
            'smtp_encryption' => 'tls',
        ]);
        $this->assertSame('', $nullHostTransport->getStream()->getHost());
    }
}
