<?php

namespace App\Http\Controllers;

use App\Models\LeaveCreditImport;
use App\Services\AuditLogger;
use App\Services\BulkLeaveCreditImportService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

class LeaveCreditImportController extends Controller
{
    public function create(): View
    {
        return view('leave-credits.imports.create');
    }

    public function template(BulkLeaveCreditImportService $importer): StreamedResponse
    {
        $spreadsheet = $importer->template();

        return response()->streamDownload(function () use ($spreadsheet): void {
            try {
                (new Xlsx($spreadsheet))->save('php://output');
            } finally {
                $spreadsheet->disconnectWorksheets();
            }
        }, 'leave-credit-import-template.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    public function store(
        Request $request,
        BulkLeaveCreditImportService $importer,
        AuditLogger $auditLogger
    ): RedirectResponse {
        $data = $request->validate([
            'file' => ['required', 'file', 'max:'.BulkLeaveCreditImportService::MAX_FILE_KILOBYTES, 'mimes:xlsx,xls'],
        ]);
        $import = $importer->stage($data['file'], $request->user());
        $auditLogger->record('leave_credit_import.staged', $import, [
            'reference' => $import->reference,
            'total_records' => $import->total_records,
            'source_sha256' => $import->source_sha256,
        ]);

        return redirect()->route('leave-credits.imports.show', $import)
            ->with('success', "Preview ready for {$import->reference}. No leave balances have been changed.");
    }

    public function show(LeaveCreditImport $leaveCreditImport): View
    {
        $import = $leaveCreditImport->load(['uploader', 'confirmer']);
        $rows = $import->rows()
            ->with('employee.department')
            ->paginate(100)
            ->withQueryString();
        $statusCounts = $import->rows()
            ->select('validation_status', DB::raw('COUNT(*) as total'))
            ->groupBy('validation_status')
            ->pluck('total', 'validation_status');

        return view('leave-credits.imports.show', [
            'import' => $import,
            'rows' => $rows,
            'statusCounts' => $statusCounts,
            'validCount' => (int) $statusCounts->get('valid', 0),
            'duplicateCount' => (int) $statusCounts->get('duplicate', 0),
            'notFoundCount' => (int) $statusCounts->get('employee_not_found', 0),
            'missingCount' => (int) $statusCounts->get('missing_information', 0),
            'invalidCount' => (int) $statusCounts->get('invalid_data', 0),
        ]);
    }

    public function confirm(
        LeaveCreditImport $leaveCreditImport,
        Request $request,
        BulkLeaveCreditImportService $importer,
        AuditLogger $auditLogger
    ): RedirectResponse {
        $summary = $importer->confirm($leaveCreditImport, $request->user(), $auditLogger);
        $message = sprintf(
            'Imported %d valid employee record(s); %d invalid or duplicate record(s) were skipped.',
            $summary['successful_records'],
            $summary['failed_records']
        );

        return redirect()->route('leave-credits.imports.show', $leaveCreditImport)
            ->with($summary['status'] === 'failed' ? 'warning' : 'success', $message);
    }

    public function downloadSummary(LeaveCreditImport $leaveCreditImport): StreamedResponse
    {
        $import = $leaveCreditImport->load('rows.employee.department');
        $fileName = Str::slug($import->reference).'-summary.csv';

        return response()->streamDownload(function () use ($import): void {
            $stream = fopen('php://output', 'w');
            if ($stream === false) {
                throw new \RuntimeException('The import summary report could not be opened for writing.');
            }

            fputcsv($stream, [
                'Source Row',
                'Employee ID',
                'Employee Name',
                'Department',
                'Vacation Leave Balance',
                'Sick Leave Balance',
                'Effective Date',
                'Status',
                'Validation Details',
            ]);

            foreach ($import->rows as $row) {
                $vacation = $row->credit_data['VACATION']['available_balance'] ?? '';
                $sick = $row->credit_data['SICK']['available_balance'] ?? '';
                fputcsv($stream, [
                    $row->source_row,
                    $this->safeCsvCell($row->employee_no),
                    $this->safeCsvCell($row->employee?->full_name ?? $row->employee_name),
                    $this->safeCsvCell($row->employee?->department?->name ?? $row->department_name),
                    $vacation,
                    $sick,
                    $row->effective_date?->toDateString() ?? '',
                    $row->imported_at ? 'Imported' : Str::headline($row->validation_status),
                    $this->safeCsvCell(implode(' ', $row->validation_errors ?? [])),
                ]);
            }

            fclose($stream);
        }, $fileName, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function safeCsvCell(?string $value): string
    {
        $value = $value ?? '';

        return preg_match('/^[\s]*[=+\-@]/u', $value) ? "'".$value : $value;
    }
}
