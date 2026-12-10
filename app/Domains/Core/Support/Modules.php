<?php

namespace App\Domains\Core\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Functional modules, switched on at three levels, each one only ever
 * narrowing the previous:
 *  1. the whole application (`app_settings.modules.disabled`, global admins);
 *  2. the center (`centers.modules`, null = everything);
 *  3. the account (`users.modules`, `user_center_modules`, null = no restriction).
 * Enforced by the `module:<key>` route middleware and mirrored in the nav.
 */
class Modules
{
    public const PATIENTS = 'patients';

    /** Identity, medical and other documents of a patient. */
    public const DOCUMENTS = 'documents';

    /** Consent collection (signed or uploaded) and consent templates. */
    public const CONSENTS = 'consents';

    public const TREATMENTS = 'treatments';

    public const SCHEDULING = 'scheduling';

    public const PRACTITIONERS = 'practitioners';

    public const BILLING = 'billing';

    /** Expenses, accounting export and the monthly/daily result. */
    public const ACCOUNTING = 'accounting';

    /** Automatic appointment reminders (patient e-mail, practitioner notification). */
    public const REMINDERS = 'reminders';

    /** Measurements (blood pressure, glucose...) recorded in a session. */
    public const MEASUREMENTS = 'measurements';

    /** Bulk import of patients, treatments and sessions from a workbook. */
    public const IMPORTS = 'imports';

    private const DISABLED_KEY = 'modules.disabled';

    /** @return array<int, string> */
    public static function all(): array
    {
        return [
            self::PATIENTS, self::DOCUMENTS, self::CONSENTS, self::TREATMENTS, self::MEASUREMENTS,
            self::SCHEDULING, self::REMINDERS, self::PRACTITIONERS, self::BILLING, self::ACCOUNTING, self::IMPORTS,
        ];
    }

    /**
     * A module that needs another one to make sense (a treatment or an
     * invoice always belongs to a patient).
     *
     * @return array<string, array<int, string>>
     */
    public static function dependencies(): array
    {
        return [
            self::DOCUMENTS => [self::PATIENTS],
            self::CONSENTS => [self::PATIENTS],
            self::TREATMENTS => [self::PATIENTS],
            self::BILLING => [self::PATIENTS],
            self::ACCOUNTING => [self::BILLING],
            self::REMINDERS => [self::SCHEDULING],
            self::MEASUREMENTS => [self::TREATMENTS],
            self::IMPORTS => [self::PATIENTS, self::TREATMENTS],
        ];
    }

    /**
     * Keeps only known keys and adds any missing dependency.
     *
     * @param  array<int, mixed>|null  $modules
     * @return array<int, string>|null
     */
    public static function normalize(?array $modules): ?array
    {
        if ($modules === null) {
            return null;
        }

        $modules = array_values(array_intersect(self::all(), $modules));

        foreach (self::dependencies() as $module => $required) {
            if (in_array($module, $modules, true)) {
                $modules = array_merge($modules, $required);
            }
        }

        return array_values(array_intersect(self::all(), array_unique($modules)));
    }

    /**
     * Modules switched on for the whole application. A module whose
     * dependency is switched off is off too.
     *
     * @return array<int, string>
     */
    public static function globallyEnabled(): array
    {
        $enabled = array_values(array_diff(self::all(), self::globallyDisabled()));

        do {
            $before = count($enabled);
            $enabled = array_values(array_filter($enabled, fn (string $module) => array_diff(self::dependencies()[$module] ?? [], $enabled) === []));
        } while (count($enabled) !== $before);

        return $enabled;
    }

    /**
     * Modules an admin switched off for the whole application (as stored,
     * without the ones only off because of a dependency).
     *
     * @return array<int, string>
     */
    public static function globallyDisabled(): array
    {
        return Cache::rememberForever('app.modules.disabled', function () {
            $value = DB::table('app_settings')->where('key', self::DISABLED_KEY)->value('value');
            $decoded = $value === null ? [] : json_decode((string) $value, true);

            return array_values(array_intersect(self::all(), is_array($decoded) ? $decoded : []));
        });
    }

    /**
     * @param  array<int, string>  $enabled  modules to keep on; dependencies are added
     */
    public static function setGloballyEnabled(array $enabled): void
    {
        $disabled = array_values(array_diff(self::all(), self::normalize($enabled) ?? []));

        DB::table('app_settings')->updateOrInsert(
            ['key' => self::DISABLED_KEY],
            ['value' => json_encode($disabled), 'updated_at' => now(), 'created_at' => now()],
        );

        Cache::forget('app.modules.disabled');
    }
}
