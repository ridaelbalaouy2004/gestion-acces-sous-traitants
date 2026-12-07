<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'company_document_id',
    'version',
    'file_name',
    'file_path',
    'mime_type',
    'issued_at',
    'expires_at',
    'uploaded_by',
    'uploaded_at',
    'notes',
    'is_current',
])]
class CompanyDocumentVersion extends Model
{
    protected function casts(): array
    {
        return [
            'issued_at' => 'date',
            'expires_at' => 'date',
            'uploaded_at' => 'datetime',
            'is_current' => 'boolean',
        ];
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(CompanyDocument::class, 'company_document_id');
    }

    public function uploadedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function bulkEntryBatches(): HasMany
    {
        return $this->hasMany(CompanyBulkEntryBatch::class, 'source_document_version_id');
    }
}
