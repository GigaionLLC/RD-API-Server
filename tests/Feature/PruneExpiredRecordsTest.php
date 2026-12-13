<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\DeployToken;
use App\Models\OauthSession;
use App\Models\ShareRecord;
use App\Models\User;
use App\Models\VerifyCode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * `rd:prune-expired` deletes dead credentials and one-time records once the grace period after
 * expiry has passed, and leaves everything that still works alone.
 */
class PruneExpiredRecordsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        config(['rustdesk.expired_record_grace_days' => 7, 'rustdesk.audit_retention_days' => 180]);
        $this->user = User::create(['username' => 'u', 'password' => 'secret12345', 'status' => User::STATUS_NORMAL]);
    }

    private function token(array $attrs): AuthToken
    {
        return AuthToken::create($attrs + [
            'user_id' => $this->user->id, 'credential_version' => 1, 'token' => Str::random(60),
            'status' => AuthToken::STATUS_ACTIVE, 'expires_at' => now()->addDays(30),
        ]);
    }

    private function code(array $attrs): VerifyCode
    {
        return VerifyCode::create($attrs + [
            'user_id' => $this->user->id, 'credential_version' => 1, 'type' => VerifyCode::TYPE_EMAIL,
            'uuid' => 'u', 'rustdesk_id' => 'r', 'challenge_hash' => hash('sha256', Str::random()),
            'status' => VerifyCode::STATUS_ACTIVE, 'expires_at' => now()->addMinutes(5),
        ]);
    }

    private function deployToken(array $attrs): DeployToken
    {
        return DeployToken::create($attrs + [
            'user_id' => $this->user->id, 'credential_version' => 1, 'token' => Str::random(40), 'name' => 'rollout',
        ]);
    }

    private function oauthState(): OauthSession
    {
        return OauthSession::create([
            'code' => OauthSession::keyFor(Str::random(32)), 'op' => 'kc', 'rustdesk_id' => 'r', 'uuid' => 'u',
            'expires_at' => now()->addMinutes(10),
        ]);
    }

    public function test_records_are_kept_until_the_grace_period_after_expiry(): void
    {
        $expiring = $this->token(['expires_at' => now()->addDay()]);
        $live = $this->token([]);
        $code = $this->code([]);
        $share = ShareRecord::create(['user_id' => $this->user->id, 'peer_id' => 'p', 'share_token' => 's', 'expires_at' => now()->addDay()]);
        $forever = ShareRecord::create(['user_id' => $this->user->id, 'peer_id' => 'p', 'share_token' => 't', 'expires_at' => null]);
        $state = $this->oauthState();

        // Expired, but still inside the 7-day grace window: nothing goes yet.
        $this->travel(5)->days();
        Artisan::call('rd:prune-expired');
        $this->assertModelExists($expiring);
        $this->assertModelExists($code);
        $this->assertModelExists($share);
        $this->assertModelExists($state);

        $this->travel(5)->days();
        Artisan::call('rd:prune-expired');
        $this->assertModelMissing($expiring);
        $this->assertModelMissing($code);
        $this->assertModelMissing($share);
        $this->assertModelMissing($state);
        $this->assertModelExists($live);
        $this->assertModelExists($forever);
    }

    public function test_revoked_tokens_and_retired_codes_go_after_the_grace_period(): void
    {
        $revoked = $this->token(['status' => AuthToken::STATUS_REVOKED, 'expires_at' => now()->addDays(90)]);
        $retired = $this->code(['status' => VerifyCode::STATUS_INACTIVE, 'expires_at' => now()->addDays(90)]);
        $active = $this->code(['expires_at' => now()->addDays(90)]);

        $this->travel(8)->days();
        Artisan::call('rd:prune-expired');

        $this->assertModelMissing($revoked);
        $this->assertModelMissing($retired);
        $this->assertModelExists($active);
    }

    public function test_expired_unused_deploy_tokens_go_and_used_ones_wait_for_the_audit_window(): void
    {
        $unused = $this->deployToken(['expires_at' => now()->addDay()]);
        $used = $this->deployToken(['expires_at' => now()->addDay(), 'last_used_at' => now()]);
        $noExpiry = $this->deployToken(['expires_at' => null]);

        $this->travel(10)->days();
        Artisan::call('rd:prune-expired');
        $this->assertModelMissing($unused);
        $this->assertModelExists($used);
        $this->assertModelExists($noExpiry);

        $this->travel(180)->days();
        Artisan::call('rd:prune-expired');
        $this->assertModelMissing($used);
        $this->assertModelExists($noExpiry);
    }

    public function test_grace_option_overrides_config(): void
    {
        $expired = $this->token(['expires_at' => now()->subHour()]);

        Artisan::call('rd:prune-expired', ['--grace' => 0]);

        $this->assertModelMissing($expired);
    }
}
