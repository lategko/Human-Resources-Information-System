<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LeaveCreditImportRow extends Model
{
    protected $fillable = [
        'leave_credit_import_id', 'source_row', 'employee_id', 'employee_no', 'employee_name',
        'department_name', 'effective_date', 'remarks', 'validation_status',
        'validation_errors', 'credit_data', 'imported_at',
    ];

    protected function casts(): array
    {
        return [
            'effective_date' => 'date',
            'validation_errors' => 'array',
            'credit_data' => 'array',
            'imported_at' => 'datetime',
        ];
    }

    public function import(): BelongsTo
    {
        return $this->belongsTo(LeaveCreditImport::class, 'leave_credit_import_id');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class)->withTrashed();
    }
}
