<?php

namespace App\Notifications;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class PrivilegedLoginOtp extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly string $code)
    {
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $name = $notifiable instanceof User ? $notifiable->name : null;
        $viewData = [
            'code' => $this->code,
            'greeting' => filled($name) ? 'Hello, '.$name.'!' : 'Hello!',
            'label' => 'Login Verification Code',
            'heading' => 'Confirm Your Sign-In',
            'bodyMessage' => 'You requested to sign in to the Municipality of Camalaniugan Human Resource Information System.',
            'instruction' => 'To complete your sign-in, please enter the verification code below.',
            'securityNotice' => 'If you did not initiate this login attempt, please ignore this email.',
            'subject' => 'Camalaniugan HRIS | Login Verification Code',
        ];

        return (new MailMessage())
            ->subject($viewData['subject'])
            ->view('emails.auth.email-verification-otp', $viewData)
            ->text('emails.auth.email-verification-otp-text', $viewData);
    }
}
