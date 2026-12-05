<?php

namespace App\Models;

use Database\Factories\CompanyBulkEntryRowHistoryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'row_id',
    'user_id',
    'action',
    'from_status',
    'to_status',
    'old_data',
    'new_data',
    'reason',
])]
class CompanyBulkEntryRowHistory extends Model
{
    /** @use HasFactory<CompanyBulkEntryRowHistoryFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return [
            'old_data' => 'array',
            'new_data' => 'array',
        ];
    }

    public function row(): BelongsTo
    {
        return $this->belongsTo(CompanyBulkEntryRow::class, 'row_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
