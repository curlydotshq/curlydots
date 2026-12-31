<?php

use App\Models\Team;
use App\Models\User;
use App\Modules\Billing\Models\CreditTransaction;
use App\Modules\Billing\Services\CreditLedger;
use Illuminate\Auth\Events\Verified;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Encryption\Encrypter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;

uses(RefreshDatabase::class);

beforeEach(function () {
    config()->set('billing.enabled', true);
    Notification::fake();
});

test('production requires a stable fingerprint key independent of the application encryption key', function () {
    config(['app.env' => 'production', 'billing.starter_claim_key' => null]);
    $team = Team::factory()->create();
    $owner = User::factory()->asTeamOwner($team)->create();
    $ledger = app(CreditLedger::class);
    expect(fn () => $ledger->grantStarterCredit($team))->toThrow(RuntimeException::class, 'BILLING_STARTER_CLAIM_KEY');
    config(['billing.starter_claim_key' => bin2hex(random_bytes(32))]);
    expect($ledger->grantStarterCredit($team))->toBeTrue();
    app()->instance('encrypter', new Encrypter(random_bytes(32), 'AES-256-CBC'));
    $other = Team::factory()->create();
    $owner->teams()->attach($other, ['role' => 'owner']);
    expect($ledger->grantStarterCredit($other))->toBeFalse();
});

test('hosted registration sends a verification link and verification credits only the first owned team', function () {
    $this->postJson('/register', [
        'name' => 'Owner', 'email' => 'owner@example.org',
        'password' => 'correct-horse-battery', 'password_confirmation' => 'correct-horse-battery',
    ])->assertSuccessful();
    $owner = User::query()->sole();
    $notification = Notification::sent($owner, VerifyEmail::class)->sole();
    $owner->teams()->attach(Team::factory()->create(), ['role' => 'admin']);
    $this->actingAs($owner)->postJson('/api/teams', ['name' => 'First'])->assertSuccessful();
    $this->postJson('/api/teams', ['name' => 'Second'])->assertSuccessful();
    $this->artisan('billing:grant-starter-credit')->expectsOutput('Granted the starter credit to 0 teams.')->assertSuccessful();
    $this->assertDatabaseCount('starter_credit_claims', 0);
    $this->assertDatabaseCount('credit_transactions', 0);

    $this->getJson($notification->toMail($owner)->actionUrl)->assertSuccessful();
    expect(CreditTransaction::query()->sole()->team->slug)->toBe('first');
    event(new Verified($owner->refresh()));
    $this->postJson('/api/teams', ['name' => 'Third'])->assertSuccessful();
    expect(CreditTransaction::query()->sole()->team->slug)->toBe('first');
});

test('the owner cannot claim again after an email change or deleting the credited team', function () {
    $owner = User::factory()->create();
    $this->actingAs($owner)->postJson('/api/teams', ['name' => 'Original'])->assertSuccessful();
    expect(CreditTransaction::query()->sole()->amount_usd_micros)->toBe(5_000_000);
    Team::query()->sole()->delete();
    $owner->update(['email' => 'second@example.org']);
    $this->postJson('/api/teams', ['name' => 'New'])->assertSuccessful();
    $this->assertDatabaseCount('credit_transactions', 0);
    $this->assertDatabaseCount('starter_credit_claims', 3);
});

test('disabled amounts and rolled-back grants do not consume eligibility', function () {
    config()->set('billing.credits.starter_grant_usd_micros', 0);
    $team = Team::factory()->withVerifiedOwner()->create();
    $this->assertDatabaseCount('starter_credit_claims', 0);
    config()->set('billing.credits.starter_grant_usd_micros', 5_000_000);
    $ledger = app(CreditLedger::class);
    DB::beginTransaction();
    expect($ledger->grantStarterCredit($team))->toBeTrue();
    DB::rollBack();
    $this->assertDatabaseCount('starter_credit_claims', 0);
    expect($ledger->grantStarterCredit($team))->toBeTrue();
    $this->assertDatabaseCount('credit_transactions', 1);
});

test('normalized email claims outlive account deletion without storing personal details', function (string $original, string $repeat) {
    $owner = User::factory()->create(['email' => $original]);
    $this->actingAs($owner)->postJson('/api/teams', ['name' => 'Original'])->assertSuccessful();
    $owner->delete();
    $alias = User::factory()->create(['email' => $repeat]);
    $this->actingAs($alias)->postJson('/api/teams', ['name' => 'Repeat'])->assertSuccessful();
    expect(CreditTransaction::query()->sole()->team->slug)->toBe('original');
    $claims = DB::table('starter_credit_claims')->get();
    expect($claims)->toHaveCount(3);
    foreach ($claims as $claim) {
        expect(array_keys((array) $claim))->toBe(['fingerprint'])
            ->and($claim->fingerprint)->toMatch('/^[a-f0-9]{64}$/');
    }
})->with([
    ['Owner@example.org', 'owner@example.org'],
    ['alice+tag@example.org', 'ALICE+other@example.org'],
    ['a.li.ce+tag@googlemail.com', 'alice@gmail.com'],
]);

test('distinct non-Gmail mailboxes and paid credit are unaffected', function () {
    foreach (['a.lice@example.org', 'alice@example.org'] as $email) {
        $team = Team::factory()->create();
        User::factory()->asTeamOwner($team)->create(['email' => $email]);
        CreditTransaction::factory()->purchase()->create(['team_id' => $team->id]);
        $ledger = app(CreditLedger::class);
        expect($ledger->grantStarterCredit($team))->toBeTrue()
            ->and($ledger->grantStarterCredit($team))->toBeFalse()
            ->and($ledger->balanceUsdMicros($team))->toBe(15_000_000);
    }
});

test('backfill imports expired historical grants before earlier teams and skips missing owners', function () {
    $candidate = Team::factory()->create();
    $owner = User::factory()->asTeamOwner($candidate)->create(['email' => 'me@example.org']);
    $legacy = Team::factory()->create();
    $owner->teams()->attach($legacy, ['role' => 'owner']);
    CreditTransaction::factory()->create(['team_id' => $legacy->id, 'expires_at' => now()->subDay()]);
    User::factory()->asTeamOwner()->create(['email' => 'me+another@example.org']);
    User::factory()->withTeam()->create();
    Team::factory()->create();
    $this->artisan('billing:grant-starter-credit')->expectsOutput('Granted the starter credit to 0 teams.')->assertSuccessful();
    expect(CreditTransaction::query()->sole()->team_id)->toBe($legacy->id);
    $this->assertDatabaseCount('starter_credit_claims', 3);
});

test('self-hosted registration and verification do not send a billing email or claim credit', function () {
    config()->set('billing.enabled', false);
    $this->postJson('/register', [
        'name' => 'Owner', 'email' => 'owner@example.org',
        'password' => 'correct-horse-battery', 'password_confirmation' => 'correct-horse-battery',
    ])->assertSuccessful();
    Notification::assertNothingSent();
    $owner = User::query()->sole();
    $this->actingAs($owner)->postJson('/api/teams', ['name' => 'First'])->assertSuccessful();
    $owner->markEmailAsVerified();
    event(new Verified($owner));
    $this->assertDatabaseCount('starter_credit_claims', 0);
    $this->assertDatabaseCount('credit_transactions', 0);
});

/** @return array{available: bool, email_verified: bool, team_slug: string|null} */
function starterCreditStatus(User $user): array
{
    return test()->actingAs($user->refresh())->getJson('/api/user/starter-credit')->assertOk()->json();
}

test('the starter credit is offered until the first team of a new user has it', function () {
    $owner = User::factory()->unverified()->create();
    expect(starterCreditStatus($owner))->toMatchArray(['available' => true, 'email_verified' => false, 'team_slug' => null, 'amount_usd_micros' => 5_000_000, 'valid_days' => 90]);

    $this->postJson('/api/teams', ['name' => 'First'])->assertSuccessful();
    $this->postJson('/api/teams', ['name' => 'Second'])->assertSuccessful();
    expect(starterCreditStatus($owner))->toMatchArray(['available' => true, 'team_slug' => 'first']);

    $owner->markEmailAsVerified();
    event(new Verified($owner));
    expect(CreditTransaction::query()->sole()->team->slug)->toBe('first')
        ->and(starterCreditStatus($owner))->toMatchArray(['available' => false, 'email_verified' => true]);

    $owner->forceFill(['email' => 'moved@example.org', 'email_verified_at' => null])->save();
    expect(starterCreditStatus($owner))->toMatchArray(['available' => false, 'email_verified' => false]);
});

test('a confirmed user without a team is still offered the starter credit', function () {
    $owner = User::factory()->create();
    expect(starterCreditStatus($owner))->toMatchArray(['available' => true, 'email_verified' => true, 'team_slug' => null]);
    $this->postJson('/api/teams', ['name' => 'First'])->assertSuccessful();
    expect(CreditTransaction::query()->count())->toBe(1)
        ->and(starterCreditStatus($owner)['available'])->toBeFalse();
});

test('the starter credit is not offered to people who would not get it', function () {
    $earlier = User::factory()->create(['email' => 'alice@example.org']);
    $this->actingAs($earlier)->postJson('/api/teams', ['name' => 'Earlier'])->assertSuccessful();
    $credited = Team::query()->sole();

    $sameMailbox = User::factory()->unverified()->create(['email' => 'alice+again@example.org']);
    $member = User::factory()->unverified()->withTeam($credited)->create();
    $laterOwner = User::factory()->unverified()->asTeamOwner(Team::factory()->hasAttached(User::factory(), ['role' => 'owner'])->create())->create();
    foreach ([$sameMailbox, $member, $laterOwner] as $user) {
        expect(starterCreditStatus($user)['available'])->toBeFalse();
    }

    $newUser = User::factory()->unverified()->create();
    config()->set('billing.credits.starter_grant_usd_micros', 0);
    expect(starterCreditStatus($newUser)['available'])->toBeFalse();
    config()->set('billing.enabled', false);
    $this->getJson('/api/user/starter-credit')->assertNotFound();
});

test('the verification email promises the starter credit only to users who get it', function () {
    $newUser = User::factory()->unverified()->create();
    $credited = User::factory()->create();
    $this->actingAs($credited)->postJson('/api/teams', ['name' => 'Credited'])->assertSuccessful();

    $mail = fn (User $user): string => (string) (new VerifyEmail)->toMail($user)->subject.(new VerifyEmail)->toMail($user)->render();
    expect($mail($newUser))->toContain('$5.00 of free AI credit')
        ->and($mail($credited))->toContain('Confirm your email address')->not->toContain('$5');
});

test('the verification link leads back to the app, signed out, expired or valid', function () {
    config()->set('app.frontend_url', 'https://app.example.test');
    config()->set('fortify.redirects.email-verification', 'https://app.example.test/dashboard');
    $owner = User::factory()->unverified()->create();
    $link = (new VerifyEmail)->toMail($owner)->actionUrl;
    $path = substr($link, strlen(url('/')));

    $this->get($link)->assertRedirect('https://app.example.test/login?'.http_build_query(['redirect' => $path]));

    $this->actingAs($owner);
    $this->get(URL::temporarySignedRoute('verification.verify', now()->subMinute(), ['id' => $owner->id, 'hash' => sha1($owner->email)]))
        ->assertRedirect('https://app.example.test/dashboard?verified=0');
    $this->get(URL::temporarySignedRoute('verification.verify', now()->addHour(), ['id' => $owner->id, 'hash' => sha1('old@example.org')]))
        ->assertRedirect('https://app.example.test/dashboard?verified=0');
    expect($owner->refresh()->hasVerifiedEmail())->toBeFalse();

    session()->forget('url.intended');
    $this->get($link)->assertRedirect('https://app.example.test/dashboard?verified=1');
    expect($owner->refresh()->hasVerifiedEmail())->toBeTrue();
});
