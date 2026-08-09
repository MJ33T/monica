<?php

namespace Tests\Feature\Import;

use App\Domains\Import\ManageImport\Jobs\ProcessContactImport;
use App\Models\ImportJob;
use App\Models\User;
use App\Models\Vault;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ImportInitiationTest extends TestCase
{
    use RefreshDatabase;

    public function test_valid_csv_creates_import_and_dispatches_job_without_processing_contacts(): void
    {
        Queue::fake();

        $user = User::factory()->create();

        $vault = Vault::factory()->create([
            'account_id' => $user->account_id,
        ]);

        Sanctum::actingAs($user, ['write']);

        $file = UploadedFile::fake()->create(
            'contacts.csv',
            10,
            'text/csv'
        );

        $response = $this->postJson('/api/import', [
            'file' => $file,
            'vault_id' => $vault->id,
        ]);

        $response->assertCreated();

        $this->assertDatabaseHas('import_jobs', [
            'account_id' => $user->account_id,
            'user_id' => $user->id,
            'vault_id' => $vault->id,
            'filename' => 'contacts.csv',
            'status' => ImportJob::STATUS_PENDING,
            'processed_rows' => 0,
            'failed_rows' => 0,
        ]);

        Queue::assertPushed(
            ProcessContactImport::class,
            function (ProcessContactImport $job) {
                return true;
            }
        );

        $this->assertDatabaseCount('contacts', 0);
    }

    public function test_non_csv_file_is_rejected(): void
    {
        Queue::fake();

        $user = User::factory()->create();

        $vault = Vault::factory()->create([
            'account_id' => $user->account_id,
        ]);

        Sanctum::actingAs($user, ['write']);

        $file = UploadedFile::fake()->create(
            'contacts.txt',
            10,
            'text/plain'
        );

        $response = $this->withHeaders([
            'Accept' => 'application/json',
            'X-Requested-With' => 'XMLHttpRequest',
        ])->post('/api/import', [
            'file' => $file,
            'vault_id' => $vault->id,
        ]);

        $response->assertStatus(422);

        $response->assertJsonValidationErrors([
            'file',
        ]);

        $this->assertDatabaseCount('import_jobs', 0);

        Queue::assertNothingPushed();
    }

    public function test_missing_required_fields_are_rejected(): void
    {
        Queue::fake();

        $user = User::factory()->create();

        Sanctum::actingAs($user, ['write']);

        $response = $this->postJson('/api/import', []);

        $response->assertUnprocessable();

        $this->assertDatabaseCount('import_jobs', 0);

        Queue::assertNothingPushed();
    }
}
