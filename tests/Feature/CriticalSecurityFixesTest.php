<?php

namespace Tests\Feature;

use App\Models\ReverseShareInvite;
use App\Models\Setting;
use App\Models\User;
use App\Support\ApiTokens;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class CriticalSecurityFixesTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'secure-password-1';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->seed();
        Queue::fake();
        Setting::where('key', 'allow_reverse_shares')->update(['value' => 'true']);
    }

    private function makeUser(string $email, array $flags = []): User
    {
        return User::createAccount([
            'name' => 'User',
            'email' => $email,
            'password' => self::PASSWORD,
        ], $flags + ['active' => true, 'admin' => false]);
    }

    private function fresh(): static
    {
        $this->app['auth']->forgetGuards();
        $this->app['tymon.jwt']->unsetToken();
        $this->app['tymon.jwt.auth']->unsetToken();

        return $this;
    }

    private function webLogin(User $user): array
    {
        $response = $this->fresh()->postJson('/api/auth/login', [
            'email' => $user->email,
            'password' => self::PASSWORD,
        ])->assertOk();

        return [
            'access' => $response->json('data.access_token'),
            'refresh' => $response->getCookie('refresh_token', false)->getValue(),
        ];
    }

    private function appLogin(User $user): array
    {
        $response = $this->fresh()->postJson('/api/app/v1/auth/login', [
            'email' => $user->email,
            'password' => self::PASSWORD,
        ])->assertOk();

        return [
            'access' => $response->json('data.access_token'),
            'refresh' => $response->json('data.refresh_token'),
        ];
    }

    public function test_email_invite_to_admin_has_no_invite_code_and_cannot_take_over_account(): void
    {
        $attacker = $this->makeUser('attacker@example.com');
        $admin = $this->makeUser('admin@example.com', ['admin' => true]);

        $response = $this->actingAs($attacker, 'api')->postJson('/api/reverse-shares/invite', [
            'recipient_name' => 'Admin',
            'recipient_email' => $admin->email,
        ])->assertOk();

        $this->assertNull($response->json('data.invite.invite_code'));

        // Even if an existing invite row had both an invite_code and a real user's ID
        // (after accept-by-id), the public accept endpoint must refuse to issue a token.
        $invite = ReverseShareInvite::first();
        $invite->invite_code = 'legacy-leaked-code';
        $invite->save();

        $this->fresh()->actingAs($admin, 'api')
            ->postJson('/api/reverse-shares/accept-by-id', ['invite_id' => $invite->id])
            ->assertOk();

        $this->assertSame($admin->id, $invite->fresh()->guest_user_id);

        $this->fresh()->postJson('/api/reverse-shares/accept', [
            'invite_code' => 'legacy-leaked-code',
        ])->assertNotFound();
    }

    public function test_link_only_guest_invite_still_works(): void
    {
        $sender = $this->makeUser('sender@example.com');

        $code = $this->actingAs($sender, 'api')->postJson('/api/reverse-shares/invite', [
            'label' => 'Guest Drop',
        ])->assertOk()->json('data.invite.invite_code');

        $this->assertNotEmpty($code);

        $response = $this->fresh()->postJson('/api/reverse-shares/accept', [
            'invite_code' => $code,
        ])->assertOk()
            ->assertJsonPath('data.invite_label', 'Guest Drop');
        $this->assertTrue((bool) $response->json('data.guest'));
    }

    public function test_admin_deactivated_user_cannot_self_reactivate_via_verification_endpoints(): void
    {
        $user = $this->makeUser('deactivated@example.com', ['active' => false]);
        $user->forceFill([
            'email_verified_at' => now(),
            'email_verification_code' => '123456',
            'email_verification_code_expires_at' => now()->addMinutes(15),
        ])->save();

        // Web resend must not issue a code for an already-verified deactivated account.
        $this->postJson('/api/auth/resend-verification', ['email' => $user->email])->assertOk();
        $this->assertSame('123456', $user->fresh()->email_verification_code);

        // App resend must not issue a code either.
        $this->postJson('/api/app/v1/auth/resend-verification', ['email' => $user->email])->assertOk();
        $this->assertSame('123456', $user->fresh()->email_verification_code);

        // Even with a matching code, verify-email must refuse to reactivate the account.
        $this->postJson('/api/auth/verify-email', [
            'email' => $user->email,
            'code' => '123456',
        ])->assertStatus(400);
        $this->assertFalse((bool) $user->fresh()->active);

        $this->postJson('/api/app/v1/auth/verify-email', [
            'email' => $user->email,
            'code' => '123456',
        ])->assertStatus(400);
        $this->assertFalse((bool) $user->fresh()->active);
    }

    public function test_refresh_tokens_are_rejected_as_access_tokens(): void
    {
        $user = $this->makeUser('refresh@example.com');
        $web = $this->webLogin($user);
        $app = $this->appLogin($user);

        $this->fresh()->getJson('/api/users/me', [
            'Authorization' => 'Bearer ' . $web['refresh'],
        ])->assertUnauthorized();

        $this->fresh()->getJson('/api/users/me', [
            'Authorization' => 'Bearer ' . $app['refresh'],
        ])->assertUnauthorized();

        $this->fresh()->getJson('/api/users/me', [
            'Authorization' => 'Bearer ' . $app['access'],
        ])->assertOk();
    }

    public function test_deactivated_user_access_token_is_immediately_rejected(): void
    {
        $user = $this->makeUser('active@example.com');
        $session = $this->appLogin($user);

        $this->fresh()->getJson('/api/users/me', [
            'Authorization' => 'Bearer ' . $session['access'],
        ])->assertOk();

        $user->active = false;
        $user->save();

        $this->fresh()->getJson('/api/users/me', [
            'Authorization' => 'Bearer ' . $session['access'],
        ])->assertUnauthorized();
    }

    public function test_admin_password_update_revokes_existing_sessions_and_api_tokens(): void
    {
        $admin = $this->makeUser('admin-pw@example.com', ['admin' => true]);
        $user = $this->makeUser('target@example.com');

        $adminSession = $this->webLogin($admin);
        $userSession = $this->appLogin($user);

        $user->createToken('CLI', [ApiTokens::SHARES_READ]);
        $this->assertSame(1, $user->tokens()->count());

        $this->fresh()->putJson("/api/users/{$user->id}", [
            'password' => 'new-admin-password-2',
            'password_confirmation' => 'new-admin-password-2',
        ], [
            'Authorization' => 'Bearer ' . $adminSession['access'],
        ])->assertOk();

        $this->assertSame(0, $user->fresh()->tokens()->count());

        $this->fresh()->getJson('/api/users/me', [
            'Authorization' => 'Bearer ' . $userSession['access'],
        ])->assertUnauthorized();

        $this->fresh()->postJson('/api/app/v1/auth/refresh', [
            'refresh_token' => $userSession['refresh'],
        ])->assertUnauthorized();
    }

    public function test_epub_thumbnail_rejects_non_raster_cover_extension(): void
    {
        $dir = sys_get_temp_dir() . '/erugo-epub-sec-' . uniqid();
        mkdir($dir, 0700, true);
        $epub = $dir . '/malicious.epub';
        $thumb = $dir . '/thumb.webp';

        try {
            $zip = new \ZipArchive();
            $this->assertTrue($zip->open($epub, \ZipArchive::CREATE));
            $zip->addFromString('content.opf', '<?xml version="1.0"?><package><metadata><meta name="cover" content="c"/></metadata><manifest><item id="c" href="evil.svg"/></manifest></package>');
            $zip->addFromString('evil.svg', '<svg xmlns="http://www.w3.org/2000/svg" width="100" height="100"></svg>');
            $zip->close();

            $made = app(\App\Services\ThumbnailService::class)
                ->generateThumbnailFromPath($epub, $thumb, 'application/epub+zip', 'malicious.epub');

            $this->assertFalse($made);
            $this->assertFileDoesNotExist($thumb);
        } finally {
            array_map('unlink', glob($dir . '/*') ?: []);
            @rmdir($dir);
        }
    }

    public function test_thumbnail_service_rejects_text_payload_disguised_as_media(): void
    {
        $dir = sys_get_temp_dir() . '/erugo-mime-sec-' . uniqid();
        mkdir($dir, 0700, true);
        $playlist = $dir . '/fake.mp4';
        $svgAsPsd = $dir . '/fake.psd';
        $thumb = $dir . '/thumb.webp';

        try {
            file_put_contents($playlist, "#EXTM3U\nhttp://127.0.0.1:8080/internal\n");
            file_put_contents($svgAsPsd, '<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"></svg>');

            $service = app(\App\Services\ThumbnailService::class);
            $this->assertFalse($service->generateThumbnailFromPath($playlist, $thumb, 'video/mp4', 'fake.mp4'));
            $this->assertFalse($service->generateThumbnailFromPath($svgAsPsd, $thumb, 'image/vnd.adobe.photoshop', 'fake.psd'));
            $this->assertFileDoesNotExist($thumb);
        } finally {
            array_map('unlink', glob($dir . '/*') ?: []);
            @rmdir($dir);
        }
    }

    public function test_application_url_sanitizes_cors_origin_file(): void
    {
        $admin = $this->makeUser('admin-cors@example.com', ['admin' => true]);
        $corsFile = storage_path('cors.origin');
        $hadFile = file_exists($corsFile);
        $previous = $hadFile ? file_get_contents($corsFile) : null;

        try {
            $this->fresh()->actingAs($admin, 'api')->putJson('/api/settings', [
                'settings' => [
                    ['key' => 'application_url', 'value' => "https://example.com\nLD_PRELOAD=/tmp/evil.so"],
                ],
            ])->assertOk();

            $this->assertSame('', file_get_contents($corsFile));

            $this->fresh()->actingAs($admin, 'api')->putJson('/api/settings', [
                'settings' => [
                    ['key' => 'application_url', 'value' => 'https://example.com'],
                ],
            ])->assertOk();

            $this->assertSame('https://example.com', file_get_contents($corsFile));
        } finally {
            if ($hadFile) {
                file_put_contents($corsFile, $previous);
            } elseif (file_exists($corsFile)) {
                unlink($corsFile);
            }
        }
    }

    public function test_email_templates_update_rejects_layout_id(): void
    {
        $admin = $this->makeUser('admin-tpl@example.com', ['admin' => true]);
        $layoutPath = storage_path('templates/emails/layout.twig');

        $this->fresh()->actingAs($admin, 'api')->putJson('/api/email-templates', [
            [
                'id' => 'layout',
                'content' => 'anything',
                'subject' => 'Test',
                'variables' => [
                    'header' => 'h',
                    'content' => 'c',
                ],
            ],
        ])->assertStatus(400);

        $this->assertFileDoesNotExist($layoutPath);
    }

    public function test_tusd_pre_create_caps_cumulative_partial_upload_bytes(): void
    {
        config(['services.tusd.hook_secret' => 'test-hook-key']);
        Setting::where('key', 'max_share_size')->update(['value' => '1']);
        Setting::where('key', 'max_share_size_unit')->update(['value' => 'GB']);
        app(\App\Services\SettingsService::class)->clearCache();

        $user = $this->makeUser('partial-quota@example.com');
        \App\Models\UploadSession::create([
            'upload_id' => 'd1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4',
            'user_id' => $user->id,
            'filename' => 'part1.bin',
            'filesize' => 950 * 1024 * 1024,
            'filetype' => 'application/octet-stream',
            'total_chunks' => 1,
            'chunks_received' => 0,
            'status' => 'partial',
        ]);

        $token = \PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth::fromUser($user);
        $response = $this->postJson('/api/tusd-hooks', [
            'Type' => 'pre-create',
            'Event' => [
                'Upload' => [
                    'Size' => 100 * 1024 * 1024,
                    'SizeIsDeferred' => false,
                    'IsPartial' => true,
                    'MetaData' => [
                        'filename' => 'part2.bin',
                        'filetype' => 'application/octet-stream',
                        'filesize' => (string) (200 * 1024 * 1024),
                    ],
                ],
                'HTTPRequest' => [
                    'Header' => ['Authorization' => ['Bearer ' . $token]],
                ],
            ],
        ], ['Hook-Secret' => 'test-hook-key']);

        $response->assertOk();
        $response->assertJsonPath('RejectUpload', true);
        $response->assertJsonPath('HTTPResponse.StatusCode', 413);
    }

    public function test_download_resume_rejects_suffix_range_bypass(): void
    {
        $request = \Illuminate\Http\Request::create('/shares/test/download', 'GET', [], [], [], [
            'HTTP_RANGE' => 'bytes=-1000',
            'HTTP_IF_RANGE' => '"fake-etag"',
        ]);

        $this->assertNull(\App\Support\DownloadResume::rangeStart($request));
    }

    public function test_set_download_limit_validates_amount(): void
    {
        $owner = $this->makeUser('limit-owner@example.com');
        $share = \App\Models\Share::create([
            'user_id' => $owner->id,
            'name' => 'Limited',
            'path' => 'test/' . uniqid(),
            'long_id' => 'limit-' . uniqid(),
            'size' => 10,
            'file_count' => 1,
            'status' => 'ready',
            'expires_at' => now()->addDays(7),
        ]);

        foreach ([0, -2, 'abc'] as $badAmount) {
            $this->fresh()->actingAs($owner, 'api')
                ->postJson("/api/shares/{$share->id}/set-download-limit", ['amount' => $badAmount])
                ->assertStatus(422);
        }

        $this->fresh()->actingAs($owner, 'api')
            ->postJson("/api/shares/{$share->id}/set-download-limit", ['amount' => 5])
            ->assertOk();
        $this->assertSame(5, $share->fresh()->download_limit);

        $this->fresh()->actingAs($owner, 'api')
            ->postJson("/api/shares/{$share->id}/set-download-limit", ['amount' => -1])
            ->assertOk();
        $this->assertNull($share->fresh()->download_limit);
    }

    public function test_liveshare_email_invite_rejects_unconfirmed_email(): void
    {
        config(['erugo.liveshares' => true]);

        $owner = $this->makeUser('ls-owner@example.com');
        $recipient = $this->makeUser('ls-recipient@example.com');
        $recipient->forceFill(['email_unconfirmed' => true])->save();

        $liveshare = \App\Models\Liveshare::create([
            'user_id' => $owner->id,
            'name' => 'Team Space',
            'long_id' => 'ls-' . uniqid(),
            'path' => $owner->id . '/liveshares/ls-' . uniqid(),
        ]);

        $invite = \App\Models\LiveshareInvite::create([
            'liveshare_id' => $liveshare->id,
            'created_by' => $owner->id,
            'type' => 'email',
            'email' => $recipient->email,
            'token' => str_repeat('a', 64),
            'role' => 'viewer',
            'max_uses' => 1,
        ]);

        $this->fresh()->actingAs($recipient, 'api')
            ->postJson("/api/liveshares/invite/{$invite->token}/accept")
            ->assertForbidden();

        $this->assertDatabaseMissing('liveshare_members', [
            'liveshare_id' => $liveshare->id,
            'user_id' => $recipient->id,
        ]);
    }
}
