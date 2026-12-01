<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class LeaveCreditImport extends Model
{
    protected $fillable = [
        'reference', 'file_name', 'source_sha256', 'uploaded_by', 'confirmed_by',
        'total_records', 'successful_records', 'failed_records', 'status', 'imported_at',
    ];

    protected function casts(): array
    {
        return ['imported_at' => 'datetime'];
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function confirmer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }

    public function rows(): HasMany
    {
        return $this->hasMany(LeaveCreditImportRow::class)->orderBy('source_row');
    }
}
