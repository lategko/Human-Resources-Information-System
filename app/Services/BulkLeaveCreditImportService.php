<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\LeaveCredit;
use App\Models\LeaveCreditImport;
use App\Models\LeaveCreditImportRow;
use App\Models\LeaveCreditTransaction;
use App\Models\LeaveType;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\Xls;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Throwable;

class BulkLeaveCreditImportService
{
    public const HEADERS = [
        'Employee ID',
        'Employee Name',
        'Department',
        'Beginning Vacation Leave',
        'Earned Vacation Leave',
        'Used Vacation Leave',
        'Vacation Leave Adjustments',
        'Available Vacation Leave',
        'Beginning Sick Leave',
        'Earned Sick Leave',
        'Used Sick Leave',
        'Sick Leave Adjustments',
        'Available Sick Leave',
        'Effective Date',
        'Remarks',
    ];

    public const MAX_FILE_KILOBYTES = 20480;

    private const MAX_WORKSHEET_ROWS = 5001;

    private const MAX_WORKSHEET_COLUMNS = 40;

    private const CREDIT_FIELDS = [
        'VACATION' => [
            'beginning_balance' => 'Beginning Vacation Leave',
            'earned_credits' => 'Earned Vacation Leave',
            'used_credits' => 'Used Vacation Leave',
            'adjustments' => 'Vacation Leave Adjustments',
            'available_balance' => 'Available Vacation Leave',
        ],
        'SICK' => [
            'beginning_balance' => 'Beginning Sick Leave',
            'earned_credits' => 'Earned Sick Leave',
            'used_credits' => 'Used Sick Leave',
            'adjustments' => 'Sick Leave Adjustments',
            'available_balance' => 'Available Sick Leave',
        ],
    ];

    private const REPLAYABLE_TRANSACTION_TYPES = [
        'beginning_balance',
        'earned',
        'monthly_accrual',
        'used',
        'adjustment',
        'opening_balance_import',
    ];

    public function stage(UploadedFile $file, User $uploader): LeaveCreditImport
    {
        $path = $file->getRealPath();
        if (! $path) {
            throw ValidationException::withMessages(['file' => 'The uploaded workbook could not be read.']);
        }

        $sourceHash = hash_file('sha256', $path);
        if (! is_string($sourceHash)) {
            throw new \RuntimeException('The uploaded workbook could not be fingerprinted.');
        }

        $existingImport = LeaveCreditImport::query()->where('source_sha256', $sourceHash)->first();
        if ($existingImport) {
            throw ValidationException::withMessages([
                'file' => "This workbook was already staged as {$existingImport->reference}. Open its existing preview or import history.",
            ]);
        }

        $rows = $this->readWorkbook($file, $path);
        if ($rows === []) {
            throw ValidationException::withMessages(['file' => 'The workbook contains no employee records to preview.']);
        }

        $duplicateEmployeeNos = collect($rows)
            ->map(fn (array $row) => $this->normalizeMatchValue($row['values']['Employee ID'] ?? ''))
            ->filter()
            ->countBy()
            ->filter(fn (int $count) => $count > 1)
            ->keys()
            ->all();
        $preparedRows = [];

        foreach ($rows as $sourceRow) {
            $preparedRows[] = $this->prepareRow(
                $sourceRow['source_row'],
                $sourceRow['values'],
                in_array($this->normalizeMatchValue($sourceRow['values']['Employee ID'] ?? ''), $duplicateEmployeeNos, true)
            );
        }

        try {
            return DB::transaction(function () use ($file, $sourceHash, $uploader, $preparedRows): LeaveCreditImport {
                $import = LeaveCreditImport::create([
                    'reference' => 'LCI-'.now()->format('Ymd').'-'.Str::upper(Str::random(8)),
                    'file_name' => mb_substr($file->getClientOriginalName(), 0, 255),
                    'source_sha256' => $sourceHash,
                    'uploaded_by' => $uploader->id,
                    'total_records' => count($preparedRows),
                    'failed_records' => count($preparedRows),
                    'status' => 'preview',
                ]);

                foreach ($preparedRows as $row) {
                    $import->rows()->create($row);
                }

                return $import->load('rows');
            });
        } catch (QueryException $exception) {
            if ($this->isDuplicateSourceHash($exception)) {
                throw ValidationException::withMessages([
                    'file' => 'This workbook has already been staged or imported. Open its existing preview or import history.',
                ]);
            }

            throw $exception;
        }
    }

    public function confirm(LeaveCreditImport $import, User $actor, AuditLogger $auditLogger): array
    {
        return DB::transaction(function () use ($import, $actor, $auditLogger): array {
            $lockedImport = LeaveCreditImport::query()->lockForUpdate()->findOrFail($import->id);
            if ($lockedImport->status !== 'preview') {
                throw ValidationException::withMessages([
                    'import' => 'This leave credit workbook has already been confirmed or is no longer available for import.',
                ]);
            }

            $rows = $lockedImport->rows()
                ->where('validation_status', 'valid')
                ->orderBy('source_row')
                ->get();
            $importedAt = now();

            foreach ($rows as $row) {
                $employee = Employee::query()->lockForUpdate()->find($row->employee_id);
                if (! $employee
                    || $employee->archived_at
                    || $this->normalizeMatchValue($employee->employee_no) !== $this->normalizeMatchValue((string) $row->employee_no)) {
                    throw ValidationException::withMessages([
                        'import' => "Employee {$row->employee_no} changed after preview. Upload the workbook again to refresh the preview.",
                    ]);
                }

                if (LeaveCreditImportRow::query()
                    ->where('employee_id', $employee->id)
                    ->whereDate('effective_date', $row->effective_date->toDateString())
                    ->whereNotNull('imported_at')
                    ->exists()) {
                    throw ValidationException::withMessages([
                        'import' => "Employee {$row->employee_no} already has an imported snapshot for {$row->effective_date->toDateString()}.",
                    ]);
                }

                foreach (self::CREDIT_FIELDS as $code => $_fields) {
                    $snapshot = $row->credit_data[$code] ?? null;
                    if (! is_array($snapshot)) {
                        throw new \RuntimeException("The validated {$code} snapshot is missing from import row {$row->source_row}.");
                    }
                    $compatibilityError = $this->snapshotCompatibilityError(
                        $employee,
                        $code,
                        $row->effective_date->toDateString(),
                        $this->toCents($snapshot['available_balance'])
                    );
                    if ($compatibilityError) {
                        throw ValidationException::withMessages(['import' => $compatibilityError]);
                    }

                    $this->applySnapshot(
                        $employee,
                        $code,
                        $snapshot,
                        $row->effective_date->toDateString(),
                        $row->remarks,
                        $lockedImport->reference,
                        $actor
                    );
                }

                $row->forceFill(['imported_at' => $importedAt])->save();
            }

            $successfulRecords = $rows->count();
            $failedRecords = $lockedImport->total_records - $successfulRecords;
            $lockedImport->forceFill([
                'confirmed_by' => $actor->id,
                'imported_at' => $importedAt,
                'successful_records' => $successfulRecords,
                'failed_records' => $failedRecords,
                'status' => $successfulRecords === 0
                    ? 'failed'
                    : ($failedRecords === 0 ? 'imported' : 'partial'),
            ])->save();

            $auditLogger->record('leave_credit_import.confirmed', $lockedImport, [
                'reference' => $lockedImport->reference,
                'total_records' => $lockedImport->total_records,
                'successful_records' => $successfulRecords,
                'failed_records' => $failedRecords,
                'source_sha256' => $lockedImport->source_sha256,
            ]);

            return [
                'successful_records' => $successfulRecords,
                'failed_records' => $failedRecords,
                'status' => $lockedImport->status,
            ];
        });
    }

    public function template(): Spreadsheet
    {
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Leave Credits');
        $sheet->fromArray(self::HEADERS, null, 'A1');
        $sheet->getStyle('A1:O1')->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => 'solid', 'startColor' => ['rgb' => '17324D']],
            'alignment' => ['vertical' => 'center', 'wrapText' => true],
        ]);
        $sheet->getRowDimension(1)->setRowHeight(34);
        $sheet->getStyle('A:A')->getNumberFormat()->setFormatCode('@');
        $sheet->getStyle('D:M')->getNumberFormat()->setFormatCode('0.00');
        $sheet->getStyle('N:N')->getNumberFormat()->setFormatCode('yyyy-mm-dd');
        $sheet->freezePane('A2');
        $sheet->setAutoFilter('A1:O1');
        foreach (range('A', 'O') as $column) {
            $sheet->getColumnDimension($column)->setAutoSize(true);
        }

        $instructions = $spreadsheet->createSheet();
        $instructions->setTitle('Instructions');
        $instructions->fromArray([
            ['HIRS Bulk Leave Credit Import'],
            ['Use one row per existing Employee ID. Do not add employee accounts.'],
            ['Keep the first worksheet headers unchanged and enter values below the header row.'],
            ['Use Employee ID exactly as shown in HIRS; employee name and department are required for review.'],
            ['Enter leave amounts as numeric days with up to two decimal places. Do not use text such as "days".'],
            ['Beginning, earned, used, and available values must be non-negative. Adjustments may be positive or negative.'],
            ['Available balance must equal beginning + earned + adjustments - used for both Vacation and Sick Leave.'],
            ['Enter Effective Date as YYYY-MM-DD or as a valid Excel date. It is the official as-of date for the imported snapshot.'],
            ['Remarks are optional. Invalid, duplicate, and unmatched rows are previewed and not imported.'],
            ['The import does not create employees and does not create monthly-accrual transactions.'],
        ]);
        $instructions->getStyle('A1')->getFont()->setBold(true)->setSize(16)->getColor()->setRGB('17324D');
        $instructions->getColumnDimension('A')->setWidth(115);
        $instructions->getStyle('A1:A10')->getAlignment()->setWrapText(true)->setVertical('top');
        foreach (range(2, 10) as $row) {
            $instructions->getRowDimension($row)->setRowHeight(30);
        }

        return $spreadsheet;
    }

    private function readWorkbook(UploadedFile $file, string $path): array
    {
        $extension = mb_strtolower($file->getClientOriginalExtension());
        if (! in_array($extension, ['xlsx', 'xls'], true)) {
            throw ValidationException::withMessages(['file' => 'Upload an .xlsx or .xls workbook.']);
        }
        if ($extension === 'xlsx') {
            $this->validateXlsxArchive($path);
        }

        $spreadsheet = null;
        try {
            $reader = IOFactory::createReaderForFile($path);
            if (! $reader instanceof Xlsx && ! $reader instanceof Xls) {
                throw ValidationException::withMessages(['file' => 'The uploaded file is not a supported Excel workbook.']);
            }
            $sheetNames = $reader->listWorksheetNames($path);
            if ($sheetNames === []) {
                throw ValidationException::withMessages(['file' => 'The workbook does not contain a worksheet.']);
            }
            $reader->setLoadSheetsOnly($sheetNames[0]);
            $reader->setReadDataOnly(false);
            $spreadsheet = $reader->load($path);
            $sheet = $spreadsheet->getActiveSheet();
            $lastRow = $sheet->getHighestDataRow();
            $lastColumn = Coordinate::columnIndexFromString($sheet->getHighestDataColumn());
            if ($lastRow > self::MAX_WORKSHEET_ROWS || $lastColumn > self::MAX_WORKSHEET_COLUMNS) {
                throw ValidationException::withMessages([
                    'file' => 'The workbook exceeds the permitted 5,000 records or 40 columns.',
                ]);
            }

            $headerMap = $this->headerMap($sheet);
            $rows = [];
            for ($sourceRow = 2; $sourceRow <= $lastRow; $sourceRow++) {
                $values = [];
                $hasData = false;
                foreach (self::HEADERS as $header) {
                    $column = $headerMap[$header];
                    $cell = $sheet->getCell([$column, $sourceRow]);
                    $value = $header === 'Employee ID'
                        ? $cell->getFormattedValue()
                        : $cell->getCalculatedValue();
                    if ($value !== null && trim((string) $value) !== '') {
                        $hasData = true;
                    }
                    $values[$header] = $value;
                }
                if ($hasData) {
                    $rows[] = ['source_row' => $sourceRow, 'values' => $values];
                }
            }

            return $rows;
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            report($exception);
            throw ValidationException::withMessages([
                'file' => 'The workbook is not readable. Upload a valid .xlsx or .xls file using the provided template.',
            ]);
        } finally {
            $spreadsheet?->disconnectWorksheets();
        }
    }

    private function headerMap(Worksheet $sheet): array
    {
        $lastColumn = Coordinate::columnIndexFromString($sheet->getHighestDataColumn());
        $found = [];
        for ($column = 1; $column <= $lastColumn; $column++) {
            $value = $sheet->getCell([$column, 1])->getFormattedValue();
            $found[$this->normalizeHeader((string) $value)] = $column;
        }

        $map = [];
        $missing = [];
        foreach (self::HEADERS as $header) {
            $key = $this->normalizeHeader($header);
            if (! isset($found[$key])) {
                $missing[] = $header;
            } else {
                $map[$header] = $found[$key];
            }
        }
        if ($missing !== []) {
            throw ValidationException::withMessages([
                'file' => 'The workbook is missing required columns: '.implode(', ', $missing).'.',
            ]);
        }

        return $map;
    }

    private function prepareRow(int $sourceRow, array $values, bool $isDuplicate): array
    {
        $employeeNo = $this->employeeNumber($values['Employee ID'] ?? null);
        $employeeName = $this->stringValue($values['Employee Name'] ?? null);
        $departmentName = $this->stringValue($values['Department'] ?? null);
        $effectiveDate = $this->parseDate($values['Effective Date'] ?? null);
        $remarks = mb_substr($this->stringValue($values['Remarks'] ?? null), 0, 2000);
        $errors = [];
        $missing = [];

        foreach (['Employee ID' => $employeeNo, 'Employee Name' => $employeeName, 'Department' => $departmentName] as $label => $value) {
            if ($value === '') {
                $missing[] = $label;
            }
        }
        if (! $effectiveDate) {
            $missing[] = 'Effective Date';
        }

        $creditData = [];
        foreach (self::CREDIT_FIELDS as $code => $fields) {
            $creditData[$code] = [];
            foreach ($fields as $field => $header) {
                $raw = $values[$header] ?? null;
                if ($this->isBlank($raw)) {
                    $missing[] = $header;
                    $creditData[$code][$field] = null;
                    continue;
                }
                $number = $this->parseDecimal($raw);
                if ($number === null || abs($number) > 999999.99) {
                    $errors[] = "{$header} must be a numeric value with no more than two decimal places and a maximum of 999,999.99.";
                    $creditData[$code][$field] = null;
                    continue;
                }
                if ($field !== 'adjustments' && $number < 0) {
                    $errors[] = "{$header} cannot be negative.";
                }
                $creditData[$code][$field] = $this->decimalString($number);
            }

            $beginning = $this->toCents($creditData[$code]['beginning_balance']);
            $earned = $this->toCents($creditData[$code]['earned_credits']);
            $used = $this->toCents($creditData[$code]['used_credits']);
            $adjustments = $this->toCents($creditData[$code]['adjustments']);
            $available = $this->toCents($creditData[$code]['available_balance']);
            if ($beginning !== null && $earned !== null && $used !== null && $adjustments !== null && $available !== null) {
                if ($beginning + $earned + $adjustments - $used !== $available) {
                    $errors[] = "Available {$code} balance must equal beginning + earned + adjustments - used.";
                }
                if ($available < 0) {
                    $errors[] = "Available {$code} balance cannot be negative.";
                }
            }
        }

        $employee = null;
        if ($employeeNo !== '') {
            $employee = Employee::query()
                ->with('department')
                ->whereNull('archived_at')
                ->whereRaw('LOWER(employee_no) = ?', [mb_strtolower($employeeNo)])
                ->first();
        }

        $status = 'valid';
        if ($isDuplicate) {
            $status = 'duplicate';
            $errors[] = 'This Employee ID occurs more than once in the workbook.';
        } elseif ($missing !== []) {
            $status = 'missing_information';
            $errors = array_merge($errors, array_map(fn (string $field) => "{$field} is required.", array_unique($missing)));
        } elseif (! $employee) {
            $status = 'employee_not_found';
            $errors[] = 'No active, non-archived HIRS employee record matches this Employee ID.';
        } elseif ($errors !== []) {
            $status = 'invalid_data';
        } else {
            foreach (self::CREDIT_FIELDS as $code => $_fields) {
                $snapshotError = $this->snapshotCompatibilityError(
                    $employee,
                    $code,
                    $effectiveDate,
                    $this->toCents($creditData[$code]['available_balance'])
                );
                if ($snapshotError) {
                    $status = 'invalid_data';
                    $errors[] = $snapshotError;
                }
            }
            if (LeaveCreditImportRow::query()
                ->where('employee_id', $employee->id)
                ->whereDate('effective_date', $effectiveDate)
                ->whereNotNull('imported_at')
                ->exists()) {
                $status = 'duplicate';
                $errors[] = "An import for this employee and effective date ({$effectiveDate}) was already confirmed.";
            }
        }

        return [
            'source_row' => $sourceRow,
            'employee_id' => $employee?->id,
            'employee_no' => $employeeNo !== '' ? $employeeNo : null,
            'employee_name' => $employeeName !== '' ? $employeeName : null,
            'department_name' => $departmentName !== '' ? $departmentName : null,
            'effective_date' => $effectiveDate,
            'remarks' => $remarks !== '' ? $remarks : null,
            'validation_status' => $status,
            'validation_errors' => array_values(array_unique($errors)) ?: null,
            'credit_data' => $creditData,
        ];
    }

    private function snapshotCompatibilityError(Employee $employee, string $code, string $effectiveDate, ?int $snapshotBalance): ?string
    {
        if ($snapshotBalance === null) {
            return "The {$code} balance cannot be verified.";
        }
        $leaveTypeId = LeaveType::query()->where('code', $code)->value('id');
        if (! $leaveTypeId) {
            throw new \RuntimeException("The {$code} leave policy is not configured.");
        }

        $credit = LeaveCredit::query()
            ->where('employee_id', $employee->id)
            ->where('leave_type_id', $leaveTypeId)
            ->first();
        if (! $credit) {
            return null;
        }

        $futureTransactions = LeaveCreditTransaction::query()
            ->where('leave_credit_id', $credit->id)
            ->whereDate('effective_date', '>', $effectiveDate)
            ->orderBy('effective_date')
            ->orderBy('id')
            ->get();
        if ($futureTransactions->contains(fn (LeaveCreditTransaction $transaction) => $transaction->type === 'opening_balance_import')) {
            return "The {$code} effective date precedes a more recent imported balance snapshot.";
        }

        $runningBalance = $snapshotBalance;
        foreach ($futureTransactions as $transaction) {
            if (! in_array($transaction->type, self::REPLAYABLE_TRANSACTION_TYPES, true)
                || $transaction->type === 'opening_balance_import') {
                return "The {$code} account has a later transaction type that cannot be safely reconciled.";
            }
            $amount = $this->toCents($transaction->amount);
            if ($amount === null) {
                return "The {$code} account has a later transaction with an invalid amount.";
            }
            if (($transaction->type === 'used' && $amount > 0)
                || (in_array($transaction->type, ['beginning_balance', 'earned', 'monthly_accrual'], true) && $amount < 0)) {
                return "The {$code} account has an inconsistent later transaction that cannot be safely reconciled.";
            }
            $runningBalance += $amount;
            if ($runningBalance < 0) {
                return "The {$code} balance would be negative after later transactions are reapplied.";
            }
        }

        return null;
    }

    private function applySnapshot(
        Employee $employee,
        string $code,
        array $snapshot,
        string $effectiveDate,
        ?string $remarks,
        string $reference,
        User $actor
    ): void {
        $leaveType = LeaveType::query()->where('code', $code)->firstOrFail();
        $credit = LeaveCredit::query()
            ->where('employee_id', $employee->id)
            ->where('leave_type_id', $leaveType->id)
            ->lockForUpdate()
            ->first();
        if (! $credit) {
            $credit = LeaveCredit::create([
                'employee_id' => $employee->id,
                'leave_type_id' => $leaveType->id,
                'effective_date' => $effectiveDate,
            ]);
            $credit = LeaveCredit::query()->lockForUpdate()->findOrFail($credit->id);
        }

        $components = [
            'beginning_balance' => $this->toCents($snapshot['beginning_balance']),
            'earned_credits' => $this->toCents($snapshot['earned_credits']),
            'used_credits' => $this->toCents($snapshot['used_credits']),
            'adjustments' => $this->toCents($snapshot['adjustments']),
        ];
        if (in_array(null, $components, true)) {
            throw new \RuntimeException("The validated {$code} snapshot contains an invalid component.");
        }

        $runningBalance = $this->toCents($snapshot['available_balance']);
        $futureTransactions = LeaveCreditTransaction::query()
            ->where('leave_credit_id', $credit->id)
            ->whereDate('effective_date', '>', $effectiveDate)
            ->orderBy('effective_date')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
        foreach ($futureTransactions as $transaction) {
            $amount = $this->toCents($transaction->amount);
            if ($amount === null) {
                throw new \RuntimeException("The {$code} account has a later transaction with an invalid amount.");
            }
            $previousBalance = $runningBalance;
            $runningBalance += $amount;
            match ($transaction->type) {
                'beginning_balance' => $components['beginning_balance'] += $amount,
                'earned', 'monthly_accrual' => $components['earned_credits'] += $amount,
                'used' => $components['used_credits'] -= $amount,
                'adjustment' => $components['adjustments'] += $amount,
                default => throw new \RuntimeException("Unsupported transaction type {$transaction->type} encountered during leave credit reconciliation."),
            };
            if ($runningBalance < 0) {
                throw ValidationException::withMessages([
                    'import' => "Reapplying later {$code} transactions would make the balance negative.",
                ]);
            }
            $transaction->forceFill([
                'previous_balance' => $this->fromCents($previousBalance),
                'balance_after' => $this->fromCents($runningBalance),
            ])->save();
        }

        $credit->forceFill([
            'beginning_balance' => $this->fromCents($components['beginning_balance']),
            'earned_credits' => $this->fromCents($components['earned_credits']),
            'used_credits' => $this->fromCents($components['used_credits']),
            'adjustments' => $this->fromCents($components['adjustments']),
            'effective_date' => $effectiveDate,
        ])->save();

        $importedBalance = $this->toCents($snapshot['available_balance']);
        LeaveCreditTransaction::create([
            'leave_credit_id' => $credit->id,
            'created_by' => $actor->id,
            'type' => 'opening_balance_import',
            'amount' => $this->fromCents($importedBalance),
            'previous_balance' => '0.00',
            'balance_after' => $this->fromCents($importedBalance),
            'effective_date' => $effectiveDate,
            'remarks' => trim(($remarks ? $remarks.' · ' : '')."Official opening balance import {$reference}"),
        ]);
    }

    private function validateXlsxArchive(string $path): void
    {
        $archive = new \ZipArchive;
        if ($archive->open($path) !== true) {
            throw ValidationException::withMessages(['file' => 'The uploaded XLSX file is not a readable workbook.']);
        }
        try {
            if ($archive->numFiles < 1 || $archive->numFiles > 1000) {
                throw ValidationException::withMessages(['file' => 'The workbook contains too many internal files.']);
            }
            $uncompressedBytes = 0;
            for ($index = 0; $index < $archive->numFiles; $index++) {
                $stat = $archive->statIndex($index);
                if (! $stat) {
                    throw ValidationException::withMessages(['file' => 'The XLSX archive is invalid.']);
                }
                $uncompressedBytes += $stat['size'];
                if ($uncompressedBytes > 50 * 1024 * 1024 || preg_match('~(^|/)\.\.?(/|$)~', $stat['name'])) {
                    throw ValidationException::withMessages(['file' => 'The workbook archive exceeds the permitted size or contains an invalid path.']);
                }
            }
        } finally {
            $archive->close();
        }
    }

    private function employeeNumber(mixed $value): string
    {
        if (is_int($value) || is_float($value)) {
            return rtrim(rtrim(sprintf('%.10F', $value), '0'), '.');
        }

        return trim((string) ($value ?? ''));
    }

    private function stringValue(mixed $value): string
    {
        return preg_replace('/\s+/u', ' ', trim((string) ($value ?? ''))) ?? '';
    }

    private function parseDate(mixed $value): ?string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d');
        }
        if (is_numeric($value) && (float) $value > 0) {
            try {
                return ExcelDate::excelToDateTimeObject((float) $value)->format('Y-m-d');
            } catch (Throwable) {
                return null;
            }
        }

        $text = trim((string) ($value ?? ''));
        if ($text === '') {
            return null;
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $text);

        return $date && $date->format('Y-m-d') === $text ? $text : null;
    }

    private function parseDecimal(mixed $value): ?float
    {
        if (! is_int($value) && ! is_float($value) && (! is_string($value) || trim($value) === '' || ! is_numeric(trim($value)))) {
            return null;
        }
        $number = (float) $value;
        if (! is_finite($number) || abs($number * 100 - round($number * 100)) > 0.00001) {
            return null;
        }

        return round($number, 2);
    }

    private function isBlank(mixed $value): bool
    {
        return $value === null || (is_string($value) && trim($value) === '');
    }

    private function normalizeHeader(string $value): string
    {
        $value = str_replace(['_', '-'], ' ', $value);

        return mb_strtolower(preg_replace('/\s+/u', ' ', trim($value)) ?? '');
    }

    private function normalizeMatchValue(string $value): string
    {
        return mb_strtolower(preg_replace('/\s+/u', ' ', trim($value)) ?? '');
    }

    private function toCents(mixed $value): ?int
    {
        if ($value === null || ! is_numeric($value)) {
            return null;
        }

        return (int) round((float) $value * 100);
    }

    private function fromCents(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }

    private function decimalString(float $value): string
    {
        return number_format($value, 2, '.', '');
    }

    private function isDuplicateSourceHash(QueryException $exception): bool
    {
        return in_array((string) $exception->getCode(), ['23000', '23505'], true)
            && str_contains(mb_strtolower($exception->getMessage()), 'source_sha256');
    }
}
