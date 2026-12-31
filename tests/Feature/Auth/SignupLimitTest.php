<?php

use App\Models\User;
use App\Modules\Auth\Mail\NewAccountMail;
use App\Modules\Auth\Mail\SignupLimitMail;
use App\Modules\Teams\Models\TeamInvitation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['billing.enabled' => true, 'billing.signups.notify_email' => 'operator@example.org']);
    Mail::fake();
    Notification::fake();
});

function signUp(string $email, string $name = "Ada O'Neil")
{
    Auth::guard('web')->logout();

    return test()->postJson('/register', [
        'name' => $name, 'email' => $email,
        'password' => 'correct-horse-battery', 'password_confirmation' => 'correct-horse-battery',
    ]);
}

test('the operator gets an email about each new account', function () {
    signUp('ada@example.org')->assertCreated();
    signUp('ada@example.org')->assertUnprocessable()->assertJsonValidationErrors('email');

    Mail::assertQueuedCount(1);
    Mail::assertQueued(NewAccountMail::class, function (NewAccountMail $mail): bool {
        $mail->assertHasSubject('New CurlyDots account: ada@example.org');
        $mail->assertSeeInText("Name: Ada O'Neil");
        $mail->assertSeeInText('This is account 1 of 100 possible today.');

        return $mail->hasTo('operator@example.org');
    });
});

test('the operator is warned once at 50, 80 and 100 percent, then nobody can sign up until the next day in Germany', function () {
    config(['billing.signups.daily_limit' => 5, 'billing.signups.daily_limit_per_ip' => 100]);
    $this->travelTo('2026-12-27 22:59:00');
    $warnings = fn (): array => Mail::queued(SignupLimitMail::class)->map(fn (SignupLimitMail $mail): array => [$mail->percent, $mail->accounts])->values()->all();

    $expected = [1 => [], 2 => [], 3 => [[50, 3]], 4 => [[50, 3], [80, 4]], 5 => [[50, 3], [80, 4], [100, 5]]];
    foreach ($expected as $number => $sent) {
        signUp("user{$number}@example.org")->assertCreated();
        expect($warnings())->toBe($sent);
    }

    User::query()->oldest('id')->first()->delete();
    signUp('late@example.org')->assertUnprocessable()->assertExactJson(['message' => 'We cannot create more accounts today. Please try again tomorrow.']);
    expect(User::query()->where('email', 'late@example.org')->exists())->toBeFalse()->and($warnings())->toHaveCount(3);
    Mail::queued(SignupLimitMail::class)->last()->assertHasSubject("CurlyDots sign-ups at 100% of today's limit")
        ->assertSeeInText('Nobody can create another account until midnight in Germany.');

    $this->travelTo('2026-12-27 23:00:00');
    signUp('late@example.org')->assertCreated();
    expect($warnings())->toHaveCount(3);
});

test('one network creates five accounts a day without using up places of others', function (array $addresses, string $other) {
    $this->travelTo('2026-12-27 22:59:00');
    foreach ($addresses as $number => $address) {
        $this->withServerVariables(['REMOTE_ADDR' => $address]);
        $response = signUp("user{$number}@example.org");
        $number < 5 ? $response->assertCreated() : $response->assertUnprocessable()
            ->assertExactJson(['message' => 'Too many accounts were created from your network today. Please try again tomorrow.']);
    }
    $this->assertDatabaseHas('daily_signups', ['accounts' => 5]);

    $this->withServerVariables(['REMOTE_ADDR' => $other]);
    signUp('other@example.org')->assertCreated();

    $this->travelTo('2026-12-27 23:00:00');
    $this->withServerVariables(['REMOTE_ADDR' => $addresses[0]]);
    signUp('tomorrow@example.org')->assertCreated();
})->with([
    'IPv4 address' => [array_fill(0, 6, '203.0.113.7'), '203.0.113.8'],
    'IPv6 network' => [array_map(fn (int $host): string => "2001:db8:1:2:{$host}::1", range(1, 6)), '2001:db8:1:3::1'],
]);

test('typos in the form do not count as accounts', function () {
    foreach (range(1, 6) as $attempt) {
        signUp('not-an-address')->assertUnprocessable()->assertJsonValidationErrors('email');
    }

    signUp('ada@example.org')->assertCreated();
});

test('an account survives an unreachable mail queue', function () {
    Mail::shouldReceive('to')->andThrow(new RuntimeException('Queue is down.'));

    signUp('ada@example.org')->assertCreated();
    expect(User::query()->count())->toBe(1);
});

test('self-hosted installations have no limit and send no emails', function () {
    config(['billing.enabled' => false, 'billing.signups.daily_limit' => 0, 'billing.signups.daily_limit_per_ip' => 0]);

    signUp('ada@example.org')->assertCreated();
    Mail::assertNothingOutgoing();
});

test('with invited registration only the first account and people who opened their invitation can sign up', function (bool $billing) {
    config(['auth.registration' => 'invited', 'billing.enabled' => $billing]);
    $invite = fn (string $email, $expires): TeamInvitation => TeamInvitation::factory()->create([
        'email' => $email, 'expires_at' => $expires, 'token_hash' => hash('sha256', $email),
    ]);
    $open = fn (TeamInvitation $invitation) => test()->withHeader('Referer', config('app.url'))
        ->getJson("/api/invitations/{$invitation->uuid}?token={$invitation->email}");

    signUp('first@example.org')->assertCreated();
    $invited = $invite('invited@example.org', now()->addDay());
    $expired = $invite('expired@example.org', now()->subDay());

    // Knowing the address is not enough
    signUp('invited@example.org')->assertUnprocessable()
        ->assertJsonPath('message', 'Only invited people can create an account here. Please open the link in your invitation and use the email address it was sent to.');

    $open($invited)->assertOk();
    signUp('stranger@example.org')->assertUnprocessable();
    signUp('Invited@example.org')->assertCreated();

    $open($expired)->assertNotFound();
    signUp('expired@example.org')->assertUnprocessable();
})->with(['hosted' => true, 'self-hosted' => false]);
