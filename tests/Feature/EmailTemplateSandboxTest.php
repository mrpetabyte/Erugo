<?php

namespace Tests\Feature;

use App\Mail\accountCreatedMail;
use App\Mail\emailVerificationMail;
use App\Mail\liveshareInviteMail;
use App\Mail\passwordResetMail;
use App\Mail\reverseShareInviteMail;
use App\Mail\shareCreatedMail;
use App\Mail\shareDeletedWarningMail;
use App\Mail\shareDeletionWarningMail;
use App\Mail\shareDownloadedMail;
use App\Mail\shareExpiredWarningMail;
use App\Mail\shareExpiryWarningMail;
use App\Models\Liveshare;
use App\Models\LiveshareInvite;
use App\Models\ReverseShareInvite;
use App\Models\Share;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Tests\TestCase;

/**
 * Admin-edited email templates are saved as Twig files and rendered on the
 * server, so they run in a sandbox: values can be printed, but config,
 * PHP functions and methods are out of reach.
 */
class EmailTemplateSandboxTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private bool $hadTemplatesDir;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->seed();

        $this->hadTemplatesDir = is_dir(storage_path('templates'));

        // Each test rewrites the same template within a second, which Twig's
        // compile cache wouldn't notice.
        app('twig')->setCache(false);

        $this->admin = User::createAccount([
            'name' => 'Admin',
            'email' => 'admin@example.com',
            'password' => 'password',
        ], ['active' => true, 'admin' => true]);
    }

    protected function tearDown(): void
    {
        File::delete(File::glob(storage_path('templates/emails/*.twig')));
        if (!$this->hadTemplatesDir) {
            File::deleteDirectory(storage_path('templates'));
        }
        parent::tearDown();
    }

    /**
     * Each test saves a different template: Twig names the compiled class
     * after the template, so within one PHP process a rewritten template
     * would keep rendering the old version.
     */
    private function saveTemplate(string $content, string $id = 'passwordResetMail'): void
    {
        $this->putJson('/api/email-templates', [[
            'id' => $id,
            'subject' => 'Reset your password',
            'content' => $content,
            'variables' => [
                'header' => 'Reset',
                'content' => $content,
                'action_url' => '{{ settings.application_url }}/reset',
                'action_text' => 'Reset password',
            ],
        ]], ['Authorization' => 'Bearer ' . JWTAuth::fromUser($this->admin)])->assertOk();
    }

    private function render(string $id = 'passwordResetMail'): string
    {
        return view("emails.{$id}", [
            'user' => $this->admin,
            'token' => 'reset-token',
            'settings' => ['application_url' => 'https://erugo.example', 'application_name' => 'Erugo'],
        ])->render();
    }

    public function test_normal_template_values_still_render(): void
    {
        $this->saveTemplate('<p>Hello {{ user.name|upper }}, your code is {{ token }}.</p>');

        $html = $this->render();

        $this->assertStringContainsString('Hello ADMIN, your code is reset-token.', $html);
        // settings come from the database here, so only check the path.
        $this->assertStringContainsString('/reset', $html);
    }

    public function test_config_cannot_be_read(): void
    {
        $this->saveTemplate('{{ config("app.key") }}', 'accountCreatedMail');

        $this->expectException(\Throwable::class);
        $html = $this->render('accountCreatedMail');

        $this->assertStringNotContainsString((string) config('app.key'), $html);
    }

    public function test_php_functions_cannot_be_called_through_filters(): void
    {
        $this->saveTemplate("{{ ['id']|map('system')|join }}", 'emailVerificationMail');

        $this->expectException(\Throwable::class);
        $this->render('emailVerificationMail');
    }

    public function test_methods_cannot_be_called_on_models(): void
    {
        $this->saveTemplate('{{ user.delete() }}', 'shareDownloadedMail');

        try {
            $this->render('shareDownloadedMail');
            $this->fail('The template ran a method');
        } catch (\Throwable $e) {
            $this->assertNotNull($this->admin->fresh(), 'The admin account was deleted by the template');
        }
    }

    public function test_built_in_templates_are_not_sandboxed(): void
    {
        // No custom template saved: the built-in one renders as before.
        $html = $this->render();

        $this->assertStringContainsString('reset-token', $html);
    }

    public function test_share_created_template_renders_user_is_guest_under_sandbox(): void
    {
        File::ensureDirectoryExists(storage_path('templates/emails'));
        File::copy(
            resource_path('views/emails/shareCreatedMail.twig'),
            storage_path('templates/emails/shareCreatedMail.twig')
        );

        $share = Share::create([
            'user_id' => $this->admin->id,
            'name' => 'Quarterly Report',
            'path' => 'shares/quarterly-report',
            'long_id' => 'quarterly-report',
            'size' => 123,
            'file_count' => 2,
            'expires_at' => now()->addDays(7),
        ]);

        $regularHtml = (new shareCreatedMail($this->admin->fresh(), $share, ['name' => 'Alice Example', 'email' => 'alice@example.com']))->render();
        $this->assertStringContainsString('You have files to download', $regularHtml);
        $this->assertStringContainsString('Admin shared 0 files with you.', $regularHtml);

        $guest = User::createAccount([
            'name' => 'Guest Uploader',
            'email' => 'guest@example.com',
            'password' => 'password',
        ], ['active' => true, 'is_guest' => true]);

        $guestHtml = (new shareCreatedMail($guest->fresh(), $share, ['name' => 'Bob Example', 'email' => 'bob@example.com']))->render();
        $this->assertStringContainsString('Quarterly Report', $guestHtml);
        $this->assertStringContainsString('Someone uploaded 0 files using your reverse share invite.', $guestHtml);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_all_builtin_templates_render_under_sandbox_including_null_attributes(): void
    {
        File::ensureDirectoryExists(storage_path('templates/emails'));
        foreach (File::glob(resource_path('views/emails/*.twig')) as $src) {
            $base = basename($src);
            if ($base === 'layout.twig') {
                continue;
            }
            File::copy($src, storage_path("templates/emails/{$base}"));
        }

        // Keep $share unrefreshed so nullable/defaulted attributes like download_count are unset.
        $share = Share::create([
            'user_id' => $this->admin->id,
            'name' => 'Sandbox Audit Share',
            'path' => 'shares/sandbox-audit',
            'long_id' => 'sandbox-audit',
            'size' => 100,
            'file_count' => 1,
            'expires_at' => now()->addDays(7),
        ]);
        $share->setRelation('user', $this->admin);

        $reverseInvite = new ReverseShareInvite([
            'message' => null,
            'recipient_name' => 'Guest User',
            'recipient_email' => 'guest@example.com',
            'expires_at' => now()->addDays(7),
        ]);
        $reverseInvite->setRelation('user', $this->admin);

        $liveshare = new Liveshare(['name' => 'Test Liveshare']);
        $liveshareInvite = new LiveshareInvite([
            'email' => 'guest@example.com',
            'role' => 'editor',
            'expires_at' => now()->addDays(7),
        ]);
        $liveshareInvite->setRelation('liveshare', $liveshare);

        $mailables = [
            'accountCreatedMail' => new accountCreatedMail('tok', $this->admin),
            'emailVerificationMail' => new emailVerificationMail('123456', $this->admin),
            'liveshareInviteMail' => new liveshareInviteMail($liveshareInvite, $this->admin, 'https://example.com/invite/123'),
            'passwordResetMail' => new passwordResetMail('tok', $this->admin),
            'reverseShareInviteMail' => new reverseShareInviteMail($this->admin, $reverseInvite, 'CODE123'),
            'shareCreatedMail' => new shareCreatedMail($this->admin, $share, ['name' => 'Dest', 'email' => 'd@e.com']),
            'shareDeletedWarningMail' => new shareDeletedWarningMail($share),
            'shareDeletionWarningMail' => new shareDeletionWarningMail($share),
            'shareDownloadedMail' => new shareDownloadedMail($share),
            'shareExpiredWarningMail' => new shareExpiredWarningMail($share),
            'shareExpiryWarningMail' => new shareExpiryWarningMail($share),
        ];

        foreach ($mailables as $name => $mailable) {
            $html = $mailable->render();
            $this->assertNotEmpty($html, "Template {$name} rendered empty HTML");
        }

        // Real methods on Eloquent models must remain blocked even when a property shares the name.
        foreach (['{{ user.delete() }}', '{{ share.delete() }}', '{{ share.user() }}'] as $idx => $expr) {
            $id = "methodBlockTest{$idx}";
            $template = "{% extends 'emails/layout' %}{% block content %}{$expr}{% endblock %}";
            File::put(storage_path("templates/emails/{$id}.twig"), $template);

            try {
                view("emails.{$id}", [
                    'user' => $this->admin,
                    'share' => $share,
                    'settings' => ['application_url' => 'https://erugo.example', 'application_name' => 'Erugo'],
                ])->render();
                $this->fail("Expected sandbox to block {$expr}");
            } catch (\Throwable $e) {
                $this->assertNotNull($this->admin->fresh(), "Model was deleted by {$expr}");
                $this->assertNotNull($share->fresh(), "Share was deleted by {$expr}");
            }
        }
    }
}
