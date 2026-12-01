<?php

namespace App\Http\Controllers;

use App\Services\AuditLogger;
use App\Services\EmailVerificationOtpService;
use App\Services\SessionSecurityService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Rules\Password;
use Illuminate\View\View;
use RuntimeException;
use Throwable;

class AccountProfileController extends Controller
{
    public function __invoke(Request $request): View
    {
        $user = $request->user();
        $emailOtp = app(EmailVerificationOtpService::class);

        return view('account.profile', [
            'user' => $user->load('employee.department', 'employee.position'),
            'pendingPasswordEmail' => $emailOtp->pendingEmail($user, 'password-change'),
            'passwordResendCooldownSeconds' => $emailOtp->resendCooldownSeconds($user, 'password-change'),
        ]);
    }

    public function edit(Request $request, EmailVerificationOtpService $emailOtp): View|RedirectResponse
    {
        $user = $request->user();
        $pendingEmail = $emailOtp->pendingEmail($user, 'change');

        if ($pendingEmail && ! $request->boolean('changeEmail')) {
            return redirect()->route('account.profile.email-change.challenge');
        }

        return view('account.profile-edit', [
            'user' => $user->load('employee.department', 'employee.position'),
            'pendingEmail' => $pendingEmail,
        ]);
    }

    public function update(
        Request $request,
        AuditLogger $auditLogger,
        EmailVerificationOtpService $emailOtp,
    ): RedirectResponse {
        $user = $request->user()->loadMissing('employee');
        $employee = $user->employee;
        $normalized = [
            'username' => filled($request->input('username'))
                ? Str::lower(trim((string) $request->input('username')))
                : null,
        ];
        if ($request->has('email')) {
            $normalized['email'] = filled($request->input('email'))
                ? Str::lower(trim((string) $request->input('email')))
                : null;
        }
        $request->merge($normalized);
        $rules = [
            'username' => [
                Rule::requiredIf(fn () => $employee || ! filled($request->input('email'))),
                'nullable', 'string', 'min:3', 'max:100',
                'regex:/^[a-z0-9]+(?:[._-][a-z0-9]+)*$/', Rule::unique('users', 'username')->ignore($user->id),
            ],
            'email' => ['nullable', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
        ];

        if ($employee) {
            $rules += [
                'contact_number' => ['nullable', 'string', 'max:40'],
                'address' => ['nullable', 'string', 'max:2000'],
            ];
        } else {
            $rules += [
                'name' => ['required', 'string', 'max:150'],
                'first_name' => ['nullable', 'required_with:last_name', 'string', 'max:100'],
                'middle_name' => ['nullable', 'string', 'max:100'],
                'last_name' => ['nullable', 'required_with:first_name', 'string', 'max:100'],
                'suffix' => ['nullable', 'string', 'max:20'],
                'profile_gender' => ['nullable', 'string', 'max:20'],
                'profile_birthdate' => ['nullable', 'date', 'before:today'],
                'profile_contact_number' => ['nullable', 'string', 'max:40'],
                'profile_address' => ['nullable', 'string', 'max:2000'],
            ];
        }
        $credentialsChanged = $user->username !== $request->input('username', $user->username)
            || $user->email !== $request->input('email', $user->email);
        if ($credentialsChanged) {
            $rules['current_password'] = ['required', 'current_password'];
        }

        $data = $request->validate($rules);
        $email = $data['email'] ?? $user->email;
        $emailChanged = $user->email !== $email;

        if ($emailChanged && filled($user->email) && ! filled($email)) {
            throw ValidationException::withMessages([
                'email' => 'Enter a new email address to verify before replacing the registered address.',
            ]);
        }

        $pendingEmailChange = $emailChanged && filled($email);
        $sendEmailChangeCode = $pendingEmailChange
            && $emailOtp->pendingEmail($user, 'change') !== $email;

        DB::transaction(function () use ($data, $employee, $user): void {
            if ($employee) {
                $employee->update(Arr::only($data, ['contact_number', 'address']));
            } else {
                $nameParts = Arr::only($data, ['first_name', 'middle_name', 'last_name', 'suffix']);
                $hasNameParts = filled($nameParts['first_name'] ?? null) && filled($nameParts['last_name'] ?? null);
                $user->name = $hasNameParts
                    ? trim(implode(' ', array_filter($nameParts)))
                    : $data['name'];
                foreach ($nameParts as $field => $value) {
                    if (array_key_exists($field, $data)) {
                        $user->{$field} = $value;
                    }
                }
                foreach (['profile_gender', 'profile_birthdate', 'profile_contact_number', 'profile_address'] as $field) {
                    if (array_key_exists($field, $data)) {
                        $user->{$field} = $data[$field];
                    }
                }
            }

            $user->username = $data['username'] ?? null;
            $user->save();
        });

        $changedFields = array_keys($data);
        if ($pendingEmailChange) {
            $changedFields = array_values(array_diff($changedFields, ['email']));
        }
        $auditLogger->record('account.profile_updated', $user, ['fields' => $changedFields]);

        if ($pendingEmailChange) {
            if ($sendEmailChangeCode) {
                $emailOtp->send($user, (string) $email, 'change', 'email');
                $request->session()->put('hris.email_change.attempts', 0);
                $auditLogger->record('account.email_change_requested', $user, ['email_change_pending' => true]);
            }

            return redirect()->route('account.profile.email-change.challenge')->with(
                'status',
                ($sendEmailChangeCode
                    ? 'A six-digit verification code was sent to your new email address. '
                    : 'A verification code is already active for your new email address. ')
                    .'Your current email remains active until the new address is verified.'
            );
        }

        return redirect()->route('account.profile')->with('success', 'Your profile information has been updated.');
    }

    public function updatePhoto(Request $request, AuditLogger $auditLogger): RedirectResponse
    {
        $request->validate([
            'photo' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
        ]);

        $user = $request->user();
        $newPath = $request->file('photo')->storePublicly('profile-photos', 'public');

        if (! $newPath) {
            throw new RuntimeException('The profile photo could not be saved.');
        }

        $oldPath = $user->profile_photo_path;

        try {
            $user->profile_photo_path = $newPath;
            $user->saveOrFail();
        } catch (Throwable $exception) {
            Storage::disk('public')->delete($newPath);
            throw $exception;
        }

        $this->deleteStoredPhoto($oldPath);
        $auditLogger->record('account.profile_photo_updated', $user);

        return redirect()->route('account.profile')->with('success', 'Your profile photo has been updated.');
    }

    public function deletePhoto(Request $request, AuditLogger $auditLogger): RedirectResponse
    {
        $user = $request->user();
        $oldPath = $user->profile_photo_path;
        $user->profile_photo_path = null;
        $user->saveOrFail();

        $this->deleteStoredPhoto($oldPath);
        $auditLogger->record('account.profile_photo_removed', $user);

        return redirect()->route('account.profile')->with('success', 'Your profile photo has been removed.');
    }

    public function updatePassword(
        Request $request,
        EmailVerificationOtpService $emailOtp,
    ): RedirectResponse
    {
        $data = $request->validate([
            'current_password' => ['required', 'current_password'],
            'new_password' => ['required', 'string', Password::min(12), 'different:current_password', 'confirmed'],
        ]);

        $user = $request->user();
        if (! filled($user->email)) {
            throw ValidationException::withMessages([
                'email' => 'Add a registered email address before requesting a password change so a security code can be sent.',
            ]);
        }

        $emailOtp->send($user, $user->email, 'password-change', 'new_password', [
            'password_hash' => Hash::make($data['new_password']),
        ]);
        $request->session()->put('hris.password_change.attempts', 0);

        return redirect()->route('account.profile')->with(
            'status',
            'A password-change security code was sent to your registered email. Your current password remains active until you verify it.'
        );
    }

    public function verifyPasswordChange(
        Request $request,
        EmailVerificationOtpService $emailOtp,
        AuditLogger $auditLogger,
        SessionSecurityService $sessionSecurity,
    ): RedirectResponse {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:6'],
        ]);
        $user = $request->user();
        $pendingEmail = $emailOtp->pendingEmail($user, 'password-change');

        if (! $pendingEmail || $pendingEmail !== $user->email) {
            $emailOtp->forget($user, 'password-change');

            throw ValidationException::withMessages([
                'code' => 'There is no active password-change code. Submit your password change again to request one.',
            ]);
        }

        $challenge = $emailOtp->consume($user, $pendingEmail, 'password-change', $data['code']);
        if (! $challenge) {
            $this->rejectPasswordChangeCode($request, $emailOtp, $user);
        }

        $passwordHash = $challenge['context']['password_hash'] ?? null;
        if (! is_string($passwordHash) || $passwordHash === '') {
            throw ValidationException::withMessages([
                'code' => 'The password-change request is no longer valid. Submit your password change again.',
            ]);
        }

        $completeSetup = ($challenge['context']['complete_account_setup'] ?? false) === true;
        $usernameChanged = ($challenge['context']['username_changed'] ?? false) === true;
        DB::transaction(function () use ($user, $pendingEmail, $passwordHash, $completeSetup): void {
            $lockedUser = $user->newQuery()->lockForUpdate()->findOrFail($user->id);
            if ($lockedUser->email !== $pendingEmail) {
                throw ValidationException::withMessages([
                    'code' => 'The registered email changed. Submit your password change again to request a new code.',
                ]);
            }

            $lockedUser->password = $passwordHash;
            if ($completeSetup) {
                $lockedUser->must_change_password = false;
                $lockedUser->account_setup_completed = true;
            }
            $lockedUser->saveOrFail();
        });

        $user->refresh();
        $sessionSecurity->invalidateOtherSessions($user, $request->session()->getId());
        $request->session()->forget('hris.password_change.attempts');
        $auditLogger->record('account.password_updated', $user, [
            'first_login_setup' => $completeSetup,
        ]);

        if ($completeSetup) {
            $auditLogger->record('account.setup_completed', $user, [
                'password_changed' => true,
                'username_changed' => $usernameChanged,
            ]);
        }

        $redirectRoute = $completeSetup ? 'dashboard' : 'account.profile';

        return redirect()->route($redirectRoute)->with(
            'success',
            $completeSetup
                ? 'Your password has been changed and account setup is complete.'
                : 'Your password has been changed successfully.'
        );
    }

    public function resendPasswordChange(Request $request, EmailVerificationOtpService $emailOtp): RedirectResponse
    {
        $user = $request->user();
        $pendingEmail = $emailOtp->pendingEmail($user, 'password-change');
        $context = $emailOtp->pendingContext($user, 'password-change');

        if (! $pendingEmail || $pendingEmail !== $user->email || ! is_string($context['password_hash'] ?? null)) {
            $emailOtp->forget($user, 'password-change');

            throw ValidationException::withMessages([
                'email' => 'There is no active password-change request. Submit your password change again.',
            ]);
        }

        $emailOtp->send($user, $pendingEmail, 'password-change', 'email', $context);
        $request->session()->put('hris.password_change.attempts', 0);

        return back()->with('status', 'A new password-change security code was sent to your registered email.');
    }

    public function generateMfaRecoveryCodes(Request $request, AuditLogger $auditLogger): RedirectResponse
    {
        abort_unless(in_array($request->user()->role, ['admin', 'mayor', 'office_head'], true), 403);

        $codes = [];
        $hashedCodes = [];
        for ($index = 0; $index < 10; $index++) {
            $code = 'HRIS-'.strtoupper(Str::random(10));
            $codes[] = $code;
            $hashedCodes[] = Hash::make($code);
        }

        $request->user()->forceFill([
            'mfa_recovery_codes' => $hashedCodes,
            'mfa_recovery_codes_generated_at' => now(),
        ])->save();

        $auditLogger->record('account.mfa_recovery_codes_generated', $request->user());

        return redirect()->route('account.profile')->with(
            'mfa_recovery_codes',
            $codes
        );
    }

    private function deleteStoredPhoto(?string $path): void
    {
        if (! $path || ! Str::startsWith($path, 'profile-photos/')) {
            return;
        }

        $disk = Storage::disk('public');

        if ($disk->exists($path) && ! $disk->delete($path)) {
            throw new RuntimeException('The previous profile photo could not be removed.');
        }
    }

    private function rejectPasswordChangeCode(
        Request $request,
        EmailVerificationOtpService $emailOtp,
        \App\Models\User $user,
    ): never {
        if ($emailOtp->recordFailedAttempt($user, 'password-change')) {
            $request->session()->forget('hris.password_change.attempts');

            throw ValidationException::withMessages([
                'code' => 'Too many incorrect security codes. Submit your password change again to request a new code.',
            ]);
        }

        throw ValidationException::withMessages([
            'code' => 'The password-change security code is invalid or expired.',
        ]);
    }
}
