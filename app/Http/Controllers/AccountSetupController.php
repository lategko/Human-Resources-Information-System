<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\AuditLogger;
use App\Services\EmailVerificationOtpService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class AccountSetupController extends Controller
{
    public function create(Request $request, EmailVerificationOtpService $emailOtp): View|RedirectResponse
    {
        $user = $request->user();
        if ($user->isAdministrator()) {
            return redirect()->route('dashboard');
        }
        if ($user->account_setup_completed && ! $user->must_change_password) {
            return redirect()->route('account.profile.edit');
        }

        $pendingEmail = $emailOtp->pendingEmail($user, 'change');
        if ($pendingEmail && ! $request->boolean('changeEmail')) {
            return redirect()->route('account.profile.email-change.challenge');
        }

        return view('account.setup', [
            'user' => $user->load('employee'),
            'pendingEmail' => $pendingEmail,
            'allowEmailChange' => $request->boolean('changeEmail'),
            'pendingPasswordEmail' => $emailOtp->pendingEmail($user, 'password-change'),
            'passwordResendCooldownSeconds' => $emailOtp->resendCooldownSeconds($user, 'password-change'),
        ]);
    }

    public function update(
        Request $request,
        AuditLogger $auditLogger,
        EmailVerificationOtpService $emailOtp,
    ): RedirectResponse
    {
        $user = $request->user()->loadMissing('employee');
        if ($user->isAdministrator()) {
            return redirect()->route('dashboard');
        }
        if ($user->account_setup_completed && ! $user->must_change_password) {
            return redirect()->route('account.profile.edit');
        }

        $request->merge([
            'username' => Str::lower(trim((string) $request->input('username'))),
            'email' => filled($request->input('email'))
                ? Str::lower(trim((string) $request->input('email')))
                : null,
        ]);

        $pendingEmail = $emailOtp->pendingEmail($user, 'change');
        if ($pendingEmail) {
            $requestedEmail = $request->input('email');
            if ($requestedEmail === $pendingEmail) {
                return redirect()->route('account.profile.email-change.challenge')->with(
                    'status',
                    'Verify the pending email address before continuing account setup.'
                );
            }

            if (! filled($requestedEmail)) {
                throw ValidationException::withMessages([
                    'email' => 'Enter an email address to continue or verify the pending address.',
                ]);
            }

            $currentEmail = filled($user->email) ? Str::lower(trim((string) $user->email)) : null;
            if ($requestedEmail === $currentEmail) {
                $emailOtp->forget($user, 'change');
                $request->session()->forget('hris.email_change.attempts');
            }
        }

        $rules = [
            'username' => [
                'required', 'string', 'min:3', 'max:100', 'regex:/^[a-z0-9]+(?:[._-][a-z0-9]+)*$/',
                Rule::unique('users', 'username')->ignore($user->id),
            ],
            'email' => ['nullable', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            'contact_number' => ['nullable', 'string', 'max:40'],
            'address' => ['nullable', 'string', 'max:2000'],
        ];
        $usernameChanged = $user->username !== $request->input('username');
        $emailChanged = $user->email !== $request->input('email');
        if ($usernameChanged || $emailChanged) {
            $rules['current_password'] = ['required', 'current_password'];
        }
        if ($user->must_change_password) {
            $rules += [
                'current_password' => ['required', 'current_password'],
                'new_password' => ['required', 'string', Password::min(12), 'different:current_password', 'confirmed'],
            ];
        }

        $data = $request->validate($rules);
        $emailChanged = $user->email !== ($data['email'] ?? null);
        $usernameChanged = $user->username !== $data['username'];
        if ($emailChanged && filled($user->email) && ! filled($data['email'] ?? null)) {
            throw ValidationException::withMessages([
                'email' => 'Enter a new email address and verify it before replacing the registered address.',
            ]);
        }

        if ($emailChanged && filled($data['email'] ?? null)) {
            $this->saveSetupDetails($user, $data, false);
            $emailOtp->send($user, $data['email'], 'change', 'email');
            $request->session()->put('hris.email_change.attempts', 0);
            $auditLogger->record('account.email_change_requested', $user, [
                'email_change_pending' => true,
                'source' => 'account_setup',
            ]);

            return redirect()->route('account.profile.email-change.challenge')->with(
                'status',
                'A six-digit verification code was sent to the new email address. Verify it before continuing setup.'
            );
        }

        if ($user->must_change_password) {
            if (! filled($user->email)) {
                throw ValidationException::withMessages([
                    'email' => 'Add and verify a registered email address before changing your temporary password so a security code can be sent.',
                ]);
            }

            $this->saveSetupDetails($user, $data, false);
            $emailOtp->send($user, $user->email, 'password-change', 'new_password', [
                'password_hash' => Hash::make($data['new_password']),
                'complete_account_setup' => true,
                'username_changed' => $usernameChanged,
            ]);
            $request->session()->put('hris.password_change.attempts', 0);

            return redirect()->route('account.setup')->with(
                'status',
                'A password-change security code was sent to your registered email. Your temporary password remains active until you verify it.'
            );
        }

        $this->saveSetupDetails($user, $data, true);
        $auditLogger->record('account.setup_completed', $user, [
            'email_added' => false,
            'username_changed' => $usernameChanged,
        ]);

        return redirect()->route('dashboard')->with('success', 'Your account setup is complete.');
    }

    private function saveSetupDetails(User $user, array $data, bool $complete): void
    {
        DB::transaction(function () use ($data, $user, $complete): void {
            if ($user->employee) {
                $user->employee->update([
                    'contact_number' => $data['contact_number'] ?? null,
                    'address' => $data['address'] ?? null,
                ]);
            } else {
                $user->profile_contact_number = $data['contact_number'] ?? null;
                $user->profile_address = $data['address'] ?? null;
            }

            $user->username = $data['username'];
            if ($complete) {
                $user->account_setup_completed = true;
            }
            $user->save();
        });
        $user->refresh();
    }
}
