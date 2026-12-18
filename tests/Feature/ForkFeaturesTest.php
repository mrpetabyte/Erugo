<?php

namespace Tests\Feature;

use App\Jobs\maintainDb;
use App\Models\File;
use App\Models\ReverseShareInvite;
use App\Models\Setting;
use App\Models\Share;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use Tests\TestCase;

class ForkFeaturesTest extends TestCase
{
    use RefreshDatabase;

    private array $createdDirs = [];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->seed();
        Queue::fake();
        Setting::where('key', 'allow_reverse_shares')->update(['value' => 'true']);
    }

    protected function tearDown(): void
    {
        foreach ($this->createdDirs as $dir) {
            if (is_dir($dir)) {
                array_map('unlink', glob($dir . '/*') ?: []);
                @rmdir($dir);
            }
        }
        parent::tearDown();
    }

    public function test_directdl_query_parameter_triggers_direct_download(): void
    {
        $owner = User::createAccount([
            'name' => 'Owner',
            'email' => 'owner@example.com',
            'password' => 'password',
        ], ['active' => true]);

        $sharePath = $owner->id . '/directdl-' . Str::random(8);
        $dir = storage_path('app/shares/' . $sharePath);
        mkdir($dir, 0750, true);
        $this->createdDirs[] = $dir;
        file_put_contents($dir . '/hello.txt', 'hello direct download');

        $share = Share::create([
            'user_id' => $owner->id,
            'name' => 'Direct Download',
            'path' => $sharePath,
            'long_id' => 'directdl-' . Str::random(8),
            'size' => 21,
            'file_count' => 1,
            'status' => 'ready',
            'expires_at' => Carbon::now()->addDays(7),
        ]);
        File::create([
            'share_id' => $share->id,
            'name' => 'hello.txt',
            'original_name' => 'hello.txt',
            'type' => 'text/plain',
            'size' => 21,
        ]);

        $response = $this->get('/shares/' . $share->long_id . '?directdl=1');
        $response->assertOk();
        $response->assertHeader('Content-Disposition');
        $this->assertStringContainsString('hello.txt', $response->headers->get('Content-Disposition'));
    }

    public function test_email_invite_rejects_unregistered_address(): void
    {
        $sender = User::createAccount([
            'name' => 'Sender',
            'email' => 'sender@example.com',
            'password' => 'password',
        ], ['active' => true]);

        $this->actingAs($sender, 'api')->postJson('/api/reverse-shares/invite', [
            'recipient_name' => 'Stranger',
            'recipient_email' => 'stranger@example.com',
        ])->assertStatus(422)
            ->assertJsonPath('message', 'No account found for this email');
    }

    public function test_guest_accept_sets_48h_refresh_cookie(): void
    {
        $sender = User::createAccount([
            'name' => 'Sender',
            'email' => 'sender@example.com',
            'password' => 'password',
        ], ['active' => true]);

        $code = $this->actingAs($sender, 'api')->postJson('/api/reverse-shares/invite', [
            'label' => 'Uploads',
        ])->assertOk()->json('data.invite.invite_code');

        $this->app['auth']->forgetGuards();

        $response = $this->postJson('/api/reverse-shares/accept', ['invite_code' => $code])
            ->assertOk()
            ->assertJsonPath('data.invite_label', 'Uploads');
        $this->assertTrue((bool) $response->json('data.guest'));

        $cookie = $response->getCookie('refresh_token', false);
        $this->assertNotNull($cookie);
        $payload = JWTAuth::setToken($cookie->getValue())->getPayload();
        $this->assertEqualsWithDelta(now()->addHours(48)->timestamp, $payload->get('exp'), 120);
    }

    public function test_maintain_db_keeps_guest_with_live_share_and_cleans_expired_unused(): void
    {
        $sender = User::createAccount([
            'name' => 'Sender',
            'email' => 'sender@example.com',
            'password' => 'password',
        ], ['active' => true]);

        // 1. Expired unused invite -> both invite and guest removed
        $unusedGuest = User::createAccount([
            'name' => 'Unused',
            'email' => Str::random(20),
            'password' => 'password',
        ], ['is_guest' => true, 'active' => true]);
        $unusedInvite = ReverseShareInvite::create([
            'user_id' => $sender->id,
            'guest_user_id' => $unusedGuest->id,
            'invite_code' => 'unused-' . Str::random(6),
            'label' => 'Unused',
            'expires_at' => now()->subDays(10),
        ]);

        // 2. Expired invite with a live share -> invite AND guest kept alive
        $liveGuest = User::createAccount([
            'name' => 'Live',
            'email' => Str::random(20),
            'password' => 'password',
        ], ['is_guest' => true, 'active' => true]);
        $liveGuest->forceFill(['created_at' => now()->subDays(10)])->save();
        $liveInvite = ReverseShareInvite::create([
            'user_id' => $sender->id,
            'guest_user_id' => $liveGuest->id,
            'invite_code' => 'live-' . Str::random(6),
            'label' => 'Live',
            'expires_at' => now()->subDays(10),
        ]);
        $share = Share::create([
            'user_id' => null,
            'name' => 'Live share',
            'path' => 'live-' . Str::random(6),
            'long_id' => 'live-' . Str::random(6),
            'size' => 0,
            'file_count' => 0,
            'status' => 'ready',
            'expires_at' => now()->addDays(5),
        ]);
        $share->invite_id = $liveInvite->id;
        $share->save();

        (new maintainDb())->handle();

        $this->assertDatabaseMissing('reverse_share_invites', ['id' => $unusedInvite->id]);
        $this->assertDatabaseMissing('users', ['id' => $unusedGuest->id]);
        $this->assertDatabaseHas('reverse_share_invites', ['id' => $liveInvite->id]);
        $this->assertDatabaseHas('users', ['id' => $liveGuest->id]);
    }
}
