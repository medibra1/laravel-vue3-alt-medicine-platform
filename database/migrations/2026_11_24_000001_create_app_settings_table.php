<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Application-wide settings (key → JSON value). First key:
 * `modules.disabled`, the modules switched off for the whole app.
 *
 * Documents, consents, measurements, reminders and accounting were split
 * out of patients, treatments, scheduling and billing: every existing
 * module restriction (center or account) that has the parent gets them
 * too, so nobody loses something they had before.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('app_settings', function (Blueprint $table) {
            $table->string('key')->primary();
            $table->json('value')->nullable();
            $table->timestamps();
        });

        // Bulk import is built but not in use yet: off for everyone.
        DB::table('app_settings')->insert([
            'key' => 'modules.disabled',
            'value' => json_encode(['imports']),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->extend('centers', 'id');
        $this->extend('users', 'id');
        $this->extend('user_center_modules', null);
    }

    public function down(): void
    {
        Schema::dropIfExists('app_settings');
    }

    /** New module ← module it was split from. */
    private const SPLIT_FROM = [
        'documents' => 'patients',
        'consents' => 'patients',
        'measurements' => 'treatments',
        'reminders' => 'scheduling',
        'accounting' => 'billing',
    ];

    private function extend(string $table, ?string $key): void
    {
        DB::table($table)->whereNotNull('modules')->orderBy($key ?? 'user_id')->get()->each(function ($row) use ($table, $key) {
            $modules = json_decode((string) $row->modules, true);

            if (! is_array($modules)) {
                return;
            }

            $added = array_keys(array_filter(self::SPLIT_FROM, fn (string $parent) => in_array($parent, $modules, true)));

            $where = $key ? [$key => $row->{$key}] : ['user_id' => $row->user_id, 'center_id' => $row->center_id];
            DB::table($table)->where($where)->update([
                'modules' => json_encode(array_values(array_unique([...$modules, ...$added]))),
            ]);
        });
    }
};
