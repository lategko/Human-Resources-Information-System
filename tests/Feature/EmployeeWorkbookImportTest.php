<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeAssignmentHistory;
use App\Models\EmployeeEmploymentHistory;
use App\Models\EmployeeImport;
use App\Models\EmployeeServiceProfile;
use App\Models\Position;
use App\Models\User;
use App\Services\EmployeeUsernameGenerator;
use App\Services\EmployeeWorkbookImportService;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Cell\DataValidation;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xls;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class EmployeeWorkbookImportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        config(['hris.employee_import.default_password' => 'P@ssword123']);
        User::create([
            'name' => 'Test HRMO User',
            'email' => 'hrmo@example.test',
            'password' => 'TestAccount123!',
            'role' => 'admin',
            'is_active' => true,
        ]);
        Storage::fake('local');
    }

    public function test_hrmo_can_stage_all_source_columns_without_mapping_ambiguous_values(): void
    {
        $file = $this->workbookUpload();
        $hrmo = User::where('role', 'admin')->firstOrFail();

        $this->actingAs($hrmo)
            ->post(route('employee-imports.store'), ['file' => $file])
            ->assertRedirect();

        $import = EmployeeImport::firstOrFail();
        $row = $import->rows()->firstOrFail();
        $storedSourceData = DB::table('employee_import_rows')->where('id', $row->id)->value('source_data');
        $this->assertSame('mapping_required', $import->status);
        $this->assertStringNotContainsString('Test', $storedSourceData);
        $this->assertCount(28, $import->source_headers);
        $this->assertSame('OFFICE', $import->source_headers[7]['label']);
        $this->assertSame('OFFICE', $import->source_headers[18]['label']);
        $this->assertNull($import->source_headers[23]['label']);
        $this->assertSame('Office H source', $row->source_data[7]['display_value']);
        $this->assertSame('Office S source', $row->source_data[18]['display_value']);
        $this->assertSame('01/02/2024', $row->source_data[23]['display_value']);
        $this->assertDatabaseCount('employees', 0);

        $this->actingAs($hrmo)->get(route('employee-imports.index'))
            ->assertOk()
            ->assertSee('Analyzed')
            ->assertSee('1 plantilla item(s)')
            ->assertSee('0 duplicates skipped');
        $this->actingAs($hrmo)->get(route('employee-imports.show', $import))
            ->assertOk()
            ->assertSee('OFFICE column')
            ->assertSee('Confirm automatic matches')
            ->assertSee('Column H — OFFICE')
            ->assertSee('Column S — OFFICE')
            ->assertSee('Office H source')
            ->assertSee('Needs HR Confirmation');
        $this->actingAs($hrmo)->get(route('employee-imports.show', [$import, 'office_column' => 8]))
            ->assertOk()
            ->assertSee('name="office_source_column" value="8"', false)
            ->assertSee('Save matches and validate employees');
        $this->actingAs($hrmo)->get(route('employee-imports.show', [$import, 'office_column' => 19]))
            ->assertOk()
            ->assertSee('name="office_source_column" value="19"', false)
            ->assertSee('name="department_map['.hash('sha256', 'Office S source').']"', false);
        $this->actingAs($hrmo)->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Employee workbook imports')
            ->assertSee('employee-test.xlsx');
    }

    public function test_admin_approves_mappings_and_imports_valid_names_without_individual_review(): void
    {
        Notification::fake();
        $department = $this->officialDepartment();
        $position = Position::create([
            'department_id' => $department->id,
            'title' => 'Import Test Position',
        ]);
        $import = $this->stage($this->workbookUpload());
        $officeKey = hash('sha256', 'Office H source');
        $positionKey = hash('sha256', "Office H source\0Import Test Position");

        $this->actingAs(User::where('role', 'admin')->firstOrFail())
            ->post(route('employee-imports.confirm', $import), ['confirm_import' => '1'])
            ->assertSessionHasErrors('mapping');

        $this->putMapping($import, [
            'office_source_column' => 8,
            'employment_status' => 'Active',
            'date_source_column' => 24,
            'date_target' => 'source_only',
            'department_map' => [$officeKey => $department->id],
            'position_map' => [$positionKey => $position->id],
        ])->assertRedirect();

        $import->refresh();
        $this->assertSame('ready_for_import', $import->status);
        $this->assertNotNull($import->previewed_at);
        $this->assertSame(0, $import->review_count);
        $this->assertSame('ready', $import->rows()->firstOrFail()->status);
        $this->assertSame('source_only', $import->field_mappings['date_target']);
        $this->assertDatabaseCount('employee_import_mapping_events', 1);
        $this->assertDatabaseCount('employees', 0);
        $this->actingAs(User::where('role', 'admin')->firstOrFail())
            ->get(route('employee-imports.show', [$import, 'row_status' => 'all']))
            ->assertOk()
            ->assertSee('Ready to import')
            ->assertSee('Test')
            ->assertSee('Person')
            ->assertDontSee('Pending HRMO Review');

        $temporaryPassword = config('hris.employee_import.default_password');
        $this->actingAs(User::where('role', 'admin')->firstOrFail())
            ->post(route('employee-imports.confirm', $import), ['confirm_import' => '1'])
            ->assertRedirect();

        $import->refresh();
        $employee = Employee::where('employee_no', 'IMP-0001')->firstOrFail();
        $this->assertSame('completed', $import->status);
        $this->assertSame(1, $import->imported_count);
        $this->assertDatabaseCount('employee_import_mapping_events', 1);
        $this->assertSame('Test', $employee->first_name);
        $this->assertSame('Person', $employee->last_name);
        $this->assertSame('2020-01-02', $employee->date_hired->toDateString());
        $this->assertNull(EmployeeServiceProfile::firstOrFail()->license_expiration_date);
        $this->assertSame(2, EmployeeEmploymentHistory::where('employee_id', $employee->id)->count());
        $this->assertNotNull($employee->user_id);
        $this->assertSame('employee', $employee->user->role);
        $this->assertSame($employee->email, $employee->user->email);
        $this->assertSame('test.person', $employee->user->username);
        $this->assertTrue($employee->user->is_active);
        $this->assertTrue($employee->user->must_change_password);
        $this->assertFalse($employee->user->account_setup_completed);
        $this->assertTrue(Hash::check($temporaryPassword, $employee->user->password));
        $this->assertFalse(Hash::check('WrongTemporaryPassword123!', $employee->user->password));
        $this->post(route('logout'));
        $this->post(route('login.store'), [
            'login' => ' '.$employee->user->username.' ',
            'password' => 'incorrect-temporary-password',
        ])->assertSessionHasErrors('login');
        $this->travel(30)->seconds();
        $this->post(route('login.store'), [
            'login' => $employee->user->username,
            'password' => $temporaryPassword,
        ])->assertRedirect(route('account.setup'));
        $this->get(route('dashboard'))->assertRedirect(route('account.setup'));
        $this->get(route('account.profile'))->assertRedirect(route('account.setup'));
        $this->post(route('logout'));
        $this->post(route('login.store'), [
            'login' => ' '.mb_strtoupper($employee->user->email).' ',
            'password' => $temporaryPassword,
        ])->assertRedirect(route('account.setup'));
        $this->assertAuthenticatedAs($employee->user);

        $this->get(route('account.setup'))
            ->assertOk()
            ->assertSee('Change your temporary password')
            ->assertSee('Current Password')
            ->assertSee('New Password')
            ->assertSee('Confirm New Password')
            ->assertSee('Show new password');

        $setupData = [
            'username' => $employee->user->username,
            'email' => $employee->user->email,
            'contact_number' => '',
            'address' => '',
            'current_password' => 'WrongTemporaryPassword123!',
            'new_password' => 'EmployeeNewSecurePass123!',
            'new_password_confirmation' => 'EmployeeNewSecurePass123!',
        ];
        $this->put(route('account.setup.update'), $setupData)
            ->assertSessionHasErrors('current_password');
        $this->assertTrue($employee->user->fresh()->must_change_password);

        $setupData['current_password'] = $temporaryPassword;
        $setupData['new_password_confirmation'] = 'DifferentNewSecurePass123!';
        $this->put(route('account.setup.update'), $setupData)
            ->assertSessionHasErrors('new_password');
        $this->assertTrue($employee->user->fresh()->must_change_password);

        $setupData['new_password_confirmation'] = $setupData['new_password'];
        $setupData['email'] = 'setup.employee@example.test';
        $this->put(route('account.setup.update'), $setupData)
            ->assertRedirect(route('account.profile.email-change.challenge'));
        $emailCode = null;
        Notification::assertSentOnDemand(\App\Notifications\EmailVerificationOtp::class, function ($notification, $channels, $notifiable) use (&$emailCode): bool {
            if (($notifiable->routes['mail'] ?? null) !== 'setup.employee@example.test' || $notification->purpose !== 'change') {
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
        Notification::assertSentOnDemand(\App\Notifications\EmailVerificationOtp::class, function ($notification, $channels, $notifiable) use (&$passwordCode): bool {
            if (($notifiable->routes['mail'] ?? null) !== 'setup.employee@example.test' || $notification->purpose !== 'password-change') {
                return false;
            }

            $passwordCode = $notification->code;

            return true;
        });
        $this->assertTrue(Hash::check($temporaryPassword, $employee->user->fresh()->password));
        $this->post(route('account.profile.password.verify'), ['code' => $passwordCode])
            ->assertRedirect(route('dashboard'));
        $employee->user->refresh();
        $this->assertFalse($employee->user->must_change_password);
        $this->assertTrue($employee->user->account_setup_completed);
        $this->assertSame('setup.employee@example.test', $employee->user->email);
        $this->assertNotNull($employee->user->email_verified_at);
        $this->assertTrue(Hash::check('EmployeeNewSecurePass123!', $employee->user->password));
        $this->assertFalse(Hash::check($temporaryPassword, $employee->user->password));

        $this->post(route('logout'));
        $this->post(route('login.store'), [
            'login' => $employee->user->username,
            'password' => 'EmployeeNewSecurePass123!',
        ])->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($employee->user);
        $this->get(route('dashboard'))->assertOk();
        $this->post(route('logout'));

        $row = $import->rows()->firstOrFail();
        $this->assertSame('01/02/2024', $row->source_data[23]['display_value']);
        $this->assertSame('imported', $row->status);
        $this->assertSame('sent', $row->review_data['import_result']['setup_link_status']);
        $this->actingAs(User::where('role', 'admin')->firstOrFail())
            ->get(route('employee-imports.show', $import))
            ->assertOk()
            ->assertSee('Successfully imported');
        $this->actingAs(User::where('role', 'admin')->firstOrFail())
            ->post(route('employee-imports.confirm', $import), ['confirm_import' => '1'])
            ->assertSessionHasErrors('mapping');
        $this->assertDatabaseCount('employees', 1);
    }

    public function test_testing_uses_a_reduced_bcrypt_cost(): void
    {
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->assertSame(4, config('hashing.bcrypt.rounds'));
        $this->assertSame('bcrypt', Hash::info(Hash::make('test-only-password'))['algoName']);
    }

    public function test_large_imports_use_the_configured_hashed_password_and_are_saved_in_batches(): void
    {
        $department = $this->officialDepartment();
        Position::create(['department_id' => $department->id, 'title' => 'Import Test Position']);
        $extraRows = [];
        for ($number = 2; $number <= 120; $number++) {
            $extraRows[] = [
                0 => sprintf('IMP-%04d', $number),
                1 => "Batch Person {$number}, Test",
            ];
        }

        $import = $this->stage($this->workbookUpload(extraRows: $extraRows));
        $this->putMapping($import, ['office_source_column' => 8])->assertRedirect();
        $initialEmployeeCount = Employee::count();
        $initialUserCount = User::count();
        $adminId = User::where('role', 'admin')->firstOrFail()->id;
        $importer = app(EmployeeWorkbookImportService::class);
        $hasher = Hash::driver();
        $countingHasher = new class($hasher) implements Hasher
        {
            public int $makeCalls = 0;

            /** @var list<string> */
            public array $passwords = [];

            public function __construct(private readonly Hasher $hasher) {}

            public function info($hashedValue): array
            {
                return $this->hasher->info($hashedValue);
            }

            public function make(#[\SensitiveParameter] $value, array $options = []): string
            {
                $this->makeCalls++;
                $this->passwords[] = $value;

                return $this->hasher->make($value, $options);
            }

            public function check(#[\SensitiveParameter] $value, $hashedValue, array $options = []): bool
            {
                return $this->hasher->check($value, $hashedValue, $options);
            }

            public function needsRehash($hashedValue, array $options = []): bool
            {
                return $this->hasher->needsRehash($hashedValue, $options);
            }
        };
        $hashManager = Hash::getFacadeRoot();
        $hashManager->extend('counting-bcrypt', fn ($app) => $countingHasher);
        config(['hashing.driver' => 'counting-bcrypt']);
        $hashManager->forgetDrivers();

        $batchCount = 0;
        do {
            $import = $importer->confirm($import, $adminId);
            $batchCount++;
        } while ($import->status === 'importing');

        $this->assertSame(3, $batchCount);
        $this->assertSame('completed', $import->status);
        $this->assertSame(120, $import->imported_count);
        $this->assertSame(120, $import->accounts_created_count);
        $this->assertSame(120, $import->rows()->whereNotNull('employee_id')->count());
        $this->assertSame(120, $import->rows()->where('status', 'imported')->count());
        $this->assertSame($initialEmployeeCount + 120, Employee::count());
        $this->assertSame($initialUserCount + 120, User::count());
        $this->assertSame(120, $countingHasher->makeCalls);
        $this->assertSame(['P@ssword123'], array_values(array_unique($countingHasher->passwords)));
        $importedEmployees = Employee::query()
            ->whereIn('employee_no', array_map(fn (int $number) => sprintf('IMP-%04d', $number), range(1, 120)))
            ->with('user')
            ->orderBy('employee_no')
            ->get();
        $this->assertCount(120, $importedEmployees);
        foreach ($importedEmployees as $index => $employee) {
            $this->assertTrue(Hash::check($countingHasher->passwords[$index], $employee->user->password));
        }
        config(['hashing.driver' => 'bcrypt']);
        $hashManager->forgetDrivers();
    }

    public function test_admin_can_create_department_and_position_from_mapping_and_reuse_them_later(): void
    {
        $admin = User::where('role', 'admin')->firstOrFail();
        $import = $this->stage($this->workbookUpload());
        $officeKey = hash('sha256', 'Office H source');
        $positionKey = hash('sha256', "Office H source\0Import Test Position");

        $this->actingAs($admin)->get(route('employee-imports.show', $import))
            ->assertOk()
            ->assertSee('+ Create New Department')
            ->assertSee('Create position');

        $this->putMapping($import, [
            'office_source_column' => 8,
            'department_map' => [$officeKey => 'create'],
            'new_departments' => [$officeKey => [
                'name' => 'Import Test Office',
                'code' => 'IMPOFF',
                'authorize' => '1',
            ]],
            'position_map' => [$positionKey => 'create'],
            'new_positions' => [$positionKey => [
                'title' => 'Import Test Position',
                'salary_grade' => '12',
            ]],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $department = Department::where('name', 'Import Test Office')->firstOrFail();
        $position = Position::where('department_id', $department->id)
            ->where('title', 'Import Test Position')
            ->firstOrFail();
        $this->assertSame('12', $position->salary_grade);
        $this->assertContains('Office H source', $department->aliases);
        $this->assertTrue(app(EmployeeWorkbookImportService::class)->officialDepartments()->contains('id', $department->id));
        $this->assertSame($department->id, $import->fresh()->field_mappings['department_map'][$officeKey]);
        $this->assertSame($position->id, $import->fresh()->field_mappings['position_map'][$positionKey]);
        $this->assertDatabaseCount('employees', 0);
        $this->assertDatabaseCount('employee_service_profiles', 0);

        $reimport = $this->stage($this->workbookUpload());
        $summary = app(EmployeeWorkbookImportService::class)->mappingSummary($reimport, 8);
        $this->assertSame($department->id, $summary['department_map'][$officeKey]);
        $this->assertSame($position->id, $summary['position_map'][$positionKey]);

        $this->actingAs($admin)->get(route('employee-imports.show', $reimport))
            ->assertOk()
            ->assertSee('Import Test Office')
            ->assertSee('Import Test Position');
    }

    public function test_admin_can_create_an_unmatched_position_from_the_mapping_action_for_all_affected_records(): void
    {
        $admin = User::where('role', 'admin')->firstOrFail();
        $department = $this->officialDepartment();
        $import = $this->stage($this->workbookUpload(
            overrides: [7 => 'HRMO/PESO', 8 => 'New Import Position'],
            extraRows: [[0 => 'IMP-0002', 1 => 'Second, Person', 7 => 'HRMO/PESO', 8 => 'New Import Position']]
        ));
        $officeKey = hash('sha256', 'HRMO/PESO');
        $positionKey = hash('sha256', "HRMO/PESO\0New Import Position");
        $userCount = User::count();

        $this->actingAs($admin)->get(route('employee-imports.show', $import))
            ->assertOk()
            ->assertSee('+ Create New Position')
            ->assertSee('Affected employee records: 2');

        $response = $this->actingAs($admin)->put(route('employee-imports.mapping', $import), [
            'office_source_column' => 8,
            'department_map' => [$officeKey => $department->id],
            'position_map' => [$positionKey => ''],
            'create_position' => [$positionKey => '1'],
            'new_positions' => [$positionKey => [
                'title' => 'New Import Position',
                'salary_grade' => '12',
            ]],
        ])->assertRedirect()
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');
        $this->assertStringContainsString('1 new position(s) created', session('success'));

        $position = Position::query()
            ->where('department_id', $department->id)
            ->where('title', 'New Import Position')
            ->firstOrFail();
        $savedImport = $import->fresh();
        $this->assertSame('12', $position->salary_grade);
        $this->assertSame($position->id, $savedImport->field_mappings['position_map'][$positionKey]);
        $this->assertSame($position->id, $savedImport->field_mappings['created_position_map'][$positionKey]);
        $this->assertSame(1, Position::where('department_id', $department->id)
            ->where('title', 'New Import Position')->count());
        $this->assertSame(2, app(EmployeeWorkbookImportService::class)->importSummary($savedImport, 8)['importable']);
        $this->assertSame($userCount, User::count());
        $positionMatch = app(EmployeeWorkbookImportService::class)->mappingSummary($savedImport, 8)['position_matches'][$positionKey];
        $this->assertSame('Automatically Matched – Newly Created HRIS Position', $positionMatch['status']);

        $this->actingAs($admin)->get(route('employee-imports.show', $savedImport))
            ->assertOk()
            ->assertSee('Automatically Matched – Newly Created HRIS Position')
            ->assertSee('New Import Position');

        $reimport = $this->stage($this->workbookUpload(overrides: [7 => 'HRMO/PESO', 8 => 'New Import Position']));
        $this->assertSame(
            $position->id,
            app(EmployeeWorkbookImportService::class)->mappingSummary($reimport, 8)['position_map'][$positionKey]
        );
        $this->assertSame(1, Position::where('department_id', $department->id)
            ->where('title', 'New Import Position')->count());
    }

    public function test_new_department_requires_explicit_approval_and_does_not_create_on_failure(): void
    {
        $import = $this->stage($this->workbookUpload());
        $officeKey = hash('sha256', 'Office H source');

        $this->putMapping($import, [
            'office_source_column' => 8,
            'department_map' => [$officeKey => 'create'],
            'new_departments' => [$officeKey => [
                'name' => 'Unapproved Office',
                'code' => 'NOAUTH',
            ]],
        ])->assertSessionHasErrors("new_departments.{$officeKey}.authorize");

        $this->assertDatabaseMissing('departments', ['name' => 'Unapproved Office']);
        $this->assertSame('mapping_required', $import->fresh()->status);
    }

    public function test_existing_department_selection_ignores_unchecked_unused_creation_fields(): void
    {
        $department = $this->officialDepartment();
        $position = Position::create([
            'department_id' => $department->id,
            'title' => 'Import Test Position',
        ]);
        $import = $this->stage($this->workbookUpload());
        $officeKey = hash('sha256', 'Office H source');
        $positionKey = hash('sha256', "Office H source\0Import Test Position");

        $this->putMapping($import, [
            'office_source_column' => 8,
            'department_map' => [$officeKey => $department->id],
            'new_departments' => [$officeKey => [
                'name' => 'Unused Department Form',
                'code' => 'UNUSED',
            ]],
            'position_map' => [$positionKey => $position->id],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertDatabaseMissing('departments', ['name' => 'Unused Department Form']);
        $this->assertSame($department->id, $import->fresh()->field_mappings['department_map'][$officeKey]);
    }

    public function test_unvalidated_rows_are_not_counted_as_employee_corrections(): void
    {
        $import = $this->stage($this->workbookUpload());
        $summary = app(EmployeeWorkbookImportService::class)->importSummary($import, 8);

        $this->assertSame(1, $summary['awaiting_validation']);
        $this->assertSame(0, $summary['corrections']);
        $this->assertSame(0, $summary['mapping_blocked_records']);

        $this->actingAs(User::where('role', 'admin')->firstOrFail())
            ->get(route('employee-imports.show', [$import, 'row_status' => 'awaiting_validation']))
            ->assertOk()
            ->assertSee('Awaiting Validation')
            ->assertDontSee('Records needing correction</span>');
    }

    public function test_existing_mayor_account_is_skipped_from_current_and_future_plantilla_imports(): void
    {
        $mayor = User::create([
            'name' => 'ISIDRO TALOSIG CABADDU',
            'email' => 'isidro.mayor@example.test',
            'password' => 'TestAccount123!',
            'role' => 'mayor',
            'is_active' => true,
        ]);
        $usersBeforeImport = User::count();
        $employeeName = [
            12 => 'CABADDU',
            13 => 'ISIDRO',
            14 => 'TALOSIG',
        ];

        foreach (range(1, 2) as $batch) {
            $import = $this->stage($this->plantillaWorkbookUpload(
                office: 'HRMO/PESO',
                firstEmployeeOverrides: $employeeName
            ));
            $row = $import->rows()->where('source_row', 4)->firstOrFail();

            $this->assertSame('duplicate', $row->status);
            $this->assertContains(
                'This record matches the existing Mayor account and will be skipped to avoid creating a duplicate account.',
                $row->issues
            );
            $this->assertSame(1, $import->skipped_count);
        }

        $this->assertSame($usersBeforeImport, User::count());
        $this->assertSame('mayor', $mayor->fresh()->role);
        $this->assertSame('ISIDRO TALOSIG CABADDU', $mayor->fresh()->name);
        $this->assertDatabaseCount('employees', 0);
    }

    public function test_duplicate_plantilla_item_number_is_skipped_during_staging(): void
    {
        $import = $this->stage($this->plantillaWorkbookUpload(duplicateItemNumber: true));

        $rows = $import->rows()->orderBy('source_row')->get();
        $this->assertSame('duplicate', $rows[1]->status);
        $this->assertContains('Duplicate plantilla item number within this workbook.', $rows[1]->issues);
        $this->assertSame(1, $import->skipped_count);
    }

    public function test_verified_office_head_designation_is_assigned_automatically(): void
    {
        $department = $this->officialDepartment();
        Position::create(['department_id' => $department->id, 'title' => 'Import Test Position']);
        config(['hris.employee_import.office_head_designations' => [[
            'department_code' => 'HRMO/PESO',
            'position_title' => 'Import Test Position',
        ]]]);
        $import = $this->stage($this->workbookUpload(overrides: [7 => 'HRMO/PESO']));
        Notification::fake();

        $this->putMapping($import, ['office_source_column' => 8])->assertRedirect();
        $import->refresh();
        $row = $import->rows()->firstOrFail();
        $this->assertSame('ready', $row->status);
        $this->assertSame('office_head', $row->review_data['classification']['role']);
        $this->assertSame('office_head', $row->review_data['classification']['suggested_role']);

        $this->actingAs(User::where('role', 'admin')->firstOrFail())
            ->post(route('employee-imports.confirm', $import), ['confirm_import' => '1'])
            ->assertRedirect();

        $employee = Employee::where('employee_no', 'IMP-0001')->firstOrFail();
        $this->assertSame('office_head', $employee->user->role);
        $this->assertSame($employee->user->id, $department->fresh()->head_user_id);
        $this->assertTrue($employee->position->is_office_head_designation);
        Notification::assertSentTo($employee->user, ResetPassword::class);
    }

    public function test_municipal_treasurer_in_mto_is_suggested_as_office_head(): void
    {
        $department = Department::where('code', 'MTO')->firstOrFail();
        $position = Position::create(['department_id' => $department->id, 'title' => 'Municipal Treasurer']);
        $office = 'MTO';
        $sourcePosition = 'Municipal Treasurer';
        $import = $this->stage($this->workbookUpload(
            name: 'Lourdes Unciano Cepeda',
            overrides: [7 => $office, 8 => $sourcePosition]
        ));
        Notification::fake();
        $this->putMapping($import, [
            'office_source_column' => 8,
            'department_map' => [hash('sha256', $office) => $department->id],
            'position_map' => [hash('sha256', $office."\0".$sourcePosition) => $position->id],
        ])->assertRedirect();

        $row = $import->rows()->firstOrFail();
        $this->assertSame('ready', $row->status);
        $this->assertSame('office_head', $row->review_data['classification']['suggested_role']);
        $this->assertSame('office_head', $row->review_data['classification']['role']);

        $this->actingAs(User::where('role', 'admin')->firstOrFail())
            ->post(route('employee-imports.confirm', $import), ['confirm_import' => '1'])
            ->assertRedirect();

        $employee = Employee::where('first_name', 'Lourdes')->firstOrFail();
        $this->assertSame('office_head', $employee->user->role);
        $this->assertSame($employee->user->id, $department->fresh()->head_user_id);
    }

    public function test_verified_department_head_designations_get_independent_department_scoped_assignments(): void
    {
        $records = [
            ['code' => 'MTO', 'employee_no' => 'IMP-HEAD-1', 'name' => 'Lourdes Unciano Cepeda', 'position' => 'Municipal Treasurer'],
            ['code' => 'MHO', 'employee_no' => 'IMP-HEAD-2', 'name' => 'MHO Head Test', 'position' => 'Municipal Health Officer'],
            ['code' => 'GSO', 'employee_no' => 'IMP-HEAD-3', 'name' => 'GSO Head Test', 'position' => 'General Services Officer'],
            ['code' => 'MEO', 'employee_no' => 'IMP-HEAD-4', 'name' => 'MEO Head Test', 'position' => 'Municipal Engineer'],
        ];
        $departments = Department::query()->whereIn('code', collect($records)->pluck('code'))->get()->keyBy('code');
        $this->assertCount(4, $departments);
        $globalEngineerPosition = Position::create(['title' => 'Municipal Engineer']);
        $departmentMap = collect($records)->mapWithKeys(
            fn (array $record) => [hash('sha256', $record['code']) => $departments[$record['code']]->id]
        )->all();
        $extraRows = collect(array_slice($records, 1))->map(fn (array $record) => [
            0 => $record['employee_no'],
            1 => $record['name'],
            7 => $record['code'],
            8 => $record['position'],
        ])->all();
        $import = $this->stage($this->workbookUpload(
            name: $records[0]['name'],
            overrides: [
                0 => $records[0]['employee_no'],
                7 => $records[0]['code'],
                8 => $records[0]['position'],
            ],
            extraRows: $extraRows
        ));
        $mayorAccountsBefore = User::query()->where('role', 'mayor')->count();
        $mayorBefore = User::query()->where('role', 'mayor')->first();
        $mayorSnapshot = $mayorBefore?->only(['name', 'username', 'email', 'password', 'role', 'can_final_approve']);

        Notification::fake();
        $this->putMapping($import, [
            'office_source_column' => 8,
            'department_map' => $departmentMap,
        ])->assertRedirect();

        $rows = $import->refresh()->rows()->orderBy('source_row')->get();
        $this->assertCount(4, $rows);
        foreach ($rows as $row) {
            $this->assertSame('ready', $row->status);
            $this->assertSame('office_head', $row->review_data['classification']['suggested_role']);
        }
        $summary = app(EmployeeWorkbookImportService::class)->importSummary($import, 8);
        $this->assertSame(4, $summary['office_heads']);
        $this->assertSame(0, $summary['employees']);
        $this->assertSame(0, $summary['awaiting_role_confirmation']);

        $this->actingAs(User::where('role', 'admin')->firstOrFail())
            ->post(route('employee-imports.confirm', $import), ['confirm_import' => '1'])
            ->assertRedirect();

        $headUserIds = [];
        foreach ($records as $record) {
            $department = $departments[$record['code']]->fresh();
            $employee = Employee::query()->where('employee_no', $record['employee_no'])->firstOrFail();
            $this->assertSame('office_head', $employee->user->role);
            $this->assertSame($department->id, $employee->department_id);
            $this->assertSame($department->id, $employee->position->department_id);
            $this->assertTrue($employee->position->is_office_head_designation);
            $this->assertSame($employee->user_id, $department->head_user_id);
            $headUserIds[] = $department->head_user_id;
        }
        $this->assertCount(4, array_unique($headUserIds));

        $municipalEngineer = Employee::query()->where('employee_no', 'IMP-HEAD-4')->firstOrFail();
        $this->assertNotSame($globalEngineerPosition->id, $municipalEngineer->position_id);
        $this->assertSame($departments['MEO']->id, $municipalEngineer->position->department_id);
        $this->assertSame($mayorAccountsBefore, User::query()->where('role', 'mayor')->count());
        if ($mayorBefore) {
            $this->assertSame($mayorSnapshot, $mayorBefore->fresh()->only([
                'name', 'username', 'email', 'password', 'role', 'can_final_approve',
            ]));
        }
    }

    public function test_hr_approved_department_and_position_aliases_are_reused_for_later_batches(): void
    {
        $department = $this->officialDepartment();
        $position = Position::create(['department_id' => $department->id, 'title' => 'Personnel Officer']);
        $office = 'Office H source';
        $sourcePosition = 'Import Test Position';
        $import = $this->stage($this->workbookUpload());
        $this->putMapping($import, [
            'office_source_column' => 8,
            'department_map' => [hash('sha256', $office) => $department->id],
            'position_map' => [hash('sha256', $office."\0".$sourcePosition) => $position->id],
        ])->assertRedirect();

        $this->assertContains($office, $department->fresh()->aliases);
        $this->assertSame([$sourcePosition], $position->fresh()->aliases);

        $nextImport = $this->stage($this->workbookUpload());
        $importer = app(EmployeeWorkbookImportService::class);
        $departmentMap = $importer->suggestedDepartmentMap($nextImport, 8);
        $positionMap = $importer->suggestedPositionMap($nextImport, 8, $departmentMap);
        $this->assertSame($department->id, $departmentMap[hash('sha256', $office)]);
        $this->assertSame($position->id, $positionMap[hash('sha256', $office."\0".$sourcePosition)]);
        $summary = $importer->mappingSummary($nextImport, 8);
        $this->assertCount(0, $summary['departments']);
        $this->assertCount(0, $summary['positions']);
        $this->assertSame('Matched by Approved Alias', $summary['department_matches'][hash('sha256', $office)]['status']);
        $this->assertSame('Matched by Approved Alias', $summary['position_matches'][hash('sha256', $office."\0".$sourcePosition)]['status']);
    }

    public function test_mapping_screen_suggests_close_existing_department_and_position_matches(): void
    {
        $this->officialDepartment();
        Position::create(['title' => 'Import Test Position']);
        $import = $this->stage($this->workbookUpload(overrides: [
            7 => 'HRMO/PES0',
            8 => 'Import Test Positon',
        ]));
        $summary = app(EmployeeWorkbookImportService::class)->mappingSummary($import, 8);
        $this->assertNotEmpty($summary['department_suggestions'][hash('sha256', 'HRMO/PES0')]);
        $this->assertNotEmpty($summary['position_suggestions'][hash('sha256', "HRMO/PES0\0Import Test Positon")]);

        $this->actingAs(User::where('role', 'admin')->firstOrFail())
            ->get(route('employee-imports.show', [$import, 'office_column' => 8]))
            ->assertOk()
            ->assertSee('Possible matches — HR confirmation required')
            ->assertSee('HRMO/PESO')
            ->assertSee('Import Test Position')
            ->assertSee('Suggested System Role')
            ->assertSee('Confirmed System Role')
            ->assertSee('Employee Number')
            ->assertSee('Import Status');
    }

    public function test_normalized_department_names_and_configured_aliases_auto_match_with_reasons(): void
    {
        $department = $this->officialDepartment();
        $import = $this->stage($this->workbookUpload(overrides: [7 => '  hrmo - peso  ']));
        $importer = app(EmployeeWorkbookImportService::class);
        $key = hash('sha256', 'hrmo - peso');

        $this->assertSame($department->id, $importer->suggestedDepartmentMap($import, 8)[$key]);
        $details = $importer->mappingSummary($import, 8)['department_matches'][$key];
        $this->assertSame('Automatically Matched', $details['status']);
        $this->assertSame('HRMO/PESO', $details['department_name']);

        $aliasImport = $this->stage($this->workbookUpload(overrides: [7 => 'Human Resources Management Office']));
        $aliasKey = hash('sha256', 'Human Resources Management Office');
        $aliasDetails = $importer->mappingSummary($aliasImport, 8)['department_matches'][$aliasKey];

        $this->assertSame($department->id, $importer->suggestedDepartmentMap($aliasImport, 8)[$aliasKey]);
        $this->assertSame('Matched by Approved Alias', $aliasDetails['status']);
    }

    public function test_department_configured_alias_variations_match_without_similarity_selection(): void
    {
        $department = Department::query()->where('code', 'OMA')->firstOrFail();
        $import = $this->stage($this->workbookUpload(overrides: [7 => 'Municipal Accounting Office']));
        $key = hash('sha256', 'Municipal Accounting Office');

        $this->assertSame(
            $department->id,
            app(EmployeeWorkbookImportService::class)->suggestedDepartmentMap($import, 8)[$key]
        );
    }

    public function test_unapproved_mayor_and_vice_mayor_office_values_are_not_auto_assigned(): void
    {
        $this->officialDepartment();
        $offices = [
            'MAYOR’S OFFICE (EXECUTIVE)',
            'MAYOR’S OFFICE (MENRO)',
            'VICE-MAYOR’S OFFICE',
        ];
        $importer = app(EmployeeWorkbookImportService::class);

        foreach ($offices as $office) {
            $import = $this->stage($this->workbookUpload(overrides: [7 => $office]));
            $key = hash('sha256', $office);
            $summary = $importer->mappingSummary($import, 8);

            $this->assertArrayNotHasKey($key, $summary['department_map'], $office);
            $this->assertContains($summary['department_matches'][$key]['status'], [
                'Needs HR Confirmation',
                'Unmatched',
            ]);
        }
    }

    public function test_unmatched_department_and_position_values_require_hr_confirmation(): void
    {
        $this->officialDepartment();
        $importer = app(EmployeeWorkbookImportService::class);

        $unmatchedDepartment = 'Unverified Municipal Office';
        $departmentImport = $this->stage($this->workbookUpload(overrides: [
            7 => $unmatchedDepartment,
            8 => 'Unlisted Position',
        ]));
        $departmentKey = hash('sha256', $unmatchedDepartment);
        $departmentSummary = $importer->mappingSummary($departmentImport, 8);

        $this->assertArrayNotHasKey($departmentKey, $departmentSummary['department_map']);
        $this->assertSame(
            'Needs HR Confirmation',
            $departmentSummary['department_matches'][$departmentKey]['status']
        );

        $unmatchedPosition = 'Unlisted Position';
        $positionImport = $this->stage($this->workbookUpload(overrides: [
            7 => 'HRMO/PESO',
            8 => $unmatchedPosition,
        ]));
        $positionKey = hash('sha256', "HRMO/PESO\0{$unmatchedPosition}");
        $positionSummary = $importer->mappingSummary($positionImport, 8);
        $importSummary = $importer->importSummary($positionImport, 8);

        $this->assertArrayNotHasKey($positionKey, $positionSummary['position_map']);
        $this->assertSame(
            'Needs HR Confirmation',
            $positionSummary['position_matches'][$positionKey]['status']
        );
        $this->assertSame(1, $importSummary['position_confirmation_count']);
        $this->assertSame(0, $importSummary['unmatched_position_count']);
    }

    public function test_official_workbook_columns_and_department_values_are_recognized(): void
    {
        $path = $this->actualOfficialWorkbookPath();
        if (! $path) {
            $this->markTestSkipped('The supplied official workbook is not available in private import storage.');
        }

        $import = $this->stage(UploadedFile::fake()->createWithContent(
            'REVISED-TEMPLATE_HRMO-AND-PLANTILLA-with-guide-in-excel(1).xlsx',
            file_get_contents($path)
        ));
        $importer = app(EmployeeWorkbookImportService::class);
        $departmentMap = $importer->suggestedDepartmentMap($import, 1);
        $expectedDepartments = [
            'MAYOR’S OFFICE (PESO)' => 'HRMO/PESO',
            'MAYOR’S OFFICE (LOCAL DISASTER RISK REDUCTION MANAGEMENT)' => 'MDRRMO',
            'SANGGUNIANG BAYAN OFFICE' => 'SBO',
            'SECRETARY TO THE SANGGUNIAN' => 'SBO',
            "MUNICIPAL PLANNING & DEVELOPMENT COORDINATOR'S OFFICE" => 'MPDO',
            "MUNICIPAL ASSESSOR'S OFFICE" => 'MASO',
            "MUNICIPAL CIVIL REGISTRAR'S OFFICE" => 'MCRO',
            'MUNICIPAL BUDGET OFFICE' => 'MBO',
            'MUNICIPAL TREASURY OFFICE' => 'MTO',
            "MUNICIPAL ACCOUNTANT'S OFFICE" => 'OMA',
            "MUNICIPAL ENGINEER'S OFFICE" => 'MEO',
            'MUNICIPAL HEALTH OFFICE' => 'MHO',
            'MUNICIPAL AGRICULTURE OFFICE' => 'MAO',
            'MUNICIPAL SOCIAL WELFARE AND DEVELOPMENT OFFICE' => 'MSWDO',
            'GENERAL SERVICES OFFICE' => 'GSO',
            "MAYOR'S OFFICE (ECONOMIC ENTERPRISE)" => 'EEO',
        ];

        $this->assertSame('PLANTILLA', $import->worksheet_name);
        $this->assertSame(2, $import->header_row);
        $this->assertSame('ORGANIZATIONAL UNIT (1)', $import->source_headers[0]['label']);
        $this->assertSame('ITEM NUMBER (2)', $import->source_headers[1]['label']);
        $this->assertSame('POSITION TITLE (3)', $import->source_headers[2]['label']);
        $this->assertSame(159, $import->plantilla_item_count);
        $this->assertSame(127, $import->rows()->count());
        $this->assertSame(32, $import->vacant_count);
        $this->assertSame(2802, $import->position_reference_count);

        foreach ($expectedDepartments as $office => $code) {
            $department = Department::where('code', $code)->firstOrFail();
            $this->assertSame($department->id, $departmentMap[hash('sha256', $office)] ?? null, $office);
        }

        $summary = $importer->mappingSummary($import, 1);
        foreach ([
            'MAYOR’S OFFICE (EXECUTIVE)',
            'MAYOR’S OFFICE (MENRO)',
            'VICE-MAYOR’S OFFICE',
        ] as $unresolvedOffice) {
            $this->assertArrayNotHasKey(hash('sha256', $unresolvedOffice), $departmentMap, $unresolvedOffice);
            $this->assertContains($summary['department_matches'][hash('sha256', $unresolvedOffice)]['status'], [
                'Needs HR Confirmation',
                'Unmatched',
            ]);
        }

        $eeo = Department::where('code', 'EEO')->firstOrFail();
        $this->actingAs(User::where('role', 'admin')->firstOrFail())
            ->get(route('employee-imports.show', [$import, 'office_column' => 1]))
            ->assertOk()
            ->assertSee("MAYOR'S OFFICE (ECONOMIC ENTERPRISE)")
            ->assertSee('Matched by Approved Alias')
            ->assertSee('value="'.$eeo->id.'" selected', false);

        $this->actingAs(User::where('role', 'admin')->firstOrFail())
            ->put(route('employee-imports.mapping', $import), ['office_source_column' => 1])
            ->assertRedirect()
            ->assertSessionHasNoErrors();
        $this->assertSame(
            $eeo->id,
            $import->fresh()->field_mappings['department_map'][hash('sha256', "MAYOR'S OFFICE (ECONOMIC ENTERPRISE)")]
        );
        $this->actingAs(User::where('role', 'admin')->firstOrFail())
            ->get(route('employee-imports.show', [$import, 'office_column' => 1]))
            ->assertOk()
            ->assertSee('value="'.$eeo->id.'" selected', false);
    }

    public function test_partial_department_mapping_revalidates_only_records_with_valid_assignments(): void
    {
        $department = $this->officialDepartment();
        Position::create(['department_id' => $department->id, 'title' => 'Import Test Position']);
        $unmatchedOffice = "MAYOR'S OFFICE (MENRO)";
        $import = $this->stage($this->workbookUpload(
            overrides: [7 => 'HRMO / PESO'],
            extraRows: [[0 => 'IMP-0002', 1 => 'Second, Person', 7 => $unmatchedOffice]]
        ));
        $unmatchedKey = hash('sha256', $unmatchedOffice);

        $this->putMapping($import, [
            'office_source_column' => 8,
            'department_map' => [$unmatchedKey => ''],
        ])->assertRedirect();

        $import->refresh();
        $rows = $import->rows()->orderBy('source_row')->get();
        $this->assertSame('ready', $rows[0]->status);
        $this->assertSame('needs_review', $rows[1]->status);
        $this->assertSame($unmatchedOffice, $rows[1]->source_data[7]['display_value']);
        $summary = app(EmployeeWorkbookImportService::class)->importSummary($import, 8);
        $this->assertSame(1, $summary['mapping_blocked_records']);
        $this->assertSame(0, $summary['corrections']);
        $this->assertSame('partially_ready', $import->status);
        $this->assertSame(1, $summary['importable']);
        $this->assertSame(1, $summary['awaiting_department_mapping']);

        $this->actingAs(User::where('role', 'admin')->firstOrFail())
            ->get(route('employee-imports.show', [$import, 'office_column' => 8, 'row_status' => 'awaiting_mapping']))
            ->assertOk()
            ->assertSee('Awaiting Mapping')
            ->assertSee($unmatchedOffice)
            ->assertDontSee('Records needing correction</span>');

        $this->actingAs(User::where('role', 'admin')->firstOrFail())
            ->post(route('employee-imports.confirm', $import), ['confirm_import' => '1'])
            ->assertRedirect();

        $this->assertDatabaseCount('employees', 1);
        $this->assertSame('completed_with_errors', $import->fresh()->status);
        $this->assertSame('needs_review', $rows[1]->fresh()->status);
    }

    public function test_mapping_incomplete_batch_never_displays_ready_or_imports_unvalidated_rows(): void
    {
        $import = $this->stage($this->workbookUpload(overrides: [
            7 => 'Unlisted Department',
            8 => 'Unlisted Position',
        ]));
        $office = 'Unlisted Department';
        $positionKey = hash('sha256', $office."\0Unlisted Position");

        $this->putMapping($import, [
            'office_source_column' => 8,
            'department_map' => [hash('sha256', $office) => ''],
            'position_map' => [$positionKey => ''],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $import->refresh();
        $summary = app(EmployeeWorkbookImportService::class)->importSummary($import, 8);
        $this->assertSame('mapping_required', $import->status);
        $this->assertSame(0, $summary['valid']);
        $this->assertSame(1, $summary['mapping_blocked_records']);

        $this->actingAs(User::where('role', 'admin')->firstOrFail())
            ->get(route('employee-imports.show', [$import, 'office_column' => 8]))
            ->assertOk()
            ->assertSee('Mapping required')
            ->assertSee('There are no valid records ready to import.');

        $this->actingAs(User::where('role', 'admin')->firstOrFail())
            ->post(route('employee-imports.confirm', $import), ['confirm_import' => '1'])
            ->assertRedirect()
            ->assertSessionHasErrors('mapping');

        $this->assertDatabaseCount('employees', 0);
    }

    public function test_import_rechecks_eligibility_when_a_mapped_position_becomes_inactive(): void
    {
        $department = $this->officialDepartment();
        $position = Position::create([
            'department_id' => $department->id,
            'title' => 'Import Test Position',
        ]);
        $import = $this->stage($this->workbookUpload());
        $officeKey = hash('sha256', 'Office H source');
        $positionKey = hash('sha256', "Office H source\0Import Test Position");

        $this->putMapping($import, [
            'office_source_column' => 8,
            'department_map' => [$officeKey => $department->id],
            'position_map' => [$positionKey => $position->id],
        ])->assertRedirect()->assertSessionHasNoErrors();
        $position->update(['is_active' => false]);

        $this->actingAs(User::where('role', 'admin')->firstOrFail())
            ->post(route('employee-imports.confirm', $import), ['confirm_import' => '1'])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertSame('completed_with_errors', $import->fresh()->status);
        $row = $import->rows()->firstOrFail();
        $this->assertSame('needs_review', $row->status);
        $this->assertContains('The mapped position is no longer active or does not match the department.', $row->issues);
        $this->assertDatabaseCount('employees', 0);
    }

    public function test_position_matching_uses_the_confirmed_department_and_normalized_title(): void
    {
        $department = $this->officialDepartment();
        $otherDepartment = Department::create(['name' => 'Other Approved Office']);
        $expectedPosition = Position::create(['department_id' => $department->id, 'title' => 'HR Officer']);
        Position::create(['department_id' => $otherDepartment->id, 'title' => 'HR Officer']);
        Position::create(['title' => 'HR Officer']);
        $import = $this->stage($this->workbookUpload(overrides: [
            7 => 'HRMO / PESO',
            8 => 'hr officer!',
        ]));
        $importer = app(EmployeeWorkbookImportService::class);
        $departmentMap = $importer->suggestedDepartmentMap($import, 8);
        $positionKey = hash('sha256', "HRMO / PESO\0hr officer!");
        $summary = $importer->mappingSummary($import, 8);

        $this->assertSame($expectedPosition->id, $importer->suggestedPositionMap($import, 8, $departmentMap)[$positionKey]);
        $this->assertSame('Automatically Matched', $summary['position_matches'][$positionKey]['status']);
    }

    public function test_position_matching_requires_hr_confirmation_for_conflicting_salary_grades(): void
    {
        $department = $this->officialDepartment();
        $position = Position::create([
            'department_id' => $department->id,
            'title' => 'HR Officer',
            'salary_grade' => '11',
        ]);
        $import = $this->stage($this->plantillaWorkbookUpload(office: 'HRMO/PESO'));
        $importer = app(EmployeeWorkbookImportService::class);
        $positionKey = hash('sha256', "HRMO/PESO\0HR Officer");
        $summary = $importer->mappingSummary($import, 1);

        $this->assertCount(1, $importer->positionPairs($import, 1));
        $this->assertArrayNotHasKey($positionKey, $summary['position_map']);
        $this->assertSame('Needs HR Confirmation', $summary['position_matches'][$positionKey]['status']);
        $this->assertStringContainsString('salary grade 10', $summary['position_matches'][$positionKey]['reason']);
        $this->assertStringContainsString('salary grade 11', $summary['position_matches'][$positionKey]['reason']);
        $this->assertSame($position->id, $summary['position_suggestions'][$positionKey][0]['id']);

        $this->actingAs(User::where('role', 'admin')->firstOrFail())
            ->get(route('employee-imports.show', [$import, 'office_column' => 1]))
            ->assertOk()
            ->assertSee('salary grade 10')
            ->assertSee('salary grade 11')
            ->assertSee('SG 11');

        $position->update(['salary_grade' => '10']);
        $matchedSummary = $importer->mappingSummary($import, 1);
        $this->assertSame($position->id, $matchedSummary['position_map'][$positionKey]);

        $conflictingImport = $this->stage($this->plantillaWorkbookUpload(
            office: 'HRMO/PESO',
            firstEmployeeOverrides: [3 => '12']
        ));
        $conflictingSummary = $importer->mappingSummary($conflictingImport, 1);
        $this->assertArrayNotHasKey($positionKey, $conflictingSummary['position_map']);
        $this->assertSame(
            'Workbook records show multiple salary grades for this position',
            $conflictingSummary['position_matches'][$positionKey]['reason']
        );
    }

    public function test_official_reference_positions_are_filtered_created_canonically_and_reused_during_partial_import(): void
    {
        $import = $this->stage($this->plantillaWorkbookUpload(
            office: 'HRMO/PESO',
            firstEmployeeOverrides: [2 => 'Unknown position']
        ));
        $this->assertSame(2, $import->position_reference_count);
        $this->assertSame(['HR Officer', 'Other official position'], $import->position_reference_titles);

        $importer = app(EmployeeWorkbookImportService::class);
        $knownPositionKey = hash('sha256', "HRMO/PESO\0HR Officer");
        $unknownPositionKey = hash('sha256', "HRMO/PESO\0Unknown position");
        $summary = $importer->mappingSummary($import, 1);
        $importSummary = $importer->importSummary($import, 1);
        $this->assertSame('Official Reference Match', $summary['position_matches'][$knownPositionKey]['status']);
        $this->assertArrayNotHasKey($unknownPositionKey, $summary['position_map']);
        $this->assertFalse($summary['positions']->contains('position', 'HR Officer'));
        $this->assertSame(2, $importSummary['positions_detected']);
        $this->assertSame(0, $importSummary['matched_positions']);
        $this->assertSame(1, $importSummary['reference_position_matches']);
        $this->assertSame(2, $importSummary['position_reference_count']);

        $this->actingAs(User::where('role', 'admin')->firstOrFail())
            ->get(route('employee-imports.show', [$import, 'office_column' => 1]))
            ->assertOk()
            ->assertSee('Existing HRIS positions matched')
            ->assertSee('Source position pairs with exact reference title')
            ->assertSee('1 / 2')
            ->assertSee('Available titles in Positions reference');

        $this->putMapping($import, ['office_source_column' => 1])->assertRedirect()->assertSessionHasNoErrors();

        $position = Position::query()->where('department_id', $this->officialDepartment()->id)
            ->where('title', 'HR Officer')
            ->firstOrFail();
        $this->assertSame('10', $position->salary_grade);
        $this->assertSame($position->id, $import->fresh()->field_mappings['position_map'][$knownPositionKey]);
        $this->assertArrayNotHasKey($unknownPositionKey, $import->fresh()->field_mappings['position_map']);
        $this->assertSame('partially_ready', $import->fresh()->status);
        $this->assertSame(1, $importer->importSummary($import, 1)['importable']);
        $this->assertSame(1, $importer->importSummary($import, 1)['awaiting_position_mapping']);

        $this->actingAs(User::where('role', 'admin')->firstOrFail())
            ->post(route('employee-imports.confirm', $import), ['confirm_import' => '1'])
            ->assertRedirect();
        $this->assertSame('completed_with_errors', $import->fresh()->status);
        $this->assertSame(1, $import->fresh()->imported_count);
        $this->assertSame('needs_review', $import->rows()->where('source_row', 4)->firstOrFail()->status);

        $reimport = $this->stage($this->plantillaWorkbookUpload(
            office: 'HRMO/PESO',
            firstEmployeeOverrides: [2 => 'Unknown position']
        ));
        $reimportSummary = $importer->mappingSummary($reimport, 1);
        $this->assertSame($position->id, $reimportSummary['position_map'][$knownPositionKey]);
        $this->assertArrayNotHasKey($unknownPositionKey, $reimportSummary['position_map']);
        $this->assertSame(1, Position::query()->where('department_id', $position->department_id)
            ->where('title', 'HR Officer')->count());

        $formattedReimport = $this->stage($this->plantillaWorkbookUpload(
            office: 'HRMO/PESO',
            firstEmployeeOverrides: [2 => ' hr officer! ']
        ));
        $formattedKey = hash('sha256', "HRMO/PESO\0hr officer!");
        $this->assertSame($position->id, $importer->mappingSummary($formattedReimport, 1)['position_map'][$formattedKey]);
    }

    public function test_creating_a_position_reuses_an_existing_unassigned_position(): void
    {
        $department = $this->officialDepartment();
        $position = Position::create(['title' => 'Existing Shared Position']);
        $import = $this->stage($this->workbookUpload(overrides: [
            7 => 'HRMO/PESO',
            8 => 'Existing Shared Position',
        ]));
        $positionKey = hash('sha256', "HRMO/PESO\0Existing Shared Position");

        $this->putMapping($import, [
            'office_source_column' => 8,
            'position_map' => [$positionKey => 'create'],
            'create_position' => [$positionKey => '1'],
        ])->assertRedirect();

        $this->assertSame(1, Position::where('title', 'Existing Shared Position')->count());
        $this->assertSame($position->id, $import->fresh()->field_mappings['position_map'][$positionKey]);
        $this->assertSame($department->id, $import->fresh()->field_mappings['department_map'][hash('sha256', 'HRMO/PESO')]);
    }

    public function test_position_directory_designation_assigns_office_head_role_automatically(): void
    {
        config(['hris.employee_import.office_head_designations' => []]);
        $department = $this->officialDepartment();
        $position = Position::create([
            'department_id' => $department->id,
            'title' => 'Office Director',
            'is_office_head_designation' => true,
        ]);
        $import = $this->stage($this->workbookUpload(overrides: [7 => 'HRMO/PESO', 8 => $position->title]));
        $this->putMapping($import, ['office_source_column' => 8])->assertRedirect();

        $row = $import->rows()->firstOrFail();
        $this->assertSame('office_head', $row->review_data['classification']['role']);
        $this->assertSame('office_head', $row->review_data['classification']['suggested_role']);
        $this->actingAs(User::where('role', 'admin')->firstOrFail())
            ->post(route('employee-imports.confirm', $import), ['confirm_import' => '1'])
            ->assertRedirect();

        $employee = Employee::where('employee_no', 'IMP-0001')->firstOrFail();
        $this->assertSame('office_head', $employee->user->role);
        $this->assertSame($employee->user->id, $department->fresh()->head_user_id);
    }

    public function test_verified_municipal_mayor_role_is_suggested_and_requires_admin_confirmation(): void
    {
        $department = Department::create([
            'name' => 'Mayor’s Office (Executive)',
            'code' => 'MAYOR-EXEC',
            'is_active' => true,
        ]);
        $position = Position::create(['department_id' => $department->id, 'title' => 'Municipal Mayor']);
        $office = 'Mayor’s Office (Executive)';
        config(['hris.employee_import.official_departments' => [
            ...config('hris.employee_import.official_departments'),
            ['name' => $office, 'code' => 'MAYOR-EXEC'],
        ]]);
        $sourcePosition = 'Municipal Mayor';
        $import = $this->stage($this->workbookUpload(
            name: 'Isidro Talosig Cabaddu',
            overrides: [7 => $office, 8 => $sourcePosition]
        ));
        Notification::fake();
        $this->putMapping($import, [
            'office_source_column' => 8,
            'department_map' => [hash('sha256', $office) => $department->id],
            'position_map' => [hash('sha256', $office."\0".$sourcePosition) => $position->id],
        ])->assertRedirect();

        $row = $import->rows()->firstOrFail();
        $this->assertSame('needs_review', $row->status);
        $this->assertSame('mayor', $row->review_data['classification']['suggested_role']);
        $this->assertSame('employee', $row->review_data['classification']['role']);

        $importer = app(EmployeeWorkbookImportService::class);
        $summary = $importer->importSummary($import, 8);
        $this->assertSame(1, $summary['awaiting_role_confirmation']);
        $this->assertSame(0, $summary['employees']);
        $this->assertNull($importer->roleReviewSummary($import, $row)['confirmed_role']);
        $this->assertTrue($importer->roleReviewSummary($import, $row)['awaiting_confirmation']);
        $this->actingAs(User::where('role', 'admin')->firstOrFail())
            ->get(route('employee-imports.show', [$import, 'office_column' => 8]))
            ->assertOk()
            ->assertSee('Awaiting HR role confirmation')
            ->assertSee('Awaiting HR confirmation')
            ->assertDontSee('<span class="role-badge role-badge-employee">Employee</span>', false);

        $parsedName = app(EmployeeWorkbookImportService::class)->parsedName($row);
        $this->actingAs(User::where('role', 'admin')->firstOrFail())
            ->put(route('employee-imports.rows.review', [$import, $row]), [
                'first_name' => $parsedName['first_name'],
                'middle_name' => $parsedName['middle_name'],
                'last_name' => $parsedName['last_name'],
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();
        $row->refresh();
        $this->assertTrue($importer->roleReviewSummary($import, $row)['awaiting_confirmation']);

        $this->actingAs(User::where('role', 'admin')->firstOrFail())
            ->put(route('employee-imports.rows.review', [$import, $row]), [
                'first_name' => $parsedName['first_name'],
                'middle_name' => $parsedName['middle_name'],
                'last_name' => $parsedName['last_name'],
                'role' => 'mayor',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->actingAs(User::where('role', 'admin')->firstOrFail())
            ->post(route('employee-imports.confirm', $import), ['confirm_import' => '1'])
            ->assertRedirect();

        $employee = Employee::where('first_name', 'Isidro')->firstOrFail();
        $this->assertSame('mayor', $employee->user->role);
        $this->assertTrue($employee->user->isMayor());
        $this->assertSame(1, User::where('role', 'mayor')->count());
    }

    public function test_imported_mayor_candidate_is_blocked_when_a_different_active_mayor_exists(): void
    {
        $existingMayor = User::create([
            'name' => 'Existing Mayor Account',
            'username' => 'existing.mayor',
            'email' => 'existing.mayor@example.test',
            'password' => 'ExistingMayorPassword123!',
            'role' => 'mayor',
            'is_active' => true,
        ]);
        $existingMayorHash = $existingMayor->password;
        $department = Department::create([
            'name' => 'Mayor’s Office (Executive)',
            'code' => 'MAYOR-EXEC',
            'is_active' => true,
        ]);
        $position = Position::create(['department_id' => $department->id, 'title' => 'Municipal Mayor']);
        $office = 'Mayor’s Office (Executive)';
        config(['hris.employee_import.official_departments' => [
            ...config('hris.employee_import.official_departments'),
            ['name' => $office, 'code' => 'MAYOR-EXEC'],
        ]]);
        $sourcePosition = 'Municipal Mayor';
        $import = $this->stage($this->workbookUpload(
            name: 'Isidro Talosig Cabaddu',
            overrides: [7 => $office, 8 => $sourcePosition]
        ));
        $this->putMapping($import, [
            'office_source_column' => 8,
            'department_map' => [hash('sha256', $office) => $department->id],
            'position_map' => [hash('sha256', $office."\0".$sourcePosition) => $position->id],
        ])->assertRedirect();

        $row = $import->rows()->firstOrFail();
        $this->assertSame('needs_review', $row->status);
        $this->assertStringContainsString('different Mayor account', implode(' ', $row->issues));
        $this->assertSame('mayor', $row->review_data['classification']['suggested_role']);

        $parsedName = app(EmployeeWorkbookImportService::class)->parsedName($row);
        $this->actingAs(User::where('role', 'admin')->firstOrFail())
            ->put(route('employee-imports.rows.review', [$import, $row]), [
                'first_name' => $parsedName['first_name'],
                'middle_name' => $parsedName['middle_name'],
                'last_name' => $parsedName['last_name'],
                'role' => 'employee',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();
        $this->actingAs(User::where('role', 'admin')->firstOrFail())
            ->post(route('employee-imports.confirm', $import), ['confirm_import' => '1'])
            ->assertRedirect();

        $this->assertSame('mayor', $existingMayor->fresh()->role);
        $this->assertSame($existingMayorHash, $existingMayor->fresh()->password);
        $this->assertSame('employee', Employee::where('first_name', 'Isidro')->firstOrFail()->user->role);
    }

    public function test_admin_role_correction_updates_department_assignment_and_is_audited_without_changing_credentials(): void
    {
        $department = $this->officialDepartment();
        $position = Position::create(['department_id' => $department->id, 'title' => 'Import Test Position']);
        $import = $this->stage($this->workbookUpload(overrides: [7 => 'HRMO/PESO']));
        Notification::fake();
        $this->putMapping($import, [
            'office_source_column' => 8,
            'department_map' => [hash('sha256', 'Office H source') => $department->id],
            'position_map' => [hash('sha256', "Office H source\0Import Test Position") => $position->id],
        ])->assertRedirect();
        $admin = User::where('role', 'admin')->firstOrFail();
        $this->actingAs($admin)
            ->post(route('employee-imports.confirm', $import), ['confirm_import' => '1'])
            ->assertRedirect();

        $employee = Employee::where('employee_no', 'IMP-0001')->firstOrFail();
        $user = $employee->user;
        $user->forceFill([
            'password' => 'ChangedByEmployee123!',
            'must_change_password' => false,
            'account_setup_completed' => true,
        ])->save();
        $passwordHash = $user->fresh()->password;
        $row = $import->fresh()->rows()->firstOrFail();

        $this->actingAs($admin)
            ->put(route('employee-imports.rows.role', [$import, $row]), [
                'role' => 'office_head',
                'reason' => 'Verified department head assignment by HR Admin.',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $user->refresh();
        $this->assertSame('office_head', $user->role);
        $this->assertSame($user->id, $department->fresh()->head_user_id);
        $this->assertTrue($position->fresh()->is_office_head_designation);
        $this->assertSame($passwordHash, $user->password);
        $this->assertFalse($user->must_change_password);
        $this->assertTrue($user->account_setup_completed);
        $this->assertTrue(Hash::check('ChangedByEmployee123!', $user->password));

        $audit = AuditLog::query()
            ->where('action', 'employee_import.role_changed')
            ->where('subject_type', User::class)
            ->where('subject_id', $user->id)
            ->latest('id')
            ->firstOrFail();
        $this->assertSame($admin->id, $audit->user_id);
        $this->assertSame('employee', $audit->metadata['previous_role']);
        $this->assertSame('office_head', $audit->metadata['new_role']);
        $this->assertSame($employee->id, $audit->metadata['employee_id']);
        $this->assertSame($admin->id, $audit->metadata['administrator_id']);
        $this->actingAs($admin)
            ->get(route('employee-imports.show', [$import, 'row_status' => 'role_review']))
            ->assertOk()
            ->assertSee('Imported employee accounts')
            ->assertSee('Office Head')
            ->assertSee('Suggested System Role');

        $reimport = $this->stage($this->workbookUpload(overrides: [7 => 'HRMO/PESO']));
        $this->putMapping($reimport, [
            'office_source_column' => 8,
            'department_map' => [hash('sha256', 'Office H source') => $department->id],
            'position_map' => [hash('sha256', "Office H source\0Import Test Position") => $position->id],
        ])->assertRedirect();
        $this->assertSame('ready_to_update', $reimport->rows()->firstOrFail()->status);
        $this->actingAs($admin)
            ->post(route('employee-imports.confirm', $reimport), ['confirm_import' => '1'])
            ->assertRedirect();
        $this->assertSame('office_head', $user->fresh()->role);
        $this->assertSame($passwordHash, $user->fresh()->password);
        $this->assertFalse($user->fresh()->must_change_password);
        $this->assertTrue($user->fresh()->account_setup_completed);
        $this->assertSame($user->id, $department->fresh()->head_user_id);
    }

    public function test_normalized_name_matches_require_confirmation_before_creating_a_second_employee(): void
    {
        $department = $this->officialDepartment();
        Position::create(['department_id' => $department->id, 'title' => 'Import Test Position']);
        Employee::create([
            'department_id' => $department->id,
            'employee_no' => 'EXIST-0001',
            'first_name' => 'Test',
            'last_name' => 'Person',
            'employment_status' => 'Active',
        ]);
        $import = $this->stage($this->workbookUpload());
        $this->putMapping($import, ['office_source_column' => 8])->assertRedirect();
        $row = $import->rows()->firstOrFail();
        $this->assertSame('needs_review', $row->status);
        $this->assertStringContainsString('same normalized name', implode(' ', $row->issues));
        $this->assertSame(1, app(EmployeeWorkbookImportService::class)->importSummary($import, 8)['possible_duplicates']);

        $this->actingAs(User::where('role', 'admin')->firstOrFail())
            ->put(route('employee-imports.rows.review', [$import, $row]), [
                'first_name' => 'Test',
                'last_name' => 'Person',
                'employee_no' => 'IMP-0001',
                'sex' => 'Female',
                'date_of_birth' => '1990-01-01',
                'position_level' => 'Level 1',
                'source_classification' => 'CAT-A',
                'employment_type' => 'Permanent',
                'email' => 'imp-0001@example.test',
                'confirm_distinct_employee' => '1',
            ])->assertRedirect();

        $this->assertSame('ready', $row->fresh()->status);
        $this->assertSame(0, app(EmployeeWorkbookImportService::class)->importSummary($import, 8)['possible_duplicates']);
        $this->actingAs(User::where('role', 'admin')->firstOrFail())
            ->post(route('employee-imports.confirm', $import), ['confirm_import' => '1'])
            ->assertRedirect();
        $this->assertDatabaseCount('employees', 2);
    }

    public function test_failed_account_creation_rolls_back_employee_and_account_inserts(): void
    {
        $department = $this->officialDepartment();
        Position::create(['department_id' => $department->id, 'title' => 'Import Test Position']);
        User::create([
            'name' => 'Existing Username',
            'username' => 'test.person',
            'email' => 'existing.username@example.test',
            'password' => 'ExistingPassword123!',
            'role' => 'employee',
            'is_active' => true,
        ]);
        $import = $this->stage($this->workbookUpload());
        $this->putMapping($import, ['office_source_column' => 8])->assertRedirect();
        $import->refresh();
        $initialUserCount = User::count();
        $usernameGenerator = \Mockery::mock(EmployeeUsernameGenerator::class);
        $usernameGenerator->shouldReceive('generateForNameParts')->once()->andReturn('test.person');
        $this->app->instance(EmployeeUsernameGenerator::class, $usernameGenerator);

        $completed = app(EmployeeWorkbookImportService::class)->confirm(
            $import,
            User::where('role', 'admin')->firstOrFail()->id
        );

        $this->assertDatabaseCount('employees', 0);
        $this->assertSame($initialUserCount, User::count());
        $this->assertSame('completed_with_errors', $completed->status);
        $this->assertSame('failed', $import->rows()->firstOrFail()->status);
        $this->assertNull($import->rows()->firstOrFail()->employee_id);
    }

    public function test_plantilla_worksheet_detects_row_two_headers_excludes_vacancies_and_reimports_idempotently(): void
    {
        $department = $this->officialDepartment();
        Position::create(['department_id' => $department->id, 'title' => 'HR Officer']);
        $file = $this->plantillaWorkbookUpload();
        $import = $this->stage($file);

        $this->assertSame('PLANTILLA', $import->worksheet_name);
        $this->assertSame(2, $import->header_row);
        $this->assertCount(8, $import->worksheet_names);
        $this->assertCount(35, $import->source_headers);
        $this->assertSame(2, $import->row_count);
        $this->assertSame(4, $import->source_row_count);
        $this->assertSame(1, $import->excluded_rows_count);
        $this->assertSame(3, $import->plantilla_item_count);
        $this->assertSame(1, $import->vacant_count);
        $this->assertSame(2, $import->position_reference_count);
        $this->assertSame([4, 6], $import->rows()->orderBy('source_row')->pluck('source_row')->all());
        $this->assertSame(['JUAN', 'M.', 'DELA CRUZ', null], array_values($this->app
            ->make(EmployeeWorkbookImportService::class)
            ->parsedName($import->rows()->firstOrFail())));
        $this->assertSame('P', $import->rows()->firstOrFail()->source_data[20]['display_value']);
        $this->assertSame('f', $import->rows()->firstOrFail()->source_data[17]['data_type']);
        $this->assertNotEmpty($import->rows()->firstOrFail()->source_data[17]['display_value']);
        $this->assertDatabaseCount('employees', 0);

        $this->actingAs(User::where('role', 'admin')->firstOrFail())
            ->get(route('employee-imports.show', [$import, 'office_column' => 1]))
            ->assertOk()
            ->assertSee('Plantilla Guidelines')
            ->assertSee('ORGANIZATIONAL UNIT (1)')
            ->assertSee('headers on row 2');

        $this->putMapping($import, ['office_source_column' => 1])->assertRedirect();
        $import->refresh();
        $this->assertSame(['ready', 'ready'], $import->rows()->orderBy('source_row')->pluck('status')->all());
        $this->actingAs(User::where('role', 'admin')->firstOrFail())
            ->post(route('employee-imports.confirm', $import), ['confirm_import' => '1'])
            ->assertRedirect();

        $employees = Employee::orderBy('first_name')->get();
        $this->assertCount(2, $employees);
        $this->assertSame(2, $import->fresh()->imported_count);
        $this->assertSame(2, $import->fresh()->accounts_created_count);
        $this->assertSame(['E', 'P'], EmployeeServiceProfile::orderBy('source_classification')->pluck('source_classification')->all());
        $this->assertSame(2, EmployeeServiceProfile::whereNotNull('source_identity_hash')->count());
        $this->assertSame(2, EmployeeServiceProfile::whereNotNull('plantilla_item_no')->count());
        foreach ($employees as $employee) {
            $this->assertStringStartsWith('HRIS-', $employee->employee_no);
            $this->assertSame($department->id, $employee->department_id);
            $this->assertSame('employee', $employee->user->role);
            $this->assertTrue($employee->user->must_change_password);
        }
        $credentialsBeforeReimport = [];
        foreach (Employee::with('user')->get() as $employee) {
            $employee->user->forceFill([
                'password' => 'ChangedByEmployee123!',
                'must_change_password' => false,
                'account_setup_completed' => true,
            ])->save();
            $user = $employee->user->fresh();
            $credentialsBeforeReimport[$user->id] = [
                'password' => $user->password,
                'role' => $user->role,
                'must_change_password' => $user->must_change_password,
                'account_setup_completed' => $user->account_setup_completed,
            ];
        }

        $reimport = $this->stage($this->plantillaWorkbookUpload());
        $this->assertSame(['existing_to_update', 'existing_to_update'], $reimport->rows()->orderBy('source_row')->pluck('status')->all());
        $this->putMapping($reimport, ['office_source_column' => 1])->assertRedirect();
        $this->actingAs(User::where('role', 'admin')->firstOrFail())
            ->post(route('employee-imports.confirm', $reimport), ['confirm_import' => '1'])
            ->assertRedirect();

        $this->assertDatabaseCount('employees', 2);
        $this->assertSame(2, $reimport->fresh()->updated_count);
        $this->assertSame(0, $reimport->fresh()->accounts_created_count);
        foreach (Employee::with('user')->get() as $employee) {
            $this->assertSame($credentialsBeforeReimport[$employee->user->id]['password'], $employee->user->password);
            $this->assertSame($credentialsBeforeReimport[$employee->user->id]['role'], $employee->user->role);
            $this->assertFalse($employee->user->must_change_password);
            $this->assertTrue($employee->user->account_setup_completed);
            $this->assertTrue(Hash::check('ChangedByEmployee123!', $employee->user->password));
        }
    }

    public function test_official_department_structure_has_exactly_sixteen_offices_and_excludes_pnp_and_bfp(): void
    {
        $officialNames = collect(config('hris.employee_import.official_departments'))
            ->pluck('name')
            ->all();

        $this->assertCount(16, $officialNames);
        $this->assertSame(16, Department::query()->whereIn('name', $officialNames)->count());
        $this->assertFalse(Department::query()->whereIn('code', ['PNP', 'BFP'])->exists());
    }

    public function test_plantilla_records_for_pnp_and_bfp_are_excluded_from_employee_imports(): void
    {
        foreach (['PNP', 'PHILIPPINE NATIONAL POLICE', 'BFP', 'BUREAU OF FIRE PROTECTION'] as $office) {
            $import = $this->stage($this->plantillaWorkbookUpload($office));

            $this->assertSame(3, $import->plantilla_item_count);
            $this->assertSame(1, $import->vacant_count);
            $this->assertSame(2, $import->excluded_office_count);
            $this->assertSame(3, $import->excluded_rows_count);
            $this->assertSame(0, $import->rows()->count());
            $this->assertDatabaseCount('employees', 0);
            $this->assertDatabaseMissing('departments', ['code' => 'PNP']);
            $this->assertDatabaseMissing('departments', ['code' => 'BFP']);
        }
    }

    public function test_missing_source_email_does_not_block_employee_or_account_creation(): void
    {
        $department = $this->officialDepartment();
        $position = Position::create(['department_id' => $department->id, 'title' => 'Import Test Position']);
        $import = $this->stage($this->workbookUpload(includeEmail: false));
        $this->putMapping($import, [
            'office_source_column' => 8,
            'department_map' => [hash('sha256', 'Office H source') => $department->id],
            'position_map' => [hash('sha256', "Office H source\0Import Test Position") => $position->id],
        ])->assertRedirect();

        $row = $import->rows()->firstOrFail();
        $this->assertSame('ready', $row->status);
        $this->assertDatabaseCount('employees', 0);

        $this->actingAs(User::where('role', 'admin')->firstOrFail())
            ->post(route('employee-imports.confirm', $import), ['confirm_import' => '1'])
            ->assertRedirect();
        $employee = Employee::where('employee_no', 'IMP-0001')->firstOrFail();
        $this->assertNull($employee->user->email);
        $this->assertSame('test.person', $employee->user->username);
        $this->assertTrue($employee->user->must_change_password);
        $this->assertFalse($employee->user->account_setup_completed);
        $this->assertSame('employee', $employee->user->role);
    }

    public function test_legacy_xls_workbooks_can_be_uploaded_and_analyzed(): void
    {
        $import = $this->stage($this->workbookUpload(extension: 'xls'));

        $this->assertSame('mapping_required', $import->status);
        $this->assertCount(28, $import->source_headers);
        $this->assertSame('Office H source', $import->rows()->firstOrFail()->source_data[7]['display_value']);
    }

    public function test_imported_account_can_set_its_password_from_a_single_use_reset_link(): void
    {
        $user = User::create([
            'name' => 'Imported Employee',
            'email' => 'setup.employee@example.test',
            'password' => 'RandomUnsharedPassword123!',
            'role' => 'employee',
            'is_active' => true,
            'must_change_password' => true,
            'account_setup_completed' => false,
        ]);
        $token = Password::createToken($user);

        $this->post(route('password.update'), [
            'token' => $token,
            'email' => $user->email,
            'password' => 'EmployeeSecurePass123!',
            'password_confirmation' => 'EmployeeSecurePass123!',
        ])->assertRedirect(route('login'));

        $this->assertTrue(Hash::check('EmployeeSecurePass123!', $user->fresh()->password));
        $this->assertFalse(Hash::check('RandomUnsharedPassword123!', $user->fresh()->password));
        $this->assertFalse($user->fresh()->must_change_password);
        $this->assertFalse($user->fresh()->account_setup_completed);
        $this->post(route('login.store'), [
            'email' => $user->email,
            'password' => 'EmployeeSecurePass123!',
        ])->assertRedirect(route('account.setup'));
    }

    public function test_common_name_formats_keep_middle_initials_and_compound_surnames(): void
    {
        $examples = [
            'ABECILLA, DOMINADOR P.' => ['DOMINADOR', 'P.', 'ABECILLA', null],
            'AGPALZA, FLORYNETH P.' => ['FLORYNETH', 'P.', 'AGPALZA', null],
            'ALARIO, JOENA C.' => ['JOENA', 'C.', 'ALARIO', null],
            'DE LA CRUZ, MARIA ELENA' => ['MARIA', 'ELENA', 'DE LA CRUZ', null],
            'Maria Elena de la Cruz' => ['Maria', 'Elena', 'de la Cruz', null],
            'SMITH JR., JOHN P.' => ['JOHN', 'P.', 'SMITH', 'Jr.'],
        ];
        $importer = app(EmployeeWorkbookImportService::class);

        foreach ($examples as $sourceName => [$firstName, $middleName, $lastName, $suffix]) {
            $import = $this->stage($this->workbookUpload($sourceName));
            $row = $import->rows()->firstOrFail();
            $parsed = $importer->parsedName($row);

            $this->assertSame($sourceName, $row->source_data[1]['display_value']);
            $this->assertSame($firstName, $parsed['first_name']);
            $this->assertSame($middleName, $parsed['middle_name']);
            $this->assertSame($lastName, $parsed['last_name']);
            $this->assertSame($suffix, $parsed['suffix']);
        }
    }

    public function test_valid_rows_import_while_problematic_rows_can_be_corrected_and_resumed(): void
    {
        $department = $this->officialDepartment();
        $position = Position::create(['department_id' => $department->id, 'title' => 'Import Test Position']);
        $import = $this->stage($this->workbookUpload('Good, Employee', [], [
            [0 => 'IMP-0002', 1 => 'Needs, Correction', 3 => '', 5 => ''],
        ]));
        $this->assertSame('', $import->rows()->where('source_row', 3)->firstOrFail()->source_data[5]['display_value']);
        $officeKey = hash('sha256', 'Office H source');
        $positionKey = hash('sha256', "Office H source\0Import Test Position");

        $this->putMapping($import, [
            'office_source_column' => 8,
            'employment_status' => 'Active',
            'date_target' => 'source_only',
            'department_map' => [$officeKey => $department->id],
            'position_map' => [$positionKey => $position->id],
        ])->assertRedirect();

        $import->refresh();
        $this->assertSame(1, $import->review_count);
        $this->actingAs(User::where('role', 'admin')->firstOrFail())
            ->post(route('employee-imports.confirm', $import), ['confirm_import' => '1'])
            ->assertRedirect();
        $import->refresh();
        $this->assertSame('completed_with_errors', $import->status);
        $this->assertSame(1, $import->imported_count);
        $this->assertDatabaseHas('employees', ['employee_no' => 'IMP-0001']);
        $this->assertDatabaseMissing('employees', ['employee_no' => 'IMP-0002']);

        $problemRow = $import->rows()->where('source_row', 3)->firstOrFail();
        $this->assertContains('Birth date is missing, invalid, or not in the past.', $problemRow->issues);
        $this->assertContains('Gender is missing or has an unsupported value.', $problemRow->issues);
        $this->actingAs(User::where('role', 'admin')->firstOrFail())
            ->put(route('employee-imports.rows.review', [$import, $problemRow]), [
                'first_name' => 'Needs',
                'middle_name' => '',
                'last_name' => 'Correction',
                'suffix' => '',
                'sex' => 'F',
                'date_of_birth' => '1990-01-01',
                'email' => 'imp-0002@example.test',
            ])->assertRedirect();
        $this->actingAs(User::where('role', 'admin')->firstOrFail())
            ->post(route('employee-imports.confirm', $import), ['confirm_import' => '1'])
            ->assertRedirect();

        $this->assertSame('completed', $import->fresh()->status);
        $this->assertSame(2, $import->fresh()->imported_count);
        $this->assertDatabaseCount('employees', 2);
        $correctedEmployee = Employee::where('employee_no', 'IMP-0002')->firstOrFail();
        $this->assertSame('F', $correctedEmployee->sex);
        $this->assertSame('1990-01-01', $correctedEmployee->date_of_birth->toDateString());
        $this->actingAs(User::where('role', 'admin')->firstOrFail())
            ->post(route('employee-imports.confirm', $import), ['confirm_import' => '1'])
            ->assertSessionHasErrors('mapping');
        $this->assertDatabaseCount('employees', 2);
    }

    public function test_existing_employees_are_updated_and_non_hr_roles_cannot_run_imports(): void
    {
        $department = $this->officialDepartment();
        $position = Position::create(['department_id' => $department->id, 'title' => 'Existing Position']);
        $targetPosition = Position::create([
            'department_id' => $department->id,
            'title' => 'Import Target Position',
        ]);
        $existing = Employee::create([
            'department_id' => $department->id,
            'position_id' => $position->id,
            'employee_no' => 'IMP-0001',
            'first_name' => 'Existing',
            'last_name' => 'Record',
            'employment_status' => 'Active',
        ]);
        $import = $this->stage($this->workbookUpload());

        $employeeUser = User::create([
            'name' => 'TEST Employee',
            'email' => 'import-test-employee@example.test',
            'password' => 'TestPassword123!',
            'role' => 'employee',
            'is_active' => true,
        ]);
        $this->actingAs($employeeUser)
            ->get(route('employee-imports.index'))
            ->assertForbidden();
        $this->actingAs($employeeUser)
            ->put(route('employee-imports.mapping', $import), [
                'office_source_column' => 8,
                'department_map' => [hash('sha256', 'Office H source') => $department->id],
                'create_position' => [hash('sha256', "Office H source\0Unauthorized Position") => '1'],
                'new_positions' => [hash('sha256', "Office H source\0Unauthorized Position") => [
                    'title' => 'Unauthorized Position',
                ]],
            ])
            ->assertForbidden();
        $this->assertDatabaseMissing('positions', ['title' => 'Unauthorized Position']);
        $this->actingAs($employeeUser)
            ->post(route('employee-imports.confirm', $import), ['confirm_import' => '1'])
            ->assertForbidden();

        $this->assertSame('existing_to_update', $import->rows()->firstOrFail()->status);
        $this->assertSame('Existing', $existing->fresh()->first_name);
        $this->assertDatabaseCount('employees', 1);
        $this->putMapping($import, [
            'office_source_column' => 8,
            'department_map' => [hash('sha256', 'Office H source') => $department->id],
            'position_map' => [hash('sha256', "Office H source\0Import Test Position") => $targetPosition->id],
        ])->assertRedirect();
        $this->assertSame('ready_to_update', $import->rows()->firstOrFail()->status);
        $importAdmin = User::where('role', 'admin')->firstOrFail();
        $this->actingAs($importAdmin)->post(route('employee-imports.confirm', $import), ['confirm_import' => '1'])
            ->assertRedirect();

        $existing->refresh();
        $this->assertSame('Test', $existing->first_name);
        $this->assertSame($department->id, $existing->department_id);
        $this->assertSame($targetPosition->id, $existing->position_id);
        $this->assertNotNull($existing->user_id);
        $this->assertSame('employee', $existing->user->role);
        $this->assertSame(1, $import->fresh()->updated_count);
        $this->assertSame(1, $import->fresh()->accounts_created_count);
        $this->assertDatabaseCount('employees', 1);
        $this->assertDatabaseHas('employee_assignment_histories', [
            'employee_id' => $existing->id,
            'change_type' => 'updated',
            'previous_department_id' => $department->id,
            'previous_position_id' => $position->id,
            'department_id' => $department->id,
            'position_id' => $targetPosition->id,
            'changed_by' => $importAdmin->id,
        ]);
        $this->assertSame(1, EmployeeAssignmentHistory::where('employee_id', $existing->id)->count());
        $this->actingAs(User::where('role', 'admin')->firstOrFail())
            ->get(route('employee-imports.show', $import))
            ->assertOk()
            ->assertSee('Employee records updated')
            ->assertSee('Updated');

        $reimport = $this->stage($this->workbookUpload());
        $this->putMapping($reimport, [
            'office_source_column' => 8,
            'department_map' => [hash('sha256', 'Office H source') => $department->id],
            'position_map' => [hash('sha256', "Office H source\0Import Test Position") => $targetPosition->id],
        ])->assertRedirect();
        $reimport->refresh();
        $this->assertSame('ready_to_update', $reimport->rows()->firstOrFail()->status);
        $this->actingAs(User::where('role', 'admin')->firstOrFail())
            ->post(route('employee-imports.confirm', $reimport), ['confirm_import' => '1'])
            ->assertRedirect();
        $this->assertSame(1, Employee::count());
        $this->assertSame(1, $reimport->fresh()->updated_count);
        $this->assertSame(0, $reimport->fresh()->accounts_created_count);
        $this->assertSame(1, EmployeeAssignmentHistory::where('employee_id', $existing->id)->count());
    }

    public function test_import_skips_protected_admin_accounts_without_modifying_employee_or_login_data(): void
    {
        $department = $this->officialDepartment();
        $position = Position::create(['department_id' => $department->id, 'title' => 'Import Test Position']);
        $user = User::create([
            'name' => 'Protected Administrator',
            'email' => 'protected.admin@example.test',
            'password' => 'PreservedPassword123!',
            'role' => 'admin',
            'is_active' => true,
            'can_final_approve' => true,
        ]);
        $employee = Employee::create([
            'user_id' => $user->id,
            'department_id' => $department->id,
            'position_id' => $position->id,
            'employee_no' => 'IMP-0001',
            'first_name' => 'Old',
            'last_name' => 'Name',
            'email' => $user->email,
            'employment_status' => 'Separated',
        ]);
        $import = $this->stage($this->workbookUpload());
        Notification::fake();
        $this->putMapping($import, ['office_source_column' => 8])->assertRedirect();
        $this->actingAs(User::where('role', 'admin')->firstOrFail())
            ->post(route('employee-imports.confirm', $import), ['confirm_import' => '1'])
            ->assertRedirect();

        $employee->refresh();
        $user->refresh();
        $this->assertSame('Old', $employee->first_name);
        $this->assertSame('Separated', $employee->employment_status);
        $this->assertSame('protected.admin@example.test', $user->email);
        $this->assertSame('admin', $user->role);
        $this->assertTrue(Hash::check('PreservedPassword123!', $user->password));
        $this->assertTrue($user->can_final_approve);
        $this->assertSame('duplicate', $import->rows()->firstOrFail()->status);
        $this->assertSame(0, $import->fresh()->updated_count);
        $this->assertSame(0, $import->fresh()->accounts_created_count);
        $this->assertSame(1, $import->fresh()->skipped_count);
        Notification::assertNothingSent();
    }

    public function test_reimport_preserves_linked_employee_password_and_change_status_without_duplicate_account(): void
    {
        $department = $this->officialDepartment();
        $position = Position::create(['department_id' => $department->id, 'title' => 'Import Test Position']);
        $admin = User::where('role', 'admin')->firstOrFail();
        $adminPasswordHash = $admin->password;
        $user = User::create([
            'name' => 'Existing Employee',
            'username' => 'existing.employee',
            'email' => null,
            'password' => 'ExistingEmployeePassword123!',
            'role' => 'employee',
            'is_active' => true,
            'can_final_approve' => false,
        ]);
        $user->forceFill([
            'must_change_password' => false,
            'account_setup_completed' => true,
        ])->save();
        $passwordHash = $user->fresh()->password;
        $employee = Employee::create([
            'user_id' => $user->id,
            'department_id' => $department->id,
            'position_id' => $position->id,
            'employee_no' => 'IMP-0001',
            'first_name' => 'Existing',
            'last_name' => 'Employee',
            'employment_status' => 'Active',
        ]);
        $import = $this->stage($this->workbookUpload());
        $this->putMapping($import, [
            'office_source_column' => 8,
            'department_map' => [hash('sha256', 'Office H source') => $department->id],
            'position_map' => [hash('sha256', "Office H source\0Import Test Position") => $position->id],
        ])->assertRedirect();

        $this->actingAs($admin)
            ->post(route('employee-imports.confirm', $import), ['confirm_import' => '1'])
            ->assertRedirect();

        $user->refresh();
        $employee->refresh();
        $this->assertSame($user->id, $employee->user_id);
        $this->assertSame(2, User::count());
        $this->assertSame('employee', $user->role);
        $this->assertFalse($user->can_final_approve);
        $this->assertNull($user->email);
        $this->assertTrue($user->is_active);
        $this->assertSame($passwordHash, $user->password);
        $this->assertFalse($user->must_change_password);
        $this->assertTrue($user->account_setup_completed);
        $this->assertTrue(Hash::check('ExistingEmployeePassword123!', $user->password));
        $this->assertFalse(Hash::check('P@ssword123', $user->password));
        $this->assertSame($adminPasswordHash, $admin->fresh()->password);
        $this->assertSame(0, $import->fresh()->accounts_created_count);

        $this->post(route('logout'));
        $this->post(route('login.store'), [
            'login' => $user->username,
            'password' => 'ExistingEmployeePassword123!',
        ])->assertRedirect(route('dashboard'));
    }

    public function test_workbook_employment_status_is_normalized_and_unsupported_values_need_correction(): void
    {
        $department = $this->officialDepartment();
        Position::create(['department_id' => $department->id, 'title' => 'Import Test Position']);
        $import = $this->stage($this->workbookUpload(
            extraRows: [[0 => 'IMP-0002', 28 => 'Employment Pending']],
            employmentStatus: 'On Leave'
        ));
        $this->putMapping($import, ['office_source_column' => 8])->assertRedirect();

        $rows = $import->rows()->orderBy('source_row')->get();
        $this->assertSame('ready', $rows[0]->status);
        $this->assertSame('needs_review', $rows[1]->status);
        $this->assertContains('Employment status is not a supported value.', $rows[1]->issues);

        $this->actingAs(User::where('role', 'admin')->firstOrFail())
            ->post(route('employee-imports.confirm', $import), ['confirm_import' => '1'])
            ->assertRedirect();
        $this->assertSame('On Leave', Employee::where('employee_no', 'IMP-0001')->firstOrFail()->employment_status);
        $this->assertSame('completed_with_errors', $import->fresh()->status);
    }

    public function test_duplicate_employee_numbers_inside_a_workbook_are_skipped_once(): void
    {
        $department = $this->officialDepartment();
        Position::create(['department_id' => $department->id, 'title' => 'Import Test Position']);
        $import = $this->stage($this->workbookUpload(extraRows: [[1 => 'Second, Person']]));
        $this->assertSame(
            ['unvalidated', 'duplicate'],
            $import->rows()->orderBy('source_row')->pluck('status')->all()
        );
        $this->putMapping($import, ['office_source_column' => 8])->assertRedirect();
        $this->actingAs(User::where('role', 'admin')->firstOrFail())
            ->post(route('employee-imports.confirm', $import), ['confirm_import' => '1'])
            ->assertRedirect();

        $this->assertSame(1, Employee::count());
        $this->assertSame(1, $import->fresh()->imported_count);
        $this->assertSame(1, $import->fresh()->skipped_count);
        $this->assertSame('duplicate', $import->rows()->where('source_row', 3)->value('status'));
    }

    public function test_hrmo_can_review_an_individual_name_without_changing_original_source_data(): void
    {
        $department = $this->officialDepartment();
        $position = Position::create(['department_id' => $department->id, 'title' => 'Import Test Position']);
        $import = $this->stage($this->workbookUpload('Unparseable'));
        $officeKey = hash('sha256', 'Office H source');
        $positionKey = hash('sha256', "Office H source\0Import Test Position");

        $this->putMapping($import, [
            'office_source_column' => 8,
            'employment_status' => 'Active',
            'date_target' => 'source_only',
            'department_map' => [$officeKey => $department->id],
            'position_map' => [$positionKey => $position->id],
        ])->assertRedirect();

        $import->refresh();
        $row = $import->rows()->firstOrFail();
        $this->assertSame('review_required', $import->status);
        $this->assertSame('needs_review', $row->status);
        $this->assertSame('Unparseable', $row->source_data[1]['display_value']);
        $this->actingAs(User::where('role', 'admin')->firstOrFail())
            ->get(route('employee-imports.show', $import))
            ->assertOk()
            ->assertSee('Needs Attention')
            ->assertSee('There are no valid records ready to import.');

        $reviewer = User::where('role', 'admin')->firstOrFail();
        $this->actingAs($reviewer)->put(route('employee-imports.rows.review', [$import, $row]), [
            'first_name' => 'Reviewed',
            'middle_name' => 'By HRMO',
            'last_name' => 'Officer',
            'suffix' => '',
            'email' => 'imp-0001@example.test',
        ])->assertRedirect();

        $row->refresh();
        $this->assertSame('Reviewed', $row->review_data['name']['first_name']);
        $this->assertSame($reviewer->id, $row->reviewed_by);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'employee_import.row_reviewed',
            'subject_id' => $row->id,
        ]);
        $this->assertSame('Unparseable', $row->source_data[1]['display_value']);

        $this->actingAs($reviewer)->post(route('employee-imports.confirm', $import), ['confirm_import' => '1'])
            ->assertRedirect();
        $employee = Employee::where('employee_no', 'IMP-0001')->firstOrFail();
        $this->assertSame('Reviewed', $employee->first_name);
        $this->assertSame('Officer', $employee->last_name);
        $this->assertSame('completed', $import->fresh()->status);
    }

    public function test_original_workbook_download_is_limited_to_hr_users_and_audited(): void
    {
        $import = $this->stage($this->workbookUpload());
        $employeeUser = User::create([
            'name' => 'TEST Employee',
            'email' => 'import-download-test@example.test',
            'password' => 'TestPassword123!',
            'role' => 'employee',
            'is_active' => true,
        ]);
        $this->actingAs($employeeUser)
            ->get(route('employee-imports.source', $import))
            ->assertForbidden();

        $this->actingAs(User::where('role', 'admin')->firstOrFail())
            ->get(route('employee-imports.source', $import))
            ->assertOk();
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'employee_import.source_downloaded',
            'subject_id' => $import->id,
        ]);
    }

    private function putMapping(EmployeeImport $import, array $data)
    {
        if (isset($data['office_source_column']) && ! isset($data['department_map'])) {
            $departmentId = $this->officialDepartment()->id;
            $data['department_map'] = app(EmployeeWorkbookImportService::class)
                ->officeValues($import, (int) $data['office_source_column'])
                ->mapWithKeys(fn (string $office) => [hash('sha256', $office) => $departmentId])
                ->all();
        }

        return $this->actingAs(User::where('role', 'admin')->firstOrFail())
            ->put(route('employee-imports.mapping', $import), $data);
    }

    private function actualOfficialWorkbookPath(): ?string
    {
        foreach (glob(storage_path('app/private/employee-imports/*.xlsx')) ?: [] as $path) {
            $reader = IOFactory::createReaderForFile($path);
            $reader->setReadDataOnly(true);
            $workbook = $reader->load($path);
            $plantilla = $workbook->getSheetByName('PLANTILLA');
            $isOfficialWorkbook = $plantilla
                && $workbook->getSheetByName('HRMO')
                && $workbook->getSheetByName('Positions')
                && $plantilla->getCell('A2')->getFormattedValue() === 'ORGANIZATIONAL UNIT (1)'
                && $plantilla->getCell('B2')->getFormattedValue() === 'ITEM NUMBER (2)'
                && $plantilla->getCell('C2')->getFormattedValue() === 'POSITION TITLE (3)';
            $workbook->disconnectWorksheets();
            if ($isOfficialWorkbook) {
                return $path;
            }
        }

        return null;
    }

    private function officialDepartment(): Department
    {
        return Department::query()->where('code', 'HRMO/PESO')->firstOrFail();
    }

    private function stage(UploadedFile $file): EmployeeImport
    {
        $this->actingAs(User::where('role', 'admin')->firstOrFail())
            ->post(route('employee-imports.store'), ['file' => $file])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        return EmployeeImport::latest('id')->firstOrFail();
    }

    private function workbookUpload(
        string $name = 'Person, Test',
        array $overrides = [],
        array $extraRows = [],
        bool $includeEmail = true,
        string $extension = 'xlsx',
        ?string $employmentStatus = null
    ): UploadedFile {
        $headers = [
            'NO.', 'NAME', 'POSITION LEVEL', 'BDATE', 'CAT', 'GENDER',
            'NATURE OF APPOINTMENT', 'OFFICE', 'LATEST POSITION', '1st POSITION',
            '2nd POSITION', '3rd POSITION', '4th POSITION', 'DATE APPOINTED (1st)',
            'DATE APPOINTED (2nd)', 'DATE APPOINTED (3rd)', 'DATE APPOINTED (4th)',
            'LATEST DATE APPOINTED', 'OFFICE', 'ELIGIBILITY/PERCENT',
            'LICENSE- DATE EXPIRATION', 'EDUCATIONAL ATTAINMENT', 'YEARS IN SERVICE',
            null, 'EXPECTED DATE OF MANDATORY RETIREMENT', 'AGE', 'YEARS IN SERVICE',
        ];
        if ($includeEmail) {
            $headers[] = 'EMAIL';
        }
        if ($employmentStatus !== null) {
            $headers[] = 'EMPLOYMENT STATUS';
        }
        $baseValues = [
            'IMP-0001', $name, 'Level 1', '1990-01-01', 'CAT-A', 'Female',
            'Permanent', 'Office H source', 'Import Test Position', 'Earlier Position',
            null, null, null, '2020-01-02', null, null, null,
            '2024-01-02', 'Office S source', 'Eligibility A', 'License source',
            'Bachelor', '4', '01/02/2024', '2050-01-02', '36', '4',
        ];
        if ($includeEmail) {
            $baseValues[] = 'imp-0001@example.test';
        }
        if ($employmentStatus !== null) {
            $baseValues[] = $employmentStatus;
        }
        $values = array_replace($baseValues, $overrides);
        $rows = [$values];
        foreach ($extraRows as $extraRow) {
            $row = array_replace($baseValues, $extraRow);
            if ($includeEmail && ! array_key_exists(27, $extraRow)) {
                $row[27] = strtolower(str_replace([' ', ','], '', (string) $row[0])).'@example.test';
            }
            $rows[] = $row;
        }
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        foreach ($headers as $index => $header) {
            $sheet->setCellValue([$index + 1, 1], $header);
            foreach ($rows as $rowIndex => $rowValues) {
                $sheet->setCellValue([$index + 1, $rowIndex + 2], $rowValues[$index]);
            }
        }
        $dateColumns = [
            4 => '1990-01-01',
            14 => '2020-01-02',
            18 => '2024-01-02',
            24 => '2024-01-02',
            25 => '2050-01-02',
        ];
        foreach ($rows as $rowIndex => $rowValues) {
            foreach ($dateColumns as $column => $date) {
                if ($rowValues[$column - 1] === null || $rowValues[$column - 1] === '') {
                    continue;
                }
                $sheet->setCellValue([$column, $rowIndex + 2], ExcelDate::PHPToExcel(new \DateTimeImmutable($date)));
                $sheet->getStyle([$column, $rowIndex + 2])->getNumberFormat()->setFormatCode('mm/dd/yyyy');
            }
        }
        $temporaryPath = tempnam(sys_get_temp_dir(), 'hris-import-test-');
        $writer = $extension === 'xls' ? new Xls($spreadsheet) : new Xlsx($spreadsheet);
        $writer->save($temporaryPath);
        $spreadsheet->disconnectWorksheets();
        $content = file_get_contents($temporaryPath);
        @unlink($temporaryPath);

        return UploadedFile::fake()->createWithContent("employee-test.{$extension}", $content);
    }

    private function plantillaWorkbookUpload(
        string $office = 'Human Resources Office',
        bool $duplicateItemNumber = false,
        array $firstEmployeeOverrides = []
    ): UploadedFile {
        $headers = [
            'ORGANIZATIONAL UNIT (1)', 'ITEM NUMBER (2)', 'POSITION TITLE (3)',
            'SALARY GRADE (4)', 'AUTHORIZED SALARY (5)', 'ACTUAL SALARY (6)',
            'STEP (7)', 'TIN (8)', 'DATE OF ORIGINAL APPOINTMENT (9)',
            'DATE OF LAST PROMOTION (10)', 'DATE OF LAST SALARY INCREASE (11)',
            'LEVEL (12)', 'LAST NAME (13)', 'FIRST NAME (14)', 'MIDDLE NAME (15)',
            'GENDER (16)', 'BIRTHDATE (17)', 'AGE (18)', 'ELIGIBILITY/IES (19)',
            'EDUCATIONAL LEVEL (20)', 'STATUS (21)', 'DATE OF LAST APPOINTMENT (22)',
            'PREVIOUS POSITION (23)', 'DATE OF PREVIOUS APPOINTMENT (24)',
            'PLANTILLA STATUS (25)', 'REMARKS (26)', 'CONTACT NUMBER (27)',
            'EMAIL ADDRESS (28)', 'ADDRESS (29)', 'GSIS BP NUMBER (30)',
            'PAG-IBIG NUMBER (31)', 'PHILHEALTH NUMBER (32)', 'SSS NUMBER (33)',
            'CIVIL STATUS (34)', 'RELIGION (35)',
        ];
        $spreadsheet = new Spreadsheet;
        $spreadsheet->getActiveSheet()->setTitle('HRMO');
        $spreadsheet->getActiveSheet()->setCellValue('A1', 'HRMO instructions');
        $plantilla = $spreadsheet->createSheet();
        $plantilla->setTitle('PLANTILLA');
        $plantilla->mergeCells('A1:AI1');
        $plantilla->setCellValue('A1', 'Municipal Plantilla of Personnel');
        foreach ($headers as $index => $header) {
            $plantilla->setCellValue([$index + 1, 2], $header);
        }

        $sectionRow = array_fill(0, count($headers), null);
        $sectionRow[0] = 'OFFICE OF THE MUNICIPAL MAYOR';
        $vacantRow = array_fill(0, count($headers), null);
        $vacantRow[0] = 'Human Resources Office';
        $vacantRow[1] = 'VACANT-003';
        $vacantRow[2] = 'HR Officer';
        $vacantRow[12] = 'VACANT';
        $vacantRow[13] = 'VACANT';
        $vacantRow[14] = 'VACANT';
        $employeeRows = [
            [
                $office, 'HR-001', 'HR Officer', '10', '1000', '1000', '1',
                'TIN-001', '2018-01-02', null, null, '1', 'DELA CRUZ', 'JUAN', 'M.',
                'M', '1985-03-04', null, null, 'Bachelor', 'P', '2020-06-07',
                null, null, 'Active', null, null, null, null, 'GSIS-001',
            ],
            [
                $office, 'HR-002', 'HR Officer', '10', '1000', '1000', '1',
                null, '2019-02-03', null, null, '1', 'SANTOS', 'ANA', null,
                'F', '1990-04-05', null, null, 'Bachelor', 'E', '2021-07-08',
                null, null, 'Active', null, null, null, null, null,
            ],
        ];
        $employeeRows[0] = array_replace($employeeRows[0], $firstEmployeeOverrides);
        if ($duplicateItemNumber) {
            $employeeRows[1][1] = $employeeRows[0][1];
        }

        foreach ([3 => $sectionRow, 4 => $employeeRows[0], 5 => $vacantRow, 6 => $employeeRows[1]] as $rowNumber => $values) {
            foreach ($values as $index => $value) {
                if ($value !== null && $value !== '') {
                    $plantilla->setCellValue([$index + 1, $rowNumber], $value);
                }
            }
        }
        foreach ([4 => '1985-03-04', 6 => '1990-04-05'] as $rowNumber => $date) {
            $plantilla->setCellValue("Q{$rowNumber}", ExcelDate::PHPToExcel(new \DateTimeImmutable($date)));
            $plantilla->getStyle("Q{$rowNumber}")->getNumberFormat()->setFormatCode('mm/dd/yyyy');
            $plantilla->setCellValue("R{$rowNumber}", '=DATEDIF(Q'.$rowNumber.',TODAY(),"Y")');
        }
        $plantilla->getCell('P4')->getDataValidation()->setType(DataValidation::TYPE_LIST);
        $plantilla->getCell('P4')->getDataValidation()->setFormula1('"M,F"');

        foreach ([
            'Plantilla Guidelines',
            'Positions',
            'Educational Level',
            'JOCOSC6 and 1st level Career',
            'CS Eligibility for Latest Appt.',
            'Eligibilities',
        ] as $title) {
            $reference = $spreadsheet->createSheet();
            $reference->setTitle($title);
            $reference->setCellValue('A1', $title === 'Positions' ? 'HR Officer' : 'Reference information');
            if ($title === 'Positions') {
                $reference->setCellValue('A2', 'Other official position');
                $reference->setCellValue('A3', 'Instructions: use this reference list only');
                $reference->setCellValue('A4', 'POSITION TITLE');
            }
        }
        $spreadsheet->getSheetByName('Eligibilities')->setSheetState(Worksheet::SHEETSTATE_HIDDEN);
        $spreadsheet->setActiveSheetIndex(0);

        $temporaryPath = tempnam(sys_get_temp_dir(), 'hris-plantilla-test-');
        (new Xlsx($spreadsheet))->save($temporaryPath);
        $spreadsheet->disconnectWorksheets();
        $content = file_get_contents($temporaryPath);
        @unlink($temporaryPath);

        return UploadedFile::fake()->createWithContent('REVISED-TEMPLATE_HRMO-AND-PLANTILLA-with-guide-in-excel.xlsx', $content);
    }
}
