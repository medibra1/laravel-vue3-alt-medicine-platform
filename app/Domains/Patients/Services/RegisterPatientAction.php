<?php

namespace App\Domains\Patients\Services;

use App\Domains\Auth\Models\User;
use App\Domains\Core\Models\Center;
use App\Domains\Patients\Models\Patient;

/**
 * Creates a patient in a center: number, author, `draft` status — and
 * `confirmed` right away when the data is already complete (bulk
 * import). Shared by PatientController::storeDraft() and the importer
 * so both number and status patients the same way.
 */
class RegisterPatientAction
{
    public function __construct(private readonly PatientNumberGenerator $numbers) {}

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function __invoke(Center $center, array $attributes, User $author, bool $confirmed = false): Patient
    {
        $patient = Patient::create([
            ...$attributes,
            'intake_center_id' => $center->id,
            'patient_number' => $this->numbers->next($center),
            'created_by' => $author->id,
        ]);

        $patient->setStatus('draft');

        if ($confirmed) {
            $patient->setStatus('confirmed');
        }

        return $patient;
    }
}
