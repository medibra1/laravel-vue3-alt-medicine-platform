<?php

use App\Domains\Auth\Models\User;
use App\Domains\Common\Models\EnumOption;
use App\Domains\Core\Models\Center;
use App\Domains\Core\Support\Modules;
use App\Domains\Patients\Models\CareItem;
use App\Domains\Patients\Models\Disease;
use App\Domains\Patients\Models\Patient;
use App\Domains\Patients\Models\Treatment;
use App\Domains\Patients\Models\TreatmentSessionDiseaseProgress;
use App\Domains\Patients\Models\TreatmentSessionMeasurement;
use App\Domains\Practitioners\Models\Practitioner;
use App\Domains\Scheduling\Models\Appointment;

test('guests are redirected to login', function () {
    $treatment = Treatment::factory()->create();

    $this->post(route('admin.treatments.sessions.store', $treatment))
        ->assertRedirect(route('login'));
});

test('super admin can create a session with care items and disease progress', function () {
    $superAdmin = actingAsSuperAdmin();
    $center = Center::factory()->create();
    $treatment = Treatment::factory()->for($center, 'center')->create();
    $disease = Disease::factory()->create();
    $treatment->diseases()->sync([$disease->id]);
    $careItem = CareItem::factory()->create();

    $response = $this->actingAs($superAdmin)->post(route('admin.treatments.sessions.store', $treatment), [
        'session_date' => '2026-08-20',
        'modality' => 'in_person',
        'care_item_ids' => [$careItem->id],
        'disease_progress' => [
            ['disease_id' => $disease->id, 'outcome' => 'ongoing', 'notes' => 'Amélioration légère'],
        ],
    ]);

    $response->assertRedirect(route('admin.patients.edit', $treatment->patient_id));
    $session = $treatment->sessions()->firstOrFail();
    expect($session->careItems()->pluck('care_items.id')->all())->toBe([$careItem->id]);
    expect($session->diseaseProgress()->where('disease_id', $disease->id)->first()->outcome)->toBe('ongoing');
});

test('outcome_percentage is required when outcome is percentage', function () {
    $superAdmin = actingAsSuperAdmin();
    $treatment = Treatment::factory()->create();
    $disease = Disease::factory()->create();
    $treatment->diseases()->sync([$disease->id]);

    $response = $this->actingAs($superAdmin)->post(route('admin.treatments.sessions.store', $treatment), [
        'session_date' => '2026-08-20',
        'modality' => 'in_person',
        'disease_progress' => [
            ['disease_id' => $disease->id, 'outcome' => 'percentage'],
        ],
    ]);

    $response->assertSessionHasErrors('disease_progress.0.outcome_percentage');
});

test('updating a session upserts disease progress instead of duplicating it', function () {
    $superAdmin = actingAsSuperAdmin();
    $treatment = Treatment::factory()->create();
    $disease = Disease::factory()->create();
    $treatment->diseases()->sync([$disease->id]);

    $first = $this->actingAs($superAdmin)->post(route('admin.treatments.sessions.store', $treatment), [
        'session_date' => '2026-08-20',
        'modality' => 'in_person',
        'disease_progress' => [
            ['disease_id' => $disease->id, 'outcome' => 'ongoing'],
        ],
    ]);
    $first->assertRedirect();
    $session = $treatment->sessions()->firstOrFail();

    $this->actingAs($superAdmin)->patch(route('admin.treatments.sessions.update', [$treatment, $session]), [
        'session_date' => '2026-08-20',
        'modality' => 'in_person',
        'disease_progress' => [
            ['disease_id' => $disease->id, 'outcome' => 'cured'],
        ],
    ]);

    expect(TreatmentSessionDiseaseProgress::query()->where('treatment_session_id', $session->id)->count())->toBe(1);
    expect($session->diseaseProgress()->first()->outcome)->toBe('cured');
});

test('super admin can add several measurements to a session', function () {
    $superAdmin = actingAsSuperAdmin();
    $treatment = Treatment::factory()->create();
    $bloodPressure = EnumOption::factory()->create(['enum_type' => 'session_measurement_type', 'code' => 'blood_pressure']);
    $weight = EnumOption::factory()->create(['enum_type' => 'session_measurement_type', 'code' => 'weight']);

    $response = $this->actingAs($superAdmin)->post(route('admin.treatments.sessions.store', $treatment), [
        'session_date' => '2026-08-20',
        'modality' => 'in_person',
        'measurements' => [
            ['measurement_type_option_id' => $bloodPressure->id, 'value' => '12/8', 'unit' => 'mmHg'],
            ['measurement_type_option_id' => $weight->id, 'value' => '78', 'unit' => 'kg', 'notes' => 'À jeun'],
        ],
    ]);

    $response->assertRedirect(route('admin.patients.edit', $treatment->patient_id));
    $session = $treatment->sessions()->firstOrFail();
    expect($session->measurements()->count())->toBe(2);
    expect($session->measurements()->where('measurement_type_option_id', $bloodPressure->id)->first()->value)->toBe('12/8');
    expect($session->measurements()->where('measurement_type_option_id', $weight->id)->first()->notes)->toBe('À jeun');
});

test('updating a session upserts measurements instead of duplicating them', function () {
    $superAdmin = actingAsSuperAdmin();
    $treatment = Treatment::factory()->create();
    $bloodPressure = EnumOption::factory()->create(['enum_type' => 'session_measurement_type', 'code' => 'blood_pressure']);

    $first = $this->actingAs($superAdmin)->post(route('admin.treatments.sessions.store', $treatment), [
        'session_date' => '2026-08-20',
        'modality' => 'in_person',
        'measurements' => [
            ['measurement_type_option_id' => $bloodPressure->id, 'value' => '14/9'],
        ],
    ]);
    $first->assertRedirect();
    $session = $treatment->sessions()->firstOrFail();

    $this->actingAs($superAdmin)->patch(route('admin.treatments.sessions.update', [$treatment, $session]), [
        'session_date' => '2026-08-20',
        'modality' => 'in_person',
        'measurements' => [
            ['measurement_type_option_id' => $bloodPressure->id, 'value' => '12/8'],
        ],
    ]);

    expect(TreatmentSessionMeasurement::query()->where('treatment_session_id', $session->id)->count())->toBe(1);
    expect($session->measurements()->first()->value)->toBe('12/8');
});

test('a measurement referencing a non-existent enum option is rejected', function () {
    $superAdmin = actingAsSuperAdmin();
    $treatment = Treatment::factory()->create();

    $response = $this->actingAs($superAdmin)->post(route('admin.treatments.sessions.store', $treatment), [
        'session_date' => '2026-08-20',
        'modality' => 'in_person',
        'measurements' => [
            ['measurement_type_option_id' => 999999, 'value' => '12/8'],
        ],
    ]);

    $response->assertSessionHasErrors('measurements.0.measurement_type_option_id');
});

test('a session without any measurement remains valid', function () {
    $superAdmin = actingAsSuperAdmin();
    $treatment = Treatment::factory()->create();

    $response = $this->actingAs($superAdmin)->post(route('admin.treatments.sessions.store', $treatment), [
        'session_date' => '2026-08-20',
        'modality' => 'in_person',
    ]);

    $response->assertRedirect(route('admin.patients.edit', $treatment->patient_id));
    $session = $treatment->sessions()->firstOrFail();
    expect($session->measurements()->count())->toBe(0);
});

test('a session that resolves the last unresolved disease auto-closes the treatment', function () {
    $superAdmin = actingAsSuperAdmin();
    $center = Center::factory()->create();
    $treatment = Treatment::factory()->for($center, 'center')->create();
    $treatment->setStatus('ongoing');
    $diseaseA = Disease::factory()->create();
    $diseaseB = Disease::factory()->create();
    $treatment->diseases()->sync([$diseaseA->id, $diseaseB->id]);

    // First session resolves only one of the two diseases — still ongoing.
    $this->actingAs($superAdmin)->post(route('admin.treatments.sessions.store', $treatment), [
        'session_date' => '2026-08-20',
        'modality' => 'in_person',
        'disease_progress' => [
            ['disease_id' => $diseaseA->id, 'outcome' => 'cured'],
        ],
    ]);
    expect($treatment->fresh()->latestStatus()->name)->toBe('ongoing');

    // Second session resolves the last one — the treatment auto-closes.
    $this->actingAs($superAdmin)->post(route('admin.treatments.sessions.store', $treatment), [
        'session_date' => '2026-08-21',
        'modality' => 'in_person',
        'disease_progress' => [
            ['disease_id' => $diseaseB->id, 'outcome' => 'not_cured'],
        ],
    ]);
    $fresh = $treatment->fresh();
    expect($fresh->latestStatus()->name)->toBe('closed');
    expect($fresh->closure_reason)->toBe('resolved');
});

test('a treatment with one actively tracked and one non-tracked disease auto-closes once only the tracked one resolves', function () {
    $superAdmin = actingAsSuperAdmin();
    $center = Center::factory()->create();
    $treatment = Treatment::factory()->for($center, 'center')->create();
    $treatment->setStatus('ongoing');
    $trackedDisease = Disease::factory()->create();
    $secondaryDisease = Disease::factory()->create();
    $treatment->diseases()->sync([
        $trackedDisease->id => ['actively_tracked' => true],
        $secondaryDisease->id => ['actively_tracked' => false],
    ]);

    // Resolves the only actively tracked disease — $secondaryDisease is
    // never given an outcome at all, and must not be waited on.
    $this->actingAs($superAdmin)->post(route('admin.treatments.sessions.store', $treatment), [
        'session_date' => '2026-08-20',
        'modality' => 'in_person',
        'disease_progress' => [
            ['disease_id' => $trackedDisease->id, 'outcome' => 'cured'],
        ],
    ]);

    $fresh = $treatment->fresh();
    expect($fresh->latestStatus()->name)->toBe('closed');
    expect($fresh->closure_reason)->toBe('resolved');
});

test('a session marking a disease as still ongoing does not close the treatment', function () {
    $superAdmin = actingAsSuperAdmin();
    $treatment = Treatment::factory()->create();
    $treatment->setStatus('ongoing');
    $disease = Disease::factory()->create();
    $treatment->diseases()->sync([$disease->id]);

    $this->actingAs($superAdmin)->post(route('admin.treatments.sessions.store', $treatment), [
        'session_date' => '2026-08-20',
        'modality' => 'in_person',
        'disease_progress' => [
            ['disease_id' => $disease->id, 'outcome' => 'ongoing'],
        ],
    ]);

    expect($treatment->fresh()->latestStatus()->name)->toBe('ongoing');
});

test('manager cannot create a session on a treatment from another center', function () {
    $ownCenter = Center::factory()->create();
    $otherCenter = Center::factory()->create();
    $treatment = Treatment::factory()->for($otherCenter, 'center')->create();
    $manager = actingAsManagerOf($ownCenter);

    $response = $this->actingAs($manager)->post(route('admin.treatments.sessions.store', $treatment), [
        'session_date' => '2026-08-20',
        'modality' => 'in_person',
    ]);

    $response->assertForbidden();
});

test('manager can create a session on a treatment in their own center', function () {
    $ownCenter = Center::factory()->create();
    $treatment = Treatment::factory()->for($ownCenter, 'center')->create();
    $manager = actingAsManagerOf($ownCenter);

    $response = $this->actingAs($manager)->post(route('admin.treatments.sessions.store', $treatment), [
        'session_date' => '2026-08-20',
        'modality' => 'in_person',
    ]);

    $response->assertRedirect();
    expect($treatment->sessions()->count())->toBe(1);
});

test('manager cannot delete a session from a treatment in another center', function () {
    $ownCenter = Center::factory()->create();
    $otherCenter = Center::factory()->create();
    $treatment = Treatment::factory()->for($otherCenter, 'center')->create();
    $session = $treatment->sessions()->create(['session_date' => '2026-08-20', 'created_by' => User::factory()->create()->id]);
    $manager = actingAsManagerOf($ownCenter);

    $response = $this->actingAs($manager)->delete(route('admin.treatments.sessions.destroy', [$treatment, $session]));

    $response->assertForbidden();
    expect($treatment->sessions()->whereKey($session->id)->exists())->toBeTrue();
});

test('super admin can delete a session', function () {
    $superAdmin = actingAsSuperAdmin();
    $treatment = Treatment::factory()->create();
    $session = $treatment->sessions()->create(['session_date' => '2026-08-20', 'created_by' => $superAdmin->id]);

    $response = $this->actingAs($superAdmin)->delete(route('admin.treatments.sessions.destroy', [$treatment, $session]));

    $response->assertRedirect();
    expect($treatment->sessions()->whereKey($session->id)->exists())->toBeFalse();
});

test('deleting a session calls refreshClosureStatus without breaking an ongoing treatment', function () {
    // Treatment::refreshClosureStatus() is a no-op unless the treatment is
    // still `ongoing` (see its docblock — no auto-reopen path exists), and
    // deleting a session can never *resolve* a disease, only remove
    // progress — so this can't assert a status transition today. It does
    // assert destroy() calls it safely (consistent with store()/update())
    // and that a still-unresolved treatment is untouched, which would
    // regress if a future refreshClosureStatus() change ever closed a
    // treatment based on stale/deleted data.
    $superAdmin = actingAsSuperAdmin();
    $center = Center::factory()->create();
    $treatment = Treatment::factory()->for($center, 'center')->create();
    $treatment->setStatus('ongoing');
    $disease = Disease::factory()->create();
    $treatment->diseases()->sync([$disease->id]);

    $session = $treatment->sessions()->create(['session_date' => '2026-08-20', 'created_by' => $superAdmin->id]);
    $session->diseaseProgress()->create(['disease_id' => $disease->id, 'outcome' => 'ongoing']);

    $response = $this->actingAs($superAdmin)->delete(route('admin.treatments.sessions.destroy', [$treatment, $session]));

    $response->assertRedirect();
    expect($treatment->fresh()->currentStatusName())->toBe('ongoing');
});

test('deleting a session whose treatment_id does not match the route treatment returns 404', function () {
    $superAdmin = actingAsSuperAdmin();
    $treatmentA = Treatment::factory()->create();
    $treatmentB = Treatment::factory()->create();
    $session = $treatmentA->sessions()->create(['session_date' => '2026-08-20', 'created_by' => $superAdmin->id]);

    $response = $this->actingAs($superAdmin)->delete(route('admin.treatments.sessions.destroy', [$treatmentB, $session]));

    $response->assertNotFound();
    expect($treatmentA->sessions()->whereKey($session->id)->exists())->toBeTrue();
});

test('creating a session with an appointment_id marks the appointment completed and links it', function () {
    $superAdmin = actingAsSuperAdmin();
    $center = Center::factory()->create();
    $practitioner = Practitioner::factory()->for($center, 'center')->create();
    $patient = Patient::factory()->create(['intake_center_id' => $center->id]);
    $treatment = Treatment::factory()->for($center, 'center')->for($patient, 'patient')->create();
    $appointment = Appointment::query()->create([
        'center_id' => $center->id,
        'practitioner_id' => $practitioner->id,
        'patient_id' => $patient->id,
        'treatment_id' => $treatment->id,
        'starts_at' => '2026-09-10 10:00:00',
        'duration_minutes' => 30,
        'status' => 'scheduled',
        'created_by' => $superAdmin->id,
    ]);

    $response = $this->actingAs($superAdmin)->post(route('admin.treatments.sessions.store', $treatment), [
        'session_date' => '2026-09-10',
        'modality' => 'in_person',
        'appointment_id' => $appointment->id,
    ]);

    $response->assertRedirect(route('admin.patients.edit', $treatment->patient_id));
    $session = $treatment->sessions()->firstOrFail();
    $fresh = $appointment->fresh();
    expect($fresh->status)->toBe('completed');
    expect($fresh->treatment_session_id)->toBe($session->id);
});

test('creating a session with an appointment_id belonging to another patient is refused', function () {
    $superAdmin = actingAsSuperAdmin();
    $center = Center::factory()->create();
    $practitioner = Practitioner::factory()->for($center, 'center')->create();
    $patient = Patient::factory()->create(['intake_center_id' => $center->id]);
    $otherPatient = Patient::factory()->create(['intake_center_id' => $center->id]);
    $treatment = Treatment::factory()->for($center, 'center')->for($patient, 'patient')->create();
    $appointment = Appointment::query()->create([
        'center_id' => $center->id,
        'practitioner_id' => $practitioner->id,
        'patient_id' => $otherPatient->id,
        'starts_at' => '2026-09-10 10:00:00',
        'duration_minutes' => 30,
        'status' => 'scheduled',
        'created_by' => $superAdmin->id,
    ]);

    $response = $this->actingAs($superAdmin)->post(route('admin.treatments.sessions.store', $treatment), [
        'session_date' => '2026-09-10',
        'modality' => 'in_person',
        'appointment_id' => $appointment->id,
    ]);

    $response->assertForbidden();
    expect($treatment->sessions()->count())->toBe(0);
    expect($appointment->fresh()->status)->toBe('scheduled');
});

test('a session persists its modality', function () {
    $superAdmin = actingAsSuperAdmin();
    $treatment = Treatment::factory()->create();

    $response = $this->actingAs($superAdmin)->post(route('admin.treatments.sessions.store', $treatment), [
        'session_date' => '2026-08-20',
        'modality' => 'remote',
    ]);

    $response->assertRedirect(route('admin.patients.edit', $treatment->patient_id));
    expect($treatment->sessions()->firstOrFail()->modality)->toBe('remote');
});

test('modality is required when creating a session', function () {
    $superAdmin = actingAsSuperAdmin();
    $treatment = Treatment::factory()->create();

    $response = $this->actingAs($superAdmin)->post(route('admin.treatments.sessions.store', $treatment), [
        'session_date' => '2026-08-20',
    ]);

    $response->assertSessionHasErrors('modality');
});

test('an invalid modality value is rejected', function () {
    $superAdmin = actingAsSuperAdmin();
    $treatment = Treatment::factory()->create();

    $response = $this->actingAs($superAdmin)->post(route('admin.treatments.sessions.store', $treatment), [
        'session_date' => '2026-08-20',
        'modality' => 'by_carrier_pigeon',
    ]);

    $response->assertSessionHasErrors('modality');
});

test('measurements are ignored when the measurements module is off, and existing ones are kept', function () {
    $superAdmin = actingAsSuperAdmin();
    $treatment = Treatment::factory()->create();
    $weight = EnumOption::factory()->create(['enum_type' => 'session_measurement_type', 'code' => 'weight']);

    $this->actingAs($superAdmin)->post(route('admin.treatments.sessions.store', $treatment), [
        'session_date' => '2026-08-20',
        'modality' => 'in_person',
        'measurements' => [['measurement_type_option_id' => $weight->id, 'value' => '78']],
    ])->assertRedirect();
    $session = $treatment->sessions()->firstOrFail();

    Modules::setGloballyEnabled(array_diff(Modules::all(), ['measurements']));

    $this->actingAs($superAdmin)->patch(route('admin.treatments.sessions.update', [$treatment, $session]), [
        'session_date' => '2026-08-20',
        'modality' => 'in_person',
        'measurements' => [['measurement_type_option_id' => $weight->id, 'value' => '90']],
    ])->assertRedirect();

    expect($session->measurements()->first()->value)->toBe('78');
});
