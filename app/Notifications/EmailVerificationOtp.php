<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class EmailVerificationOtp extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly string $code,
        public readonly string $purpose = 'change',
        public readonly ?string $recipientName = null,
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $isPasswordChange = $this->purpose === 'password-change';
        $viewData = [
            'code' => $this->code,
            'greeting' => filled($this->recipientName) ? 'Hello, '.$this->recipientName.'!' : 'Hello!',
            'label' => $isPasswordChange ? 'Password Change Verification Code' : 'Email Verification Code',
            'heading' => $isPasswordChange ? 'Confirm Your Password Change' : 'Verify Your Email Address',
            'bodyMessage' => $isPasswordChange
                ? 'You requested a password change for your Municipality of Camalaniugan Human Resource Information System account.'
                : ($this->purpose === 'initial'
                    ? 'Thank you for registering your email address with the Municipality of Camalaniugan Human Resource Information System.'
                    : 'You requested an update to the email address registered to your Municipality of Camalaniugan Human Resource Information System account.'),
            'instruction' => $isPasswordChange
                ? 'To authorize this password change, please enter the verification code below.'
                : 'To complete the email verification process, please enter the verification code below.',
            'securityNotice' => $isPasswordChange
                ? 'If you did not request this password change, you may safely ignore this email. Your current password will remain active until verification succeeds.'
                : 'If you did not request this verification code, you may safely ignore this email.',
            'subject' => $isPasswordChange
                ? 'Camalaniugan HRIS | Confirm Your Password Change'
                : 'Camalaniugan HRIS | Verify Your Email Address',
        ];

        return (new MailMessage())
            ->subject($viewData['subject'])
            ->view('emails.auth.email-verification-otp', $viewData)
            ->text('emails.auth.email-verification-otp-text', $viewData);
    }
}
