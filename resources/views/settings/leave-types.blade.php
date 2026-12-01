@extends('layouts.app')
@section('title', 'Leave Policy Management')
@section('content')
    @php
        $selectedRules = $selectedLeaveType ? ($selectedLeaveType->rules ?? []) : [];
        $documentRows = collect($selectedLeaveType?->required_documents ?? [])
            ->map(fn ($name) => ['name' => $name, 'mandatory' => true])
            ->concat(collect($selectedRules['optional_documents'] ?? [])
                ->map(fn ($name) => ['name' => $name, 'mandatory' => false]))
            ->values();
    @endphp

    <div class="page-heading leave-policy-heading">
        <div>
            <span class="eyebrow">SYSTEM SETTINGS</span>
            <h1>Leave Policy Management</h1>
            <p>Manage leave types, employee eligibility, entitlements, and application requirements.</p>
        </div>
        @if($selectedLeaveType)
            <span class="leave-policy-status {{ $selectedLeaveType->is_active ? 'status-approved' : 'status-disapproved' }}">
                {{ $selectedLeaveType->is_active ? 'Policy active' : 'Policy inactive' }}
            </span>
        @endif
    </div>

    @if($selectedLeaveType)
        <div class="leave-policy-layout">
            <aside class="leave-policy-sidebar" aria-label="Leave types">
                <div class="leave-policy-sidebar-heading">
                    <b>Leave types</b>
                    <span>{{ $leaveTypes->count() }} policies</span>
                </div>
                <nav class="leave-policy-nav">
                    @foreach($leaveTypes as $type)
                        <a href="{{ route('settings.leave-types', ['leave_type' => $type->id]) }}"
                            class="{{ $type->id === $selectedLeaveType->id ? 'active' : '' }}"
                            @if($type->id === $selectedLeaveType->id) aria-current="page" @endif>
                            <span class="{{ $type->is_active ? 'policy-dot active' : 'policy-dot' }}"></span>
                            <span class="leave-policy-nav-copy">
                                <b>{{ $type->name }}</b>
                                <small>{{ $type->code }}</small>
                            </span>
                            <i data-lucide="chevron-right" aria-hidden="true"></i>
                        </a>
                    @endforeach
                </nav>
            </aside>

            <section class="leave-policy-main">
                <form method="POST"
                    action="{{ route('settings.leave-types.update', $selectedLeaveType) }}"
                    class="leave-policy-form"
                    x-data="{ documents: @js($documentRows), dirty: false }"
                    x-on:input="dirty = true"
                    x-on:change="dirty = true"
                    x-init="window.addEventListener('beforeunload', event => { if (dirty) { event.preventDefault(); event.returnValue = ''; } })"
                    data-confirm-type="warning"
                    data-confirm-title="Save Leave Policy Changes?"
                    data-confirm-message="Save the updated eligibility, credit, filing, and document requirements for {{ $selectedLeaveType->name }}?"
                    data-confirm-text="Save Changes">
                    @csrf
                    @method('PUT')
                    <input type="hidden" name="leave_type" value="{{ $selectedLeaveType->id }}">

                    <div class="leave-policy-section">
                        <div class="leave-policy-section-heading">
                            <span class="leave-policy-section-icon"><i data-lucide="info" aria-hidden="true"></i></span>
                            <div><h2>General information</h2><p>Basic identity and employee-facing guidance.</p></div>
                        </div>
                        <div class="leave-policy-grid three-columns">
                            <label>
                                <span>Leave name *</span>
                                <input type="text" name="name" maxlength="150" value="{{ old('name', $selectedLeaveType->name) }}" required>
                            </label>
                            <label>
                                <span>Leave code</span>
                                <input type="text" value="{{ $selectedLeaveType->code }}" readonly>
                            </label>
                            <label class="leave-policy-status-control">
                                <span>Status</span>
                                <span class="toggle-row">
                                    <input type="hidden" name="is_active" value="0">
                                    <input class="toggle-input" type="checkbox" name="is_active" value="1" @checked(old('is_active', $selectedLeaveType->is_active))>
                                    <span class="toggle-track" aria-hidden="true"><span></span></span>
                                    <b>{{ $selectedLeaveType->is_active ? 'Active' : 'Inactive' }}</b>
                                </span>
                            </label>
                            <label class="field-span">
                                <span>Employee guidance</span>
                                <textarea name="guidance" rows="3" maxlength="3000" placeholder="Explain when and how employees should use this leave type.">{{ old('guidance', $selectedLeaveType->guidance) }}</textarea>
                            </label>
                        </div>
                    </div>

                    <div class="leave-policy-section">
                        <div class="leave-policy-section-heading">
                            <span class="leave-policy-section-icon"><i data-lucide="wallet" aria-hidden="true"></i></span>
                            <div><h2>Leave entitlement</h2><p>Configure balance, accrual, and policy duration.</p></div>
                        </div>
                        <div class="leave-policy-grid three-columns">
                            <label>
                                <span>Annual entitlement</span>
                                <div class="number-with-unit">
                                    <input type="number" name="annual_entitlement_days" min="0" max="999999" step="0.01" value="{{ old('annual_entitlement_days', $selectedRules['annual_entitlement_days'] ?? '') }}">
                                    <small>days / year</small>
                                </div>
                            </label>
                            <label>
                                <span>Maximum entitlement</span>
                                <div class="number-with-unit">
                                    <input type="number" name="entitlement_days" min="0" max="999999" step="0.01" value="{{ old('entitlement_days', $selectedRules['entitlement_days'] ?? '') }}">
                                    <small>days</small>
                                </div>
                            </label>
                            <label>
                                <span>Monthly accrual</span>
                                <div class="number-with-unit">
                                    <input type="number" name="monthly_accrual" min="0" max="31" step="0.01" value="{{ old('monthly_accrual', $selectedRules['monthly_accrual'] ?? '') }}">
                                    <small>days / month</small>
                                </div>
                            </label>
                            <label>
                                <span>Maximum working days</span>
                                <input type="number" name="max_working_days" min="0" max="365" value="{{ old('max_working_days', $selectedRules['max_working_days'] ?? '') }}">
                            </label>
                            <label>
                                <span>Maximum entitlement period</span>
                                <div class="number-with-unit">
                                    <input type="number" name="max_entitlement_months" min="1" max="60" value="{{ old('max_entitlement_months', $selectedRules['max_entitlement_months'] ?? '') }}">
                                    <small>months</small>
                                </div>
                            </label>
                            <label>
                                <span>Entitlement period</span>
                                <select name="entitlement_period">
                                    <option value="">Not specified</option>
                                    @foreach(['annual' => 'Annual', 'calendar_days' => 'Calendar days', 'working_days' => 'Working days', 'one_time' => 'One-time'] as $value => $label)
                                        <option value="{{ $value }}" @selected(old('entitlement_period', $selectedRules['entitlement_period'] ?? '') === $value)>{{ $label }}</option>
                                    @endforeach
                                </select>
                            </label>
                            <label>
                                <span>Credit source</span>
                                <input type="text" name="credit_source" maxlength="40" value="{{ old('credit_source', $selectedRules['credit_source'] ?? '') }}" placeholder="For example: FORCED">
                            </label>
                        </div>
                        <div class="leave-policy-toggles">
                            <label class="setting-toggle-card">
                                <input type="hidden" name="requires_credit" value="0">
                                <input type="checkbox" name="requires_credit" value="1" @checked(old('requires_credit', $selectedLeaveType->requires_credit))>
                                <span><b>Requires leave credits</b><small>Deduct from the employee’s applicable balance.</small></span>
                            </label>
                            <label class="setting-toggle-card">
                                <input type="hidden" name="carry_over_allowed" value="0">
                                <input type="checkbox" name="carry_over_allowed" value="1" @checked(old('carry_over_allowed', $selectedRules['carry_over_allowed'] ?? false))>
                                <span><b>Allow carry-over</b><small>Permit unused entitlement to continue to the next period.</small></span>
                            </label>
                            <label class="setting-toggle-card">
                                <input type="hidden" name="forfeit_unused_at_year_end" value="0">
                                <input type="checkbox" name="forfeit_unused_at_year_end" value="1" @checked(old('forfeit_unused_at_year_end', $selectedRules['forfeit_unused_at_year_end'] ?? false))>
                                <span><b>Forfeit unused balance</b><small>Remove unused entitlement at year end.</small></span>
                            </label>
                            <label class="setting-toggle-card">
                                <input type="hidden" name="is_sensitive" value="0">
                                <input type="checkbox" name="is_sensitive" value="1" @checked(old('is_sensitive', $selectedLeaveType->is_sensitive))>
                                <span><b>Sensitive leave</b><small>Restrict medical or confidential details to authorized users.</small></span>
                            </label>
                        </div>
                    </div>

                    <div class="leave-policy-section">
                        <div class="leave-policy-section-heading">
                            <span class="leave-policy-section-icon"><i data-lucide="clipboard-check" aria-hidden="true"></i></span>
                            <div><h2>Application requirements</h2><p>Set filing timing and HR review requirements.</p></div>
                        </div>
                        <div class="leave-policy-grid three-columns">
                            <label class="leave-policy-inline-toggle">
                                <span>Advance filing</span>
                                <span class="toggle-row">
                                    <input type="hidden" name="filing_advance_required" value="0">
                                    <input class="toggle-input" type="checkbox" name="filing_advance_required" value="1" @checked(old('filing_advance_required', isset($selectedRules['filing_advance_days'])))>
                                    <span class="toggle-track" aria-hidden="true"><span></span></span>
                                    <b>Required</b>
                                </span>
                            </label>
                            <label>
                                <span>Filing days in advance</span>
                                <div class="number-with-unit">
                                    <input type="number" name="filing_advance_days" min="0" max="365" value="{{ old('filing_advance_days', $selectedRules['filing_advance_days'] ?? '') }}">
                                    <small>days</small>
                                </div>
                            </label>
                            <label class="leave-policy-inline-toggle">
                                <span>HRMO review</span>
                                <span class="toggle-row">
                                    <input type="hidden" name="eligibility_review_required" value="0">
                                    <input class="toggle-input" type="checkbox" name="eligibility_review_required" value="1" @checked(old('eligibility_review_required', $selectedRules['eligibility_review_required'] ?? false))>
                                    <span class="toggle-track" aria-hidden="true"><span></span></span>
                                    <b>Employee eligibility required</b>
                                </span>
                            </label>
                        </div>
                    </div>

                    <div class="leave-policy-section">
                        <div class="leave-policy-section-heading document-heading">
                            <span class="leave-policy-section-icon"><i data-lucide="files" aria-hidden="true"></i></span>
                            <div><h2>Required documents</h2><p>Add, edit, or remove supporting documents.</p></div>
                            <button type="button" class="button button-outline button-small" x-on:click="documents.push({ name: '', mandatory: true })">
                                <i data-lucide="plus" aria-hidden="true"></i> Add document
                            </button>
                        </div>
                        <div class="document-policy-list">
                            <template x-if="documents.length === 0">
                                <div class="leave-policy-empty">No supporting documents configured.</div>
                            </template>
                            <template x-for="(document, index) in documents" :key="index">
                                <div class="document-policy-row">
                                    <span class="document-policy-drag" aria-hidden="true"><i data-lucide="file-text"></i></span>
                                    <label>
                                        <span>Document name</span>
                                        <input type="text" maxlength="255" x-model="document.name" :name="`document_names[${index}]`" required>
                                    </label>
                                    <label class="document-mandatory">
                                        <input type="hidden" :name="`document_mandatory[${index}]`" value="0">
                                        <input type="checkbox" :name="`document_mandatory[${index}]`" value="1" x-model="document.mandatory">
                                        <span><b>Mandatory</b><small x-text="document.mandatory ? 'Required for submission or waiver' : 'Optional supporting document'"></small></span>
                                    </label>
                                    <button type="button" class="document-remove" x-on:click="documents.splice(index, 1)" aria-label="Remove document">
                                        <i data-lucide="trash-2" aria-hidden="true"></i>
                                    </button>
                                </div>
                            </template>
                        </div>
                    </div>

                    <details class="leave-policy-advanced">
                        <summary>
                            <span><i data-lucide="settings-2" aria-hidden="true"></i><b>Advanced policy settings</b></span>
                            <i data-lucide="chevron-down" aria-hidden="true"></i>
                        </summary>
                        <div class="leave-policy-advanced-content">
                            <label>
                                <span>Policy configuration JSON</span>
                                <textarea name="rules_json" rows="12" spellcheck="false" required>{{ old('rules_json', json_encode($selectedLeaveType->rules ?? new stdClass(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) }}</textarea>
                                <small>For technical policy review. Existing application fields and conditional document rules are preserved.</small>
                            </label>
                        </div>
                    </details>

                    <div class="leave-policy-savebar">
                        <span x-show="dirty" x-cloak class="leave-policy-unsaved"><i data-lucide="circle-alert" aria-hidden="true"></i> Unsaved changes</span>
                        <span x-show="!dirty" class="leave-policy-saved">Policy settings are saved</span>
                        <button class="button button-primary" type="submit" data-loading-text="Saving changes…">
                            <i data-lucide="save" aria-hidden="true"></i> Save Changes
                        </button>
                    </div>
                </form>
            </section>
        </div>
    @else
        <div class="panel leave-policy-empty-state">
            <i data-lucide="file-clock" aria-hidden="true"></i>
            <h2>No leave types configured</h2>
            <p>Create leave types before configuring policies.</p>
        </div>
    @endif
@endsection
