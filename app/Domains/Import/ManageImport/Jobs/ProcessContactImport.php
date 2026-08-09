<?php

namespace App\Domains\Import\ManageImport\Jobs;

use App\Domains\Import\ManageImport\Services\ImportContactService;
use App\Models\ImportJob;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

class ProcessContactImport implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    public int $timeout = 300;

    public function __construct(
        private readonly string $importJobId
    ) {
    }

    public function handle(ImportContactService $importContactService): void 
    {
        $import = ImportJob::findOrFail($this->importJobId);

        if ($import->status === ImportJob::STATUS_COMPLETED) 
        {
            return;
        }

        $importContactService->process($import);
    }

    public function failed(Throwable $exception): void 
    {
        $import = ImportJob::find($this->importJobId);

        if (! $import) {
            return;
        }

        $import->update([
            'status' => ImportJob::STATUS_FAILED,
            'failure_message' => $exception->getMessage(),
            'completed_at' => now(),
        ]);
    }
}