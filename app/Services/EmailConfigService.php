<?php

namespace App\Services;

use Illuminate\Support\Facades\Mail;
use Illuminate\Mail\Mailable;

class EmailConfigService
{

  private $settingService;
  private $settings;

  public function __construct()
  {
    $this->settingService = new SettingsService();
    $this->settings = $this->settingService->getMailSettings();
  }

  public function configureMailer()
  {
    $settings = $this->settings;

    $encryption = strtolower(trim((string) ($settings['encryption'] ?? '')));
    $port = ($settings['port'] === '' || $settings['port'] === null) ? null : (int) $settings['port'];
    $host = (string) ($settings['host'] ?? '');

    // Laravel 13's MailManager::createSmtpTransport() uses DSN 'scheme' rather than 'encryption'.
    $config = [
      'transport' => 'smtp',
      'scheme' => $encryption === 'ssl' ? 'smtps' : 'smtp',
      'host' => $host,
      'port' => $port,
      'timeout' => null,
    ];

    if ($encryption === 'none' || $encryption === '') {
      $config['auto_tls'] = false;
    }

    // Only add authentication credentials if they are actually provided
    // This allows SMTP relays that don't require authentication to work
    // Note: We also check for the string "null", which older versions of the
    // settings screen saved for empty fields
    $hasUsername = !empty($settings['username']) && $settings['username'] !== 'null';
    $hasPassword = !empty($settings['password']) && $settings['password'] !== 'null';
    if ($hasUsername && $hasPassword) {
      $config['username'] = $settings['username'];
      $config['password'] = $settings['password'];
    }

    // Set EHLO domain from the sender email address to avoid 'localhost' issues
    // with some SMTP relays (e.g., Gmail SMTP relay)
    if (!empty($settings['from_address']) && strpos($settings['from_address'], '@') !== false) {
      $config['local_domain'] = explode('@', $settings['from_address'])[1];
    }

    $mailer = Mail::build($config);

    return $mailer;
  }

  public function configureMailable(Mailable $mailable)
  {
    $mailable->from($this->settings['from_address'], $this->settings['from_name']);
    return $mailable;
  }
}
