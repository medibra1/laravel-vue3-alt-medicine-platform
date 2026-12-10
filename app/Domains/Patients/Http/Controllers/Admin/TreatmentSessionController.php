<?php

namespace App\Domains\Patients\Http\Controllers\Admin;

use App\Domains\Core\Support\Modules;
use App\Domains\Patients\Http\Requests\StoreTreatmentSessionRequest;
use App\Domains\Patients\Http\Requests\UpdateTreatmentSessionRequest;
use App\Domains\Patients\Models\Treatment;
use App\Domains\Patients\Models\TreatmentSession;
use App\Domains\Patients\Services\RecordTreatmentSessionAction;
use App\Domains\Scheduling\Models\Appointment;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class TreatmentSessionController extends Controller
{
    public function store(StoreTreatmentSessionRequest $request, Treatment $treatment, RecordTreatmentSessionAction $recordSession): RedirectResponse
    {
        // The FormRequest's authorize() only checks the global
        // treatment_sessions.create permission (there's no TreatmentSession
        // instance yet to scope against, same reasoning as
        // TreatmentPolicy::create()) — the center check against the
        // *parent* Treatment happens here instead.
        if (! $request->user()->isGlobalAdmin() && $treatment->center_id !== getPermissionsTeamId()) {
            abort(403);
        }

        $validated = $request->validated();
        $diseaseProgress = $validated['disease_progress'] ?? [];
        $careItemIds = $validated['care_item_ids'] ?? [];
        $measurements = $this->measurementsIfEnabled($request, $validated);
        $appointmentId = $validated['appointment_id'] ?? null;
        unset($validated['disease_progress'], $validated['care_item_ids'], $validated['measurements'], $validated['appointment_id']);

        DB::transaction(function () use ($request, $treatment, $validated, $careItemIds, $diseaseProgress, $measurements, $appointmentId, $recordSession) {
            $session = $recordSession->create($treatment, $validated, $careItemIds, $diseaseProgress, $measurements, $request->user());
            $this->convertAppointment($appointmentId, $treatment, $session);
        });

        return redirect()->route('admin.patients.edit', $treatment->patient_id);
    }

    public function update(UpdateTreatmentSessionRequest $request, Treatment $treatment, TreatmentSession $session, RecordTreatmentSessionAction $recordSession): RedirectResponse
    {
        $validated = $request->validated();
        $diseaseProgress = $validated['disease_progress'] ?? [];
        $careItemIds = $validated['care_item_ids'] ?? [];
        $measurements = $this->measurementsIfEnabled($request, $validated);
        unset($validated['disease_progress'], $validated['care_item_ids'], $validated['measurements']);

        $recordSession->update($treatment, $session, $validated, $careItemIds, $diseaseProgress, $measurements);

        return redirect()->route('admin.patients.edit', $treatment->patient_id);
    }

    public function destroy(Treatment $treatment, TreatmentSession $session): RedirectResponse
    {
        // {session} isn't a scoped route-model binding — a session id that
        // exists but belongs to a *different* treatment than the one in
        // the URL would otherwise still resolve. TreatmentSessionPolicy
        // already protects against cross-center deletion (it scopes on
        // the session's real parent treatment), but a mismatched
        // treatment/session pair in the URL is a data-consistency bug on
        // the caller's side, not a permission question — surfaced as 404
        // rather than silently deleting the right session under the
        // wrong URL.
        abort_unless($session->treatment_id === $treatment->id, 404);

        Gate::authorize('delete', $session);

        $session->delete();
        $treatment->refreshClosureStatus();

        return redirect()->route('admin.patients.edit', $treatment->patient_id);
    }

    /**
     * When a session is logged for a booked appointment, the appointment
     * is marked completed and linked to it automatically — no separate
     * "complete" action to remember, no double entry. The patient_id
     * check guards against a stray/forged id pointing at someone else's
     * appointment (same ownership-check shape already used elsewhere in
     * this controller, e.g. destroy()'s treatment_id mismatch check).
     */
    private function convertAppointment(?int $appointmentId, Treatment $treatment, TreatmentSession $session): void
    {
        if ($appointmentId === null) {
            return;
        }

        $appointment = Appointment::query()->findOrFail($appointmentId);

        abort_if($appointment->patient_id !== $treatment->patient_id, 403);

        $appointment->update([
            'status' => 'completed',
            'treatment_session_id' => $session->id,
        ]);
    }

    /**
     * Measurements are a module: when it is off, whatever is submitted is
     * ignored (and nothing already recorded is touched — the sync only
     * upserts).
     *
     * @param  array<string, mixed>  $validated
     * @return array<int, array{measurement_type_option_id: int, value: string, unit?: ?string, notes?: ?string}>
     */
    private function measurementsIfEnabled(Request $request, array $validated): array
    {
        if (! $request->user()->hasModule(Modules::MEASUREMENTS, getPermissionsTeamId())) {
            return [];
        }

        return $validated['measurements'] ?? [];
    }
}
