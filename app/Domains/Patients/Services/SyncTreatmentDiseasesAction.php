<?php

namespace App\Domains\Patients\Services;

use App\Domains\Patients\Models\Treatment;

/**
 * Syncs the treatment_diseases pivot with per-disease actively_tracked
 * attributes rather than a plain id list — used by the treatment
 * wizard (storeDraft/updateDraft/confirm) and by the bulk import, so
 * none of them can drift into syncing the flag differently.
 * $activelyTrackedIds is expected to already be a subset of $diseaseIds
 * (enforced by the callers' validation, not re-checked here) — any id
 * in $diseaseIds not present in $activelyTrackedIds is synced as
 * actively_tracked=false.
 */
class SyncTreatmentDiseasesAction
{
    /**
     * @param  array<int>  $diseaseIds
     * @param  array<int>  $activelyTrackedIds
     */
    public function __invoke(Treatment $treatment, array $diseaseIds, array $activelyTrackedIds): void
    {
        $syncData = collect($diseaseIds)->mapWithKeys(fn (int $id) => [
            $id => ['actively_tracked' => in_array($id, $activelyTrackedIds, true)],
        ])->all();

        $treatment->diseases()->sync($syncData);
    }
}
