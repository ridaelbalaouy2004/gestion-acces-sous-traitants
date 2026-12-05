<?php

namespace Database\Factories;

use App\Models\CompanyBulkEntryBatch;
use App\Models\CompanyBulkEntryRow;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<CompanyBulkEntryRow>
 */
class CompanyBulkEntryRowFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'batch_id' => CompanyBulkEntryBatch::factory(),
            'data' => [
                'first_name' => fake()->firstName(),
                'last_name' => fake()->lastName(),
                'cin' => strtoupper(fake()->unique()->bothify('??######')),
                'position' => fake()->jobTitle(),
            ],
            'status' => CompanyBulkEntryRow::STATUS_DRAFT,
            'idempotency_key' => (string) Str::uuid(),
        ];
    }
}
