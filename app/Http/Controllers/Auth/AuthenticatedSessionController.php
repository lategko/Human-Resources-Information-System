<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\LoginAttemptBlocker;
use App\Services\PrivilegedMfaChallengeService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class AuthenticatedSessionController extends Controller
{
    private static ?string $dummyPasswordHash = null;

    public function create(Request $request, LoginAttemptBlocker $loginAttemptBlocker): View
    {
        $login = old(
            'login',
            old('email', $request->session()->get('hris.login_lockout_login'))
        );
        $loginValue = is_string($login) ? $login : '';
        $loginNotice = session('login_notice');
        $lockoutRemainingSeconds = 0;

        if ($loginValue !== '' && trim($loginValue) !== '') {
            $normalizedLogin = Str::lower(trim($loginValue));
            $user = $this->findUser($normalizedLogin);
            $lockoutStatus = $loginAttemptBlocker->remaining(
                $loginAttemptBlocker->identifierHash($user, $normalizedLogin)
            );
            $lockoutRemainingSeconds = $lockoutStatus['seconds'];

            if ($lockoutRemainingSeconds > 0) {
                $loginNotice = 'locked';
            } elseif ($lockoutStatus['expired']) {
                $loginNotice = 'available';
                $request->session()->forget('hris.login_lockout_login');
            } else {
                $request->session()->forget('hris.login_lockout_login');
            }
        }

        $isLoginLocked = $loginNotice === 'locked' && $lockoutRemainingSeconds > 0;

        return view('auth.login', compact(
            'isLoginLocked',
            'lockoutRemainingSeconds',
            'loginNotice',
            'loginValue'
        ));
    }

    public function store(
        Request $request,
        AuditLogger $auditLogger,
        LoginAttemptBlocker $loginAttemptBlocker,
        PrivilegedMfaChallengeService $mfaChallenge,
    ): RedirectResponse {
        $legacyEmailInput = ! $request->filled('login') && $request->has('email');
        $loginInput = $request->filled('login') ? $request->input('login') : $request->input('email');
        $request->merge(['login' => $loginInput]);
        $credentials = $request->validate([
            'login' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string'],
        ], [
            'login.required' => 'Enter your username or email address.',
            'password.required' => 'Enter your password.',
        ]);
        $login = Str::lower(trim($credentials['login']));
        $user = $this->findUser($login);
        $identifierHash = $loginAttemptBlocker->identifierHash($user, $login);
        $dummyPasswordHash = self::$dummyPasswordHash ??= Hash::make(Str::random(64));

        $attemptResult = $loginAttemptBlocker->attempt(
            $identifierHash,
            function () use ($user, $credentials, $dummyPasswordHash): bool|string {
                $passwordMatches = Hash::check(
                    $credentials['password'],
                    $user?->password ?? $dummyPasswordHash
                );

                if ($user === null || ! $passwordMatches) {
                    return false;
                }

                return $user->is_active && in_array($user->role, User::VALID_ROLES, true)
                    ? true
                    : 'unavailable';
            }
        );

        if ($attemptResult['outcome'] !== 'authenticated') {
            Auth::logout();
            if ($attemptResult['outcome'] === 'unavailable') {
                $request->session()->forget('hris.login_lockout_login');

                return back()
                    ->withInput(['login' => $loginInput])
                    ->withErrors([
                        ($legacyEmailInput ? 'email' : 'login') => 'Your account is currently unavailable. Please contact your HR administrator for assistance.',
                    ])
                    ->with('login_notice', 'unavailable');
            }

            $isLocked = in_array($attemptResult['outcome'], ['blocked', 'lockout_activated'], true);
            if ($isLocked) {
                $request->session()->put('hris.login_lockout_login', $login);
            } else {
                $request->session()->forget('hris.login_lockout_login');
            }

            return back()
                ->withInput(['login' => $loginInput])
                ->withErrors([
                    ($legacyEmailInput ? 'email' : 'login') => $isLocked
                        ? 'Sign-in is temporarily locked.'
                        : 'The username/email address or password you entered is incorrect. Please check your credentials and try again.',
                ])
                ->with('login_notice', $isLocked ? 'locked' : 'failed');
        }

        $request->session()->forget('hris.login_lockout_login');
        $errorField = $legacyEmailInput ? 'email' : 'login';

        if (in_array($user->role, ['admin', 'mayor', 'office_head'], true)) {
            if (! filled($user->email)) {
                throw ValidationException::withMessages([
                    $errorField => 'A registered email address is required for privileged account login verification.',
                ]);
            }

            $mfaChallenge->begin($user, $request, $errorField);

            return redirect()->route('mfa.verify');
        }

        Auth::login($user, $request->boolean('remember'));
        $request->session()->regenerate();
        $loginAttemptBlocker->reset($identifierHash);
        $auditLogger->record('auth.login');

        return redirect()->route(! $user->isAdministrator()
            && ($user->must_change_password || ! $user->account_setup_completed)
            ? 'account.setup'
            : 'dashboard')
            ->with('login_success', 'Your credentials have been verified. Redirecting you to your dashboard...');
    }

    private function findUser(string $login): ?User
    {
        return str_contains($login, '@')
            ? User::query()->whereRaw('LOWER(email) = ?', [$login])->first()
            : User::query()->whereRaw('LOWER(username) = ?', [$login])->first();
    }

    public function destroy(Request $request, AuditLogger $auditLogger): RedirectResponse
    {
        $auditLogger->record('auth.logout');
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }
}
