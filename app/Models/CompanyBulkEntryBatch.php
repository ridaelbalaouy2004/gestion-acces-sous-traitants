<?php

namespace App\Models;

use Database\Factories\CompanyBulkEntryBatchFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'company_id',
    'module',
    'source',
    'status',
    'created_by',
    'submitted_by',
    'submitted_at',
    'source_document_id',
    'source_document_version_id',
    'source_file_name',
])]
class CompanyBulkEntryBatch extends Model
{
    /** @use HasFactory<CompanyBulkEntryBatchFactory> */
    use HasFactory;

    public const MODULE_EMPLOYEES = 'employees';

    public const MODULE_MACHINERY = 'machinery';

    public const MODULE_TOOLING = 'tooling';

    public const SOURCE_EXCEL = 'excel';

    public const SOURCE_MANUAL = 'manual';

    public const STATUS_DRAFT = 'draft';

    public const STATUS_PENDING = 'pending';

    public const STATUS_IN_REVIEW = 'in_review';

    public const STATUS_RETURNED = 'returned';

    public const STATUS_COMPLETED = 'completed';

    protected function casts(): array
    {
        return [
            'submitted_at' => 'datetime',
        ];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function sourceDocument(): BelongsTo
    {
        return $this->belongsTo(CompanyDocument::class, 'source_document_id');
    }

    public function sourceDocumentVersion(): BelongsTo
    {
        return $this->belongsTo(CompanyDocumentVersion::class, 'source_document_version_id');
    }

    public function rows(): HasMany
    {
        return $this->hasMany(CompanyBulkEntryRow::class, 'batch_id');
    }
}
