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

class ImportErrorIsolationTest extends TestCase
{
    use RefreshDatabase;

    public function test_invalid_row_is_failed_and_valid_rows_continue_processing(): void
    {
        Storage::fake('local');

        $user = User::factory()->create();

        $vault = Vault::factory()->create([
            'account_id' => $user->account_id,
        ]);

        $csv = <<<'CSV'
first_name,last_name,email
John,Doe,john@example.com
Invalid,User,invalid-email
Jane,Doe,jane@example.com
CSV;

        Storage::disk('local')->put(
            'imports/contacts.csv',
            $csv
        );

        $import = ImportJob::create([
            'account_id' => $user->account_id,
            'user_id' => $user->id,
            'vault_id' => $vault->id,
            'filename' => 'contacts.csv',
            'file_path' => 'imports/contacts.csv',
            'total_rows' => 3,
            'processed_rows' => 0,
            'failed_rows' => 0,
            'status' => ImportJob::STATUS_PENDING,
        ]);

        $this->mock(CreateContact::class, function ($mock) {
            $mock->shouldReceive('execute')
                ->times(2)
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
         * John and Jane were valid.
         */
        $this->assertDatabaseCount('contacts', 2);

        /*
         * All three CSV rows were processed.
         */
        $this->assertEquals(
            3,
            $import->processed_rows
        );

        /*
         * One row failed.
         */
        $this->assertEquals(
            1,
            $import->failed_rows
        );

        /*
         * Progress is still 100%, because all rows
         * have reached a final state.
         */
        $this->assertEquals(
            100,
            $import->progress_pct
        );

        /*
         * Import succeeds because at least one contact
         * was successfully imported.
         */
        $this->assertEquals(
            ImportJob::STATUS_COMPLETED,
            $import->status
        );

        /*
         * CSV row 3 is the invalid row:
         *
         * 1 = header
         * 2 = John
         * 3 = Invalid
         * 4 = Jane
         */
        $this->assertDatabaseHas('import_rows', [
            'import_job_id' => $import->id,
            'row_number' => 3,
            'status' => ImportRow::STATUS_FAILED,
        ]);

        /*
         * Valid rows were completed.
         */
        $this->assertDatabaseHas('import_rows', [
            'import_job_id' => $import->id,
            'row_number' => 2,
            'status' => ImportRow::STATUS_COMPLETED,
        ]);

        $this->assertDatabaseHas('import_rows', [
            'import_job_id' => $import->id,
            'row_number' => 4,
            'status' => ImportRow::STATUS_COMPLETED,
        ]);
    }
}
