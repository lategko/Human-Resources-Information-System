<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\LoginAttemptBlocker;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class LoginAttemptBlockerTest extends TestCase
{
    use RefreshDatabase;

    public function test_consecutive_failed_logins_use_the_required_escalating_durations(): void
    {
        $user = $this->createEmployee();
        $blocker = app(LoginAttemptBlocker::class);
        $identifierHash = $blocker->identifierHash($user, $user->username);
        $durations = [0, 0, 0, 30, 60, 90, 120];

        foreach ($durations as $index => $duration) {
            $this->post(route('login.store'), [
                'login' => $user->username,
                'password' => 'IncorrectPassword123!',
            ])->assertSessionHasErrors('login');

            $attempt = DB::table('login_attempts')
                ->where('identifier_hash', $identifierHash)
                ->first();

            $this->assertSame($index + 1, (int) $attempt->failed_attempts);
            if ($duration === 0) {
                $this->assertNull($attempt->locked_until);
            } else {
                $this->assertSame(
                    $duration,
                    Carbon::parse($attempt->locked_until)->getTimestamp() - now()->getTimestamp()
                );
            }

            if ($duration > 0 && $index < count($durations) - 1) {
                $this->travel($duration)->seconds();
            }
        }
    }

    public function test_legacy_counter_does_not_lock_early_but_active_lockout_remains_enforced(): void
    {
        $blocker = app(LoginAttemptBlocker::class);
        $expiredUser = $this->createEmployee();
        $expiredHash = $blocker->identifierHash($expiredUser, $expiredUser->username);
        DB::table('login_attempts')->insert([
            'identifier_hash' => $expiredHash,
            'failed_attempts' => 5,
            'locked_until' => now()->subSecond(),
            'created_at' => now()->subMinutes(2),
            'updated_at' => now()->subSecond(),
        ]);

        $expiredResult = $blocker->attempt($expiredHash, fn (): bool => false);

        $this->assertSame('failed', $expiredResult['outcome']);
        $this->assertSame(0, $expiredResult['lockout_seconds']);
        $this->assertDatabaseHas('login_attempts', [
            'identifier_hash' => $expiredHash,
            'failed_attempts' => 1,
            'counter_policy_version' => 1,
            'locked_until' => null,
        ]);

        $activeUser = $this->createEmployee('active.lockout.employee');
        $activeHash = $blocker->identifierHash($activeUser, $activeUser->username);
        DB::table('login_attempts')->insert([
            'identifier_hash' => $activeHash,
            'failed_attempts' => 5,
            'locked_until' => now()->addSeconds(30),
            'created_at' => now()->subMinutes(2),
            'updated_at' => now(),
        ]);
        $verificationCalls = 0;

        $activeResult = $blocker->attempt($activeHash, function () use (&$verificationCalls): bool {
            $verificationCalls++;

            return false;
        });

        $this->assertSame('blocked', $activeResult['outcome']);
        $this->assertSame(0, $verificationCalls);
        $this->assertDatabaseHas('login_attempts', [
            'identifier_hash' => $activeHash,
            'failed_attempts' => 5,
            'counter_policy_version' => 0,
        ]);
    }

    public function test_first_three_failures_show_the_normal_notification_without_lockout(): void
    {
        $user = $this->createEmployee();
        $blocker = app(LoginAttemptBlocker::class);
        $identifierHash = $blocker->identifierHash($user, $user->username);
        $expectedMessage = 'The username/email address or password you entered is incorrect. Please check your credentials and try again.';

        for ($failedAttempts = 1; $failedAttempts <= 3; $failedAttempts++) {
            $this->post(route('login.store'), [
                'login' => $user->username,
                'password' => 'IncorrectPassword123!',
            ])->assertSessionHasErrors(['login' => $expectedMessage]);

            $this->get(route('login'))
                ->assertSee('Sign-in unsuccessful')
                ->assertSee($expectedMessage)
                ->assertDontSee('Sign-in temporarily locked');

            $attempt = DB::table('login_attempts')
                ->where('identifier_hash', $identifierHash)
                ->first();
            $this->assertSame($failedAttempts, (int) $attempt->failed_attempts);
            $this->assertNull($attempt->locked_until);
            $this->assertDatabaseMissing('audit_logs', ['action' => 'auth.login_lockout_activated']);
        }
    }

    public function test_lockout_blocks_login_across_sessions_and_shows_a_live_countdown(): void
    {
        $user = $this->createEmployee();

        for ($failedAttempts = 1; $failedAttempts <= 4; $failedAttempts++) {
            $this->post(route('login.store'), [
                'login' => $user->username,
                'password' => 'IncorrectPassword123!',
            ])->assertSessionHasErrors('login');
        }

        $this->get(route('login'))
            ->assertSee('Sign-in temporarily locked')
            ->assertSee('00:30')
            ->assertSee('loginLocked: true', false)
            ->assertSee('data-login-submit disabled', false)
            ->assertSee('autocomplete="username" required autofocus disabled', false)
            ->assertSee('autocomplete="current-password" required disabled', false)
            ->assertSee("We've detected multiple unsuccessful sign-in attempts. For your account's protection, sign-in has been temporarily restricted.")
            ->assertSee('Please wait until the countdown finishes before trying again.');

        $this->travel(12)->seconds();
        $remainingSeconds = app(LoginAttemptBlocker::class)
            ->remaining(app(LoginAttemptBlocker::class)->identifierHash($user, $user->username))['seconds'];
        $expectedClock = sprintf(
            '%02d:%02d',
            intdiv($remainingSeconds, 60),
            $remainingSeconds % 60
        );
        $this->get(route('login'))->assertSee($expectedClock);

        $this->flushSession();
        $this->post(route('login.store'), [
            'login' => $user->username,
            'password' => 'SecurePassword123!',
        ])->assertSessionHasErrors('login');

        $this->assertGuest();
        $this->assertSame(4, (int) DB::table('login_attempts')->value('failed_attempts'));
    }

    public function test_login_is_permitted_after_expiration_and_success_resets_failed_attempts(): void
    {
        $user = $this->createEmployee();

        for ($failedAttempts = 1; $failedAttempts <= 4; $failedAttempts++) {
            $this->post(route('login.store'), [
                'login' => $user->username,
                'password' => 'IncorrectPassword123!',
            ])->assertSessionHasErrors('login');
        }

        $this->travel(30)->seconds();
        $this->post(route('login.store'), [
            'login' => $user->username,
            'password' => 'SecurePassword123!',
        ])->assertRedirect(route('dashboard'));

        $this->assertAuthenticatedAs($user);
        $this->assertDatabaseHas('login_attempts', [
            'failed_attempts' => 0,
            'locked_until' => null,
        ]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'auth.login_failed']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'auth.login_lockout_activated']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'auth.login_lockout_expired']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'auth.login']);
    }

    public function test_expired_lockout_displays_the_available_notification(): void
    {
        $user = $this->createEmployee();

        for ($failedAttempts = 1; $failedAttempts <= 4; $failedAttempts++) {
            $this->post(route('login.store'), [
                'login' => $user->username,
                'password' => 'IncorrectPassword123!',
            ])->assertSessionHasErrors('login');
        }

        $this->travel(30)->seconds();
        $this->get(route('login'))
            ->assertSee('Sign-in available')
            ->assertSee('You may now try signing in again.')
            ->assertSee('loginLocked: false', false)
            ->assertSee('data-login-submit', false)
            ->assertDontSee('data-login-submit disabled', false)
            ->assertDontSee('00:00');

        $this->assertDatabaseHas('audit_logs', ['action' => 'auth.login_lockout_expired']);
    }

    public function test_a_locked_request_never_reaches_password_verification(): void
    {
        $user = $this->createEmployee();
        $blocker = app(LoginAttemptBlocker::class);
        $identifierHash = $blocker->identifierHash($user, $user->username);

        for ($failedAttempts = 1; $failedAttempts <= 4; $failedAttempts++) {
            $this->post(route('login.store'), [
                'login' => $user->username,
                'password' => 'IncorrectPassword123!',
            ])->assertSessionHasErrors('login');
        }

        $verificationCalls = 0;
        $result = $blocker->attempt($identifierHash, function () use (&$verificationCalls): bool {
            $verificationCalls++;

            return false;
        });

        $this->assertSame('blocked', $result['outcome']);
        $this->assertGreaterThan(0, $result['lockout_seconds']);
        $this->assertSame(0, $verificationCalls);
    }

    public function test_password_verification_and_attempt_updates_share_a_database_transaction(): void
    {
        $user = $this->createEmployee();
        $blocker = app(LoginAttemptBlocker::class);
        $identifierHash = $blocker->identifierHash($user, $user->username);
        $transactionLevel = 0;

        $blocker->attempt($identifierHash, function () use (&$transactionLevel): bool {
            $transactionLevel = DB::transactionLevel();

            return false;
        });

        $this->assertGreaterThan(0, $transactionLevel);
        $this->assertSame(1, (int) DB::table('login_attempts')->value('failed_attempts'));
    }

    public function test_concurrent_login_attempts_cannot_enter_password_verification_together(): void
    {
        $user = $this->createEmployee();
        $blocker = app(LoginAttemptBlocker::class);
        $identifierHash = $blocker->identifierHash($user, $user->username);
        $concurrentRequestLock = Cache::store('database')
            ->lock('hris:login-attempt:'.$identifierHash, 30);
        $this->assertTrue($concurrentRequestLock->get());

        try {
            $verificationCalls = 0;
            $result = $blocker->attempt($identifierHash, function () use (&$verificationCalls): bool {
                $verificationCalls++;

                return false;
            });

            $this->assertSame('blocked', $result['outcome']);
            $this->assertSame(1, $result['lockout_seconds']);
            $this->assertSame(0, $verificationCalls);
            $this->assertSame(0, (int) DB::table('login_attempts')->count());
        } finally {
            $concurrentRequestLock->release();
        }
    }

    private function createEmployee(string $username = 'lockout.employee'): User
    {
        return User::factory()->create([
            'email' => $username.'@example.test',
            'username' => $username,
            'password' => 'SecurePassword123!',
            'role' => 'employee',
            'is_active' => true,
        ]);
    }
}
