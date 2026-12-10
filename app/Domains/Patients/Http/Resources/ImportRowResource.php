<?php

namespace App\Domains\Patients\Http\Resources;

use App\Domains\Patients\Import\ImportMessages;
use App\Domains\Patients\Models\ImportRow;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A row with something to show: an error, a warning or a probable
 * duplicate to settle.
 *
 * @mixin ImportRow
 */
class ImportRowResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $raw = $this->raw;
        $columnLabel = fn (?string $field) => $field ? __("imports.fields.{$this->sheet}.{$field}") : null;
        $messages = fn (?array $list) => array_map(fn (array $message) => [
            ...$message,
            'column' => $columnLabel($message['field']),
        ], ImportMessages::renderAll($list));

        return [
            'id' => $this->id,
            'sheet' => $this->sheet,
            'row_number' => $this->row_number,
            'reference' => $this->reference,
            'label' => match ($this->sheet) {
                'patients' => trim(($raw['first_name'] ?? '').' '.($raw['last_name'] ?? '')),
                'treatments' => trim(($raw['patient'] ?? '').' · '.($raw['started_at'] ?? ''), ' ·'),
                default => trim(($raw['treatment'] ?? '').' · '.($raw['session_date'] ?? ''), ' ·'),
            },
            'phone' => $this->sheet === 'patients' ? ($raw['phone'] ?? null) : null,
            'errors' => $messages($this->errors),
            'warnings' => $messages($this->warnings),
            'decision' => $this->decision,
            'duplicate' => $this->duplicate_patient_id && $this->duplicatePatient ? [
                'id' => $this->duplicatePatient->id,
                'name' => trim("{$this->duplicatePatient->first_name} {$this->duplicatePatient->last_name}"),
                'phone' => $this->duplicatePatient->phone,
                'city' => $this->duplicatePatient->city,
                'birth_date' => $this->duplicatePatient->birth_date?->format('Y-m-d'),
                'patient_number' => $this->duplicatePatient->patient_number,
            ] : null,
        ];
    }
}
