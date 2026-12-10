<?php

namespace App\Domains\Patients\Services;

use App\Domains\Auth\Models\User;
use App\Domains\Patients\Models\Treatment;
use App\Domains\Patients\Models\TreatmentSession;

/**
 * Writes a session with its care items, disease progress and
 * measurements, then lets the treatment close itself if every disease
 * is now resolved. Shared by TreatmentSessionController and the bulk
 * import — the closure rule must run the same way whatever wrote the
 * session. Callers own the transaction.
 */
class RecordTreatmentSessionAction
{
    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<int>  $careItemIds
     * @param  array<int, array{disease_id: int, outcome?: ?string, outcome_percentage?: ?int, notes?: ?string}>  $diseaseProgress
     * @param  array<int, array{measurement_type_option_id: int, value: string, unit?: ?string, notes?: ?string}>  $measurements
     */
    public function create(
        Treatment $treatment,
        array $attributes,
        array $careItemIds,
        array $diseaseProgress,
        array $measurements,
        User $author,
        bool $refreshClosure = true,
    ): TreatmentSession {
        $session = $treatment->sessions()->create([
            ...$attributes,
            'created_by' => $author->id,
        ]);

        $this->syncDetails($session, $careItemIds, $diseaseProgress, $measurements);

        if ($refreshClosure) {
            $treatment->refreshClosureStatus();
        }

        return $session;
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<int>  $careItemIds
     * @param  array<int, array{disease_id: int, outcome?: ?string, outcome_percentage?: ?int, notes?: ?string}>  $diseaseProgress
     * @param  array<int, array{measurement_type_option_id: int, value: string, unit?: ?string, notes?: ?string}>  $measurements
     */
    public function update(
        Treatment $treatment,
        TreatmentSession $session,
        array $attributes,
        array $careItemIds,
        array $diseaseProgress,
        array $measurements,
    ): void {
        $session->update($attributes);
        $this->syncDetails($session, $careItemIds, $diseaseProgress, $measurements);
        $treatment->refreshClosureStatus();
    }

    /**
     * @param  array<int>  $careItemIds
     * @param  array<int, array{disease_id: int, outcome?: ?string, outcome_percentage?: ?int, notes?: ?string}>  $diseaseProgress
     * @param  array<int, array{measurement_type_option_id: int, value: string, unit?: ?string, notes?: ?string}>  $measurements
     */
    private function syncDetails(TreatmentSession $session, array $careItemIds, array $diseaseProgress, array $measurements): void
    {
        $session->careItems()->sync($careItemIds);

        // Upsert on [treatment_session_id, disease_id] so re-saving a
        // session (e.g. correcting a percentage) updates the existing
        // progress row instead of creating a duplicate for the same
        // disease at the same session — the DB unique constraint mirrors
        // this intent.
        foreach ($diseaseProgress as $row) {
            $session->diseaseProgress()->updateOrCreate(
                ['disease_id' => $row['disease_id']],
                [
                    'outcome' => $row['outcome'] ?? null,
                    'outcome_percentage' => $row['outcome_percentage'] ?? null,
                    'notes' => $row['notes'] ?? null,
                ]
            );
        }

        // Same upsert reasoning, on [treatment_session_id,
        // measurement_type_option_id].
        foreach ($measurements as $row) {
            $session->measurements()->updateOrCreate(
                ['measurement_type_option_id' => $row['measurement_type_option_id']],
                [
                    'value' => $row['value'],
                    'unit' => $row['unit'] ?? null,
                    'notes' => $row['notes'] ?? null,
                ]
            );
        }
    }
}
