<?php

namespace App\Models;

use Database\Factories\CompanyBulkEntryRowFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\ValidationException;

#[Fillable([
    'batch_id',
    'source_row_number',
    'data',
    'status',
    'return_reason',
    'idempotency_key',
    'created_by',
    'updated_by',
    'reviewed_by',
    'submitted_at',
    'reviewed_at',
    'approved_at',
    'company_employee_id',
    'company_machinery_id',
    'company_tooling_id',
])]
class CompanyBulkEntryRow extends Model
{
    /** @use HasFactory<CompanyBulkEntryRowFactory> */
    use HasFactory;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_PENDING = 'pending';

    public const STATUS_RETURNED = 'returned';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REMOVED = 'removed';

    protected static function booted(): void
    {
        static::saving(function (self $row): void {
            $targets = array_filter([
                'company_employee_id' => $row->company_employee_id,
                'company_machinery_id' => $row->company_machinery_id,
                'company_tooling_id' => $row->company_tooling_id,
            ], fn (mixed $id): bool => $id !== null && $id !== '');

            if (count($targets) > 1 || ($row->status === self::STATUS_APPROVED && count($targets) !== 1)) {
                throw ValidationException::withMessages([
                    'business_record' => 'Une ligne approuvée doit être liée à une seule fiche métier.',
                ]);
            }

            if ($targets === []) {
                return;
            }

            if ($row->status !== self::STATUS_APPROVED) {
                throw ValidationException::withMessages([
                    'business_record' => 'Une fiche métier ne peut être liée qu’à une ligne approuvée.',
                ]);
            }

            $batch = $row->batch()->first();
            $target = match ($batch?->module) {
                CompanyBulkEntryBatch::MODULE_EMPLOYEES => [
                    'company_employee_id' => CompanyEmployee::class,
                ],
                CompanyBulkEntryBatch::MODULE_MACHINERY => [
                    'company_machinery_id' => CompanyMachinery::class,
                ],
                CompanyBulkEntryBatch::MODULE_TOOLING => [
                    'company_tooling_id' => CompanyTooling::class,
                ],
                default => [],
            };

            if (array_keys($targets) !== array_keys($target)) {
                throw ValidationException::withMessages([
                    'business_record' => 'Le type de fiche liée ne correspond pas au module du lot.',
                ]);
            }

            $foreignKey = array_key_first($target);
            $model = $target[$foreignKey];
            $record = $model::query()
                ->whereKey($row->{$foreignKey})
                ->first(['id', 'company_id']);

            if ($record === null || (int) $record->company_id !== (int) $batch->company_id) {
                throw ValidationException::withMessages([
                    'business_record' => 'La fiche liée doit appartenir à la même entreprise que le lot.',
                ]);
            }
        });
    }

    protected function casts(): array
    {
        return [
            'data' => 'array',
            'submitted_at' => 'datetime',
            'reviewed_at' => 'datetime',
            'approved_at' => 'datetime',
        ];
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(CompanyBulkEntryBatch::class, 'batch_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(CompanyEmployee::class, 'company_employee_id');
    }

    public function machinery(): BelongsTo
    {
        return $this->belongsTo(CompanyMachinery::class, 'company_machinery_id');
    }

    public function tooling(): BelongsTo
    {
        return $this->belongsTo(CompanyTooling::class, 'company_tooling_id');
    }

    public function history(): HasMany
    {
        return $this->hasMany(CompanyBulkEntryRowHistory::class, 'row_id')->orderByDesc('created_at');
    }
}
