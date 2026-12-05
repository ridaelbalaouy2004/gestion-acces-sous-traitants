<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\CompanyBulkEntryBatch;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CompanyBulkEntryBatch>
 */
class CompanyBulkEntryBatchFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'module' => CompanyBulkEntryBatch::MODULE_EMPLOYEES,
            'source' => CompanyBulkEntryBatch::SOURCE_MANUAL,
            'status' => CompanyBulkEntryBatch::STATUS_DRAFT,
            'created_by' => User::factory(),
        ];
    }
}
