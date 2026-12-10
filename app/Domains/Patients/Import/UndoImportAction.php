<?php

namespace App\Domains\Patients\Import;

use App\Domains\Patients\Models\ImportBatch;
use App\Domains\Patients\Models\Patient;
use App\Domains\Patients\Models\Treatment;
use App\Domains\Patients\Models\TreatmentSession;
use Illuminate\Support\Facades\DB;

/**
 * Removes what an import created — only while nobody has touched it
 * since: no edit, no session/treatment/appointment/invoice/consent/
 * document added on top, no status change. Past that point the imported
 * data is mixed with real work and must be corrected record by record.
 */
class UndoImportAction
{
    public function canUndo(ImportBatch $batch): bool
    {
        if ($batch->status !== ImportBatch::STATUS_IMPORTED || $batch->imported_at === null) {
            return false;
        }

        $since = $batch->imported_at;
        $patientIds = Patient::query()->where('import_batch_id', $batch->id)->pluck('id')->all();
        $treatmentIds = Treatment::query()->where('import_batch_id', $batch->id)->pluck('id')->all();
        $sessionIds = TreatmentSession::query()->where('import_batch_id', $batch->id)->pluck('id')->all();

        $changed = Patient::query()->whereIn('id', $patientIds)->where('updated_at', '>', $since)->exists()
            || Treatment::query()->whereIn('id', $treatmentIds)->where('updated_at', '>', $since)->exists()
            || TreatmentSession::query()->whereIn('id', $sessionIds)->where('updated_at', '>', $since)->exists();

        if ($changed) {
            return false;
        }

        $notFromBatch = fn ($query) => $query->whereNull('import_batch_id')->orWhere('import_batch_id', '!=', $batch->id);

        return ! (
            Treatment::query()->whereIn('patient_id', $patientIds)->where($notFromBatch)->exists()
            || TreatmentSession::query()->whereIn('treatment_id', $treatmentIds)->where($notFromBatch)->exists()
            || DB::table('appointments')->whereIn('patient_id', $patientIds)->orWhereIn('treatment_id', $treatmentIds)->exists()
            || DB::table('billing_invoices')->whereIn('patient_id', $patientIds)->orWhereIn('treatment_id', $treatmentIds)->exists()
            || DB::table('billing_invoice_lines')->whereIn('treatment_session_id', $sessionIds)->exists()
            || DB::table('consents')->whereIn('patient_id', $patientIds)->exists()
            || DB::table('media')->where('model_type', (new Patient)->getMorphClass())->whereIn('model_id', $patientIds)->exists()
            || DB::table('statuses')->where('model_type', (new Treatment)->getMorphClass())->whereIn('model_id', $treatmentIds)->where('created_at', '>', $since)->exists()
        );
    }

    /** False when the import can no longer be undone. */
    public function __invoke(ImportBatch $batch): bool
    {
        if (! $this->canUndo($batch)) {
            return false;
        }

        DB::transaction(function () use ($batch) {
            $patientIds = Patient::query()->where('import_batch_id', $batch->id)->pluck('id')->all();
            $treatmentIds = Treatment::query()->where('import_batch_id', $batch->id)->pluck('id')->all();

            // Progress, care items and measurements cascade with the
            // sessions; the disease pivot with the treatments. Statuses
            // are polymorphic, without foreign key: removed explicitly.
            TreatmentSession::query()->where('import_batch_id', $batch->id)->delete();
            Treatment::query()->whereIn('id', $treatmentIds)->delete();
            Patient::query()->whereIn('id', $patientIds)->delete();

            DB::table('statuses')->where('model_type', (new Treatment)->getMorphClass())->whereIn('model_id', $treatmentIds)->delete();
            DB::table('statuses')->where('model_type', (new Patient)->getMorphClass())->whereIn('model_id', $patientIds)->delete();

            $batch->update(['status' => ImportBatch::STATUS_UNDONE, 'undone_at' => now()]);
        });

        return true;
    }
}
