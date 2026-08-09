<?php

namespace App\Domains\Import\ManageImport\Services;

use App\Domains\Contact\ManageContact\Services\CreateContact;
use App\Models\ImportJob;
use App\Models\ImportRow;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Throwable;

class ImportContactService
{
    private const CHUNK_SIZE = 50;

    public function process(ImportJob $import): void
    {
        $this->markAsProcessing($import);

        $disk = Storage::disk('local');

        if (! $disk->exists($import->file_path)) {
            $this->failImport(
                $import,
                'The import file could not be found.'
            );

            return;
        }

        $stream = $disk->readStream($import->file_path);

        if ($stream === false) 
        {
            $this->failImport($import, 'Unable to open the import file.');
            return;
        }

        try {
            $header = $this->readAndValidateHeader($stream, $import);

            if ($header === null) {
                return;
            }

            $this->processRows($stream, $header, $import);

            $this->finishImport($import);
        } finally {
            fclose($stream);
        }
    }

    private function markAsProcessing(ImportJob $import): void 
    {
        $import->update([
            'status' => ImportJob::STATUS_PROCESSING,
            'started_at' => $import->started_at ?? now(),
            'failure_message' => null,
        ]);
    }


    private function readAndValidateHeader($stream, ImportJob $import): ?array 
    {
        $header = fgetcsv($stream);

        if ($header === false) {
            $this->failImport($import, 'The CSV file is empty.');

            return null;
        }

        $header = array_map(
            fn ($column) => strtolower(trim((string) $column)),
            $header
        );

        $requiredColumns = [
            'first_name',
            'last_name',
            'email',
        ];

        foreach ($requiredColumns as $column) {
            if (! in_array($column, $header, true)) {
                $this->failImport(
                    $import,
                    "Missing required column: {$column}"
                );

                return null;
            }
        }

        return $header;
    }


    private function processRows($stream, array $header, ImportJob $import): void 
    {
        $rowNumber = 2;

        while (! feof($stream)) {
            $chunk = $this->readChunk($stream, $rowNumber);

            if ($chunk === []) {
                break;
            }

            foreach ($chunk as $item) {
                $this->processRow($import, $header, $item['data'], $item['row_number']);
            }

            $rowNumber += count($chunk);
        }
    }

    private function readChunk($stream, int &$rowNumber): array 
    {
        $chunk = [];

        for ($i = 0; $i < self::CHUNK_SIZE; $i++) {
            $row = fgetcsv($stream);

            if ($row === false) {
                break;
            }

            if ($this->isEmptyRow($row)) {
                $rowNumber++;

                continue;
            }

            $chunk[] = [
                'row_number' => $rowNumber,
                'data' => $row,
            ];

            $rowNumber++;
        }

        return $chunk;
    }

    private function processRow(ImportJob $import, array $header, array $row, int $rowNumber): void 
    {
        $importRow = ImportRow::firstOrCreate(
            [
                'import_job_id' => $import->id,
                'row_number' => $rowNumber,
            ],
            [
                'status' => ImportRow::STATUS_PENDING,
            ]
        );

        if ($importRow->status === ImportRow::STATUS_COMPLETED) {
            return;
        }

        $importRow->update([
            'status' => ImportRow::STATUS_PROCESSING,
            'error_message' => null,
        ]);

        $data = $this->mapRow($header, $row);

        $validator = Validator::make(
            $data,
            [
                'first_name' => ['required', 'string','max:255'],
                'last_name' => ['nullable','string','max:255'],
                'email' => ['required', 'email', 'max:255'],
            ]
        );

        if ($validator->fails()) {
            $this->markRowFailed($import, $importRow, $validator->errors()->first());
            return;
        }

        try {
            $this->createContact(
                $import,
                $importRow,
                $data
            );
        } catch (Throwable $exception) {
            $this->markRowFailed(
                $import,
                $importRow,
                $exception->getMessage()
            );
        }
    }

    private function createContact(ImportJob $import, ImportRow $importRow, array $data): void 
    {
        DB::transaction(function () use ($import, $importRow, $data) 
        {
            $lockedRow = ImportRow::query()
                ->whereKey($importRow->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedRow->status === ImportRow::STATUS_COMPLETED) {
                return;
            }

            $contact = app(CreateContact::class)->execute([
                'account_id' => $import->account_id,
                'vault_id' => $import->vault_id,
                'author_id' => $import->user_id,

                'first_name' => $data['first_name'],
                'last_name' => $data['last_name'],

                'listed' => true,
            ]);

            $lockedRow->update([
                'status' => ImportRow::STATUS_COMPLETED,
                'contact_id' => $contact->id,
                'error_message' => null,
            ]);

            $import->increment('processed_rows');
        });
    }

    private function mapRow(array $header, array $row): array 
    {
        $row = array_pad($row, count($header), null);

        return array_combine(
            $header,
            array_slice(
                $row,
                0,
                count($header)
            )
        );
    }

    private function markRowFailed(ImportJob $import, ImportRow $importRow, string $message): void 
    {
        DB::transaction(function () use ($import, $importRow, $message) 
        {
            $alreadyFailed = $importRow->status === ImportRow::STATUS_FAILED;

            $importRow->update([
                'status' => ImportRow::STATUS_FAILED,
                'error_message' => $message,
            ]);

            if (! $alreadyFailed) {
                $import->increment('processed_rows');
                $import->increment('failed_rows');
            }
        });
    }

    private function isEmptyRow(array $row): bool 
    {
        foreach ($row as $value) {
            if (trim((string) $value) !== '') {
                return false;
            }
        }

        return true;
    }

    private function finishImport(ImportJob $import): void 
    {
        $import->refresh();

        if ($import->processed_rows === 0) {
            $this->failImport($import, 'No rows were processed.');

            return;
        }

        if ($import->failed_rows ===$import->processed_rows) {
            $this->failImport($import, 'No contacts were successfully imported.');

            return;
        }

        $import->update([
            'status' => ImportJob::STATUS_COMPLETED,
            'completed_at' => now(),
        ]);

        Storage::disk('local')->delete($import->file_path);
    }

    private function failImport(ImportJob $import, string $message): void 
    {
        $import->update([
            'status' => ImportJob::STATUS_FAILED,
            'failure_message' => $message,
            'completed_at' => now(),
        ]);
    }
}