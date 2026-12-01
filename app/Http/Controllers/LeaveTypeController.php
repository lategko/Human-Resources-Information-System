<?php

namespace App\Http\Controllers;

use App\Models\LeaveType;
use App\Services\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class LeaveTypeController extends Controller
{
    public function index(Request $request): View
    {
        $leaveTypes = LeaveType::orderBy('sort_order')->get();
        $selected = $leaveTypes->firstWhere('id', $request->integer('leave_type'))
            ?? $leaveTypes->first();

        return view('settings.leave-types', [
            'leaveTypes' => $leaveTypes,
            'selectedLeaveType' => $selected,
        ]);
    }

    public function update(Request $request, LeaveType $leaveType, AuditLogger $auditLogger): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:150', Rule::unique('leave_types', 'name')->ignore($leaveType->id)],
            'guidance' => ['nullable', 'string', 'max:3000'],
            'required_documents_text' => ['nullable', 'string', 'max:3000'],
            'document_names' => ['nullable', 'array', 'max:100'],
            'document_names.*' => ['nullable', 'string', 'max:255'],
            'document_mandatory' => ['nullable', 'array', 'max:100'],
            'document_mandatory.*' => ['nullable', 'boolean'],
            'rules_json' => ['required', 'json'],
            'requires_credit' => ['required', 'boolean'],
            'is_sensitive' => ['required', 'boolean'],
            'is_active' => ['required', 'boolean'],
            'annual_entitlement_days' => ['nullable', 'numeric', 'min:0', 'max:999999'],
            'entitlement_days' => ['nullable', 'numeric', 'min:0', 'max:999999'],
            'monthly_accrual' => ['nullable', 'numeric', 'min:0', 'max:31'],
            'max_working_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'max_entitlement_months' => ['nullable', 'integer', 'min:1', 'max:60'],
            'filing_advance_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'entitlement_period' => ['nullable', 'string', 'max:40', Rule::in(['', 'annual', 'calendar_days', 'working_days', 'one_time'])],
            'credit_source' => ['nullable', 'string', 'max:40'],
            'filing_advance_required' => ['nullable', 'boolean'],
            'eligibility_review_required' => ['nullable', 'boolean'],
            'carry_over_allowed' => ['nullable', 'boolean'],
            'forfeit_unused_at_year_end' => ['nullable', 'boolean'],
        ]);

        $policyObject = json_decode($data['rules_json']);
        if (! $policyObject instanceof \stdClass) {
            throw ValidationException::withMessages(['rules_json' => 'Policy rules must be a JSON object.']);
        }
        $rules = json_decode($data['rules_json'], true, 512, JSON_THROW_ON_ERROR);

        foreach ([
            'annual_entitlement_days',
            'entitlement_days',
            'monthly_accrual',
            'max_working_days',
            'max_entitlement_months',
            'filing_advance_days',
            'credit_source',
        ] as $key) {
            $value = $data[$key] ?? null;
            if ($value === null || $value === '') {
                if ($key === 'filing_advance_days' && (bool) ($data['filing_advance_required'] ?? false)) {
                    continue;
                }
                unset($rules[$key]);
            } else {
                $rules[$key] = match ($key) {
                    'max_working_days', 'max_entitlement_months', 'filing_advance_days' => (int) $value,
                    'annual_entitlement_days', 'entitlement_days', 'monthly_accrual' => (float) $value,
                    default => $value,
                };
            }
        }
        if (filled($data['entitlement_period'] ?? null)) {
            $rules['entitlement_period'] = $data['entitlement_period'];
        } else {
            unset($rules['entitlement_period']);
        }
        $rules['filing_advance_required'] = (bool) ($data['filing_advance_required'] ?? false);
        $rules['eligibility_review_required'] = (bool) ($data['eligibility_review_required'] ?? false);
        $rules['carry_over_allowed'] = (bool) ($data['carry_over_allowed'] ?? false);
        $rules['forfeit_unused_at_year_end'] = (bool) ($data['forfeit_unused_at_year_end'] ?? false);
        if (! (bool) ($data['filing_advance_required'] ?? false)) {
            unset($rules['filing_advance_days']);
            unset($rules['filing_advance_required']);
        }

        foreach (['monthly_accrual' => 31, 'entitlement_days' => 999999, 'annual_entitlement_days' => 999999] as $key => $max) {
            if (array_key_exists($key, $rules)
                && (! is_numeric($rules[$key]) || (float) $rules[$key] < 0 || (float) $rules[$key] > $max)) {
                throw ValidationException::withMessages([
                    'rules_json' => "The {$key} policy value must be between 0 and {$max}.",
                ]);
            }
        }
        foreach (['effective_from', 'effective_through'] as $key) {
            if (isset($rules[$key])) {
                $date = is_string($rules[$key]) ? date_parse($rules[$key]) : false;
                if ($date === false || $date['error_count'] > 0 || $date['warning_count'] > 0
                    || ! checkdate((int) $date['month'], (int) $date['day'], (int) $date['year'])) {
                    throw ValidationException::withMessages(['rules_json' => "The {$key} policy value must be a valid date."]);
                }
            }
        }
        if (isset($rules['accrual_eligibility']) && ! is_array($rules['accrual_eligibility'])) {
            throw ValidationException::withMessages(['rules_json' => 'Accrual eligibility settings must be a JSON object.']);
        }
        if (isset($rules['application_fields']) && ! is_array($rules['application_fields'])) {
            throw ValidationException::withMessages(['rules_json' => 'Application fields must be a JSON array.']);
        }
        foreach ($rules['application_fields'] ?? [] as $field) {
            if (! is_array($field)
                || ! is_string($field['key'] ?? null)
                || ! preg_match('/^[a-z][a-z0-9_]{0,59}$/', $field['key'])
                || ! is_string($field['label'] ?? null)
                || ! in_array($field['type'] ?? null, ['text', 'date', 'number', 'textarea', 'select'], true)
                || ! is_bool($field['required'] ?? false)) {
                throw ValidationException::withMessages(['rules_json' => 'Each application field requires a valid key, label, type, and required flag.']);
            }
            if (($field['type'] ?? null) === 'select'
                && (! is_array($field['options'] ?? null) || $field['options'] === [])) {
                throw ValidationException::withMessages(['rules_json' => 'Each select application field must define at least one option.']);
            }
        }
        if (isset($rules['conditional_required_documents']) && ! is_array($rules['conditional_required_documents'])) {
            throw ValidationException::withMessages(['rules_json' => 'Conditional document requirements must be a JSON array.']);
        }
        $rules['consumes_regular_credit'] = (bool) $data['requires_credit'];

        $documentNames = $data['document_names'] ?? null;
        $mandatoryFlags = $data['document_mandatory'] ?? [];
        $requiredDocuments = [];
        $optionalDocuments = [];
        if (is_array($documentNames)) {
            foreach ($documentNames as $index => $name) {
                $name = trim((string) $name);
                if ($name === '') {
                    continue;
                }
                if ((bool) ($mandatoryFlags[$index] ?? false)) {
                    $requiredDocuments[] = $name;
                } else {
                    $optionalDocuments[] = $name;
                }
            }
            $rules['optional_documents'] = array_values(array_unique($optionalDocuments));
        } else {
            $requiredDocuments = collect(preg_split('/\r\n|\r|\n/', $data['required_documents_text'] ?? ''))
                ->map(fn ($line) => trim($line))->filter()->unique()->values()->all();
        }

        $leaveType->update([
            'name' => $data['name'],
            'guidance' => $data['guidance'] ?? null,
            'required_documents' => array_values(array_unique($requiredDocuments)),
            'rules' => $rules,
            'requires_credit' => $data['requires_credit'],
            'is_sensitive' => $data['is_sensitive'],
            'is_active' => $data['is_active'],
        ]);
        $auditLogger->record('leave_type.updated', $leaveType);

        return back()->with('success', 'Leave requirements and policy settings updated.');
    }
}
