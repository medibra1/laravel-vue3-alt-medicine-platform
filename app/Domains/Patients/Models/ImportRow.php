<?php

namespace App\Domains\Patients\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One spreadsheet row of an import batch, kept between the analysis and
 * the commit (and after, for traceability).
 *
 * @property array<string, string|null> $raw
 * @property array<string, mixed>|null $data
 * @property array<int, array{field: string|null, key: string, params: array<string, mixed>}>|null $errors
 * @property array<int, array{field: string|null, key: string, params: array<string, mixed>}>|null $warnings
 */
class ImportRow extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'raw' => 'array',
        'data' => 'array',
        'errors' => 'array',
        'warnings' => 'array',
        'row_number' => 'int',
    ];

    /** @return BelongsTo<ImportBatch, $this> */
    public function batch(): BelongsTo
    {
        return $this->belongsTo(ImportBatch::class, 'import_batch_id');
    }

    /** @return BelongsTo<Patient, $this> */
    public function duplicatePatient(): BelongsTo
    {
        return $this->belongsTo(Patient::class, 'duplicate_patient_id');
    }
}
