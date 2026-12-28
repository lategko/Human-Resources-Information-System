<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Employee;
use App\Models\User;
use App\Notifications\EmailVerificationOtp;
use App\Notifications\PrivilegedLoginOtp;
use App\Services\EmployeeUsernameGenerator;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class UsernameAuthenticationTest extends TestCase
{
    use RefreshDatabase;

    public function test_existing_administrator_can_sign_in_with_normalized_email_and_employee_with_username(): void
    {
        Notification::fake();
        $admin = $this->createUser('ADMIN@EXAMPLE.TEST', null, 'admin');
        $employee = $this->createUser(null, 'Juan.DelaCruz', 'employee');

        $this->post(route('login.store'), [
            'login' => '  ADMIN@EXAMPLE.TEST ',
            'password' => 'SecurePassword123!',
        ])->assertRedirect(route('mfa.verify'));
        $this->assertGuest();
        $this->get(route('dashboard'))->assertRedirect(route('login'));

        Notification::assertSentTo($admin, PrivilegedLoginOtp::class);
        $otp = null;
        Notification::sent($admin, PrivilegedLoginOtp::class, function ($notification) use (&$otp): bool {
            $otp = $notification->code;

            return true;
        });
        $this->post(route('mfa.verify.store'), ['code' => $otp])
            ->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($admin);
        $this->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Welcome back!')
            ->assertSee('Your credentials have been verified. Redirecting you to your dashboard...');

        $this->post(route('logout'));
        $this->post(route('login.store'), [
            'login' => 'JUAN.DELACRUZ',
            'password' => 'SecurePassword123!',
        ])->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($employee);
    }

    public function test_local_admin_mfa_otp_is_sent_synchronously_and_completes_login(): void
    {
        app()->detectEnvironment(fn () => 'local');
        $this->withoutMiddleware(ValidateCsrfToken::class);
        Queue::fake();
        Notification::fake();
        $admin = $this->createUser('local-mfa@example.test', 'local.mfa', 'admin');

        $this->post(route('login.store'), [
            'login' => $admin->username,
            'password' => 'SecurePassword123!',
        ])->assertRedirect(route('mfa.verify'));
        $this->assertGuest();
        Notification::assertSentTo($admin, PrivilegedLoginOtp::class);
        Queue::assertNothingPushed();

        $otp = null;
        Notification::sent($admin, PrivilegedLoginOtp::class, function ($notification) use (&$otp, $admin): bool {
            $otp = $notification->code;
            $mail = $notification->toMail($admin);

            $this->assertMatchesRegularExpression('/^\d{6}$/', $otp);
            $this->assertSame('Camalaniugan HRIS | Login Verification Code', $mail->subject);
            $html = view($mail->view['html'], $mail->viewData)->render();
            $text = view($mail->view['text'], $mail->viewData)->render();
            $this->assertStringContainsString('Confirm Your Sign-In', $html);
            $this->assertStringContainsString($otp, $html);
            $this->assertStringContainsString('expires in 10 minutes and can only be used once', $html);
            $this->assertStringContainsString('If you did not initiate this login attempt', $html);
            $this->assertStringContainsString($otp, $text);

            return true;
        });
        $this->post(route('mfa.verify.store'), ['code' => $otp])
            ->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($admin);
    }

    public function test_unverified_admin_can_complete_mfa_without_initial_email_verification(): void
    {
        app()->detectEnvironment(fn () => 'local');
        $this->withoutMiddleware(ValidateCsrfToken::class);
        Queue::fake();
        Notification::fake();
        $admin = $this->createUser('initial-admin@example.test', 'initial.admin', 'admin');
        $admin->forceFill(['email_verified_at' => null])->save();

        $this->post(route('login.store'), [
            'login' => $admin->username,
            'password' => 'IncorrectPassword123!',
        ])->assertSessionHasErrors('login');
        Notification::assertNothingSent();
        $this->assertNull($admin->fresh()->email_verified_at);

        $this->travel(30)->seconds();
        $this->post(route('login.store'), [
            'login' => $admin->username,
            'password' => 'SecurePassword123!',
            'remember' => true,
        ])->assertRedirect(route('mfa.verify'));
        $this->assertGuest();
        $this->assertNull($admin->fresh()->email_verified_at);
        $this->get(route('dashboard'))->assertRedirect(route('login'));
        Notification::assertNotSentTo($admin, EmailVerificationOtp::class);
        $mfaCode = null;
        Notification::sent($admin, PrivilegedLoginOtp::class, function ($notification) use (&$mfaCode): bool {
            $mfaCode = $notification->code;

            return true;
        });
        $this->assertIsString($mfaCode);
        $this->assertMatchesRegularExpression('/^\d{6}$/', $mfaCode);
        Queue::assertNothingPushed();
        $this->assertSame(1, (int) DB::table('login_attempts')->value('failed_attempts'));

        $this->post(route('mfa.verify.store'), ['code' => '000000'])
            ->assertSessionHasErrors('code');
        $this->assertDatabaseHas('audit_logs', ['action' => 'auth.login_failed']);
        $this->post(route('mfa.verify.store'), ['code' => $mfaCode])
            ->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($admin);
        $this->assertNull($admin->fresh()->email_verified_at);
        $this->assertSame(0, (int) DB::table('login_attempts')->value('failed_attempts'));
    }

    public function test_unverified_privileged_login_mfa_code_expires_after_ten_minutes(): void
    {
        Notification::fake();
        $admin = $this->createUser('expired-initial-admin@example.test', 'expired.initial.admin', 'admin');
        $admin->forceFill(['email_verified_at' => null])->save();

        $this->post(route('login.store'), [
            'login' => $admin->username,
            'password' => 'SecurePassword123!',
        ])->assertRedirect(route('mfa.verify'));

        $this->travel(11)->minutes();
        $this->post(route('mfa.verify.store'), ['code' => '123456'])
            ->assertSessionHasErrors('code');

        $this->assertGuest();
        $this->assertNull($admin->fresh()->email_verified_at);
        $this->get(route('dashboard'))->assertRedirect(route('login'));
    }

    public function test_unverified_imported_employee_can_log_in_without_initial_email_verification(): void
    {
        Notification::fake();
        $employee = $this->createUser('imported.employee@example.test', 'imported.employee', 'employee');
        $employee->forceFill(['email_verified_at' => null])->save();

        $this->post(route('login.store'), [
            'login' => $employee->email,
            'password' => 'SecurePassword123!',
        ])->assertRedirect(route('dashboard'));

        $this->assertAuthenticatedAs($employee);
        $this->assertNull($employee->fresh()->email_verified_at);
        Notification::assertNothingSent();
    }

    public function test_unverified_mayor_and_office_head_can_sign_in_after_mfa(): void
    {
        Notification::fake();

        foreach (['mayor', 'office_head'] as $role) {
            $user = $this->createUser($role.'-unverified@example.test', $role.'.unverified', $role);
            $user->forceFill(['email_verified_at' => null])->save();

            $this->post(route('login.store'), [
                'login' => $user->email,
                'password' => 'SecurePassword123!',
            ])->assertRedirect(route('mfa.verify'));

            $this->assertGuest();
            Notification::assertSentTo($user, PrivilegedLoginOtp::class);
            $code = null;
            Notification::sent($user, PrivilegedLoginOtp::class, function ($notification) use (&$code): bool {
                $code = $notification->code;

                return true;
            });
            $this->post(route('mfa.verify.store'), ['code' => $code])
                ->assertRedirect(route('dashboard'));
            $this->assertAuthenticatedAs($user);
            $this->assertNull($user->fresh()->email_verified_at);
            $this->post(route('logout'));
        }
    }

    public function test_first_login_requires_setup_and_prevents_employee_data_or_permission_changes(): void
    {
        Notification::fake();
        $user = $this->createUser(null, 'juan.delacruz', 'employee', [
            'must_change_password' => true,
            'account_setup_completed' => false,
        ]);
        $department = Department::create(['name' => 'HR Controlled Office']);
        $employee = Employee::create([
            'user_id' => $user->id,
            'department_id' => $department->id,
            'employee_no' => 'EMP-SETUP-1',
            'first_name' => 'Juan',
            'last_name' => 'Dela Cruz',
        ]);

        $this->post(route('login.store'), [
            'login' => $user->username,
            'password' => 'SecurePassword123!',
        ])->assertRedirect(route('account.setup'));
        $this->get(route('dashboard'))->assertRedirect(route('account.setup'));

        $setupData = [
            'username' => 'juan.delacruz.1',
            'email' => 'juan.delacruz@example.test',
            'current_password' => 'SecurePassword123!',
            'new_password' => 'NewSecurePassword123!',
            'new_password_confirmation' => 'NewSecurePassword123!',
            'contact_number' => '09171234567',
            'address' => 'Camalaniugan',
            'role' => 'admin',
            'department_id' => 999,
            'employee_no' => 'TAMPERED',
        ];
        $this->put(route('account.setup.update'), $setupData)
            ->assertRedirect(route('account.profile.email-change.challenge'));
        $this->assertTrue(Hash::check('SecurePassword123!', $user->fresh()->password));

        $emailCode = null;
        Notification::assertSentOnDemand(EmailVerificationOtp::class, function ($notification, $channels, $notifiable) use (&$emailCode): bool {
            if (($notifiable->routes['mail'] ?? null) !== 'juan.delacruz@example.test' || $notification->purpose !== 'change') {
                return false;
            }

            $emailCode = $notification->code;

            return true;
        });
        $this->post(route('account.profile.email-change.verify'), ['code' => $emailCode])
            ->assertRedirect(route('account.profile.edit'));
        $this->put(route('account.setup.update'), $setupData)
            ->assertRedirect(route('account.setup'));

        $passwordCode = null;
        Notification::assertSentOnDemand(EmailVerificationOtp::class, function ($notification, $channels, $notifiable) use (&$passwordCode): bool {
            if (($notifiable->routes['mail'] ?? null) !== 'juan.delacruz@example.test' || $notification->purpose !== 'password-change') {
                return false;
            }

            $passwordCode = $notification->code;

            return true;
        });
        $this->assertTrue(Hash::check('SecurePassword123!', $user->fresh()->password));
        $this->post(route('account.profile.password.verify'), ['code' => $passwordCode])
            ->assertRedirect(route('dashboard'));

        $user->refresh();
        $this->assertSame('juan.delacruz@example.test', $user->email);
        $this->assertNotNull($user->email_verified_at);
        $this->assertSame('juan.delacruz.1', $user->username);
        $this->assertSame('employee', $user->role);
        $this->assertFalse($user->must_change_password);
        $this->assertTrue($user->account_setup_completed);
        $this->assertTrue(Hash::check('NewSecurePassword123!', $user->password));
        $this->assertSame('EMP-SETUP-1', $employee->fresh()->employee_no);
        $this->assertSame($department->id, $employee->fresh()->department_id);
        $this->assertSame('09171234567', $employee->fresh()->contact_number);
    }

    public function test_admin_is_exempt_from_first_login_setup_and_keeps_profile_access(): void
    {
        $admin = $this->createUser('hr-admin@example.test', null, 'admin', [
            'must_change_password' => true,
            'account_setup_completed' => false,
            'mfa_recovery_codes' => [Hash::make('HRIS-ADMINRECOVERY')],
        ]);

        $this->post(route('login.store'), [
            'login' => $admin->email,
            'password' => 'SecurePassword123!',
        ])->assertRedirect(route('mfa.verify'));
        $this->post(route('mfa.verify.store'), [
            'code' => 'HRIS-ADMINRECOVERY',
        ])->assertRedirect(route('dashboard'));

        $this->get(route('account.setup'))->assertRedirect(route('dashboard'));
        $this->get(route('account.profile'))->assertOk();
        $this->get(route('account.profile.edit'))->assertOk();
    }

    public function test_completed_non_admin_accounts_cannot_use_the_setup_endpoint(): void
    {
        $user = $this->createUser('completed@example.test', 'completed.user', 'employee', [
            'must_change_password' => false,
            'account_setup_completed' => true,
        ]);

        $this->actingAs($user);
        $this->get(route('account.setup'))->assertRedirect(route('account.profile.edit'));
        $this->put(route('account.setup.update'), [
            'username' => 'changed.username',
            'email' => 'changed@example.test',
            'contact_number' => '09170000000',
            'address' => 'Changed address',
            'current_password' => 'SecurePassword123!',
        ])->assertRedirect(route('account.profile.edit'));

        $user->refresh();
        $this->assertSame('completed.user', $user->username);
        $this->assertSame('completed@example.test', $user->email);
        $this->assertTrue(Hash::check('SecurePassword123!', $user->password));
    }

    public function test_incomplete_account_requires_current_password_for_setup_credentials(): void
    {
        $user = $this->createUser('incomplete@example.test', 'incomplete.user', 'employee', [
            'must_change_password' => false,
            'account_setup_completed' => false,
        ]);

        $this->actingAs($user);
        $this->put(route('account.setup.update'), [
            'username' => 'changed.incomplete',
            'email' => 'changed.incomplete@example.test',
            'contact_number' => '09170000001',
            'address' => 'Incomplete address',
        ])->assertSessionHasErrors('current_password');

        $user->refresh();
        $this->assertSame('incomplete.user', $user->username);
        $this->assertSame('incomplete@example.test', $user->email);
    }

    public function test_employee_email_addition_is_verified_by_otp_before_saving(): void
    {
        Notification::fake();
        $user = $this->createUser(null, 'employee.profile', 'employee');
        $user->forceFill(['email_verified_at' => null])->save();
        $department = Department::create(['name' => 'Profile Office']);
        Employee::create([
            'user_id' => $user->id,
            'department_id' => $department->id,
            'employee_no' => 'EMP-PROFILE-1',
            'first_name' => 'Profile',
            'last_name' => 'Employee',
        ]);

        $this->actingAs($user)->put(route('account.profile.update'), [
            'username' => 'Employee.Profile',
            'current_password' => 'SecurePassword123!',
            'email' => 'NEW.Employee@Example.Test',
            'contact_number' => '09170000000',
            'address' => 'Municipality',
            'role' => 'admin',
            'department_id' => 999,
        ])->assertRedirect(route('account.profile.email-change.challenge'));

        $user->refresh();
        $this->assertSame('employee.profile', $user->username);
        $this->assertNull($user->email);
        $this->assertNull($user->email_verified_at);
        $code = null;
        Notification::assertSentOnDemand(EmailVerificationOtp::class, function ($notification, $channels, $notifiable) use (&$code): bool {
            if (($notifiable->routes['mail'] ?? null) !== 'new.employee@example.test') {
                return false;
            }

            $code = $notification->code;

            return true;
        });
        $this->post(route('account.profile.email-change.verify'), ['code' => $code])
            ->assertRedirect(route('account.profile.edit'));
        $this->assertSame('new.employee@example.test', $user->fresh()->email);
        $this->assertNotNull($user->fresh()->email_verified_at);
        $this->assertSame('employee', $user->fresh()->role);

        $this->post(route('logout'));
        $this->post(route('login.store'), [
            'login' => 'NEW.EMPLOYEE@EXAMPLE.TEST',
            'password' => 'SecurePassword123!',
        ])->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($user);
    }

    public function test_inactive_accounts_cannot_sign_in_with_username_or_email(): void
    {
        $user = $this->createUser('inactive@example.test', 'inactive.user', 'employee', ['is_active' => false]);

        foreach ([$user->username, $user->email] as $login) {
            $this->post(route('login.store'), [
                'login' => $login,
                'password' => 'SecurePassword123!',
            ])->assertSessionHasErrors('login');
            $this->assertGuest();
        }

        $this->get(route('login'))
            ->assertSee('Sign-in unavailable')
            ->assertSee('Your account is currently unavailable. Please contact your HR administrator for assistance.')
            ->assertDontSee('inactive or restricted');
    }

    public function test_mayor_and_office_head_require_mfa_and_employee_does_not(): void
    {
        Notification::fake();

        foreach (['mayor', 'office_head'] as $role) {
            $user = $this->createUser($role.'@example.test', $role.'.user', $role);

            $this->post(route('login.store'), [
                'login' => $user->email,
                'password' => 'SecurePassword123!',
            ])->assertRedirect(route('mfa.verify'));
            $this->assertGuest();
            $this->get(route('dashboard'))->assertRedirect(route('login'));

            Notification::assertSentTo($user, PrivilegedLoginOtp::class);

            $otp = null;
            Notification::sent($user, PrivilegedLoginOtp::class, function ($notification) use (&$otp): bool {
                $otp = $notification->code;

                return true;
            });
            $this->post(route('mfa.verify.store'), ['code' => $otp])
                ->assertRedirect(route('dashboard'));
            $this->assertAuthenticatedAs($user);
            $this->post(route('logout'));
        }

        $employee = $this->createUser('employee@example.test', 'employee.user', 'employee');
        $this->post(route('login.store'), [
            'login' => $employee->email,
            'password' => 'SecurePassword123!',
        ])->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($employee);
    }

    public function test_privileged_login_can_resend_mfa_code_after_cooldown_without_resetting_failed_attempts(): void
    {
        Notification::fake();
        $admin = $this->createUser('mfa-resend@example.test', 'mfa.resend', 'admin');

        $this->post(route('login.store'), [
            'login' => $admin->email,
            'password' => 'SecurePassword123!',
        ])->assertRedirect(route('mfa.verify'));

        $codes = [];
        Notification::sent($admin, PrivilegedLoginOtp::class, function ($notification) use (&$codes): bool {
            $codes[] = $notification->code;

            return true;
        });
        $this->assertCount(1, $codes);
        $firstCode = $codes[0];

        $challengePage = $this->get(route('mfa.verify'));
        $challengePage
            ->assertOk()
            ->assertSee(route('mfa.verify.resend'), false)
            ->assertSee('data-email-otp-resend', false);
        $this->assertMatchesRegularExpression('/data-cooldown-seconds="[1-9][0-9]*"/', $challengePage->getContent());

        $this->withSession(['hris.mfa.attempts' => 2])
            ->post(route('mfa.verify.resend'))
            ->assertSessionHasErrors('code')
            ->assertSessionHas('hris.mfa.attempts', 2);

        $this->travel(61)->seconds();
        $this->post(route('mfa.verify.resend'))
            ->assertRedirect(route('mfa.verify'))
            ->assertSessionHas('status')
            ->assertSessionHas('hris.mfa.attempts', 2);

        $codes = [];
        Notification::sent($admin, PrivilegedLoginOtp::class, function ($notification) use (&$codes): bool {
            $codes[] = $notification->code;

            return true;
        });
        $this->assertCount(2, $codes);
        $latestCode = $codes[1];
        $this->assertNotSame($firstCode, $latestCode);

        $this->post(route('mfa.verify.store'), ['code' => $firstCode])
            ->assertSessionHasErrors('code');
        $this->post(route('mfa.verify.store'), ['code' => $latestCode])
            ->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($admin);
    }

    public function test_mfa_attempt_limit_locks_the_challenge(): void
    {
        Notification::fake();
        $admin = $this->createUser('mfa-limit@example.test', 'mfa.limit', 'admin');

        $this->post(route('login.store'), [
            'login' => $admin->email,
            'password' => 'SecurePassword123!',
        ])->assertRedirect(route('mfa.verify'));

        for ($attempt = 0; $attempt < 4; $attempt++) {
            $this->post(route('mfa.verify.store'), ['code' => '000000'])
                ->assertSessionHasErrors('code');
        }

        $this->post(route('mfa.verify.store'), ['code' => '000000'])
            ->assertSessionHasErrors(['code' => 'Too many verification attempts. Please sign in again.']);
        $this->assertGuest();
        $this->get(route('mfa.verify'))->assertRedirect(route('login'));
    }

    public function test_mfa_code_expiration_and_successful_reuse_are_rejected(): void
    {
        Notification::fake();
        $admin = $this->createUser('mfa-reuse@example.test', 'mfa.reuse', 'admin');

        $this->post(route('login.store'), [
            'login' => $admin->email,
            'password' => 'SecurePassword123!',
        ])->assertRedirect(route('mfa.verify'));

        $otp = null;
        Notification::sent($admin, PrivilegedLoginOtp::class, function ($notification) use (&$otp): bool {
            $otp = $notification->code;

            return true;
        });
        Cache::forget('hris:mfa:otp:'.$admin->id);
        $this->post(route('mfa.verify.store'), ['code' => $otp])
            ->assertSessionHasErrors('code');
        $this->assertGuest();

        $this->post(route('login.store'), [
            'login' => $admin->email,
            'password' => 'SecurePassword123!',
        ])->assertRedirect(route('mfa.verify'));

        Notification::sent($admin, PrivilegedLoginOtp::class, function ($notification) use (&$otp): bool {
            $otp = $notification->code;

            return true;
        });
        $this->post(route('mfa.verify.store'), ['code' => $otp])
            ->assertRedirect(route('dashboard'));
        $this->post(route('logout'));
        $this->post(route('mfa.verify.store'), ['code' => $otp])
            ->assertRedirect();
        $this->assertGuest();
    }

    public function test_recovery_code_is_single_use(): void
    {
        Notification::fake();
        $admin = $this->createUser('mfa-recovery@example.test', 'mfa.recovery', 'admin');
        $recoveryCode = 'HRIS-SINGLEUSE';
        $admin->update(['mfa_recovery_codes' => [Hash::make($recoveryCode)]]);

        $this->post(route('login.store'), [
            'login' => $admin->email,
            'password' => 'SecurePassword123!',
        ])->assertRedirect(route('mfa.verify'));
        $this->post(route('mfa.verify.store'), ['code' => $recoveryCode])
            ->assertRedirect(route('dashboard'));

        $this->post(route('logout'));
        $admin->refresh();
        $this->assertSame([], $admin->mfa_recovery_codes);
        $this->post(route('login.store'), [
            'login' => $admin->email,
            'password' => 'SecurePassword123!',
        ])->assertRedirect(route('mfa.verify'));
        $this->post(route('mfa.verify.store'), ['code' => $recoveryCode])
            ->assertSessionHasErrors('code');
        $this->assertGuest();
    }

    public function test_hr_can_create_an_employee_account_and_send_a_secure_activation_link(): void
    {
        Notification::fake();
        $admin = $this->createUser('hr@example.test', null, 'admin');
        $department = Department::create(['name' => 'Account Office']);
        $employee = Employee::create([
            'department_id' => $department->id,
            'employee_no' => 'EMP-ACCOUNT-1',
            'first_name' => 'Maria',
            'middle_name' => 'Luz',
            'last_name' => 'Santos',
            'employment_status' => 'Active',
        ]);
        $this->actingAs($admin)
            ->get(route('users.index', ['search' => 'EMP-ACCOUNT-1']))
            ->assertOk()
            ->assertSee('Employees without linked accounts')
            ->assertSee('Create account');

        $this->post(route('users.store'), [
            'role' => 'employee',
            'employee_id' => $employee->id,
            'email' => 'Maria.Santos@example.test',
            'is_active' => 1,
        ])->assertRedirect(route('users.index'));

        $user = $employee->fresh()->user;
        $this->assertSame('maria.luz.santos', $user->username);
        $this->assertSame('maria.santos@example.test', $user->email);
        $this->assertTrue($user->must_change_password);
        $this->assertFalse($user->account_setup_completed);
        $this->assertFalse(Hash::check('password', $user->password));
        Notification::assertSentTo($user, ResetPassword::class);

        $this->post(route('users.activation-link', $user))
            ->assertRedirect();
        Notification::assertSentTo($user, ResetPassword::class);
    }

    public function test_hr_can_reveal_a_one_time_temporary_password_without_persisting_plaintext(): void
    {
        $admin = $this->createUser('hr@example.test', 'hr.admin', 'admin');
        $user = $this->createUser(null, 'employee.no.email', 'employee', [
            'must_change_password' => true,
            'account_setup_completed' => false,
        ]);
        $department = Department::create(['name' => 'Temporary Credential Office']);
        Employee::create([
            'user_id' => $user->id,
            'department_id' => $department->id,
            'employee_no' => 'EMP-TEMP-1',
            'first_name' => 'Temporary',
            'last_name' => 'Employee',
        ]);

        $response = $this->actingAs($admin)
            ->post(route('users.temporary-credential', $user));

        $response->assertOk()
            ->assertHeader('Cache-Control', 'max-age=0, no-store, private')
            ->assertViewHas('temporaryPassword', function (string $temporaryPassword) use ($user): bool {
                $this->assertGreaterThanOrEqual(32, strlen($temporaryPassword));
                $this->assertTrue(Hash::check($temporaryPassword, $user->fresh()->password));

                return true;
            });

        $user->refresh();
        $this->assertTrue($user->must_change_password);
        $this->assertFalse($user->account_setup_completed);
        $this->assertSame('employee', $user->role);
    }

    public function test_temporary_credentials_cannot_be_generated_for_non_employee_accounts(): void
    {
        $admin = $this->createUser('hr@example.test', 'hr.admin', 'admin');
        $otherAdmin = $this->createUser('another-admin@example.test', 'another.admin', 'admin');
        $originalPassword = $otherAdmin->password;

        $this->actingAs($admin)
            ->post(route('users.temporary-credential', $otherAdmin))
            ->assertForbidden();

        $this->assertSame($originalPassword, $otherAdmin->fresh()->password);
    }

    public function test_username_generation_appends_employee_number_for_duplicate_names(): void
    {
        $this->createUser(null, 'juan.delacruz', 'employee');

        $username = app(EmployeeUsernameGenerator::class)
            ->generate('Juan Dela Cruz', 'EMP-001');

        $this->assertSame('juan.delacruz2', $username);
    }

    public function test_username_generation_preserves_middle_names_and_suffixes(): void
    {
        $username = app(EmployeeUsernameGenerator::class)->generateForNameParts(
            'Juan',
            'M.',
            'Dela Cruz',
            'Jr.',
            'EMP-002'
        );

        $this->assertSame('juan.m.delacruz.jr', $username);
    }

    public function test_administrator_cannot_create_a_second_system_administrator(): void
    {
        $admin = $this->createUser('hr-admin@example.test', 'hr.admin', 'admin');

        $this->actingAs($admin)->post(route('users.store'), [
            'name' => 'Second Administrator',
            'first_name' => 'Second',
            'last_name' => 'Administrator',
            'email' => 'second.admin@example.test',
            'username' => 'second.admin',
            'role' => 'admin',
            'password' => 'SecurePassword123!',
            'password_confirmation' => 'SecurePassword123!',
            'is_active' => 1,
        ])->assertSessionHasErrors('role');

        $this->assertDatabaseCount('users', 1);
        $this->assertSame(1, User::query()->where('role', 'admin')->count());
    }

    public function test_duplicate_usernames_and_emails_are_rejected_after_normalization(): void
    {
        $user = $this->createUser('used@example.test', 'used.name', 'employee');
        $other = $this->createUser(null, 'other.name', 'employee');

        $this->actingAs($other)->put(route('account.profile.update'), [
            'username' => 'USED.NAME',
            'email' => 'USED@EXAMPLE.TEST',
            'current_password' => 'SecurePassword123!',
        ])->assertSessionHasErrors(['username', 'email']);
        $this->assertSame('other.name', $other->fresh()->username);
        $this->assertNull($other->fresh()->email);
        $this->assertSame('used.name', $user->fresh()->username);
    }

    public function test_legacy_personal_contact_route_cannot_change_hr_employee_email(): void
    {
        $user = $this->createUser('employee@example.test', 'contact.employee', 'employee');
        $department = Department::create(['name' => 'Contact Office']);
        $employee = Employee::create([
            'user_id' => $user->id,
            'department_id' => $department->id,
            'employee_no' => 'EMP-CONTACT-1',
            'first_name' => 'Contact',
            'last_name' => 'Employee',
            'email' => 'hr-record@example.test',
        ]);

        $this->actingAs($user)->put(route('my-profile.update'), [
            'email' => 'unverified@example.test',
            'contact_number' => '09171111111',
        ])->assertRedirect();

        $this->assertSame('hr-record@example.test', $employee->fresh()->email);
        $this->assertSame('09171111111', $employee->fresh()->contact_number);
    }

    private function createUser(?string $email, ?string $username, string $role, array $extra = []): User
    {
        $user = User::create([
            'name' => ucfirst($role).' Test Account',
            'email' => $email,
            'username' => $username,
            'password' => 'SecurePassword123!',
            'role' => $role,
            'is_active' => true,
            ...$extra,
        ]);
        $user->forceFill(['email_verified_at' => now()])->save();

        return $user;
    }
}
