<?php

namespace App\Domains\Patients\Import;

use App\Domains\Patients\Models\ImportBatch;
use App\Domains\Patients\Models\ImportRow;
use App\Domains\Patients\Models\Patient;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Checks every stored row of a batch against the current state of the
 * database and writes back, per row, the normalized data, errors and
 * warnings, plus the batch summary. Runs at upload, after each duplicate
 * decision, and again right before commit (the database may have changed
 * since — a practitioner removed, a treatment opened on the same
 * patient...).
 *
 * The business rules mirror the ones the app enforces one record at a
 * time: required fields of ConfirmPatientRequest, one ongoing treatment
 * per patient (StoreTreatmentDraftRequest), a session only tracks
 * diseases of its treatment (StoreTreatmentSessionRequest), a closed
 * treatment has a reason unless every tracked disease is resolved
 * (CloseTreatmentRequest / Treatment::refreshClosureStatus()).
 */
class ImportAnalyzer
{
    /** @var array<int, array<int, array{field: string|null, key: string, params: array<string, mixed>}>> */
    private array $errors = [];

    /** @var array<int, array<int, array{field: string|null, key: string, params: array<string, mixed>}>> */
    private array $warnings = [];

    /** @var array<int, array<string, mixed>> */
    private array $data = [];

    /** @var array<int, string> disease id => code as typed, for messages */
    private array $diseaseCodes = [];

    private ImportReferenceData $reference;

    public function analyze(ImportBatch $batch): void
    {
        $this->errors = [];
        $this->warnings = [];
        $this->data = [];
        $this->reference = new ImportReferenceData($batch->center);

        /** @var Collection<string, Collection<int, ImportRow>> $rows */
        $rows = $batch->rows()->orderBy('row_number')->get()->groupBy('sheet');
        $patientRows = $rows->get('patients', collect());
        $treatmentRows = $rows->get('treatments', collect());
        $sessionRows = $rows->get('sessions', collect());

        $patients = $this->analyzePatients($patientRows);
        $treatments = $this->analyzeTreatments($treatmentRows, $patients);
        $this->analyzeSessions($sessionRows, $treatments);
        $this->checkTreatmentOutcomes($treatmentRows, $sessionRows);
        $this->checkOngoingTreatments($treatmentRows, $patientRows);

        DB::transaction(function () use ($rows) {
            foreach ($rows->flatten(1) as $row) {
                /** @var ImportRow $row */
                $row->forceFill([
                    'data' => $this->data[$row->id] ?? [],
                    'errors' => $this->errors[$row->id] ?? [],
                    'warnings' => $this->warnings[$row->id] ?? [],
                ])->save();
            }
        });

        $batch->update(['summary' => $this->summary($batch, $patientRows, $treatmentRows, $sessionRows)]);
    }

    /** Nothing blocks the commit: no error, every duplicate settled. */
    public static function isReady(ImportBatch $batch): bool
    {
        $summary = $batch->summary ?? [];

        return ($summary['errors'] ?? 1) === 0
            && ($summary['pending_decisions'] ?? 1) === 0
            && (($summary['rows']['patients'] ?? 0) + ($summary['rows']['treatments'] ?? 0) + ($summary['rows']['sessions'] ?? 0)) > 0;
    }

    // ------------------------------------------------------------------
    // Patients
    // ------------------------------------------------------------------

    /**
     * @param  Collection<int, ImportRow>  $rows
     * @return array<string, array{row: ImportRow, skip: bool, existing_id: int|null}>
     */
    private function analyzePatients(Collection $rows): array
    {
        $byReference = [];
        $seenKeys = [];

        foreach ($rows as $row) {
            $raw = $row->raw;
            $data = [];

            $this->requireFields($row, 'patients');
            $reference = $this->text($raw['reference'] ?? null);
            $data['reference'] = $reference;

            if ($reference !== null) {
                $key = mb_strtolower($reference);
                if (isset($byReference[$key])) {
                    $this->error($row, 'reference', 'imports.errors.duplicate_reference', ['reference' => $reference, 'row' => $byReference[$key]['row']->row_number]);
                }
            }

            foreach (['last_name' => 255, 'first_name' => 255, 'city' => 255, 'emergency_contact_name' => 255] as $field => $max) {
                $data[$field] = $this->limited($row, $field, $raw[$field] ?? null, $max);
            }

            $data['gender'] = $this->choice($row, 'gender', $raw['gender'] ?? null, 'gender');

            foreach (['phone', 'emergency_contact_phone'] as $field) {
                $phone = $this->limited($row, $field, $raw[$field] ?? null, 30);
                if ($phone !== null && strlen((string) preg_replace('/\D+/', '', $phone)) < 6) {
                    $this->error($row, $field, 'imports.errors.invalid_phone', ['value' => $phone]);
                }
                $data[$field] = $phone;
            }

            $data['birth_date'] = $this->date($row, 'birth_date', $raw['birth_date'] ?? null);

            $email = $this->limited($row, 'email', $raw['email'] ?? null, 255);
            if ($email !== null && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                $this->error($row, 'email', 'imports.errors.invalid_email', ['value' => $email]);
            }
            $data['email'] = $email;
            $data['notes'] = $this->text($raw['notes'] ?? null);

            // Probable duplicate already in the center: the user settles
            // it (create anyway / skip / link to the existing patient).
            $duplicateId = $this->reference->probableDuplicate($data['phone'], $data['last_name'], $data['first_name']);

            if ($duplicateId !== $row->duplicate_patient_id) {
                $row->forceFill(['duplicate_patient_id' => $duplicateId, 'decision' => null])->save();
            }

            if ($duplicateId !== null) {
                $existing = Patient::query()->find($duplicateId);
                $this->warning($row, null, 'imports.warnings.duplicate_patient', [
                    'number' => $existing ? $this->reference->fullPatientNumber($existing) : $duplicateId,
                    'name' => $existing ? trim("{$existing->first_name} {$existing->last_name}") : '',
                ]);
            }

            $duplicateKey = ImportReferenceData::duplicateKey($data['phone'], $data['last_name'], $data['first_name']);
            if ($duplicateKey !== null) {
                if (isset($seenKeys[$duplicateKey])) {
                    $this->warning($row, null, 'imports.warnings.similar_in_file', ['row' => $seenKeys[$duplicateKey]]);
                } else {
                    $seenKeys[$duplicateKey] = $row->row_number;
                }
            }

            $decision = $duplicateId === null ? 'create' : $row->decision;
            $data['decision'] = $decision;
            $data['existing_patient_id'] = $decision === 'link' ? $duplicateId : null;
            $this->data[$row->id] = $data;

            if ($reference !== null && ! isset($byReference[mb_strtolower($reference)])) {
                $byReference[mb_strtolower($reference)] = [
                    'row' => $row,
                    'skip' => $decision === 'skip',
                    'existing_id' => $data['existing_patient_id'],
                ];
            }
        }

        return $byReference;
    }

    // ------------------------------------------------------------------
    // Treatments
    // ------------------------------------------------------------------

    /**
     * @param  Collection<int, ImportRow>  $rows
     * @param  array<string, array{row: ImportRow, skip: bool, existing_id: int|null}>  $patients
     * @return array<string, ImportRow>
     */
    private function analyzeTreatments(Collection $rows, array $patients): array
    {
        $byReference = [];

        foreach ($rows as $row) {
            $raw = $row->raw;
            $data = ['skipped' => false];

            $this->requireFields($row, 'treatments');
            $reference = $this->text($raw['reference'] ?? null);
            $data['reference'] = $reference;

            if ($reference !== null) {
                $key = mb_strtolower($reference);
                if (isset($byReference[$key])) {
                    $this->error($row, 'reference', 'imports.errors.duplicate_reference', ['reference' => $reference, 'row' => $byReference[$key]->row_number]);
                } else {
                    $byReference[$key] = $row;
                }
            }

            // Patient: a row of the Patients sheet, or an existing patient.
            $patientValue = $this->text($raw['patient'] ?? null);
            $data['patient_ref'] = null;
            $data['patient_existing_id'] = null;

            if ($patientValue !== null) {
                $filePatient = $patients[mb_strtolower($patientValue)] ?? null;

                if ($filePatient !== null) {
                    $data['patient_ref'] = mb_strtolower($patientValue);
                    $data['patient_existing_id'] = $filePatient['existing_id'];

                    if ($filePatient['skip']) {
                        $data['skipped'] = true;
                        $this->warning($row, 'patient', 'imports.warnings.skipped_patient', ['reference' => $patientValue]);
                    }
                } elseif (($existing = $this->reference->existingPatient($patientValue)) !== null) {
                    $data['patient_existing_id'] = $existing->id;
                } else {
                    $this->error($row, 'patient', 'imports.errors.unknown_patient', ['value' => $patientValue]);
                }
            }

            $practitioner = $this->text($raw['practitioner'] ?? null);
            $data['practitioner_id'] = null;
            if ($practitioner !== null) {
                $data['practitioner_id'] = $this->reference->practitionerId($practitioner);
                if ($data['practitioner_id'] === null) {
                    $this->error($row, 'practitioner', 'imports.errors.unknown_practitioner', ['value' => $practitioner]);
                }
            }

            $data['started_at'] = $this->date($row, 'started_at', $raw['started_at'] ?? null);
            $data['ended_at'] = $this->date($row, 'ended_at', $raw['ended_at'] ?? null);
            if ($data['started_at'] !== null && $data['ended_at'] !== null && $data['ended_at'] < $data['started_at']) {
                $this->error($row, 'ended_at', 'imports.errors.ended_before_start');
            }

            $data['disease_ids'] = $this->diseaseList($row, 'diseases', $raw['diseases'] ?? null);
            $data['secondary_disease_ids'] = $this->diseaseList($row, 'secondary_diseases', $raw['secondary_diseases'] ?? null);

            foreach (array_intersect($data['disease_ids'], $data['secondary_disease_ids']) as $id) {
                $this->error($row, 'secondary_diseases', 'imports.errors.secondary_overlap', ['value' => $this->diseaseCode($id)]);
            }

            $data['status'] = $this->choice($row, 'status', $raw['status'] ?? null, 'status');
            $data['closure_reason'] = $this->choice($row, 'closure_reason', $raw['closure_reason'] ?? null, 'closure_reason');
            $data['notes'] = $this->text($raw['notes'] ?? null);

            $this->data[$row->id] = $data;
        }

        return $byReference;
    }

    // ------------------------------------------------------------------
    // Sessions
    // ------------------------------------------------------------------

    /**
     * @param  Collection<int, ImportRow>  $rows
     * @param  array<string, ImportRow>  $treatments
     */
    private function analyzeSessions(Collection $rows, array $treatments): void
    {
        $defaultModality = $this->reference->center->setting('default_modality', 'in_person') ?? 'in_person';

        foreach ($rows as $row) {
            $raw = $row->raw;
            $data = ['skipped' => false];

            $this->requireFields($row, 'sessions');

            $treatmentValue = $this->text($raw['treatment'] ?? null);
            $treatment = $treatmentValue !== null ? ($treatments[mb_strtolower($treatmentValue)] ?? null) : null;
            $treatmentData = $treatment ? ($this->data[$treatment->id] ?? []) : [];
            $data['treatment_ref'] = $treatment ? mb_strtolower((string) $treatmentValue) : null;

            if ($treatmentValue !== null && $treatment === null) {
                $this->error($row, 'treatment', 'imports.errors.unknown_treatment', ['value' => $treatmentValue]);
            }

            if ($treatmentData['skipped'] ?? false) {
                $data['skipped'] = true;
                $this->warning($row, 'treatment', 'imports.warnings.skipped_treatment', ['reference' => $treatmentValue]);
            }

            $data['session_date'] = $this->date($row, 'session_date', $raw['session_date'] ?? null);
            $startedAt = $treatmentData['started_at'] ?? null;
            if ($data['session_date'] !== null && $startedAt !== null && $data['session_date'] < $startedAt) {
                $this->error($row, 'session_date', 'imports.errors.session_before_start', ['_date' => $startedAt]);
            }

            $duration = $this->text($raw['duration_minutes'] ?? null);
            $data['duration_minutes'] = null;
            if ($duration !== null) {
                $minutes = preg_match('/^\d+$/', (string) preg_replace('/\s*(min|mn|minutes?)$/i', '', $duration)) ? (int) $duration : 0;
                if ($minutes < 1 || $minutes > 1440) {
                    $this->error($row, 'duration_minutes', 'imports.errors.invalid_duration', ['value' => $duration]);
                } else {
                    $data['duration_minutes'] = $minutes;
                }
            }

            $data['modality'] = $this->choice($row, 'modality', $raw['modality'] ?? null, 'modality') ?? $defaultModality;
            $data['care_item_ids'] = $this->careItemList($row, $raw['care_items'] ?? null);

            $treatmentDiseaseIds = [...($treatmentData['disease_ids'] ?? []), ...($treatmentData['secondary_disease_ids'] ?? [])];
            $data['progress'] = $this->progress($row, $raw['progress'] ?? null, $treatment !== null ? $treatmentDiseaseIds : null);
            $data['notes'] = $this->text($raw['notes'] ?? null);

            $this->data[$row->id] = $data;
        }
    }

    // ------------------------------------------------------------------
    // Cross-sheet rules
    // ------------------------------------------------------------------

    /**
     * Final state of each treatment once its sessions are written: closed
     * by itself if every tracked disease ends with a final outcome
     * (Treatment::refreshClosureStatus()), closed by hand if the file
     * says so (needs a reason), ongoing otherwise.
     *
     * @param  Collection<int, ImportRow>  $treatmentRows
     * @param  Collection<int, ImportRow>  $sessionRows
     */
    private function checkTreatmentOutcomes(Collection $treatmentRows, Collection $sessionRows): void
    {
        $sessionsByTreatment = $sessionRows
            ->filter(fn (ImportRow $row) => ($this->data[$row->id]['treatment_ref'] ?? null) !== null)
            ->groupBy(fn (ImportRow $row) => $this->data[$row->id]['treatment_ref']);

        foreach ($treatmentRows as $row) {
            $data = &$this->data[$row->id];
            $reference = mb_strtolower((string) ($data['reference'] ?? ''));

            /** @var Collection<int, ImportRow> $sessions */
            $sessions = ($sessionsByTreatment->get($reference) ?? collect())
                ->sortBy(fn (ImportRow $session) => sprintf('%s-%06d', $this->data[$session->id]['session_date'] ?? '', $session->row_number));

            $latest = [];
            foreach ($sessions as $session) {
                foreach ($this->data[$session->id]['progress'] ?? [] as $item) {
                    $latest[$item['disease_id']] = $item['outcome'];
                }
            }

            $tracked = $data['disease_ids'] ?? [];
            $resolved = $tracked !== [] && collect($tracked)->every(
                fn (int $id) => isset($latest[$id]) && $latest[$id] !== 'ongoing'
            );

            $status = $data['status'] ?? ($data['closure_reason'] !== null ? 'closed' : 'ongoing');

            if ($status === 'closed' && ! $resolved && $data['closure_reason'] === null) {
                $this->error($row, 'closure_reason', 'imports.errors.closure_reason_required');
            }

            if ($status === 'ongoing' && $data['closure_reason'] !== null) {
                $this->warning($row, 'closure_reason', 'imports.warnings.closure_reason_ignored');
            }

            if ($resolved && $status === 'ongoing') {
                $this->warning($row, 'status', 'imports.warnings.auto_closed');
            }

            $data['final_state'] = $resolved ? 'resolved' : $status;
            unset($data);
        }
    }

    /**
     * One ongoing treatment per patient, counting the file and, for an
     * existing patient, what the app already has.
     *
     * @param  Collection<int, ImportRow>  $treatmentRows
     * @param  Collection<int, ImportRow>  $patientRows
     */
    private function checkOngoingTreatments(Collection $treatmentRows, Collection $patientRows): void
    {
        $byPatient = [];
        $existingIds = [];

        foreach ($treatmentRows as $row) {
            $data = $this->data[$row->id];

            if ($data['skipped']) {
                continue;
            }

            $key = $data['patient_existing_id'] !== null ? 'db:'.$data['patient_existing_id'] : ($data['patient_ref'] !== null ? 'file:'.$data['patient_ref'] : null);

            if ($key === null) {
                continue;
            }

            $byPatient[$key][] = $row;

            if ($data['patient_existing_id'] !== null) {
                $existingIds[] = $data['patient_existing_id'];
            }
        }

        $withOngoing = $this->reference->patientsWithOngoingTreatment(array_values(array_unique($existingIds)));
        $startDates = $this->reference->treatmentStartDates(array_values(array_unique($existingIds)));

        foreach ($byPatient as $key => $rows) {
            $ongoing = array_values(array_filter($rows, fn (ImportRow $row) => $this->data[$row->id]['final_state'] === 'ongoing'));

            if (count($ongoing) > 1) {
                $references = implode(', ', array_map(fn (ImportRow $row) => (string) $this->data[$row->id]['reference'], $ongoing));
                foreach ($ongoing as $row) {
                    $this->error($row, 'status', 'imports.errors.several_ongoing', ['references' => $references]);
                }
            }

            if (! str_starts_with($key, 'db:')) {
                continue;
            }

            $patientId = (int) substr($key, 3);

            if ($ongoing !== [] && in_array($patientId, $withOngoing, true)) {
                foreach ($ongoing as $row) {
                    $this->error($row, 'patient', 'imports.errors.already_ongoing');
                }
            }

            foreach ($rows as $row) {
                $startedAt = $this->data[$row->id]['started_at'];
                if ($startedAt !== null && in_array($startedAt, $startDates[$patientId] ?? [], true)) {
                    $this->warning($row, 'started_at', 'imports.warnings.same_start_date', ['_date' => $startedAt]);
                }
            }
        }
    }

    // ------------------------------------------------------------------
    // Summary
    // ------------------------------------------------------------------

    /**
     * @param  Collection<int, ImportRow>  $patientRows
     * @param  Collection<int, ImportRow>  $treatmentRows
     * @param  Collection<int, ImportRow>  $sessionRows
     * @return array<string, mixed>
     */
    private function summary(ImportBatch $batch, Collection $patientRows, Collection $treatmentRows, Collection $sessionRows): array
    {
        $fileErrors = $batch->layout['file_errors'] ?? [];
        $fileWarnings = $batch->layout['file_warnings'] ?? [];

        $decisions = $patientRows->map(fn (ImportRow $row) => $this->data[$row->id]['decision'] ?? null);

        return [
            'rows' => [
                'patients' => $patientRows->count(),
                'treatments' => $treatmentRows->count(),
                'sessions' => $sessionRows->count(),
            ],
            'errors' => count($fileErrors) + count(array_filter($this->errors)),
            'warnings' => count($fileWarnings) + count(array_filter($this->warnings)),
            'duplicates' => $patientRows->whereNotNull('duplicate_patient_id')->count(),
            'pending_decisions' => $decisions->filter(fn (?string $decision) => $decision === null)->count(),
            'create' => [
                'patients' => $decisions->filter(fn (?string $decision) => $decision === 'create')->count(),
                'linked' => $decisions->filter(fn (?string $decision) => $decision === 'link')->count(),
                'treatments' => $treatmentRows->reject(fn (ImportRow $row) => $this->data[$row->id]['skipped'])->count(),
                'sessions' => $sessionRows->reject(fn (ImportRow $row) => $this->data[$row->id]['skipped'])->count(),
            ],
            'skipped' => [
                'patients' => $decisions->filter(fn (?string $decision) => $decision === 'skip')->count(),
                'treatments' => $treatmentRows->filter(fn (ImportRow $row) => $this->data[$row->id]['skipped'])->count(),
                'sessions' => $sessionRows->filter(fn (ImportRow $row) => $this->data[$row->id]['skipped'])->count(),
            ],
            'analyzed_at' => now()->toIso8601String(),
        ];
    }

    // ------------------------------------------------------------------
    // Value helpers
    // ------------------------------------------------------------------

    private function requireFields(ImportRow $row, string $sheet): void
    {
        foreach (ImportSchema::FIELDS[$sheet] as $field => $required) {
            if ($required && $this->text($row->raw[$field] ?? null) === null) {
                $this->error($row, $field, 'imports.errors.required');
            }
        }
    }

    private function text(?string $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    private function limited(ImportRow $row, string $field, ?string $value, int $max): ?string
    {
        $value = $this->text($value);

        if ($value !== null && mb_strlen($value) > $max) {
            $this->error($row, $field, 'imports.errors.too_long', ['max' => $max]);
        }

        return $value;
    }

    private function choice(ImportRow $row, string $field, ?string $value, string $list): ?string
    {
        $value = $this->text($value);

        if ($value === null) {
            return null;
        }

        $choice = ImportSchema::valueMap($list)[ImportSchema::normalize($value)] ?? null;

        if ($choice === null) {
            $this->error($row, $field, 'imports.errors.invalid_value', ['value' => $value, '_allowed' => $list]);
        }

        return $choice;
    }

    /**
     * Y-m-d (as the reader returns real dates), or a typed date in day
     * first order: 05/01/2026, 5-1-2026, 05.01.26.
     */
    private function date(ImportRow $row, string $field, ?string $value): ?string
    {
        $value = $this->text($value);

        if ($value === null) {
            return null;
        }

        $date = null;

        if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})/', $value, $match)) {
            [$year, $month, $day] = [(int) $match[1], (int) $match[2], (int) $match[3]];
            $date = checkdate($month, $day, $year) ? sprintf('%04d-%02d-%02d', $year, $month, $day) : null;
        } elseif (preg_match('/^(\d{1,2})[\/\-.](\d{1,2})[\/\-.](\d{2}|\d{4})$/', $value, $match)) {
            [$day, $month, $year] = [(int) $match[1], (int) $match[2], (int) $match[3]];
            if ($year < 100) {
                $year += $year > (int) now()->format('y') ? 1900 : 2000;
            }
            $date = checkdate($month, $day, $year) ? sprintf('%04d-%02d-%02d', $year, $month, $day) : null;
        }

        if ($date === null) {
            $this->error($row, $field, 'imports.errors.invalid_date', ['value' => $value]);

            return null;
        }

        if ($date > now()->format('Y-m-d')) {
            $this->error($row, $field, 'imports.errors.future_date');
        }

        return $date;
    }

    /**
     * @return array<int, int>
     */
    private function diseaseList(ImportRow $row, string $field, ?string $value): array
    {
        $ids = [];

        foreach ($this->split($value, '/[;,\s\/]+/u') as $code) {
            $disease = $this->reference->disease($code);

            if ($disease['ambiguous']) {
                $this->error($row, $field, 'imports.errors.ambiguous_disease', ['value' => $code]);
            } elseif ($disease['id'] === null) {
                $this->error($row, $field, 'imports.errors.unknown_disease', ['value' => $code]);
            } else {
                $ids[] = $disease['id'];
                $this->diseaseCodes[$disease['id']] = $code;
            }
        }

        return array_values(array_unique($ids));
    }

    private function diseaseCode(int $id): string
    {
        return $this->diseaseCodes[$id] ?? (string) $id;
    }

    /**
     * @return array<int, int>
     */
    private function careItemList(ImportRow $row, ?string $value): array
    {
        $ids = [];

        foreach ($this->split($value, '/[;,\n]+/u') as $code) {
            $id = $this->reference->careItemId($code);

            if ($id === null) {
                $this->error($row, 'care_items', 'imports.errors.unknown_care_item', ['value' => $code]);
            } else {
                $ids[] = $id;
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * "101=Guéri; 408=60%" → [{disease_id, outcome, outcome_percentage}].
     *
     * @param  array<int, int>|null  $treatmentDiseaseIds  null when the treatment is unknown
     * @return array<int, array{disease_id: int, outcome: string, outcome_percentage: int|null}>
     */
    private function progress(ImportRow $row, ?string $value, ?array $treatmentDiseaseIds): array
    {
        $items = [];

        foreach ($this->split($value, '/[;,\n]+/u') as $part) {
            if (! preg_match('/^(.+?)\s*[=:]\s*(.+)$/u', $part, $match)) {
                $this->error($row, 'progress', 'imports.errors.invalid_progress', ['value' => $part]);

                continue;
            }

            $code = trim($match[1]);
            $result = trim($match[2]);
            $disease = $this->reference->disease($code);

            if ($disease['id'] === null) {
                $this->error($row, 'progress', $disease['ambiguous'] ? 'imports.errors.ambiguous_disease' : 'imports.errors.unknown_disease', ['value' => $code]);

                continue;
            }

            if ($treatmentDiseaseIds !== null && ! in_array($disease['id'], $treatmentDiseaseIds, true)) {
                $this->error($row, 'progress', 'imports.errors.progress_disease_not_in_treatment', ['value' => $code]);

                continue;
            }

            $outcome = ImportSchema::valueMap('outcome')[ImportSchema::normalize($result)] ?? null;
            $percentage = null;

            if ($outcome === null && preg_match('/^(\d{1,3})\s*%?$/', $result, $number)) {
                $percent = (int) $number[1];
                if ($percent === 100) {
                    $outcome = 'cured';
                } elseif ($percent >= 1 && $percent <= 99) {
                    $outcome = 'percentage';
                    $percentage = $percent;
                }
            }

            if ($outcome === null) {
                $this->error($row, 'progress', 'imports.errors.invalid_progress', ['value' => $part]);

                continue;
            }

            $items[$disease['id']] = ['disease_id' => $disease['id'], 'outcome' => $outcome, 'outcome_percentage' => $percentage];
        }

        return array_values($items);
    }

    /**
     * @return array<int, string>
     */
    private function split(?string $value, string $pattern): array
    {
        return array_values(array_filter(
            array_map('trim', preg_split($pattern, (string) $value) ?: []),
            fn (string $part) => $part !== '',
        ));
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function error(ImportRow $row, ?string $field, string $key, array $params = []): void
    {
        $this->errors[$row->id][] = ['field' => $field, 'key' => $key, 'params' => $params];
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function warning(ImportRow $row, ?string $field, string $key, array $params = []): void
    {
        $this->warnings[$row->id][] = ['field' => $field, 'key' => $key, 'params' => $params];
    }
}
