@extends('layouts.app')
@section('title', 'Leave credit import preview')
@section('content')
    <div class="page-heading">
        <div><span class="eyebrow">LEAVE CREDIT MANAGEMENT</span><h1>Import preview</h1><p>Reference {{ $import->reference }} · {{ $import->file_name }}</p></div>
        <div class="panel-actions">
            <a class="button button-outline" href="{{ route('leave-credits.imports.summary', $import) }}">Download summary</a>
            <a class="button button-outline" href="{{ route('leave-credits.index') }}">Back to leave credits</a>
        </div>
    </div>

    <section class="panel">
        <div class="credit-import-stat-grid">
            <article><span>Total Records</span><strong>{{ number_format($import->total_records) }}</strong></article>
            <article><span>Valid Records</span><strong>{{ number_format($validCount) }}</strong></article>
            <article><span>Invalid Records</span><strong>{{ number_format($import->status === 'preview' ? $import->total_records - $validCount : $import->failed_records) }}</strong></article>
            <article><span>Duplicate Records</span><strong>{{ number_format($duplicateCount) }}</strong></article>
            <article><span>Employees Not Found</span><strong>{{ number_format($notFoundCount) }}</strong></article>
        </div>
        <div class="credit-import-meta">
            <span><b>Uploaded by:</b> {{ $import->uploader?->name ?? 'Unknown' }}</span>
            <span><b>Uploaded:</b> {{ $import->created_at->format('M j, Y g:i A') }}</span>
            <span><b>Status:</b> {{ \Illuminate\Support\Str::headline($import->status) }}</span>
            @if($import->imported_at)<span><b>Imported:</b> {{ $import->imported_at->format('M j, Y g:i A') }}</span>@endif
        </div>
    </section>

    <section class="panel panel-spaced">
        <div class="panel-heading">
            <div><h2>Review employee records</h2><p>Only valid records will be imported. Duplicate, unmatched, missing, and invalid rows are skipped.</p></div>
            @if($import->status === 'preview' && $validCount > 0)
                <form method="POST" action="{{ route('leave-credits.imports.confirm', $import) }}"
                    data-confirm-type="import"
                    data-confirm-title="Confirm Leave Credit Import?"
                    data-confirm-message="Import {{ $validCount }} valid employee balance snapshot(s) from {{ $import->file_name }}? Existing monthly accruals and later deductions will be retained."
                    data-confirm-text="Confirm Import">
                    @csrf
                    <button class="button button-primary" type="submit" data-loading-text="Importing balances…">Confirm Import</button>
                </form>
            @elseif($import->status === 'preview')
                <p class="form-hint">No valid records are available to import. Correct the workbook and upload it again.</p>
            @endif
        </div>
        <div class="table-wrap">
            <table>
                <thead><tr><th>EMPLOYEE ID</th><th>EMPLOYEE NAME</th><th>DEPARTMENT</th><th>VACATION LEAVE</th><th>SICK LEAVE</th><th>VALIDATION STATUS</th><th>DETAILS</th></tr></thead>
                <tbody>
                    @foreach($rows as $row)
                        @php
                            $rowStatus = $row->imported_at ? 'imported' : $row->validation_status;
                            $statusLabel = match($rowStatus) {
                                'valid' => 'Valid',
                                'imported' => 'Imported',
                                'duplicate' => 'Duplicate',
                                'employee_not_found' => 'Employee Not Found',
                                'missing_information' => 'Missing Information',
                                default => 'Invalid Data',
                            };
                            $statusClass = match($rowStatus) {
                                'valid', 'imported' => 'status-approved',
                                'duplicate', 'employee_not_found', 'invalid_data', 'missing_information' => 'status-disapproved',
                                default => 'status-neutral',
                            };
                        @endphp
                        <tr>
                            <td>{{ $row->employee_no ?? '—' }}</td>
                            <td>{{ $row->employee?->full_name ?? $row->employee_name ?? '—' }}</td>
                            <td>{{ $row->employee?->department?->name ?? $row->department_name ?? '—' }}</td>
                            <td>{{ isset($row->credit_data['VACATION']['available_balance']) ? number_format((float) $row->credit_data['VACATION']['available_balance'], 2) : '—' }}</td>
                            <td>{{ isset($row->credit_data['SICK']['available_balance']) ? number_format((float) $row->credit_data['SICK']['available_balance'], 2) : '—' }}</td>
                            <td><span class="status-tag {{ $statusClass }}">{{ $statusLabel }}</span></td>
                            <td>
                                @if($row->validation_errors)
                                    <ul class="credit-import-errors">@foreach($row->validation_errors as $error)<li>{{ $error }}</li>@endforeach</ul>
                                @elseif($row->remarks)
                                    {{ $row->remarks }}
                                @else
                                    —
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <div class="pagination-wrap">{{ $rows->links() }}</div>
    </section>
@endsection
