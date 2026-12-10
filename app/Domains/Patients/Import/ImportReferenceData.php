<?php

namespace App\Domains\Patients\Import;

use App\Domains\Core\Models\Center;
use App\Domains\Patients\Models\CareItem;
use App\Domains\Patients\Models\Disease;
use App\Domains\Patients\Models\Patient;
use App\Domains\Patients\Models\Treatment;
use App\Domains\Practitioners\Models\Practitioner;

/**
 * Everything of the center the import resolves codes against, loaded
 * once per analysis. Codes, not labels: they don't depend on the
 * language and can't be misspelled into another valid value.
 */
class ImportReferenceData
{
    /** @var array<string, int> full_code / matricule => practitioner id */
    private array $practitioners = [];

    /** @var array<string, array<int, int>> code => disease ids */
    private array $diseases = [];

    /** @var array<string, int> "category-item" code => care item id */
    private array $careItems = [];

    /** @var array<string, array<int, int>> normalized label => care item ids */
    private array $careItemLabels = [];

    /** @var array<string, int>|null phone+name key => patient id */
    private ?array $duplicateIndex = null;

    /** @var array<int, Patient|null> */
    private array $patientsByNumber = [];

    public function __construct(public readonly Center $center)
    {
        $center->loadMissing('country');

        Practitioner::query()->visibleOnCenter($center->id)->get(['id', 'center_id', 'full_code', 'matricule'])
            ->each(function (Practitioner $practitioner) use ($center) {
                $this->practitioners[(string) $practitioner->full_code] = $practitioner->id;

                // The 3-digit matricule only identifies a practitioner
                // within their own center.
                if ($practitioner->center_id === $center->id && $practitioner->matricule) {
                    $this->practitioners[(string) $practitioner->matricule] = $practitioner->id;
                }
            });

        Disease::query()->where('active', true)->get(['id', 'code'])
            ->each(function (Disease $disease) {
                $this->diseases[(string) $disease->code][] = $disease->id;
            });

        CareItem::query()->where('active', true)->with('category:id,code')->get()
            ->each(function (CareItem $item) {
                $this->careItems[self::careItemCode($item)] = $item->id;

                foreach ($item->getTranslations('label') as $label) {
                    $this->careItemLabels[ImportSchema::normalize((string) $label)][] = $item->id;
                }
            });
    }

    /** The code a care item is entered with: item codes repeat across categories. */
    public static function careItemCode(CareItem $item): string
    {
        return mb_strtolower(($item->category->code ?? '').'-'.$item->code);
    }

    public function practitionerId(string $code): ?int
    {
        return $this->practitioners[trim($code)] ?? null;
    }

    /**
     * @return array{id: int|null, ambiguous: bool}
     */
    public function disease(string $code): array
    {
        $ids = $this->diseases[trim($code)] ?? [];

        return ['id' => count($ids) === 1 ? $ids[0] : null, 'ambiguous' => count($ids) > 1];
    }

    public function careItemId(string $value): ?int
    {
        $code = mb_strtolower(trim($value));

        if (isset($this->careItems[$code])) {
            return $this->careItems[$code];
        }

        // Tolerance: an exact label, if it designates a single item.
        $ids = array_values(array_unique($this->careItemLabels[ImportSchema::normalize($value)] ?? []));

        return count($ids) === 1 ? $ids[0] : null;
    }

    /**
     * An existing patient of the center, by its 4-digit number or by the
     * full 8-digit number shown in the app (country + center + number).
     */
    public function existingPatient(string $value): ?Patient
    {
        // Only digits, possibly grouped with spaces, dots or dashes.
        if (! preg_match('/^[\d\s.\-]+$/', trim($value))) {
            return null;
        }

        $digits = (string) preg_replace('/\D+/', '', $value);
        $prefix = ($this->center->country->code ?? '').$this->center->code;

        if (strlen($digits) === 8 && str_starts_with($digits, $prefix)) {
            $digits = substr($digits, 4);
        }

        if ($digits === '' || strlen($digits) > 4) {
            return null;
        }

        $number = str_pad($digits, 4, '0', STR_PAD_LEFT);
        $key = (int) $number;

        if (! array_key_exists($key, $this->patientsByNumber)) {
            $this->patientsByNumber[$key] = Patient::query()
                ->where('intake_center_id', $this->center->id)
                ->where('patient_number', $number)
                ->first();
        }

        return $this->patientsByNumber[$key];
    }

    public function fullPatientNumber(Patient $patient): string
    {
        return ($this->center->country->code ?? '').$this->center->code.$patient->patient_number;
    }

    /**
     * A patient of the center with the same phone and full name, if any.
     */
    public function probableDuplicate(?string $phone, ?string $lastName, ?string $firstName): ?int
    {
        $key = self::duplicateKey($phone, $lastName, $firstName);

        if ($key === null) {
            return null;
        }

        if ($this->duplicateIndex === null) {
            $this->duplicateIndex = [];

            Patient::query()
                ->where('intake_center_id', $this->center->id)
                ->whereNotNull('phone')
                ->orderBy('id')
                ->get(['id', 'phone', 'last_name', 'first_name'])
                ->each(function (Patient $patient) {
                    $existingKey = self::duplicateKey($patient->phone, $patient->last_name, $patient->first_name);

                    if ($existingKey !== null) {
                        $this->duplicateIndex[$existingKey] ??= $patient->id;
                    }
                });
        }

        return $this->duplicateIndex[$key] ?? null;
    }

    /**
     * Same person: same phone and same first and last name. The first name
     * matters: relatives often share one phone and one family name. The
     * phone is compared on its last 8 digits so "+225 07 00 00 00 00"
     * matches "0700000000".
     */
    public static function duplicateKey(?string $phone, ?string $lastName, ?string $firstName): ?string
    {
        $digits = (string) preg_replace('/\D+/', '', (string) $phone);
        $name = ImportSchema::normalize($lastName).'|'.ImportSchema::normalize($firstName);

        if (strlen($digits) < 6 || $name === '|') {
            return null;
        }

        return substr($digits, -8).'|'.$name;
    }

    /**
     * Existing patients that already have an ongoing treatment.
     *
     * @param  array<int, int>  $patientIds
     * @return array<int, int>
     */
    public function patientsWithOngoingTreatment(array $patientIds): array
    {
        if ($patientIds === []) {
            return [];
        }

        return Treatment::query()
            ->whereIn('patient_id', $patientIds)
            ->with('statuses')
            ->get()
            ->filter(fn (Treatment $treatment) => $treatment->currentStatusName() === 'ongoing')
            ->pluck('patient_id')
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Start dates (Y-m-d) of the existing treatments of these patients,
     * keyed by patient id.
     *
     * @param  array<int, int>  $patientIds
     * @return array<int, array<int, string>>
     */
    public function treatmentStartDates(array $patientIds): array
    {
        $dates = [];

        if ($patientIds === []) {
            return $dates;
        }

        Treatment::query()
            ->whereIn('patient_id', $patientIds)
            ->whereNotNull('started_at')
            ->get(['patient_id', 'started_at'])
            ->each(function (Treatment $treatment) use (&$dates) {
                if ($treatment->started_at !== null) {
                    $dates[(int) $treatment->patient_id][] = $treatment->started_at->format('Y-m-d');
                }
            });

        return $dates;
    }
}
