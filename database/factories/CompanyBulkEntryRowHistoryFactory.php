<?php

namespace Database\Factories;

use App\Models\CompanyBulkEntryRow;
use App\Models\CompanyBulkEntryRowHistory;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CompanyBulkEntryRowHistory>
 */
class CompanyBulkEntryRowHistoryFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'row_id' => CompanyBulkEntryRow::factory(),
            'action' => 'created',
            'to_status' => CompanyBulkEntryRow::STATUS_DRAFT,
        ];
    }
}
