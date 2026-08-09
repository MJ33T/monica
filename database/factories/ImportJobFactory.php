<?php

namespace Database\Factories;

use App\Models\Account;
use App\Models\ImportJob;
use App\Models\User;
use App\Models\Vault;
use Illuminate\Database\Eloquent\Factories\Factory;

class ImportJobFactory extends Factory
{
    protected $model = ImportJob::class;

    public function definition(): array
    {
        $account = Account::factory();

        return [
            'account_id' => $account,

            'user_id' => User::factory()->state([
                'account_id' => $account,
            ]),

            'vault_id' => Vault::factory()->state([
                'account_id' => $account,
            ]),

            'filename' => 'contacts.csv',

            'file_path' => 'imports/contacts.csv',

            'total_rows' => 0,

            'processed_rows' => 0,

            'failed_rows' => 0,

            'status' => ImportJob::STATUS_PENDING,

            'failure_message' => null,

            'started_at' => null,

            'completed_at' => null,
        ];
    }

    public function processing(): static
    {
        return $this->state([
            'status' => ImportJob::STATUS_PROCESSING,
            'started_at' => now(),
        ]);
    }

    public function completed(): static
    {
        return $this->state([
            'status' => ImportJob::STATUS_COMPLETED,
            'completed_at' => now(),
        ]);
    }

    public function failed(): static
    {
        return $this->state([
            'status' => ImportJob::STATUS_FAILED,
            'failure_message' => 'Import failed.',
            'completed_at' => now(),
        ]);
    }
}
