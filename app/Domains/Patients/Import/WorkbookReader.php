<?php

namespace App\Domains\Patients\Import;

use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Throwable;

/**
 * Reads an uploaded workbook into plain rows keyed by field. Sheets are
 * found by name and columns by header, both tolerantly (see
 * ImportSchema::normalize()): column order is free, unknown columns are
 * ignored with a warning. Only file-level problems are reported here —
 * row values are checked by ImportAnalyzer.
 *
 * Messages are stored as translation keys + params (see ImportMessages),
 * never as text, so they show in the reader's language.
 */
class WorkbookReader
{
    /**
     * @return array{
     *     layout: array<string, array{title: string, columns: array<string, string>}>,
     *     rows: array<string, array<int, array{row: int, values: array<string, string|null>}>>,
     *     file_errors: array<int, array{key: string, params: array<string, mixed>}>,
     *     file_warnings: array<int, array{key: string, params: array<string, mixed>}>,
     * }
     */
    public function read(string $path, int $centerId): array
    {
        $result = ['layout' => [], 'rows' => [], 'file_errors' => [], 'file_warnings' => []];

        try {
            $spreadsheet = IOFactory::createReaderForFile($path)->load($path);
        } catch (Throwable) {
            $result['file_errors'][] = ['key' => 'imports.file.unreadable', 'params' => []];

            return $result;
        }

        $meta = $spreadsheet->getSheetByName(ImportTemplateBuilder::META_SHEET);
        if ($meta !== null) {
            $metaCenter = $meta->getCell('B1')->getValue();
            if (is_numeric($metaCenter) && (int) $metaCenter !== $centerId) {
                $result['file_errors'][] = ['key' => 'imports.file.other_center', 'params' => []];

                return $result;
            }
        }

        foreach ($spreadsheet->getWorksheetIterator() as $worksheet) {
            $sheet = $this->identifySheet($worksheet->getTitle());

            if ($sheet === null || isset($result['layout'][$sheet])) {
                continue;
            }

            $this->readSheet($worksheet, $sheet, $result);
        }

        if ($result['layout'] === []) {
            $result['file_errors'][] = ['key' => 'imports.file.no_sheet', 'params' => []];

            return $result;
        }

        $count = array_sum(array_map('count', $result['rows']));

        if ($count === 0 && $result['file_errors'] === []) {
            $result['file_errors'][] = ['key' => 'imports.file.empty', 'params' => []];
        }

        if ($count > ImportSchema::MAX_ROWS) {
            $result['file_errors'][] = [
                'key' => 'imports.file.too_many_rows',
                'params' => ['count' => $count, 'max' => ImportSchema::MAX_ROWS],
            ];
        }

        return $result;
    }

    private function identifySheet(string $title): ?string
    {
        $normalized = ImportSchema::normalize($title);

        foreach (ImportSchema::SHEETS as $sheet) {
            if (in_array($normalized, ImportSchema::sheetKeys($sheet), true)) {
                return $sheet;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function readSheet(Worksheet $worksheet, string $sheet, array &$result): void
    {
        $highestColumn = Coordinate::columnIndexFromString($worksheet->getHighestDataColumn());
        $highestRow = $worksheet->getHighestDataRow();

        // Header row: field => column letter.
        $columns = [];
        for ($index = 1; $index <= $highestColumn; $index++) {
            $letter = Coordinate::stringFromColumnIndex($index);
            $header = trim((string) $worksheet->getCell($letter.'1')->getValue());

            if ($header === '') {
                continue;
            }

            $field = $this->identifyField($sheet, $header);

            if ($field === null || isset($columns[$field])) {
                $result['file_warnings'][] = [
                    'key' => 'imports.file.unknown_column',
                    'params' => ['_sheet' => $sheet, 'column' => $header],
                ];

                continue;
            }

            $columns[$field] = $letter;
        }

        $result['layout'][$sheet] = ['title' => $worksheet->getTitle(), 'columns' => $columns];
        $result['rows'][$sheet] = [];

        for ($row = 2; $row <= $highestRow; $row++) {
            $values = [];
            foreach ($columns as $field => $letter) {
                $values[$field] = $this->cellValue($worksheet->getCell($letter.$row));
            }

            if (array_filter($values, fn (?string $value) => $value !== null && $value !== '') === []) {
                continue;
            }

            $result['rows'][$sheet][] = ['row' => $row, 'values' => $values];
        }

        // A missing required column only matters if the sheet has rows.
        if ($result['rows'][$sheet] === []) {
            return;
        }

        foreach (ImportSchema::FIELDS[$sheet] as $field => $required) {
            if ($required && ! isset($columns[$field])) {
                $result['file_errors'][] = [
                    'key' => 'imports.file.missing_column',
                    'params' => ['_sheet' => $sheet, '_column' => "{$sheet}.{$field}"],
                ];
            }
        }
    }

    private function identifyField(string $sheet, string $header): ?string
    {
        $normalized = ImportSchema::normalize($header);

        foreach (array_keys(ImportSchema::FIELDS[$sheet]) as $field) {
            if (in_array($normalized, ImportSchema::headerKeys($sheet, $field), true)) {
                return $field;
            }
        }

        return null;
    }

    /**
     * Dates come back as Y-m-d, whole numbers without decimals, the rest
     * as trimmed text.
     */
    private function cellValue(Cell $cell): ?string
    {
        $value = $cell->getValue();

        if ($value === null) {
            return null;
        }

        if (is_string($value) && str_starts_with($value, '=')) {
            $value = $cell->getCalculatedValue();
        }

        if ((is_int($value) || is_float($value)) && ExcelDate::isDateTime($cell)) {
            try {
                return ExcelDate::excelToDateTimeObject((float) $value)->format('Y-m-d');
            } catch (Throwable) {
                return (string) $value;
            }
        }

        if (is_float($value) && floor($value) === $value && abs($value) < PHP_INT_MAX) {
            return (string) (int) $value;
        }

        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        $text = trim(is_scalar($value) ? (string) $value : (string) $cell->getFormattedValue());

        return $text === '' ? null : $text;
    }
}
