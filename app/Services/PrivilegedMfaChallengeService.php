<?php

namespace App\Services;

use App\Models\User;
use App\Notifications\PrivilegedLoginOtp;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Throwable;

class PrivilegedMfaChallengeService
{
    public function begin(User $user, Request $request, string $errorField, ?bool $remember = null): void
    {
        $rateLimitKey = $this->rateLimitKey($user);
        if (RateLimiter::tooManyAttempts($rateLimitKey, 3)) {
            throw ValidationException::withMessages([
                $errorField => 'Too many sign-in verification code requests. Wait one minute before trying again.',
            ]);
        }

        RateLimiter::hit($rateLimitKey, 60);
        $request->session()->put('hris.mfa.pending_user_id', $user->id);
        $request->session()->put('hris.mfa.attempts', 0);
        $request->session()->put('hris.mfa.remember', $remember ?? $request->boolean('remember'));
        $request->session()->save();

        try {
            $this->sendCode($user, $request, $errorField);
        } catch (ValidationException $exception) {
            $request->session()->forget('hris.mfa.pending_user_id');
            $request->session()->forget('hris.mfa.remember');

            throw $exception;
        }
    }

    public function resendCooldownSeconds(User $user): int
    {
        return RateLimiter::availableIn($this->rateLimitKey($user));
    }

    public function resend(User $user, Request $request, string $errorField): void
    {
        $rateLimitKey = $this->rateLimitKey($user);
        $cooldownSeconds = RateLimiter::availableIn($rateLimitKey);
        if ($cooldownSeconds > 0) {
            throw ValidationException::withMessages([
                $errorField => "Please wait {$cooldownSeconds} seconds before requesting another sign-in code.",
            ]);
        }

        if (RateLimiter::tooManyAttempts($rateLimitKey, 3)) {
            throw ValidationException::withMessages([
                $errorField => 'Too many sign-in verification code requests. Wait one minute before trying again.',
            ]);
        }

        RateLimiter::hit($rateLimitKey, 60);
        $this->sendCode($user, $request, $errorField);
    }

    private function sendCode(User $user, Request $request, string $errorField): void
    {
        $code = (string) random_int(100000, 999999);
        Cache::put('hris:mfa:otp:'.$user->id, Hash::make($code), now()->addMinutes(10));

        try {
            $notification = new PrivilegedLoginOtp($code);
            if (app()->environment('local')) {
                Notification::sendNow($user, $notification);
            } else {
                $user->notify($notification);
            }
        } catch (Throwable $exception) {
            Cache::forget('hris:mfa:otp:'.$user->id);
            Log::warning('Privileged MFA notification could not be dispatched.', [
                'user_id' => $user->id,
                'role' => $user->role,
                'ip_address' => $request->ip(),
                'exception' => $exception->getMessage(),
            ]);

            throw ValidationException::withMessages([
                $errorField => 'The verification message could not be sent. Please try again later.',
            ]);
        }
    }

    private function rateLimitKey(User $user): string
    {
        return 'hris:mfa:otp:send:'.$user->id;
    }
}
