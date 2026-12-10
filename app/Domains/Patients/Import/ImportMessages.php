<?php

namespace App\Domains\Patients\Import;

use Illuminate\Support\Carbon;

/**
 * Import messages are stored as translation keys + params and rendered
 * here, in the reader's language (same rule as database notifications —
 * a manager reviewing an import uploaded by someone else reads it in
 * their own language). Params starting with "_" are resolved at render
 * time:
 * - _sheet: sheet key → its title (param "sheet");
 * - _column: "sheet.field" → the column label (param "column");
 * - _date: Y-m-d → localized date (param "date");
 * - _allowed: value list name → its accepted labels (param "allowed").
 */
final class ImportMessages
{
    /**
     * @param  array{key: string, params?: array<string, mixed>}  $message
     */
    public static function render(array $message): string
    {
        $params = $message['params'] ?? [];

        if (isset($params['_sheet'])) {
            $params['sheet'] = __("imports.sheets.{$params['_sheet']}");
        }

        if (isset($params['_column'])) {
            $params['column'] = __("imports.fields.{$params['_column']}");
        }

        if (isset($params['_date'])) {
            $params['date'] = Carbon::parse((string) $params['_date'])->translatedFormat(__('formats.date'));
        }

        if (isset($params['_allowed'])) {
            $params['allowed'] = ImportSchema::allowedLabels((string) $params['_allowed']);
        }

        $params = array_filter($params, fn ($value, $name) => ! str_starts_with((string) $name, '_'), ARRAY_FILTER_USE_BOTH);

        return __($message['key'], array_map(fn ($value) => (string) $value, $params));
    }

    /**
     * @param  array<int, array{field?: string|null, key: string, params?: array<string, mixed>}>|null  $messages
     * @return array<int, array{field: string|null, message: string}>
     */
    public static function renderAll(?array $messages): array
    {
        return array_map(fn (array $message) => [
            'field' => $message['field'] ?? null,
            'message' => self::render($message),
        ], $messages ?? []);
    }
}
