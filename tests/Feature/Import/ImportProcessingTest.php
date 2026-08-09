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

class ImportProcessingTest extends TestCase
{
    use RefreshDatabase;

    public function test_valid_rows_are_imported_and_progress_is_updated(): void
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

        /*
         * Mock CreateContact so that the import service is tested
         * without depending on unrelated contact permissions/feed logic.
         *
         * The mock still creates a real Contact record.
         */
        $this->mock(CreateContact::class, function ($mock) {
            $mock->shouldReceive('execute')
                ->times(3)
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

        $this->assertDatabaseCount('contacts', 3);

        $this->assertDatabaseCount('import_rows', 3);

        $this->assertEquals(
            3,
            $import->processed_rows
        );

        $this->assertEquals(
            0,
            $import->failed_rows
        );

        $this->assertEquals(
            3,
            $import->total_rows
        );

        $this->assertEquals(
            100,
            $import->progress_pct
        );

        $this->assertEquals(
            ImportJob::STATUS_COMPLETED,
            $import->status
        );

        $this->assertNotNull($import->started_at);
        $this->assertNotNull($import->completed_at);

        $this->assertDatabaseHas('import_rows', [
            'import_job_id' => $import->id,
            'row_number' => 2,
            'status' => ImportRow::STATUS_COMPLETED,
        ]);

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
