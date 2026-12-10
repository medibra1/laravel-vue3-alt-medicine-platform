<?php

namespace App\Domains\Patients\Import;

/**
 * What the import workbook contains: sheets, columns (fields) and the
 * closed value lists. Header and value matching is tolerant: case,
 * accents, punctuation and the language (FR/EN/AR) don't matter — the
 * translated labels of lang/{fr,en,ar}/imports.php are accepted on top
 * of the extra synonyms below.
 */
final class ImportSchema
{
    public const TEMPLATE_VERSION = 1;

    public const MAX_ROWS = 2000;

    public const LOCALES = ['fr', 'en', 'ar'];

    /** @var array<int, string> */
    public const SHEETS = ['patients', 'treatments', 'sessions'];

    /**
     * Field => required, per sheet, in template column order.
     *
     * @var array<string, array<string, bool>>
     */
    public const FIELDS = [
        'patients' => [
            'reference' => true,
            'last_name' => true,
            'first_name' => true,
            'gender' => true,
            'phone' => true,
            'city' => true,
            'birth_date' => false,
            'email' => false,
            'emergency_contact_name' => false,
            'emergency_contact_phone' => false,
            'notes' => false,
        ],
        'treatments' => [
            'reference' => true,
            'patient' => true,
            'practitioner' => true,
            'started_at' => true,
            'diseases' => true,
            'secondary_diseases' => false,
            'status' => false,
            'closure_reason' => false,
            'ended_at' => false,
            'notes' => false,
        ],
        'sessions' => [
            'treatment' => true,
            'session_date' => true,
            'duration_minutes' => false,
            'modality' => false,
            'care_items' => false,
            'progress' => false,
            'notes' => false,
        ],
    ];

    /**
     * Extra header spellings, on top of the translated labels.
     *
     * @var array<string, array<string, array<int, string>>>
     */
    public const HEADER_SYNONYMS = [
        'patients' => [
            'reference' => ['ref', 'reference', 'ref patient', 'id patient', 'patient ref'],
            'last_name' => ['nom de famille', 'surname', 'family name', 'last name'],
            'first_name' => ['prenoms', 'first name', 'given name'],
            'gender' => ['sexe', 'sex', 'gender'],
            'phone' => ['tel', 'telephone', 'portable', 'mobile', 'phone number', 'contact'],
            'city' => ['localite', 'commune', 'town'],
            'birth_date' => ['naissance', 'date naissance', 'ne le', 'date of birth', 'dob', 'birthdate'],
            'email' => ['mail', 'courriel', 'adresse email', 'e mail'],
            'emergency_contact_name' => ['personne a contacter', 'contact urgence', 'emergency contact'],
            'emergency_contact_phone' => ['tel urgence', 'telephone urgence', 'emergency phone'],
            'notes' => ['remarques', 'observations', 'commentaire', 'comments', 'note'],
        ],
        'treatments' => [
            'reference' => ['ref', 'reference', 'ref traitement', 'treatment ref'],
            'patient' => ['ref patient', 'n patient', 'numero patient', 'patient ref', 'patient number'],
            'practitioner' => ['code praticien', 'praticien code', 'practitioner code'],
            'started_at' => ['debut', 'date debut', 'start', 'start date'],
            'diseases' => ['maladies', 'codes maladies', 'diseases', 'disease codes'],
            'secondary_diseases' => ['maladies secondaires', 'secondary diseases', 'other diseases'],
            'status' => ['etat', 'state'],
            'closure_reason' => ['motif', 'raison', 'reason', 'closure reason'],
            'ended_at' => ['fin', 'date fin', 'end', 'end date'],
            'notes' => ['remarques', 'observations', 'commentaire', 'comments', 'note'],
        ],
        'sessions' => [
            'treatment' => ['ref', 'traitement', 'treatment', 'treatment ref'],
            'session_date' => ['date seance', 'date de la seance', 'session date'],
            'duration_minutes' => ['duree', 'duree min', 'minutes', 'duration'],
            'modality' => ['mode', 'presentiel distance'],
            'care_items' => ['soin', 'codes soins', 'care', 'care items'],
            'progress' => ['suivi', 'evolution', 'resultats', 'progress', 'outcomes'],
            'notes' => ['remarques', 'observations', 'commentaire', 'comments', 'note'],
        ],
    ];

    /**
     * Extra sheet-name spellings, on top of the translated titles.
     *
     * @var array<string, array<int, string>>
     */
    public const SHEET_SYNONYMS = [
        'patients' => ['patient', 'malades'],
        'treatments' => ['traitement', 'treatment', 'suivis'],
        'sessions' => ['seance', 'session', 'consultations', 'visites'],
    ];

    /**
     * Closed value lists: stored value => extra spellings, on top of the
     * translated labels (imports.values.<list>.<value>).
     *
     * @var array<string, array<string, array<int, string>>>
     */
    public const VALUES = [
        'gender' => [
            'female' => ['f', 'femme', 'female', 'woman', 'feminin', 'fille', 'انثى', 'امراة'],
            'male' => ['m', 'h', 'homme', 'male', 'man', 'masculin', 'garcon', 'ذكر', 'رجل'],
        ],
        'modality' => [
            'in_person' => ['presentiel', 'sur place', 'cabinet', 'in person', 'onsite', 'حضوري'],
            'remote' => ['distance', 'a distance', 'visio', 'en ligne', 'telephone', 'remote', 'online', 'عن بعد'],
        ],
        'status' => [
            'ongoing' => ['en cours', 'actif', 'ouvert', 'ongoing', 'active', 'open', 'in progress', 'جاري'],
            'closed' => ['cloture', 'clos', 'ferme', 'termine', 'fini', 'closed', 'done', 'finished', 'مغلق', 'منتهي'],
        ],
        'closure_reason' => [
            'lost_to_follow_up' => ['injoignable', 'perdu de vue', 'unreachable', 'lost to follow up'],
            'protocol_not_followed' => ['protocole non suivi', 'arret', 'abandon', 'protocol not followed', 'stopped'],
            'closed_manually' => ['autre', 'autre motif', 'other', 'other reason'],
        ],
        'outcome' => [
            'cured' => ['gueri', 'guerie', 'cured', 'healed', 'ok', 'شفي'],
            'not_cured' => ['non gueri', 'pas gueri', 'not cured', 'echec', 'لم يشف'],
            'ongoing' => ['en cours', 'ongoing', 'in progress', 'جاري'],
        ],
    ];

    /**
     * Tolerant comparison key: lowercase, no accents/diacritics, no
     * punctuation, single spaces. Arabic letters are kept (only their
     * vowel marks go).
     */
    public static function normalize(?string $value): string
    {
        $value = mb_strtolower(trim((string) $value));

        if (class_exists(\Normalizer::class)) {
            $value = (string) \Normalizer::normalize($value, \Normalizer::FORM_D);
            $value = (string) preg_replace('/\p{Mn}+/u', '', $value);
        }

        $value = (string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $value);

        return trim((string) preg_replace('/\s+/u', ' ', $value));
    }

    /**
     * Every accepted spelling of a field header, normalized.
     *
     * @return array<int, string>
     */
    public static function headerKeys(string $sheet, string $field): array
    {
        $keys = [self::normalize($field), self::normalize(str_replace('_', ' ', $field))];

        foreach (self::LOCALES as $locale) {
            $keys[] = self::normalize(__("imports.fields.{$sheet}.{$field}", [], $locale));
        }

        foreach (self::HEADER_SYNONYMS[$sheet][$field] ?? [] as $synonym) {
            $keys[] = self::normalize($synonym);
        }

        return array_values(array_unique(array_filter($keys)));
    }

    /**
     * Every accepted spelling of a sheet title, normalized.
     *
     * @return array<int, string>
     */
    public static function sheetKeys(string $sheet): array
    {
        $keys = [self::normalize($sheet)];

        foreach (self::LOCALES as $locale) {
            $keys[] = self::normalize(__("imports.sheets.{$sheet}", [], $locale));
        }

        foreach (self::SHEET_SYNONYMS[$sheet] ?? [] as $synonym) {
            $keys[] = self::normalize($synonym);
        }

        return array_values(array_unique(array_filter($keys)));
    }

    /**
     * Normalized spelling => stored value, for one closed list.
     *
     * @return array<string, string>
     */
    public static function valueMap(string $list): array
    {
        $map = [];

        foreach (self::VALUES[$list] as $value => $synonyms) {
            $map[self::normalize($value)] = $value;
            $map[self::normalize(str_replace('_', ' ', $value))] = $value;

            foreach (self::LOCALES as $locale) {
                $map[self::normalize(__("imports.values.{$list}.{$value}", [], $locale))] = $value;
            }

            foreach ($synonyms as $synonym) {
                $map[self::normalize($synonym)] = $value;
            }
        }

        unset($map['']);

        return $map;
    }

    /** The values of a list as shown to the user, in the current language. */
    public static function allowedLabels(string $list): string
    {
        return collect(array_keys(self::VALUES[$list]))
            ->map(fn (string $value) => __("imports.values.{$list}.{$value}"))
            ->implode(', ');
    }
}
