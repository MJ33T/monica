<?php

namespace Tests\Feature\Import;

use App\Domains\Contact\ManageContact\Services\CreateContact;
use App\Domains\Import\ManageImport\Jobs\ProcessContactImport;
use App\Models\Contact;
use App\Models\ImportJob;
use App\Models\ImportRow;
use App\Models\User;
use App\Models\Vault;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ImportRetryTest extends TestCase
{
    use RefreshDatabase;

    public function test_retry_after_partial_processing_does_not_duplicate_completed_rows(): void
    {
        Storage::fake('local');

        $user = User::factory()->create();

        $vault = Vault::factory()->create([
            'account_id' => $user->account_id,
        ]);

        $csv = <<<'CSV'
first_name,last_name,email
John,Doe,john@example.com
Jane,Doe,jane@example.com
Bob,Smith,bob@example.com
CSV;

        Storage::disk('local')->put(
            'imports/contacts.csv',
            $csv
        );

        /*
         * Simulate the state after a partial first attempt.
         */
        $import = ImportJob::create([
            'account_id' => $user->account_id,
            'user_id' => $user->id,
            'vault_id' => $vault->id,
            'filename' => 'contacts.csv',
            'file_path' => 'imports/contacts.csv',
            'total_rows' => 3,
            'processed_rows' => 1,
            'failed_rows' => 0,
            'status' => ImportJob::STATUS_PROCESSING,
            'started_at' => now(),
        ]);

        /*
         * John was already imported during the first attempt.
         */
        $existingContact = Contact::create([
            'vault_id' => $vault->id,
            'first_name' => 'John',
            'last_name' => 'Doe',
            'listed' => true,
        ]);

        $completedRow = ImportRow::create([
            'import_job_id' => $import->id,
            'row_number' => 2,
            'status' => ImportRow::STATUS_COMPLETED,
            'contact_id' => $existingContact->id,
        ]);

        /*
         * Remaining rows are still pending.
         */
        ImportRow::create([
            'import_job_id' => $import->id,
            'row_number' => 3,
            'status' => ImportRow::STATUS_PENDING,
        ]);

        ImportRow::create([
            'import_job_id' => $import->id,
            'row_number' => 4,
            'status' => ImportRow::STATUS_PENDING,
        ]);

        $this->mock(CreateContact::class, function ($mock) {
            /*
             * Only Jane and Bob should be created.
             *
             * John must be skipped because row #2 is already completed.
             */
            $mock->shouldReceive('execute')
                ->twice()
                ->andReturnUsing(function (array $data) {
                    return Contact::create([
                        'vault_id' => $data['vault_id'],
                        'first_name' => $data['first_name'],
                        'last_name' => $data['last_name'],
                        'listed' => true,
                    ]);
                });
        });

        $job = new ProcessContactImport($import->id);

        $job->handle(
            app(\App\Domains\Import\ManageImport\Services\ImportContactService::class)
        );

        $import->refresh();

        /*
         * John + Jane + Bob = 3 contacts.
         */
        $this->assertDatabaseCount('contacts', 3);

        /*
         * All 3 rows are now processed.
         */
        $this->assertEquals(
            3,
            $import->processed_rows
        );

        $this->assertEquals(
            0,
            $import->failed_rows
        );

        /*
         * Progress is complete.
         */
        $this->assertEquals(
            100,
            $import->progress_pct
        );

        /*
         * Import should be completed after retry.
         */
        $this->assertEquals(
            ImportJob::STATUS_COMPLETED,
            $import->status
        );

        /*
         * The original John contact must still be
         * associated with row #2.
         */
        $this->assertDatabaseHas('import_rows', [
            'id' => $completedRow->id,
            'import_job_id' => $import->id,
            'row_number' => 2,
            'status' => ImportRow::STATUS_COMPLETED,
            'contact_id' => $existingContact->id,
        ]);

        /*
         * Jane and Bob must now be completed.
         */
        $this->assertDatabaseHas('import_rows', [
            'import_job_id' => $import->id,
            'row_number' => 3,
            'status' => ImportRow::STATUS_COMPLETED,
        ]);

        $this->assertDatabaseHas('import_rows', [
            'import_job_id' => $import->id,
            'row_number' => 4,
            'status' => ImportRow::STATUS_COMPLETED,
        ]);
    }
}
