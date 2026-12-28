<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#092c54">
    <link rel="icon" type="image/webp" href="{{ asset('image/hrislogo.webp') }}">
    <link rel="preload" as="image" href="{{ asset('image/backgroundlanding.jpg') }}" fetchpriority="high">
    <title>Sign in · Municipality of Camalaniugan HRMO</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="login-page login-page-glass" style="--login-image: url('{{ asset('image/backgroundlanding.jpg') }}')" x-data="{ showPassword: false, isSubmitting: false, loginLocked: {{ $isLoginLocked ? 'true' : 'false' }} }">
    <main class="login-shell">
        <section class="login-identity" aria-label="Municipal Human Resource Management Office">
            <div class="login-identity-inner">
                <div class="login-identity-brand">
                    <img src="{{ asset('image/hrislogo.webp') }}" alt="Municipality of Camalaniugan Human Resource Management Office seal" width="72" height="72" decoding="async">
                    <div>
                        <strong>MUNICIPALITY OF CAMALANIUGAN</strong>
                        <span>HUMAN RESOURCE MANAGEMENT OFFICE</span>
                        <small>Province of Cagayan, Philippines</small>
                    </div>
                </div>

                <div class="login-identity-copy">
                    <span class="login-identity-kicker">Municipal workforce portal</span>
                    <h2>People at the Heart of <span>Public Service.</span></h2>
                    <p>A secure, centralized platform for managing municipal employee records, services, and workforce information.</p>
                </div>

                <p class="login-identity-footer">Municipality of Camalaniugan <span aria-hidden="true">·</span> Cagayan, Philippines</p>
            </div>
        </section>

        <section class="login-panel" aria-labelledby="login-title">
            <span class="login-panel-ribbon login-panel-ribbon-top" aria-hidden="true"></span>
            <span class="login-panel-ribbon login-panel-ribbon-bottom" aria-hidden="true"></span>
            <a href="{{ route('home') }}" class="login-back">Back to portal</a>

            <div class="login-brand login-form-brand">
                <img class="login-logo" src="{{ asset('image/hrislogo.webp') }}" alt="" width="56" height="56" decoding="async">
                <div>
                    <strong>MUNICIPALITY OF CAMALANIUGAN</strong>
                    <small>HUMAN RESOURCE INFORMATION SYSTEM</small>
                </div>
            </div>

            <div class="login-heading">
                <span class="eyebrow">Secure staff access</span>
                <h1 id="login-title">Welcome Back</h1>
                <p>Sign in to continue to your HRIS account.</p>
            </div>

            @include('shared.flash-messages', ['showValidationErrors' => false])
            @php
                $loginNotice = in_array($loginNotice, ['failed', 'locked', 'available', 'unavailable'], true) ? $loginNotice : null;
                [$loginNoticeTitle, $loginNoticeMessage] = match ($loginNotice) {
                    'failed' => ['Sign-in unsuccessful', 'The username/email address or password you entered is incorrect. Please check your credentials and try again.'],
                    'locked' => ['Sign-in temporarily locked', "We've detected multiple unsuccessful sign-in attempts. For your account's protection, sign-in has been temporarily restricted."],
                    'available' => ['Sign-in available', 'You may now try signing in again.'],
                    'unavailable' => ['Sign-in unavailable', 'Your account is currently unavailable. Please contact your HR administrator for assistance.'],
                    default => ['Please review your login credentials.', null],
                };
                $lockoutClock = sprintf(
                    '%02d:%02d',
                    intdiv($lockoutRemainingSeconds, 60),
                    $lockoutRemainingSeconds % 60
                );
            @endphp
            @if($errors->any() || $loginNotice)
                <section
                    class="login-auth-error login-auth-error--{{ $loginNotice ?? 'validation' }}"
                    id="login-errors"
                    role="alert"
                    aria-live="assertive"
                    data-login-notice
                    x-data="{ visible: true }"
                    x-show="visible"
                    x-transition:enter="login-notice-transition-enter"
                    x-transition:enter-start="login-notice-transition-enter-start"
                    x-transition:enter-end="login-notice-transition-enter-end"
                    x-transition:leave="login-notice-transition-leave"
                    x-transition:leave-start="login-notice-transition-leave-start"
                    x-transition:leave-end="login-notice-transition-leave-end"
                    x-cloak
                >
                    <span class="login-auth-error-icon" aria-hidden="true">
                        <svg data-login-icon="failed" @if($loginNotice !== 'failed') hidden @endif viewBox="0 0 24 24" fill="none">
                            <circle cx="12" cy="12" r="9" stroke="currentColor" stroke-width="1.8"/>
                            <path d="m9 9 6 6m0-6-6 6" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/>
                        </svg>
                        <svg data-login-icon="locked" @if($loginNotice !== 'locked') hidden @endif viewBox="0 0 24 24" fill="none">
                            <rect x="5" y="10" width="14" height="11" rx="2" stroke="currentColor" stroke-width="1.8"/>
                            <path d="M8 10V7a4 4 0 1 1 8 0v3m-4 4v3" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/>
                        </svg>
                        <svg data-login-icon="available" @if($loginNotice !== 'available') hidden @endif viewBox="0 0 24 24" fill="none">
                            <circle cx="12" cy="12" r="9" stroke="currentColor" stroke-width="1.8"/>
                            <path d="m8 12 2.5 2.5L16 9" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>
                        </svg>
                        <svg data-login-icon="unavailable" @if($loginNotice !== 'unavailable') hidden @endif viewBox="0 0 24 24" fill="none">
                            <path d="M12 3.5 21 20H3l9-16.5Z" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/>
                            <path d="M12 9v4m0 3h.01" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/>
                        </svg>
                    </span>
                    <div class="login-auth-error-copy">
                        <strong data-login-notice-title>{{ $loginNoticeTitle }}</strong>
                        @if($loginNoticeMessage)
                            <p data-login-notice-message>{{ $loginNoticeMessage }}</p>
                        @endif
                        @if($loginNotice === 'locked' && $lockoutRemainingSeconds > 0)
                            <div class="login-lockout-countdown" data-login-lockout-countdown data-remaining-seconds="{{ $lockoutRemainingSeconds }}" aria-live="off" aria-label="Time remaining in sign-in lockout">
                                <span>{{ $lockoutClock }}</span>
                            </div>
                            <p class="login-lockout-support" data-login-lockout-support>Please wait until the countdown finishes before trying again.</p>
                        @elseif(!$loginNotice && $errors->any())
                            <ul>
                                @foreach($errors->all() as $error)
                                    <li>{{ $error }}</li>
                                @endforeach
                            </ul>
                        @endif
                    </div>
                    <button type="button" @click="visible = false">Dismiss</button>
                </section>
            @endif

            <form method="POST" action="{{ route('login.store') }}" class="form-stack login-form" @submit="if (loginLocked) { $event.preventDefault(); return; } isSubmitting = true">
                @csrf
                <label for="login">Username or Email Address
                    <input id="login" type="text" name="login" value="{{ old('login', old('email', $loginValue)) }}" placeholder="Enter your username or email address" autocomplete="username" required autofocus @disabled($isLoginLocked) @if($errors->has('login') || $errors->has('email')) aria-describedby="login-errors" aria-invalid="true" @endif>
                </label>
                <label for="password">Password
                    <span class="password-control">
                        <input id="password" :type="showPassword ? 'text' : 'password'" name="password" placeholder="Enter your password" autocomplete="current-password" required @disabled($isLoginLocked) @if($errors->has('password')) aria-describedby="login-errors" aria-invalid="true" @endif>
                        <button type="button" class="password-toggle" @click="showPassword = !showPassword" @disabled($isLoginLocked) :disabled="loginLocked" :aria-label="showPassword ? 'Hide password' : 'Show password'" :aria-pressed="showPassword.toString()" x-text="showPassword ? 'Hide' : 'Show'"></button>
                    </span>
                </label>
                <div class="login-form-options">
                    <label class="checkbox-label login-remember"><input type="checkbox" name="remember" value="1" @checked(old('remember')) @disabled($isLoginLocked)> <span>Keep me signed in</span></label>
                    <a href="{{ route('password.request') }}" class="text-link">Forgot password?</a>
                </div>
                <button type="submit" class="button button-primary button-wide login-submit" data-login-submit @disabled($isLoginLocked) :disabled="isSubmitting || loginLocked" @if($isLoginLocked) aria-describedby="login-errors" @endif>
                    <span class="login-spinner" x-show="isSubmitting" aria-hidden="true"></span>
                    <span x-text="isSubmitting ? 'Signing in…' : 'Sign In'">Sign In</span>
                </button>
            </form>

            <div class="login-privacy">
                <svg aria-hidden="true" viewBox="0 0 24 24" fill="none">
                    <rect x="5" y="10" width="14" height="11" rx="2" stroke="currentColor" stroke-width="1.8"/>
                    <path d="M8 10V7a4 4 0 1 1 8 0v3M12 14v3" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/>
                </svg>
                <p>Authorized personnel only. Your access may be monitored for security and accountability.</p>
            </div>
        </section>
    </main>
    @if($loginNotice === 'locked' && $lockoutRemainingSeconds > 0)
        <script>
            (() => {
                const notice = document.querySelector('[data-login-notice]');
                const countdown = notice?.querySelector('[data-login-lockout-countdown]');
                if (!notice || !countdown) return;

                let seconds = Number(countdown.dataset.remainingSeconds);
                const timer = window.setInterval(() => {
                    seconds = Math.max(0, seconds - 1);
                    countdown.querySelector('span').textContent =
                        `${String(Math.floor(seconds / 60)).padStart(2, '0')}:${String(seconds % 60).padStart(2, '0')}`;

                    if (seconds === 0) {
                        window.clearInterval(timer);
                        window.location.reload();
                    }
                }, 1000);
            })();
        </script>
    @endif
</body>
</html>
