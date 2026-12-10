<?php

namespace App\Domains\Patients\Import;

use App\Domains\Auth\Models\User;
use App\Domains\Core\Models\Center;
use App\Domains\Patients\Models\ImportBatch;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * Upload step: keeps the file, reads it, stores one ImportRow per
 * spreadsheet row and runs a first analysis. Nothing reaches the
 * patients/treatments tables here.
 */
class CreateImportBatchAction
{
    public function __construct(
        private readonly WorkbookReader $reader,
        private readonly ImportAnalyzer $analyzer,
    ) {}

    public function __invoke(UploadedFile $file, Center $center, User $author): ImportBatch
    {
        $content = $this->reader->read($file->getRealPath(), $center->id);

        $batch = DB::transaction(function () use ($file, $center, $author, $content) {
            $batch = ImportBatch::query()->create([
                'center_id' => $center->id,
                'created_by' => $author->id,
                'status' => ImportBatch::STATUS_ANALYZED,
                'original_name' => $file->getClientOriginalName(),
                'layout' => [
                    'sheets' => $content['layout'],
                    'file_errors' => $content['file_errors'],
                    'file_warnings' => $content['file_warnings'],
                ],
            ]);

            // A file with file-level errors (unreadable, other center,
            // missing column...) keeps no rows: it has to be fixed and
            // uploaded again anyway.
            if ($content['file_errors'] === []) {
                $now = now();
                foreach ($content['rows'] as $sheet => $rows) {
                    $referenceField = $sheet === 'sessions' ? null : 'reference';

                    foreach (array_chunk($rows, 500) as $chunk) {
                        $batch->rows()->insert(array_map(fn (array $row) => [
                            'import_batch_id' => $batch->id,
                            'sheet' => $sheet,
                            'row_number' => $row['row'],
                            'reference' => $referenceField ? ($row['values'][$referenceField] ?? null) : null,
                            'raw' => json_encode($row['values'], JSON_UNESCAPED_UNICODE),
                            'created_at' => $now,
                            'updated_at' => $now,
                        ], $chunk));
                    }
                }
            }

            return $batch;
        });

        $batch->addMedia($file)->preservingOriginal()->toMediaCollection('source');

        $this->analyzer->analyze($batch);

        return $batch->refresh();
    }
}
