<?php

namespace Tests\Feature;

use App\Models\LeaveType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LeaveTypePolicyManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_leave_policy_page_lists_leave_types_and_selected_policy(): void
    {
        $admin = User::factory()->create([
            'role' => 'admin',
            'is_active' => true,
        ]);
        $first = LeaveType::create([
            'name' => 'Vacation Leave',
            'code' => 'VACATION',
            'guidance' => 'File before the requested absence.',
            'required_documents' => ['Travel authority'],
            'rules' => ['annual_entitlement_days' => 15, 'monthly_accrual' => 1.25],
            'requires_credit' => true,
            'is_active' => true,
        ]);
        LeaveType::create([
            'name' => 'Sick Leave',
            'code' => 'SICK',
            'guidance' => 'File upon return.',
            'required_documents' => [],
            'rules' => ['annual_entitlement_days' => 15, 'eligibility_review_required' => true],
            'requires_credit' => true,
            'is_active' => true,
        ]);

        $this->actingAs($admin)
            ->get(route('settings.leave-types', ['leave_type' => $first->id]))
            ->assertOk()
            ->assertSee('Leave Policy Management')
            ->assertSee('Vacation Leave')
            ->assertSee('Sick Leave')
            ->assertSee('Travel authority');
    }

    public function test_admin_can_save_structured_policy_fields_without_losing_advanced_rules(): void
    {
        $admin = User::factory()->create([
            'role' => 'admin',
            'is_active' => true,
        ]);
        $leaveType = LeaveType::create([
            'name' => 'Special Leave',
            'code' => 'SPECIAL',
            'guidance' => 'Old guidance.',
            'required_documents' => ['Old mandatory document'],
            'rules' => [
                'application_fields' => [
                    ['key' => 'special_reason', 'label' => 'Special reason', 'type' => 'text', 'required' => true],
                ],
                'conditional_required_documents' => [
                    ['document' => 'Conditional document', 'condition' => 'minimum_working_days', 'value' => 5],
                ],
                'unknown_policy_property' => 'preserved',
            ],
            'requires_credit' => false,
            'is_sensitive' => false,
            'is_active' => true,
        ]);

        $this->actingAs($admin)->put(route('settings.leave-types.update', $leaveType), [
            'name' => 'Special Personal Leave',
            'guidance' => 'Updated employee guidance.',
            'rules_json' => json_encode([
                'application_fields' => [
                    ['key' => 'special_reason', 'label' => 'Special reason', 'type' => 'text', 'required' => true],
                ],
                'conditional_required_documents' => [
                    ['document' => 'Conditional document', 'condition' => 'minimum_working_days', 'value' => 5],
                ],
                'unknown_policy_property' => 'preserved',
            ]),
            'required_documents_text' => '',
            'document_names' => ['Medical certificate', 'Agency letter', 'Optional travel clearance'],
            'document_mandatory' => ['1', '1', '0'],
            'requires_credit' => '1',
            'is_sensitive' => '1',
            'is_active' => '1',
            'annual_entitlement_days' => '12',
            'entitlement_days' => '12',
            'monthly_accrual' => '1.00',
            'max_working_days' => '30',
            'max_entitlement_months' => '6',
            'filing_advance_days' => '5',
            'entitlement_period' => 'annual',
            'credit_source' => 'SPECIAL',
            'filing_advance_required' => '1',
            'eligibility_review_required' => '1',
            'carry_over_allowed' => '1',
            'forfeit_unused_at_year_end' => '0',
        ])->assertRedirect()->assertSessionHas('success');

        $leaveType->refresh();
        $this->assertSame('Special Personal Leave', $leaveType->name);
        $this->assertSame(['Medical certificate', 'Agency letter'], $leaveType->required_documents);
        $this->assertSame(['Optional travel clearance'], $leaveType->rules['optional_documents']);
        $this->assertEquals(12.0, $leaveType->rules['annual_entitlement_days']);
        $this->assertEquals(1.0, $leaveType->rules['monthly_accrual']);
        $this->assertSame(30, $leaveType->rules['max_working_days']);
        $this->assertSame(5, $leaveType->rules['filing_advance_days']);
        $this->assertTrue($leaveType->rules['eligibility_review_required']);
        $this->assertTrue($leaveType->rules['carry_over_allowed']);
        $this->assertSame('preserved', $leaveType->rules['unknown_policy_property']);
        $this->assertTrue($leaveType->requires_credit);
        $this->assertTrue($leaveType->is_sensitive);
        $this->assertTrue($leaveType->is_active);
        $this->assertCount(1, $leaveType->rules['application_fields']);
        $this->assertCount(1, $leaveType->rules['conditional_required_documents']);
    }

    public function test_leave_policy_validation_rejects_invalid_annual_entitlement(): void
    {
        $admin = User::factory()->create([
            'role' => 'admin',
            'is_active' => true,
        ]);
        $leaveType = LeaveType::create([
            'name' => 'Test Leave',
            'code' => 'TEST',
            'rules' => [],
            'requires_credit' => false,
            'is_active' => true,
        ]);

        $this->actingAs($admin)->put(route('settings.leave-types.update', $leaveType), [
            'name' => 'Test Leave',
            'guidance' => null,
            'rules_json' => '{}',
            'requires_credit' => '0',
            'is_sensitive' => '0',
            'is_active' => '1',
            'annual_entitlement_days' => '-1',
            'filing_advance_required' => '0',
            'eligibility_review_required' => '0',
            'carry_over_allowed' => '0',
            'forfeit_unused_at_year_end' => '0',
        ])->assertSessionHasErrors('annual_entitlement_days');
    }
}
