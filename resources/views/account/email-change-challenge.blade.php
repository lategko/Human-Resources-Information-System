<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light">
    <title>Verify your new email · Camalaniugan HRIS</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="email-verification-page">
    @php
        $emailParts = explode('@', $pendingEmail, 2);
        $localPart = $emailParts[0] ?? '';
        $emailDomain = $emailParts[1] ?? '';
        $visibleCharacters = min(2, strlen($localPart));
        $maskedEmail = $emailDomain !== ''
            ? substr($localPart, 0, $visibleCharacters).str_repeat('*', max(3, strlen($localPart) - $visibleCharacters)).'@'.$emailDomain
            : $pendingEmail;
    @endphp

    <main class="email-verification-shell">
        <section class="verification-card email-change-verification-card" aria-labelledby="verification-title">
            <a class="verification-close" href="{{ $closeUrl }}" aria-label="Close email verification">
                <svg viewBox="0 0 24 24" fill="none" aria-hidden="true">
                    <path d="m6 6 12 12M18 6 6 18" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/>
                </svg>
            </a>

            <header class="verification-brand">
                <span class="verification-brand-accent" aria-hidden="true"></span>
                <img
                    class="verification-brand-logo"
                    src="{{ asset('image/hrislogo.webp') }}"
                    alt="Municipality of Camalaniugan seal"
                    width="48"
                    height="48"
                    decoding="async"
                >
                <div class="verification-brand-copy">
                    <p class="verification-municipality">Municipality of Camalaniugan</p>
                    <p class="verification-system">Human Resource Information System</p>
                </div>
            </header>

            <div class="verification-illustration" aria-hidden="true">
                <svg viewBox="0 0 160 120" fill="none">
                    <path d="M37 24h60l22 22v47H37V24Z" fill="#fff" stroke="#bfd4eb" stroke-width="3" stroke-linejoin="round"/>
                    <path d="M97 24v23h22" fill="#eaf3ff" stroke="#bfd4eb" stroke-width="3" stroke-linejoin="round"/>
                    <path d="M51 58h43M51 69h36M51 80h24" stroke="#9bb6d3" stroke-width="4" stroke-linecap="round"/>
                    <path d="M24 54 80 91l56-37v39a9 9 0 0 1-9 9H33a9 9 0 0 1-9-9V54Z" fill="#dcecff" stroke="#2b67a5" stroke-width="3" stroke-linejoin="round"/>
                    <path d="m25 55 55 38 55-38" stroke="#2b67a5" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"/>
                    <circle cx="119" cy="35" r="17" fill="#f3bd4b" stroke="#fff" stroke-width="4"/>
                    <path d="m111.5 35 5 5 10-11" stroke="#17324d" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"/>
                </svg>
            </div>

            <p class="verification-eyebrow">Email address update</p>
            <h1 id="verification-title">Check Your Email</h1>
            <p class="verification-intro">We've sent a verification code to your email address. Please enter the code below to continue.</p>

            <div class="verification-address">
                <div class="verification-address-details">
                    <span>Verification code sent to</span>
                    <strong>{{ $maskedEmail }}</strong>
                </div>
                <a class="verification-change-email" href="{{ $changeEmailUrl }}">Change Email</a>
            </div>

            @if(session('status') || session('success'))
                <div class="verification-feedback verification-feedback-success" role="status" aria-live="polite">
                    {{ session('status') ?? session('success') }}
                </div>
            @endif

            @if($errors->any())
                <div class="verification-feedback verification-feedback-error" role="alert">
                    @foreach($errors->all() as $error)
                        <p>{{ $error }}</p>
                    @endforeach
                </div>
            @endif

            <form method="POST" action="{{ route('account.profile.email-change.verify') }}" class="verification-form" data-email-verification-form>
                @csrf
                <p class="verification-field-label" id="verification-code-label">Enter your six-digit verification code</p>

                <div class="verification-otp-grid" data-otp-inputs role="group" aria-labelledby="verification-code-label" aria-describedby="verification-code-help" hidden>
                    @for($digit = 1; $digit <= 6; $digit++)
                        <input
                            class="verification-otp-digit"
                            type="text"
                            inputmode="numeric"
                            pattern="[0-9]*"
                            maxlength="{{ $digit === 1 ? 6 : 1 }}"
                            autocomplete="{{ $digit === 1 ? 'one-time-code' : 'off' }}"
                            aria-label="Digit {{ $digit }} of 6"
                            aria-required="true"
                            data-otp-digit
                        >
                    @endfor
                </div>

                <label class="verification-fallback-label" for="verification-code" data-otp-fallback-label>Six-digit verification code</label>
                <input
                    class="verification-code-fallback"
                    id="verification-code"
                    type="text"
                    name="code"
                    value=""
                    inputmode="numeric"
                    autocomplete="one-time-code"
                    maxlength="6"
                    pattern="[0-9]{6}"
                    required
                    data-otp-code
                >
                <p class="verification-code-help" id="verification-code-help">The code expires in 10 minutes and can only be used once.</p>
                <p class="verification-client-error" data-otp-client-error role="alert" hidden></p>

                <button type="submit" class="verification-primary-button">Verify Email Address</button>
            </form>

            <form
                method="POST"
                action="{{ route('account.profile.email-change.resend') }}"
                class="verification-resend-form verification-resend-compact"
                data-email-otp-resend
                data-compact-countdown="true"
                data-cooldown-seconds="{{ max(0, (int) $resendCooldownSeconds) }}"
            >
                @csrf
                <button type="submit" class="verification-resend-button" data-resend-button @disabled($resendCooldownSeconds > 0)>
                    Resend code
                </button>
                <p class="verification-countdown" role="timer" aria-live="off">
                    Resend code <span aria-hidden="true">—</span>
                    <span data-resend-countdown>
                        @if($resendCooldownSeconds > 0)
                            {{ $resendCooldownSeconds > 60 ? floor($resendCooldownSeconds / 60).' min '.($resendCooldownSeconds % 60).' sec.' : $resendCooldownSeconds.' sec.' }}
                        @else
                            available now
                        @endif
                    </span>
                </p>
            </form>

            <aside class="verification-security-note">
                <strong>Your current email remains active</strong>
                <p>We will update your account email only after this code is verified. For your security, verification codes are single-use.</p>
            </aside>
        </section>

        <footer class="verification-footer">
            Municipality of Camalaniugan <span aria-hidden="true">·</span> Human Resource Information System
        </footer>
    </main>
</body>
</html>
