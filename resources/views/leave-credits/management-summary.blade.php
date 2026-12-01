<section class="credit-import-stat-grid" aria-label="Leave credit summary">
    <article class="panel credit-import-stat"><span>Total Employees</span><strong>{{ number_format($employeeCreditSummary['total']) }}</strong></article>
    <article class="panel credit-import-stat"><span>Employees with Leave Records</span><strong>{{ number_format($employeeCreditSummary['with_records']) }}</strong></article>
    <article class="panel credit-import-stat"><span>Employees Without Leave Records</span><strong>{{ number_format($employeeCreditSummary['without_records']) }}</strong></article>
    <article class="panel credit-import-stat"><span>Last Import Date</span><strong>{{ $lastImportAt ? \Illuminate\Support\Carbon::parse($lastImportAt)->format('M j, Y') : 'Never' }}</strong></article>
</section>

<section class="panel panel-spaced">
    <div class="panel-heading">
        <div><h2>Employee leave credit balances</h2><p>Vacation and Sick Leave balances reflect the employee’s current credit accounts.</p></div>
        <div class="panel-actions">
            <a class="button button-outline" href="{{ route('leave-credits.imports.template') }}">Download Excel template</a>
            <a class="button button-primary" href="{{ route('leave-credits.imports.create') }}">Import Leave Credits</a>
        </div>
    </div>
    <form class="filter-bar directory-filters" method="GET" action="{{ route('leave-credits.index') }}">
        <label class="search-field"><i data-lucide="search" aria-hidden="true"></i><input type="search" name="q" value="{{ request('q') }}" placeholder="Employee ID or name"></label>
        <label>Department
            <select name="department_id">
                <option value="">All departments</option>
                @foreach($departments as $department)
                    <option value="{{ $department->id }}" @selected((string) request('department_id') === (string) $department->id)>{{ $department->name }}</option>
                @endforeach
            </select>
        </label>
        <button class="button button-outline" type="submit"><i data-lucide="list-filter" aria-hidden="true"></i> Apply filters</button>
        @if(request()->hasAny(['q', 'department_id']))
            <a class="button button-outline" href="{{ route('leave-credits.index') }}">Reset</a>
        @endif
    </form>

    <div class="table-wrap">
        <table>
            <thead><tr><th>EMPLOYEE ID</th><th>EMPLOYEE NAME</th><th>DEPARTMENT</th><th>VACATION LEAVE</th><th>SICK LEAVE</th><th>LAST UPDATED</th><th>ACTIONS</th></tr></thead>
            <tbody>
                @forelse($employeeBalances as $employee)
                    @php
                        $vacationCredit = $employee->leaveCredits->first(fn ($credit) => $credit->leaveType?->code === 'VACATION');
                        $sickCredit = $employee->leaveCredits->first(fn ($credit) => $credit->leaveType?->code === 'SICK');
                        $lastUpdated = $employee->leaveCredits->max('updated_at');
                    @endphp
                    <tr>
                        <td><b>{{ $employee->employee_no }}</b></td>
                        <td>{{ $employee->full_name }}</td>
                        <td>{{ $employee->department?->name ?? '—' }}</td>
                        <td>{{ number_format($vacationCredit?->balance ?? 0, 2) }}</td>
                        <td>{{ number_format($sickCredit?->balance ?? 0, 2) }}</td>
                        <td>{{ $lastUpdated?->format('M j, Y') ?? 'No records' }}</td>
                        <td><a class="table-link" href="{{ route('leave-credits.index', ['q' => $employee->employee_no]) }}#leave-credit-ledger">View ledger</a></td>
                    </tr>
                @empty
                    <tr><td colspan="7" class="empty-note">No employee records match these filters.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <div class="pagination-wrap">{{ $employeeBalances->links() }}</div>
</section>

<section class="panel panel-spaced">
    <div class="panel-heading"><div><h2>Import history</h2><p>Previewed and confirmed official leave credit workbooks.</p></div></div>
    <div class="table-wrap">
        <table>
            <thead><tr><th>REFERENCE</th><th>FILE NAME</th><th>IMPORTED BY</th><th>IMPORT DATE</th><th>TOTAL</th><th>SUCCESSFUL</th><th>FAILED</th><th>STATUS</th><th>ACTIONS</th></tr></thead>
            <tbody>
                @forelse($importHistory as $import)
                    <tr>
                        <td><b>{{ $import->reference }}</b></td>
                        <td>{{ $import->file_name }}</td>
                        <td>{{ $import->confirmer?->name ?? $import->uploader?->name ?? 'Unknown' }}</td>
                        <td>{{ $import->imported_at?->format('M j, Y g:i A') ?? 'Not confirmed' }}</td>
                        <td>{{ number_format($import->total_records) }}</td>
                        <td>{{ number_format($import->successful_records) }}</td>
                        <td>{{ number_format($import->failed_records) }}</td>
                        <td><span class="status-tag status-{{ $import->status === 'imported' ? 'approved' : ($import->status === 'partial' ? 'pending' : ($import->status === 'failed' ? 'disapproved' : 'neutral')) }}">{{ \Illuminate\Support\Str::headline($import->status) }}</span></td>
                        <td class="table-actions">
                            <a class="table-link" href="{{ route('leave-credits.imports.show', $import) }}">Details</a>
                            <a class="table-link" href="{{ route('leave-credits.imports.summary', $import) }}">Download summary</a>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="9" class="empty-note">No leave credit imports have been staged yet.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <div class="pagination-wrap">{{ $importHistory->links() }}</div>
</section>
