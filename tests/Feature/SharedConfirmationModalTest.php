<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SharedConfirmationModalTest extends TestCase
{
    use RefreshDatabase;

    public function test_authenticated_pages_render_sweetalert_confirmation_hooks_for_department_changes(): void
    {
        $admin = User::factory()->create([
            'role' => 'admin',
            'is_active' => true,
            'account_setup_completed' => true,
        ]);

        $this->actingAs($admin)
            ->get(route('departments.index'))
            ->assertOk()
            ->assertDontSee('<dialog', false)
            ->assertDontSee('data-hris-modal', false)
            ->assertSee('data-confirm-title="Add Department?"', false)
            ->assertSee('data-confirm-title="Save Department Changes?"', false);
    }

    public function test_both_logout_controls_render_a_confirmation_prompt(): void
    {
        $admin = User::factory()->create([
            'role' => 'admin',
            'is_active' => true,
            'account_setup_completed' => true,
        ]);

        $response = $this->actingAs($admin)
            ->get(route('departments.index'))
            ->assertOk()
            ->assertSee('data-confirm-type="warning"', false)
            ->assertSee('data-confirm-title="Sign out?"', false)
            ->assertSee('data-confirm-message="Are you sure you want to sign out?"', false)
            ->assertSee('data-confirm-text="Sign out"', false);

        $this->assertSame(2, substr_count($response->getContent(), 'data-confirm-title="Sign out?"'));
    }

    public function test_password_recovery_pages_use_the_shared_flash_notice(): void
    {
        $this->withSession(['status' => 'Password link sent.'])
            ->get(route('password.request'))
            ->assertOk()
            ->assertSee('data-hris-flash', false)
            ->assertSee('Password link sent.');
    }

    public function test_temporary_password_setup_uses_the_shared_warning_confirmation(): void
    {
        $user = User::factory()->create([
            'role' => 'employee',
            'is_active' => true,
            'must_change_password' => true,
            'account_setup_completed' => false,
        ]);

        $response = $this->actingAs($user)
            ->get(route('account.setup'))
            ->assertOk()
            ->assertSee('data-confirm-type="warning"', false)
            ->assertSee('data-confirm-title="Change Password and Continue?"', false)
            ->assertSee('data-confirm-text="Request Security Code"', false)
            ->assertSee('A security code will be sent to your registered email', false)
            ->assertSee('your password will change only after verification.', false)
            ->assertDontSee('<dialog', false);

        $this->assertStringNotContainsString('data-hris-modal', $response->getContent());
    }

    public function test_sweetalert_notifications_and_dialogs_use_centered_modal_positioning(): void
    {
        $javascript = file_get_contents(resource_path('js/app.js'));
        $stylesheet = file_get_contents(resource_path('css/app.css'));

        $this->assertIsString($javascript);
        $this->assertIsString($stylesheet);
        $this->assertStringContainsString('toast: false', $javascript);
        $this->assertStringNotContainsString("position: 'top-end'", $javascript);
        $this->assertSame(3, preg_match_all("/position: 'center'/", $javascript));
        $this->assertStringContainsString('hris-swal-notification', $javascript);
        $this->assertStringContainsString('.swal2-popup.hris-swal-notification', $stylesheet);
        $this->assertStringContainsString('html[data-theme="dark"] .swal2-popup.hris-swal-notification', $stylesheet);
    }
}
