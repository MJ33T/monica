<?php

namespace Database\Factories;

use App\Models\ImportJob;
use App\Models\ImportRow;
use Illuminate\Database\Eloquent\Factories\Factory;

class ImportRowFactory extends Factory
{
    protected $model = ImportRow::class;

    public function definition(): array
    {
        return [
            'import_job_id' => ImportJob::factory(),

            'row_number' => 2,

            'status' => ImportRow::STATUS_PENDING,

            'contact_id' => null,

            'error_message' => null,
        ];
    }

    public function processing(): static
    {
        return $this->state([
            'status' => ImportRow::STATUS_PROCESSING,
        ]);
    }

    public function completed(): static
    {
        return $this->state([
            'status' => ImportRow::STATUS_COMPLETED,
            'error_message' => null,
        ]);
    }

    public function failed(string $message = 'Invalid row.'): static
    {
        return $this->state([
            'status' => ImportRow::STATUS_FAILED,
            'error_message' => $message,
        ]);
    }
}
