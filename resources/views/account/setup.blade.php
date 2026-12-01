@extends('layouts.app')
@section('title', $user->must_change_password ? 'Change password' : 'Set up your account')
@section('content')
    @php($allowEmailChange = $allowEmailChange ?? false)
    <div class="page-heading">
        <div>
            <span class="eyebrow">{{ $user->must_change_password ? 'FIRST SIGN-IN' : 'ACCOUNT SETUP' }}</span>
            @if($user->must_change_password)
                <h1>Change your temporary password</h1>
                <p>Choose a new password to secure your account before continuing to the HRIS.</p>
            @else
                <h1>Finish setting up your account</h1>
                <p>Choose your username and add optional contact details.</p>
            @endif
        </div>
    </div>

    @if($pendingPasswordEmail && ! $allowEmailChange)
        <section class="panel form-panel">
            <div class="panel-heading">
                <div>
                    <h2>Verify your password change</h2>
                    <p>A six-digit security code was sent to {{ $pendingPasswordEmail }}. Your temporary password remains active until you confirm the code.</p>
                </div>
            </div>
            <form method="POST" action="{{ route('account.profile.password.verify') }}" class="form-stack">
                @csrf
                <label for="setup-password-code">Six-digit security code
                    <input id="setup-password-code" type="text" name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="6" required>
                </label>
                @error('code')<span class="field-error" role="alert">{{ $message }}</span>@enderror
                @error('email')<span class="field-error" role="alert">{{ $message }}</span>@enderror
                <div class="form-actions"><button class="button button-primary" type="submit">Verify and complete setup</button></div>
            </form>
            <div x-data="{ seconds: {{ (int) $passwordResendCooldownSeconds }} }" x-init="if (seconds > 0) { const timer = setInterval(() => { if (seconds > 0) seconds--; else clearInterval(timer); }, 1000); }">
                <form method="POST" action="{{ route('account.profile.password.resend') }}">
                    @csrf
                    <button class="button button-outline" type="submit" :disabled="seconds > 0">
                        Resend security code <span x-show="seconds > 0">in <span x-text="seconds"></span>s</span>
                    </button>
                </form>
            </div>
        </section>
    @else
        <form method="POST" action="{{ route('account.setup.update') }}" class="panel form-panel" x-data="{ showCurrentPassword: false, showNewPassword: false, showConfirmationPassword: false }"
            data-confirm-type="warning"
            data-confirm-title="{{ $allowEmailChange ? 'Change Verification Email?' : ($user->must_change_password ? 'Change Password and Continue?' : 'Complete Account Setup?') }}"
            data-confirm-message="{{ $allowEmailChange ? 'A verification code will be sent to the new email address. Your current registered address remains active until the code is verified.' : ($user->must_change_password ? 'You are currently using a temporary password. A security code will be sent to your registered email, and your password will change only after verification.' : 'Save your username and contact information to complete account setup?') }}"
            data-confirm-text="{{ $allowEmailChange ? 'Send Verification Code' : ($user->must_change_password ? 'Request Security Code' : 'Complete Setup') }}">
            @csrf @method('PUT')
            <div class="panel-heading"><div><h2>{{ $user->name }}</h2><p>Employee number: {{ $user->employee?->employee_no ?? 'Not linked' }}</p></div></div>
            <div class="form-grid">
                <label>Username
                    <input name="username" value="{{ old('username', $user->username) }}" autocomplete="username" minlength="3" maxlength="100" required>
                    <small>Use letters and numbers; dots, underscores, and hyphens are allowed.</small>
                    @error('username')<span class="field-error" role="alert">{{ $message }}</span>@enderror
                </label>
                <label>Email address (optional)
                    <input id="setup-email" type="email" name="email" value="{{ old('email', $allowEmailChange ? ($pendingEmail ?? $user->email) : $user->email) }}" autocomplete="email">
                    <small>{{ $allowEmailChange ? 'Enter a different address to receive a new verification code. Your current email remains active until verification succeeds.' : 'A six-digit code is sent to any new email address. You must verify it before continuing.' }}</small>
                    @error('email')<span class="field-error" role="alert">{{ $message }}</span>@enderror
                </label>
                @if($user->must_change_password)
                    <label class="field-span">Current Password
                        <span class="account-password-control">
                            <input :type="showCurrentPassword ? 'text' : 'password'" name="current_password" autocomplete="current-password" required>
                            <button class="account-password-toggle" type="button" @click="showCurrentPassword = !showCurrentPassword" :aria-label="showCurrentPassword ? 'Hide current password' : 'Show current password'" x-text="showCurrentPassword ? 'Hide' : 'Show'"></button>
                        </span>
                        @error('current_password')<span class="field-error" role="alert">{{ $message }}</span>@enderror
                    </label>
                    <label>New Password
                        <span class="account-password-control">
                            <input :type="showNewPassword ? 'text' : 'password'" name="new_password" autocomplete="new-password" minlength="12" required>
                            <button class="account-password-toggle" type="button" @click="showNewPassword = !showNewPassword" :aria-label="showNewPassword ? 'Hide new password' : 'Show new password'" x-text="showNewPassword ? 'Hide' : 'Show'"></button>
                        </span>
                        @error('new_password')<span class="field-error" role="alert">{{ $message }}</span>@enderror
                    </label>
                    <label>Confirm New Password
                        <span class="account-password-control">
                            <input :type="showConfirmationPassword ? 'text' : 'password'" name="new_password_confirmation" autocomplete="new-password" minlength="12" required>
                            <button class="account-password-toggle" type="button" @click="showConfirmationPassword = !showConfirmationPassword" :aria-label="showConfirmationPassword ? 'Hide confirmation password' : 'Show confirmation password'" x-text="showConfirmationPassword ? 'Hide' : 'Show'"></button>
                        </span>
                    </label>
                    <p class="field-span account-password-guidance">Use at least 12 characters. Your current password must be different from the new password. A security code is required before the new password is applied.</p>
                @else
                    <p class="field-span alert alert-info">Your password has been set using a secure activation link.</p>
                @endif
                <label>Contact number<input name="contact_number" value="{{ old('contact_number', $user->employee?->contact_number ?? $user->profile_contact_number) }}" autocomplete="tel"></label>
                <label class="field-span">Address<textarea name="address" rows="3" autocomplete="street-address">{{ old('address', $user->employee?->address ?? $user->profile_address) }}</textarea></label>
            </div>
            <div class="form-actions">
                @if($allowEmailChange && $pendingEmail)
                    <a class="button button-outline" href="{{ route('account.profile.email-change.challenge') }}">Back to verification</a>
                @endif
                <button class="button button-primary" type="submit" data-loading-text="Saving…">{{ $allowEmailChange ? 'Send verification code' : ($user->must_change_password ? 'Request security code' : 'Complete account setup') }}</button>
            </div>
        </form>
    @endif
@endsection
