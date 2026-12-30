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

    public function test_tusd_final_upload_rejects_mixed_valid_and_invalid_partial_ids(): void
    {
        config(['services.tusd.hook_secret' => 'test-hook-key']);

        $user = $this->makeUser('concat-guard@example.com');
        $token = \PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth::fromUser($user);

        \App\Models\UploadSession::create([
            'upload_id' => 'aa11',
            'user_id' => $user->id,
            'filename' => 'part.bin',
            'filesize' => 100,
            'filetype' => 'application/octet-stream',
            'total_chunks' => 1,
            'chunks_received' => 0,
            'status' => 'partial',
        ]);

        foreach ([['aa11', '../planted'], ['aa11', 'bb22_extracted/evil'], []] as $partials) {
            $response = $this->postJson('/api/tusd-hooks', [
                'Type' => 'pre-create',
                'Event' => [
                    'Upload' => [
                        'Size' => 200,
                        'SizeIsDeferred' => false,
                        'IsPartial' => false,
                        'IsFinal' => true,
                        'PartialUploads' => $partials,
                        'MetaData' => ['filename' => 'final.bin'],
                    ],
                    'HTTPRequest' => [
                        'Header' => ['Authorization' => ['Bearer ' . $token]],
                    ],
                ],
            ], ['Hook-Secret' => 'test-hook-key']);

            $response->assertOk();
            $response->assertJsonPath('RejectUpload', true);
            $response->assertJsonPath('HTTPResponse.StatusCode', 403);
        }
    }

    public function test_bundle_upload_rejects_oversized_manifest_and_cleans_up_failed_artifacts(): void
    {
        config(['services.tusd.hook_secret' => 'test-hook-key']);
        Setting::where('key', 'max_share_size')->update(['value' => '1']);
        Setting::where('key', 'max_share_size_unit')->update(['value' => 'MB']);
        app(\App\Services\SettingsService::class)->clearCache();

        $user = $this->makeUser('bundle-cleanup@example.com');
        $dir = storage_path('app/uploads');
        @mkdir($dir, 0755, true);

        // Case 1: invalid/missing manifest
        $id1 = bin2hex(random_bytes(16));
        $zipPath1 = $dir . '/' . $id1;
        $infoPath1 = $zipPath1 . '.info';
        $extractDir1 = storage_path('app/' . \App\Models\UploadSession::bundleExtractPath($id1));

        $zip1 = new \ZipArchive();
        $zip1->open($zipPath1, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip1->addFromString('only.txt', 'hello');
        $zip1->close();
        file_put_contents($infoPath1, '{}');

        $session1 = \App\Models\UploadSession::create([
            'upload_id' => $id1,
            'user_id' => $user->id,
            'filename' => 'bad.zip',
            'filesize' => filesize($zipPath1),
            'filetype' => 'application/zip',
            'total_chunks' => 1,
            'chunks_received' => 0,
            'status' => 'pending',
        ]);

        $this->postJson('/api/tusd-hooks', [
            'Type' => 'post-finish',
            'Event' => [
                'Upload' => [
                    'ID' => $id1,
                    'Size' => filesize($zipPath1),
                    'MetaData' => ['filename' => 'bad.zip', 'isBundle' => 'true'],
                ],
                'HTTPRequest' => ['Header' => []],
            ],
        ], ['Hook-Secret' => 'test-hook-key'])->assertOk();

        $this->assertSame('failed', $session1->fresh()->status);
        $this->assertFileDoesNotExist($zipPath1);
        $this->assertFileDoesNotExist($infoPath1);
        $this->assertDirectoryDoesNotExist($extractDir1);

        // Case 2: bundle exceeding upload size limit
        $id2 = bin2hex(random_bytes(16));
        $zipPath2 = $dir . '/' . $id2;
        $infoPath2 = $zipPath2 . '.info';
        $extractDir2 = storage_path('app/' . \App\Models\UploadSession::bundleExtractPath($id2));

        $zip2 = new \ZipArchive();
        $zip2->open($zipPath2, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip2->addFromString('__erugo_manifest__.json', json_encode([
            'files' => [['path' => 'big.bin', 'originalName' => 'big.bin', 'size' => 10, 'type' => 'application/octet-stream']],
        ]));
        $zip2->addFromString('big.bin', str_repeat("\0", 2 * 1024 * 1024));
        $zip2->close();
        file_put_contents($infoPath2, '{}');

        $session2 = \App\Models\UploadSession::create([
            'upload_id' => $id2,
            'user_id' => $user->id,
            'filename' => 'big.zip',
            'filesize' => filesize($zipPath2),
            'filetype' => 'application/zip',
            'total_chunks' => 1,
            'chunks_received' => 0,
            'status' => 'pending',
        ]);

        $this->postJson('/api/tusd-hooks', [
            'Type' => 'post-finish',
            'Event' => [
                'Upload' => [
                    'ID' => $id2,
                    'Size' => filesize($zipPath2),
                    'MetaData' => ['filename' => 'big.zip', 'isBundle' => 'true'],
                ],
                'HTTPRequest' => ['Header' => []],
            ],
        ], ['Hook-Secret' => 'test-hook-key'])->assertOk();

        $this->assertSame('failed', $session2->fresh()->status);
        $this->assertFileDoesNotExist($zipPath2);
        $this->assertFileDoesNotExist($infoPath2);
        $this->assertDirectoryDoesNotExist($extractDir2);
    }

    public function test_bundle_upload_skips_symlink_entries_and_deduplicates_manifest_paths(): void
    {
        config(['services.tusd.hook_secret' => 'test-hook-key']);
        Setting::where('key', 'max_share_size')->update(['value' => '10']);
        Setting::where('key', 'max_share_size_unit')->update(['value' => 'MB']);
        app(\App\Services\SettingsService::class)->clearCache();

        $user = $this->makeUser('bundle-symlink@example.com');
        $uploadId = bin2hex(random_bytes(16));
        $zipPath = storage_path('app/uploads/' . $uploadId);
        $extractDir = storage_path('app/' . \App\Models\UploadSession::bundleExtractPath($uploadId));
        @mkdir(dirname($zipPath), 0755, true);

        try {
            $zip = new \ZipArchive();
            $zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
            $zip->addFromString('__erugo_manifest__.json', json_encode([
                'files' => [
                    ['path' => 'notes.txt', 'originalName' => 'notes.txt', 'size' => 5, 'type' => 'text/plain'],
                    ['path' => 'notes.txt', 'originalName' => 'notes.txt', 'size' => 5, 'type' => 'text/plain'],
                    ['path' => 'link.txt', 'originalName' => 'link.txt', 'size' => 11, 'type' => 'text/plain'],
                ],
            ]));
            $zip->addFromString('notes.txt', 'hello');
            $zip->addFromString('link.txt', '/etc/passwd');
            $zip->setExternalAttributesName('link.txt', \ZipArchive::OPSYS_UNIX, 0120777 << 16);
            $zip->close();

            $session = \App\Models\UploadSession::create([
                'upload_id' => $uploadId,
                'user_id' => $user->id,
                'filename' => 'bundle.zip',
                'filesize' => filesize($zipPath),
                'filetype' => 'application/zip',
                'total_chunks' => 1,
                'chunks_received' => 0,
                'status' => 'pending',
            ]);

            $this->postJson('/api/tusd-hooks', [
                'Type' => 'post-finish',
                'Event' => [
                    'Upload' => [
                        'ID' => $uploadId,
                        'Size' => filesize($zipPath),
                        'MetaData' => ['filename' => 'bundle.zip', 'isBundle' => 'true'],
                    ],
                    'HTTPRequest' => ['Header' => []],
                ],
            ], ['Hook-Secret' => 'test-hook-key'])->assertOk();

            $this->assertSame('complete', $session->fresh()->status);
            $this->assertSame(1, \App\Models\File::count());
            $this->assertSame('notes.txt', \App\Models\File::sole()->original_name);
            $this->assertFileExists($extractDir . '/notes.txt');
            $this->assertFileDoesNotExist($extractDir . '/link.txt');
        } finally {
            @unlink($zipPath);
            @unlink($zipPath . '.info');
            \Illuminate\Support\Facades\File::deleteDirectory($extractDir);
        }
    }

    public function test_upload_id_validation_guards_bundle_path_and_verify_endpoints(): void
    {
        $user = $this->makeUser('verify-id@example.com');

        $threw = false;
        try {
            \App\Models\UploadSession::bundleExtractPath('../bad');
        } catch (\InvalidArgumentException $e) {
            $threw = true;
        }
        $this->assertTrue($threw, 'Expected InvalidArgumentException for non-hex upload ID');

        $this->fresh()->actingAs($user, 'api')
            ->getJson('/api/uploads/verify/bad_id')
            ->assertNotFound();

        $this->fresh()->actingAs($user, 'api')
            ->getJson('/api/app/v1/uploads/verify/bad_id')
            ->assertNotFound();
    }

    public function test_access_token_with_one_second_clock_tick_is_accepted(): void
    {
        $ttlSeconds = (int) config('jwt.ttl') * 60;
        $legacyAccess = ['iat' => 1000, 'exp' => 1000 + $ttlSeconds + 1];

        $this->assertFalse(\App\Support\AuthTokens::payloadIsRefreshToken($legacyAccess));
        $this->assertTrue(\App\Support\AuthTokens::payloadIsAccessToken($legacyAccess));

        $refresh = ['typ' => \App\Support\AuthTokens::REFRESH, 'iat' => 1000, 'exp' => 1000 + $ttlSeconds];
        $guest = ['typ' => \App\Support\AuthTokens::GUEST, 'iat' => 1000, 'exp' => 1000 + $ttlSeconds];

        $this->assertFalse(\App\Support\AuthTokens::payloadIsAccessToken($refresh));
        $this->assertFalse(\App\Support\AuthTokens::payloadIsAccessToken($guest));
    }

    public function test_private_share_access_falls_back_to_bearer_token_when_cookie_absent(): void
    {
        $owner = $this->makeUser('private-owner@example.com');
        $invite = \App\Models\ReverseShareInvite::create([
            'user_id' => $owner->id,
            'label' => 'Private Drop',
            'invite_code' => 'priv-' . uniqid(),
            'expires_at' => now()->addDays(7),
        ]);
        $share = \App\Models\Share::create([
            'user_id' => null,
            'invite_id' => $invite->id,
            'public' => false,
            'name' => 'Private Share',
            'path' => 'test/' . uniqid(),
            'long_id' => 'priv-' . uniqid(),
            'size' => 10,
            'file_count' => 1,
            'status' => 'ready',
            'expires_at' => now()->addDays(7),
        ]);

        $session = $this->webLogin($owner);

        $this->fresh()
            ->getJson("/api/shares/{$share->long_id}", [
                'Authorization' => 'Bearer ' . $session['access'],
            ])
            ->assertOk();
    }

    public function test_admin_updating_own_password_receives_fresh_refresh_cookie(): void
    {
        $admin = $this->makeUser('self-admin@example.com', ['admin' => true]);
        $session = $this->webLogin($admin);

        $response = $this->fresh()->putJson("/api/users/{$admin->id}", [
            'password' => 'new-admin-password-1',
            'password_confirmation' => 'new-admin-password-1',
        ], [
            'Authorization' => 'Bearer ' . $session['access'],
        ])->assertOk();

        $newCookie = $response->getCookie('refresh_token', false);
        $this->assertNotNull($newCookie);

        $this->fresh()
            ->withCredentials()
            ->withUnencryptedCookie('refresh_token', $newCookie->getValue())
            ->postJson('/api/auth/refresh')
            ->assertOk();
    }
}
