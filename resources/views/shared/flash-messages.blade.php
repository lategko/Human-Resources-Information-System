@php
    $showValidationErrors = $showValidationErrors ?? true;
    $flashNotices = collect([
        ['type' => 'success', 'title' => 'Welcome back!', 'message' => session('login_success')],
        ['type' => 'success', 'title' => 'Success', 'message' => session('success')],
        ['type' => 'warning', 'title' => 'Review required', 'message' => session('warning')],
        ['type' => 'error', 'title' => 'Unable to complete the request', 'message' => session('error')],
        ['type' => 'info', 'title' => 'Information', 'message' => session('info')],
        ['type' => 'info', 'title' => 'Account update', 'message' => session('status')],
    ])->filter(fn (array $notice) => is_string($notice['message']) && trim($notice['message']) !== '')
        ->unique('message')
        ->values();

    if ($showValidationErrors && $errors->any()) {
        $flashNotices->prepend([
            'type' => 'error',
            'title' => 'Please review the highlighted fields',
            'message' => null,
        ]);
    }
@endphp

@if($flashNotices->isNotEmpty())
    <div class="hris-flash-stack" data-hris-flash @if($showValidationErrors && $errors->any()) id="validation-errors" @endif>
        @foreach($flashNotices as $notice)
            <section class="hris-notice hris-notice-{{ $notice['type'] }} {{ $notice['title'] === 'Welcome back!' ? 'hris-login-success' : '' }}" role="{{ $notice['type'] === 'error' ? 'alert' : 'status' }}">
                @if($notice['title'] === 'Welcome back!')
                    <span class="hris-login-success-icon" aria-hidden="true"><i data-lucide="circle-check"></i></span>
                @endif
                <div class="hris-notice-copy">
                    <strong>{{ $notice['title'] }}</strong>
                    @if($notice['message'])
                        <p>{{ $notice['message'] }}</p>
                    @endif
                    @if($showValidationErrors && $notice['type'] === 'error' && $errors->any())
                        <ul>
                            @foreach($errors->all() as $error)
                                <li>{{ $error }}</li>
                            @endforeach
                        </ul>
                    @endif
                </div>
                <button type="button" class="hris-notice-dismiss" data-dismiss-notice aria-label="Dismiss notification">Dismiss</button>
            </section>
        @endforeach
    </div>
@endif
