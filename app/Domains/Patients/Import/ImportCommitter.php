<?php

namespace App\Domains\Patients\Import;

use App\Domains\Auth\Models\User;
use App\Domains\Patients\Models\ImportBatch;
use App\Domains\Patients\Models\ImportRow;
use App\Domains\Patients\Models\Treatment;
use App\Domains\Patients\Services\RecordTreatmentSessionAction;
use App\Domains\Patients\Services\RegisterPatientAction;
use App\Domains\Patients\Services\SyncTreatmentDiseasesAction;
use Illuminate\Support\Facades\DB;

/**
 * Writes a checked batch to the real tables, all or nothing, through the
 * same actions as the screens (patient numbering and statuses, treatment
 * diseases and start, sessions and auto-closure). The batch is analyzed
 * again first: the database may have changed since the preview.
 */
class ImportCommitter
{
    public function __construct(
        private readonly ImportAnalyzer $analyzer,
        private readonly RegisterPatientAction $registerPatient,
        private readonly SyncTreatmentDiseasesAction $syncDiseases,
        private readonly RecordTreatmentSessionAction $recordSession,
    ) {}

    /** False when the batch is not ready (errors or duplicates left). */
    public function commit(ImportBatch $batch, User $importer): bool
    {
        $this->analyzer->analyze($batch);
        $batch->refresh();

        if (! ImportAnalyzer::isReady($batch)) {
            return false;
        }

        DB::transaction(function () use ($batch, $importer) {
            $author = $batch->createdBy;
            $center = $batch->center;
            $rows = $batch->rows()->orderBy('row_number')->get()->groupBy('sheet');

            // Patients.
            $patientIds = [];
            foreach ($rows->get('patients', collect()) as $row) {
                /** @var ImportRow $row */
                $data = $row->data ?? [];
                $key = mb_strtolower((string) $data['reference']);

                if ($data['decision'] === 'skip') {
                    continue;
                }

                if ($data['decision'] === 'link') {
                    $patientIds[$key] = (int) $data['existing_patient_id'];
                    $row->update(['created_id' => $data['existing_patient_id']]);

                    continue;
                }

                $patient = ($this->registerPatient)($center, [
                    'first_name' => $data['first_name'],
                    'last_name' => $data['last_name'],
                    'gender' => $data['gender'],
                    'phone' => $data['phone'],
                    'city' => $data['city'],
                    'birth_date' => $data['birth_date'],
                    'email' => $data['email'],
                    'emergency_contact_name' => $data['emergency_contact_name'],
                    'emergency_contact_phone' => $data['emergency_contact_phone'],
                    'notes' => $data['notes'],
                    'import_batch_id' => $batch->id,
                ], $author, confirmed: true);

                $patientIds[$key] = $patient->id;
                $row->update(['created_id' => $patient->id]);
            }

            // Treatments.
            $treatments = [];
            $finalStates = [];
            foreach ($rows->get('treatments', collect()) as $row) {
                $data = $row->data ?? [];

                if ($data['skipped']) {
                    continue;
                }

                $treatment = Treatment::query()->create([
                    'patient_id' => $data['patient_existing_id'] ?? $patientIds[$data['patient_ref']],
                    'practitioner_id' => $data['practitioner_id'],
                    'center_id' => $center->id,
                    'started_at' => $data['started_at'],
                    'ended_at' => $data['ended_at'],
                    'notes' => $data['notes'],
                    'created_by' => $author->id,
                    'import_batch_id' => $batch->id,
                ]);

                ($this->syncDiseases)(
                    $treatment,
                    [...$data['disease_ids'], ...$data['secondary_disease_ids']],
                    $data['disease_ids'],
                );
                $treatment->start();

                $key = mb_strtolower((string) $data['reference']);
                $treatments[$key] = $treatment;
                $finalStates[$key] = ['state' => $data['final_state'], 'reason' => $data['closure_reason']];
                $row->update(['created_id' => $treatment->id]);
            }

            // Sessions, oldest first: the latest progress row is the
            // latest state (see Treatment::latestOutcomePerDisease()).
            $sessions = $rows->get('sessions', collect())
                ->reject(fn (ImportRow $row) => $row->data['skipped'] ?? false)
                ->sortBy(fn (ImportRow $row) => sprintf('%s-%06d', $row->data['session_date'] ?? '', $row->row_number));

            foreach ($sessions as $row) {
                $data = $row->data ?? [];
                $treatment = $treatments[$data['treatment_ref']];

                $session = $this->recordSession->create(
                    $treatment,
                    [
                        'practitioner_id' => $treatment->practitioner_id,
                        'session_date' => $data['session_date'],
                        'duration_minutes' => $data['duration_minutes'],
                        'modality' => $data['modality'],
                        'notes' => $data['notes'],
                        'import_batch_id' => $batch->id,
                    ],
                    $data['care_item_ids'],
                    array_map(fn (array $item) => [...$item, 'notes' => null], $data['progress']),
                    [],
                    $author,
                    refreshClosure: false,
                );

                $row->update(['created_id' => $session->id]);
            }

            // Final state: closes itself when every tracked disease is
            // resolved, otherwise closed by hand if the file says so.
            foreach ($treatments as $key => $treatment) {
                $treatment->refreshClosureStatus();

                if ($finalStates[$key]['state'] === 'closed' && $treatment->currentStatusName() === 'ongoing') {
                    $treatment->manualClose((string) $finalStates[$key]['reason']);
                }
            }

            $batch->update([
                'status' => ImportBatch::STATUS_IMPORTED,
                'imported_by' => $importer->id,
                'imported_at' => now(),
            ]);
        });

        return true;
    }
}
