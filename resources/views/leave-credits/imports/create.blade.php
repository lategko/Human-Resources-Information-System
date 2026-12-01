@extends('layouts.app')
@section('title', 'Import leave credits')
@section('content')
    <div class="page-heading">
        <div><span class="eyebrow">LEAVE CREDIT MANAGEMENT</span><h1>Import leave credits</h1><p>Upload an official HR workbook, review the employee matches, then confirm the opening balance snapshots.</p></div>
        <a class="button button-outline" href="{{ route('leave-credits.index') }}">Back to leave credits</a>
    </div>

    <div class="content-grid">
        <section class="panel">
            <div class="panel-heading"><div><h2>Prepare the workbook</h2><p>Use the provided Excel template so all balances and effective dates are read consistently.</p></div></div>
            <ol class="credit-import-instructions">
                <li>Use one row per existing Employee ID. The import never creates employee accounts.</li>
                <li>Keep the first worksheet header names unchanged. Employee name and department are required for review; Employee ID is the match key.</li>
                <li>Enter numeric leave days with up to two decimal places. Beginning, earned, used, and available values cannot be negative. Adjustments may be signed.</li>
                <li>Available balance must equal beginning + earned + adjustments − used for both Vacation and Sick Leave.</li>
                <li>Enter the official as-of date as YYYY-MM-DD or a valid Excel date. Remarks are optional.</li>
            </ol>
            <a class="button button-outline" href="{{ route('leave-credits.imports.template') }}">Download Excel template (.xlsx)</a>
        </section>

        <section class="panel">
            <div class="panel-heading"><div><h2>Upload official records</h2><p>Supported formats: .xlsx and .xls. Maximum file size: 20 MB.</p></div></div>
            <form method="POST" action="{{ route('leave-credits.imports.store') }}" enctype="multipart/form-data" class="form-stack">
                @csrf
                <label>Excel workbook *
                    <input type="file" name="file" accept=".xlsx,.xls" required>
                </label>
                @error('file')<small class="form-error">{{ $message }}</small>@enderror
                <p class="form-hint">The workbook is validated and previewed first. Leave balances are not changed until you confirm the preview.</p>
                <button class="button button-primary" type="submit" data-loading-text="Validating workbook…">Upload and preview</button>
            </form>
        </section>
    </div>
@endsection
