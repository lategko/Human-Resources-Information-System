<?php

namespace App\Services;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class LoginAttemptBlocker
{
    private const COUNTER_POLICY_VERSION = 1;

    public function identifierHash(?User $user, string $normalizedLogin): string
    {
        $identifier = $user
            ? 'user:'.$user->getKey()
            : 'login:'.$normalizedLogin;

        return hash_hmac('sha256', $identifier, (string) config('app.key'));
    }

    /**
     * @return array{
     *     outcome: 'authenticated'|'unavailable'|'failed'|'blocked'|'lockout_activated',
     *     failed_attempts: int,
     *     lockout_seconds: int
     * }
     */
    public function attempt(string $identifierHash, callable $verify): array
    {
        $lock = Cache::store('database')->lock('hris:login-attempt:'.$identifierHash, 30);
        if (! $lock->get()) {
            app(AuditLogger::class)->record('auth.login_blocked', null, [
                'remaining_seconds' => 1,
                'reason' => 'concurrent_attempt',
            ]);

            return [
                'outcome' => 'blocked',
                'failed_attempts' => 0,
                'lockout_seconds' => 1,
            ];
        }

        try {
            return $this->processAttempt($identifierHash, $verify);
        } finally {
            $lock->release();
        }
    }

    /**
     * @return array{
     *     outcome: 'authenticated'|'unavailable'|'failed'|'blocked'|'lockout_activated',
     *     failed_attempts: int,
     *     lockout_seconds: int
     * }
     */
    private function processAttempt(string $identifierHash, callable $verify): array
    {
        return DB::transaction(function () use ($identifierHash, $verify): array {
            $now = now();
            DB::table('login_attempts')->insertOrIgnore([
                'identifier_hash' => $identifierHash,
                'failed_attempts' => 0,
                'counter_policy_version' => self::COUNTER_POLICY_VERSION,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $attempt = DB::table('login_attempts')
                ->where('identifier_hash', $identifierHash)
                ->lockForUpdate()
                ->first();

            $remaining = $this->remainingSeconds($attempt->locked_until, $now);
            if ($remaining > 0) {
                app(AuditLogger::class)->record('auth.login_blocked', null, [
                    'remaining_seconds' => $remaining,
                ]);

                return [
                    'outcome' => 'blocked',
                    'failed_attempts' => (int) $attempt->failed_attempts,
                    'lockout_seconds' => $remaining,
                ];
            }

            if ($attempt->locked_until !== null) {
                DB::table('login_attempts')
                    ->where('identifier_hash', $identifierHash)
                    ->update(['locked_until' => null, 'updated_at' => $now]);
                app(AuditLogger::class)->record('auth.login_lockout_expired');
            }

            if ((int) $attempt->counter_policy_version < self::COUNTER_POLICY_VERSION) {
                DB::table('login_attempts')
                    ->where('identifier_hash', $identifierHash)
                    ->update([
                        'failed_attempts' => 0,
                        'locked_until' => null,
                        'counter_policy_version' => self::COUNTER_POLICY_VERSION,
                        'updated_at' => $now,
                    ]);
                $attempt->failed_attempts = 0;
            }

            $verification = $verify();
            if ($verification === 'unavailable') {
                app(AuditLogger::class)->record('auth.login_unavailable');

                return [
                    'outcome' => 'unavailable',
                    'failed_attempts' => (int) $attempt->failed_attempts,
                    'lockout_seconds' => 0,
                ];
            }

            if (! $verification) {
                $failedAttempts = (int) $attempt->failed_attempts + 1;
                $lockoutSeconds = $failedAttempts >= 4
                    ? ($failedAttempts - 3) * 30
                    : 0;

                DB::table('login_attempts')
                    ->where('identifier_hash', $identifierHash)
                    ->update([
                        'failed_attempts' => $failedAttempts,
                        'locked_until' => $lockoutSeconds > 0
                            ? $now->copy()->addSeconds($lockoutSeconds)
                            : null,
                        'updated_at' => $now,
                    ]);

                $auditLogger = app(AuditLogger::class);
                $auditLogger->record('auth.login_failed', null, [
                    'failed_attempts' => $failedAttempts,
                    'lockout_seconds' => $lockoutSeconds,
                ]);
                if ($lockoutSeconds > 0) {
                    $auditLogger->record('auth.login_lockout_activated', null, [
                        'failed_attempts' => $failedAttempts,
                        'lockout_seconds' => $lockoutSeconds,
                    ]);
                }

                return [
                    'outcome' => $lockoutSeconds > 0 ? 'lockout_activated' : 'failed',
                    'failed_attempts' => $failedAttempts,
                    'lockout_seconds' => $lockoutSeconds,
                ];
            }

            return [
                'outcome' => 'authenticated',
                'failed_attempts' => (int) $attempt->failed_attempts,
                'lockout_seconds' => 0,
            ];
        }, 3);
    }

    public function reset(string $identifierHash): void
    {
        DB::transaction(function () use ($identifierHash): void {
            $attempt = DB::table('login_attempts')
                ->where('identifier_hash', $identifierHash)
                ->lockForUpdate()
                ->first();

            if ($attempt) {
                DB::table('login_attempts')
                    ->where('identifier_hash', $identifierHash)
                    ->update([
                        'failed_attempts' => 0,
                        'locked_until' => null,
                        'counter_policy_version' => self::COUNTER_POLICY_VERSION,
                        'updated_at' => now(),
                    ]);
            }
        }, 3);
    }

    /**
     * @return array{seconds: int, expired: bool}
     */
    public function remaining(string $identifierHash): array
    {
        return DB::transaction(function () use ($identifierHash): array {
            $attempt = DB::table('login_attempts')
                ->where('identifier_hash', $identifierHash)
                ->lockForUpdate()
                ->first();

            if (! $attempt || $attempt->locked_until === null) {
                return ['seconds' => 0, 'expired' => false];
            }

            $now = now();
            $remaining = $this->remainingSeconds($attempt->locked_until, $now);
            if ($remaining > 0) {
                return ['seconds' => $remaining, 'expired' => false];
            }

            DB::table('login_attempts')
                ->where('identifier_hash', $identifierHash)
                ->update(['locked_until' => null, 'updated_at' => $now]);
            app(AuditLogger::class)->record('auth.login_lockout_expired');

            return ['seconds' => 0, 'expired' => true];
        }, 3);
    }

    private function remainingSeconds(?string $lockedUntil, Carbon $now): int
    {
        if ($lockedUntil === null) {
            return 0;
        }

        return max(0, Carbon::parse($lockedUntil)->getTimestamp() - $now->getTimestamp());
    }
}
