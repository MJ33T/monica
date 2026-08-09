<?php
namespace App\Domains\Import\ManageImport\Api\Controllers;

use App\Domains\Import\ManageImport\Jobs\ProcessContactImport;
use App\Http\Controllers\ApiController;
use App\Http\Requests\ImportContactRequest;
use App\Models\ImportJob;
use Illuminate\Http\JsonResponse;

class ImportController extends ApiController
{

    public function __construct()
    {
        $this->middleware('abilities:write');

        parent::__construct();
    }

    public function import(ImportContactRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $user = $request->user();

        $path = $request->file('file')->store(
            'imports',
            'local'
        );

        $import = ImportJob::create([
            'account_id' => $user->account_id,
            'user_id' => $user->id,
            'vault_id' => $validated['vault_id'],

            'filename' => $request
                ->file('file')
                ->getClientOriginalName(),

            'file_path' => $path,

            'total_rows' => 0,
            'processed_rows' => 0,
            'failed_rows' => 0,

            'status' => ImportJob::STATUS_PENDING,
        ]);

        ProcessContactImport::dispatch($import->id);

        return response()->json([
            'data' => [
                'id' => $import->id,
                'filename' => $import->filename,
                'total_rows' => $import->total_rows,
                'processed_rows' => $import->processed_rows,
                'failed_rows' => $import->failed_rows,
                'status' => $import->status,
                'created_at' => $import->created_at
                    ->format('Y-m-d\TH:i:s\Z'),
            ],
        ], 201);

    }

    public function show(ImportJob $importJob): JsonResponse
    {
        $user = request()->user();

        abort_unless(
            $importJob->account_id === $user->account_id &&
            $importJob->user_id === $user->id,
            404
        );

        return response()->json([
            'data' => [
                'id' => $importJob->id,
                'filename' => $importJob->filename,
                'total_rows' => $importJob->total_rows,
                'processed_rows' => $importJob->processed_rows,
                'failed_rows' => $importJob->failed_rows,
                'status' => $importJob->status,
                'progress_pct' => $importJob->progress_pct,
                'started_at' => $importJob->started_at?->toISOString(),
                'completed_at' => $importJob->completed_at?->toISOString(),
            ],
        ]);
    }
    
}