<?php

namespace App\Filament\Resources\ImportBatches\Pages;

use App\Domain\Import\LeadFileReader;
use App\Filament\Resources\ImportBatches\ImportBatchResource;
use App\Jobs\ProcessImportBatchJob;
use App\Models\ImportBatch;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Support\Facades\Storage;

class CreateImportBatch extends CreateRecord
{
    protected static string $resource = ImportBatchResource::class;

    protected function handleRecordCreation(array $data): ImportBatch
    {
        $path = $data['upload'] ?? null;
        $original = $data['original_filename'] ?? basename((string) $path);
        $listclean = $data['listclean'] ?? null;

        if (! $path || ! Storage::disk('local')->exists($path)) {
            throw new \RuntimeException('Upload failed. Please try again.');
        }

        if (filled($listclean) && ! Storage::disk('local')->exists((string) $listclean)) {
            throw new \RuntimeException('ListClean upload failed. Please try again.');
        }

        $batch = ImportBatch::query()->create([
            'workspace_id' => auth()->user()->workspace_id,
            'user_id' => auth()->id(),
            'lead_source_id' => $data['lead_source_id'] ?? null,
            'original_filename' => is_array($original) ? (string) reset($original) : (string) $original,
            'storage_path' => $path,
            'listclean_path' => filled($listclean) ? (string) $listclean : null,
            'column_mapping' => $this->columnMapping($data),
            'status' => 'queued',
            'total_rows' => 0,
            'processed_rows' => 0,
        ]);

        // Background job — survives tab close. Requires ./bin/queue.sh running.
        ProcessImportBatchJob::dispatch($batch->id);

        return $batch;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, string|null>|null
     */
    private function columnMapping(array $data): ?array
    {
        if (! filled($data['email_column'] ?? null)) {
            return null;
        }

        $mapping = ['email' => $data['email_column']];
        foreach (array_keys(LeadFileReader::REGISTRANT_COLUMNS) as $key) {
            // Present-but-null means "skip this rule"; the processor will not auto-detect it.
            $mapping[$key] = filled($data[$key.'_column'] ?? null) ? $data[$key.'_column'] : null;
        }

        return $mapping;
    }

    protected function getRedirectUrl(): string
    {
        return ImportBatchResource::getUrl('index');
    }

    protected function afterCreate(): void
    {
        Notification::make()
            ->title('Upload queued')
            ->body('Cleaning runs in the background. You can close this tab — just keep the queue worker running on the server.')
            ->success()
            ->send();
    }
}
