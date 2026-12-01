<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Employee;
use App\Models\LeaveApplication;
use App\Models\LeaveCredit;
use App\Models\LeaveCreditImport;
use App\Models\LeaveCreditTransaction;
use App\Models\LeaveType;
use App\Models\User;
use App\Services\BulkLeaveCreditImportService;
use App\Services\LeaveWorkflowService;
use App\Services\MonthlyLeaveAccrualService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xls;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class BulkLeaveCreditImportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    public function test_admin_can_download_template_preview_and_import_opening_balances_for_employee_self_service(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        [$employeeUser, $employee, $department] = $this->linkedEmployee();
        app(\App\Services\LeaveCreditAccountService::class)->ensureRegularAccounts($employee);
        $vacation = LeaveType::query()->where('code', 'VACATION')->firstOrFail();
        $sick = LeaveType::query()->where('code', 'SICK')->firstOrFail();

        $template = $this->actingAs($admin)->get(route('leave-credits.imports.template'));
        $template->assertOk()
            ->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $templatePath = tempnam(sys_get_temp_dir(), 'leave-credit-template-');
        file_put_contents($templatePath, $template->streamedContent());
        $templateWorkbook = IOFactory::load($templatePath);
        $this->assertSame(
            BulkLeaveCreditImportService::HEADERS,
            $templateWorkbook->getSheetByName('Leave Credits')->rangeToArray('A1:O1')[0]
        );
        $templateWorkbook->disconnectWorksheets();
        unlink($templatePath);

        $file = $this->workbookUpload([
            $this->record($employee->employee_no, $employee->full_name, $department->name),
        ]);
        $previewResponse = $this->post(route('leave-credits.imports.store'), ['file' => $file])
            ->assertRedirect();
        $import = LeaveCreditImport::query()->firstOrFail();
        $previewResponse->assertRedirect(route('leave-credits.imports.show', $import));
        $this->assertSame('preview', $import->status);
        $this->assertSame(1, $import->total_records);
        $this->assertSame(0, $import->successful_records);
        $this->assertSame(0.0, (float) $employee->leaveCredits()->where('leave_type_id', $vacation->id)->firstOrFail()->balance);
        $this->assertSame(0.0, (float) $employee->leaveCredits()->where('leave_type_id', $sick->id)->firstOrFail()->balance);
        $this->get(route('leave-credits.imports.show', $import))
            ->assertOk()
            ->assertSee('Valid Records')
            ->assertSee('Confirm Import');

        $this->post(route('leave-credits.imports.confirm', $import))
            ->assertRedirect(route('leave-credits.imports.show', $import))
            ->assertSessionHas('success');

        $import->refresh();
        $this->assertSame('imported', $import->status);
        $this->assertSame(1, $import->successful_records);
        $this->assertSame(0, $import->failed_records);
        $this->assertDatabaseHas('leave_credit_import_rows', [
            'leave_credit_import_id' => $import->id,
            'employee_id' => $employee->id,
            'validation_status' => 'valid',
        ]);
        $this->assertSame(1, $employee->leaveCredits()->where('leave_type_id', $vacation->id)->count());
        $this->assertSame(1, $employee->leaveCredits()->where('leave_type_id', $sick->id)->count());

        $vacationCredit = $employee->leaveCredits()->where('leave_type_id', $vacation->id)->firstOrFail();
        $sickCredit = $employee->leaveCredits()->where('leave_type_id', $sick->id)->firstOrFail();
        $this->assertSame(10.0, (float) $vacationCredit->beginning_balance);
        $this->assertSame(2.5, (float) $vacationCredit->earned_credits);
        $this->assertSame(1.0, (float) $vacationCredit->used_credits);
        $this->assertSame(0.25, (float) $vacationCredit->adjustments);
        $this->assertSame(11.75, $vacationCredit->balance);
        $this->assertSame(7.25, $sickCredit->balance);
        $this->assertSame('2024-01-31', $vacationCredit->effective_date->toDateString());
        $this->assertSame(1, $vacationCredit->transactions()->where('type', 'opening_balance_import')->count());
        $this->assertSame(0, $vacationCredit->transactions()->whereIn('type', ['earned', 'monthly_accrual'])->count());
        $this->assertDatabaseHas('leave_credit_transactions', [
            'leave_credit_id' => $vacationCredit->id,
            'created_by' => $admin->id,
            'type' => 'opening_balance_import',
            'amount' => 11.75,
        ]);

        $this->actingAs($employeeUser)
            ->get(route('leave-credits.index'))
            ->assertOk()
            ->assertSee('My leave credits')
            ->assertSee('11.75')
            ->assertSee('7.25')
            ->assertDontSee('Import Leave Credits');

        $this->actingAs($admin)
            ->get(route('leave-credits.index'))
            ->assertOk()
            ->assertSee('Employees with Leave Records')
            ->assertSee('Import Leave Credits')
            ->assertSee($import->reference);

        $summary = $this->get(route('leave-credits.imports.summary', $import));
        $summary->assertOk()->assertHeader('content-type', 'text/csv; charset=UTF-8');
        $this->assertStringContainsString($employee->employee_no, $summary->streamedContent());
    }

    public function test_preview_marks_duplicate_unknown_missing_and_invalid_records_without_saving_balances(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        [, $employee, $department] = $this->linkedEmployee();
        $secondEmployee = Employee::create([
            'department_id' => $department->id,
            'employee_no' => 'BULK-002',
            'first_name' => 'Second',
            'last_name' => 'Employee',
            'employment_status' => 'Active',
            'employment_type' => 'Permanent',
            'date_hired' => '2020-01-01',
        ]);
        app(\App\Services\LeaveCreditAccountService::class)->ensureRegularAccounts($employee);
        app(\App\Services\LeaveCreditAccountService::class)->ensureRegularAccounts($secondEmployee);
        $duplicateOne = $this->record($employee->employee_no, $employee->full_name, $department->name);
        $duplicateTwo = $this->record($employee->employee_no, $employee->full_name, $department->name);
        $unknown = $this->record('NOT-IN-HRIS', 'Unknown Employee', $department->name);
        $missing = $this->record('', 'Missing Number', $department->name);
        $invalid = $this->record($secondEmployee->employee_no, $secondEmployee->full_name, $department->name, [
            'Earned Vacation Leave' => -1,
        ]);

        $this->actingAs($admin)
            ->post(route('leave-credits.imports.store'), [
                'file' => $this->workbookUpload([$duplicateOne, $duplicateTwo, $unknown, $missing, $invalid]),
            ])
            ->assertRedirect();

        $import = LeaveCreditImport::query()->firstOrFail();
        $this->assertSame(2, $import->rows()->where('validation_status', 'duplicate')->count());
        $this->assertSame(1, $import->rows()->where('validation_status', 'employee_not_found')->count());
        $this->assertSame(1, $import->rows()->where('validation_status', 'missing_information')->count());
        $this->assertSame(1, $import->rows()->where('validation_status', 'invalid_data')->count());

        $this->get(route('leave-credits.imports.show', $import))
            ->assertOk()
            ->assertSee('Duplicate')
            ->assertSee('Employee Not Found')
            ->assertSee('Missing Information')
            ->assertSee('Invalid Data')
            ->assertDontSee('Confirm Import');

        $this->assertSame(0.0, (float) $employee->leaveCredits()->whereHas('leaveType', fn ($query) => $query->where('code', 'VACATION'))->firstOrFail()->balance);
        $this->assertSame(0, LeaveCreditTransaction::query()->where('type', 'opening_balance_import')->count());
    }

    public function test_invalid_workbook_and_missing_required_columns_are_rejected(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);

        $this->actingAs($admin)
            ->post(route('leave-credits.imports.store'), [
                'file' => UploadedFile::fake()->createWithContent('broken.xlsx', 'not an Excel workbook'),
            ])
            ->assertSessionHasErrors('file');

        $headers = array_values(array_filter(
            BulkLeaveCreditImportService::HEADERS,
            fn (string $header) => $header !== 'Sick Leave Adjustments'
        ));
        $this->post(route('leave-credits.imports.store'), [
            'file' => $this->workbookUpload([], $headers),
        ])->assertSessionHasErrors('file');

        $this->assertSame(0, LeaveCreditImport::query()->count());
    }

    public function test_supported_xls_workbooks_can_be_staged_for_preview(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        [, $employee, $department] = $this->linkedEmployee();
        app(\App\Services\LeaveCreditAccountService::class)->ensureRegularAccounts($employee);

        $this->actingAs($admin)
            ->post(route('leave-credits.imports.store'), [
                'file' => $this->workbookUpload([
                    $this->record($employee->employee_no, $employee->full_name, $department->name),
                ], extension: 'xls'),
            ])
            ->assertRedirect();

        $import = LeaveCreditImport::query()->firstOrFail();
        $this->assertSame('valid', $import->rows()->firstOrFail()->validation_status);
        $this->assertSame(0, LeaveCreditTransaction::query()->where('type', 'opening_balance_import')->count());
    }

    public function test_repeated_workbooks_and_employee_snapshots_are_blocked(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        [, $employee, $department] = $this->linkedEmployee();
        app(\App\Services\LeaveCreditAccountService::class)->ensureRegularAccounts($employee);
        $file = $this->workbookUpload([
            $this->record($employee->employee_no, $employee->full_name, $department->name),
        ]);
        $this->actingAs($admin)->post(route('leave-credits.imports.store'), ['file' => $file])->assertRedirect();
        $firstImport = LeaveCreditImport::query()->firstOrFail();
        $this->post(route('leave-credits.imports.confirm', $firstImport))->assertRedirect();

        $this->post(route('leave-credits.imports.store'), ['file' => $file])
            ->assertSessionHasErrors('file');
        $sameSnapshot = $this->record($employee->employee_no, $employee->full_name, $department->name);
        $sameSnapshot['Remarks'] = 'Revised workbook, same employee and effective date';
        $this->post(route('leave-credits.imports.store'), [
            'file' => $this->workbookUpload([$sameSnapshot]),
        ])->assertRedirect();

        $secondImport = LeaveCreditImport::query()->latest('id')->firstOrFail();
        $this->assertSame('duplicate', $secondImport->rows()->firstOrFail()->validation_status);
        $this->post(route('leave-credits.imports.confirm', $secondImport))
            ->assertRedirect()
            ->assertSessionHas('warning');
        $this->assertSame(2, LeaveCreditTransaction::query()->where('type', 'opening_balance_import')->count());
    }

    public function test_import_rebases_later_accrual_and_deduction_transactions_without_duplicate_accrual(): void
    {
        Notification::fake();
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $mayor = User::factory()->create(['role' => 'mayor', 'is_active' => true]);
        [$employeeUser, $employee, $department] = $this->linkedEmployee();
        app(\App\Services\LeaveCreditAccountService::class)->ensureRegularAccounts($employee);
        $vacation = LeaveType::query()->where('code', 'VACATION')->firstOrFail();
        $credit = $employee->leaveCredits()->where('leave_type_id', $vacation->id)->firstOrFail();
        $credit->forceFill([
            'beginning_balance' => 4,
            'earned_credits' => 11.25,
            'used_credits' => 3,
            'adjustments' => 1,
            'effective_date' => '2024-01-01',
        ])->save();
        $monthlyAccrualId = DB::table('leave_credit_transactions')->insertGetId([
            'leave_credit_id' => $credit->id,
            'type' => 'monthly_accrual',
            'amount' => 1.25,
            'previous_balance' => 13,
            'balance_after' => 14.25,
            'effective_date' => '2024-02-29',
            'accrual_month' => '2024-02-01',
            'remarks' => 'February 2024 monthly accrual',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $monthlyAccrual = LeaveCreditTransaction::query()->findOrFail($monthlyAccrualId);
        $deduction = LeaveCreditTransaction::create([
            'leave_credit_id' => $credit->id,
            'leave_application_id' => null,
            'type' => 'used',
            'amount' => -1,
            'previous_balance' => 14.25,
            'balance_after' => 13.25,
            'effective_date' => '2024-03-15',
            'remarks' => 'Previously approved leave',
        ]);
        $row = $this->record($employee->employee_no, $employee->full_name, $department->name, [
            'Beginning Vacation Leave' => 5,
            'Earned Vacation Leave' => 2,
            'Used Vacation Leave' => 1,
            'Vacation Leave Adjustments' => 0.5,
            'Available Vacation Leave' => 6.5,
            'Effective Date' => '2024-01-31',
        ]);

        $this->actingAs($admin)->post(route('leave-credits.imports.store'), [
            'file' => $this->workbookUpload([$row]),
        ])->assertRedirect();
        $import = LeaveCreditImport::query()->firstOrFail();
        $this->assertSame('valid', $import->rows()->firstOrFail()->validation_status);
        $this->post(route('leave-credits.imports.confirm', $import))->assertRedirect();

        $credit->refresh();
        $this->assertSame(5.0, (float) $credit->beginning_balance);
        $this->assertSame(3.25, (float) $credit->earned_credits);
        $this->assertSame(2.0, (float) $credit->used_credits);
        $this->assertSame(0.5, (float) $credit->adjustments);
        $this->assertSame(6.75, $credit->balance);
        $this->assertSame(6.5, (float) $monthlyAccrual->fresh()->previous_balance);
        $this->assertSame(7.75, (float) $monthlyAccrual->fresh()->balance_after);
        $this->assertSame(7.75, (float) $deduction->fresh()->previous_balance);
        $this->assertSame(6.75, (float) $deduction->fresh()->balance_after);
        $this->assertSame('2024-02-01', $monthlyAccrual->fresh()->accrual_month->toDateString());
        $this->assertSame(1, $credit->transactions()->where('type', 'monthly_accrual')->count());

        app(MonthlyLeaveAccrualService::class)->accrue(Carbon::create(2024, 2, 1));
        $credit->refresh();
        $this->assertSame(1, $credit->transactions()->where('type', 'monthly_accrual')->count());
        $this->assertSame(3.25, (float) $credit->earned_credits);
        $this->assertSame(1, $credit->transactions()->where('type', 'monthly_accrual')->count());

        $application = LeaveApplication::create([
            'employee_id' => $employee->id,
            'leave_type_id' => $vacation->id,
            'status' => 'Pending Final Approval',
            'office_snapshot' => $department->name,
            'last_name_snapshot' => $employee->last_name,
            'first_name_snapshot' => $employee->first_name,
            'working_days' => 1,
            'start_date' => today()->addDays(10),
            'end_date' => today()->addDays(10),
        ]);
        app(LeaveWorkflowService::class)->act($application, $mayor, [
            'action' => 'approve',
            'days_with_pay' => 1,
            'days_without_pay' => 0,
        ]);
        $credit->refresh();
        $this->assertSame(3.0, (float) $credit->used_credits);
        $this->assertSame(5.75, $credit->balance);
        $this->assertDatabaseHas('leave_credit_transactions', [
            'leave_credit_id' => $credit->id,
            'leave_application_id' => $application->id,
            'type' => 'used',
            'amount' => -1,
        ]);
        $this->assertSame($employeeUser->id, $employee->user_id);
    }

    public function test_only_admins_can_open_the_import_workflow(): void
    {
        $employeeUser = User::factory()->create(['role' => 'employee', 'is_active' => true]);

        $this->actingAs($employeeUser)
            ->get(route('leave-credits.imports.create'))
            ->assertForbidden();
        $this->get(route('leave-credits.imports.template'))->assertForbidden();
    }

    private function linkedEmployee(): array
    {
        $department = Department::create(['name' => 'Bulk Credit Test Office', 'code' => 'BULK-CREDIT']);
        $employeeUser = User::factory()->create(['role' => 'employee', 'is_active' => true]);
        $employee = Employee::create([
            'user_id' => $employeeUser->id,
            'department_id' => $department->id,
            'employee_no' => 'BULK-001',
            'first_name' => 'Bulk',
            'last_name' => 'Employee',
            'employment_status' => 'Active',
            'employment_type' => 'Permanent',
            'date_hired' => '2020-01-01',
        ]);

        return [$employeeUser, $employee, $department];
    }

    private function record(string $employeeNo, string $employeeName, string $department, array $overrides = []): array
    {
        return array_replace([
            'Employee ID' => $employeeNo,
            'Employee Name' => $employeeName,
            'Department' => $department,
            'Beginning Vacation Leave' => 10,
            'Earned Vacation Leave' => 2.5,
            'Used Vacation Leave' => 1,
            'Vacation Leave Adjustments' => 0.25,
            'Available Vacation Leave' => 11.75,
            'Beginning Sick Leave' => 8,
            'Earned Sick Leave' => 1.25,
            'Used Sick Leave' => 2,
            'Sick Leave Adjustments' => 0,
            'Available Sick Leave' => 7.25,
            'Effective Date' => '2024-01-31',
            'Remarks' => 'Official HR opening balance.',
        ], $overrides);
    }

    private function workbookUpload(array $rows, ?array $headers = null, string $extension = 'xlsx'): UploadedFile
    {
        $headers ??= BulkLeaveCreditImportService::HEADERS;
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->fromArray($headers, null, 'A1');
        foreach (array_values($rows) as $rowIndex => $row) {
            foreach ($headers as $columnIndex => $header) {
                if (array_key_exists($header, $row)) {
                    $sheet->setCellValue([$columnIndex + 1, $rowIndex + 2], $row[$header]);
                }
            }
        }

        $temporaryPath = tempnam(sys_get_temp_dir(), 'leave-credit-import-test-');
        $writer = $extension === 'xls' ? new Xls($spreadsheet) : new Xlsx($spreadsheet);
        $writer->save($temporaryPath);
        $spreadsheet->disconnectWorksheets();
        $content = file_get_contents($temporaryPath);
        unlink($temporaryPath);

        return UploadedFile::fake()->createWithContent("leave-credits.{$extension}", $content);
    }
}
