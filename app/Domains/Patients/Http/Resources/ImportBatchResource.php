<?php

namespace App\Domains\Patients\Http\Resources;

use App\Domains\Patients\Import\ImportAnalyzer;
use App\Domains\Patients\Import\ImportMessages;
use App\Domains\Patients\Models\ImportBatch;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin ImportBatch
 */
class ImportBatchResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'status' => $this->status,
            'original_name' => $this->original_name,
            'center' => $this->whenLoaded('center', fn () => ['id' => $this->center->id, 'name' => $this->center->name]),
            'created_by' => $this->whenLoaded('createdBy', fn () => $this->createdBy?->name),
            'created_at' => $this->created_at?->toIso8601String(),
            'reviewed_by' => $this->whenLoaded('reviewedBy', fn () => $this->reviewedBy?->name),
            'reviewed_at' => $this->reviewed_at?->toIso8601String(),
            'rejection_reason' => $this->rejection_reason,
            'imported_by' => $this->whenLoaded('importedBy', fn () => $this->importedBy?->name),
            'imported_at' => $this->imported_at?->toIso8601String(),
            'undone_at' => $this->undone_at?->toIso8601String(),
            'summary' => $this->summary,
            'ready' => ImportAnalyzer::isReady($this->resource),
            'file_errors' => ImportMessages::renderAll($this->layout['file_errors'] ?? []),
            'file_warnings' => ImportMessages::renderAll($this->layout['file_warnings'] ?? []),
        ];
    }
}
