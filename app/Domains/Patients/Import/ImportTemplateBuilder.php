<?php

namespace App\Domains\Patients\Import;

use App\Domains\Core\Models\Center;
use App\Domains\Patients\Models\CareItem;
use App\Domains\Patients\Models\Disease;
use App\Domains\Practitioners\Models\Practitioner;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DataValidation;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * The workbook a center fills offline: one sheet per kind of record,
 * headers in the downloader's language, drop-down lists on the closed
 * values, a Lists sheet with every code of the center, a Help sheet, and
 * a hidden sheet naming the center (a file sent to the wrong center is
 * refused at upload).
 */
class ImportTemplateBuilder
{
    public const META_SHEET = '_meta';

    /** Data rows prepared with formats and drop-downs. */
    private const PREPARED_ROWS = ImportSchema::MAX_ROWS + 1;

    private const DATE_FIELDS = ['birth_date', 'started_at', 'ended_at', 'session_date'];

    private const TEXT_FIELDS = ['phone', 'emergency_contact_phone', 'patient', 'practitioner', 'diseases', 'secondary_diseases', 'care_items', 'reference', 'treatment'];

    /** Field => value list, for the drop-downs. */
    private const CHOICE_FIELDS = ['gender' => 'gender', 'status' => 'status', 'closure_reason' => 'closure_reason', 'modality' => 'modality'];

    /** Writes the workbook to a temporary file and returns its path. */
    public function build(Center $center): string
    {
        $center->loadMissing('country');
        $spreadsheet = new Spreadsheet;
        $spreadsheet->removeSheetByIndex(0);

        $lists = $this->buildLists($spreadsheet, $center);

        foreach (ImportSchema::SHEETS as $index => $sheet) {
            $this->buildDataSheet($spreadsheet, $sheet, $index, $lists);
        }

        $this->buildHelp($spreadsheet, $center);
        $this->buildMeta($spreadsheet, $center);
        $spreadsheet->setActiveSheetIndex(0);

        $path = tempnam(sys_get_temp_dir(), 'import-template-').'.xlsx';
        (new Xlsx($spreadsheet))->save($path);

        return $path;
    }

    public function fileName(Center $center): string
    {
        return 'import-'.str($center->name)->slug().'-'.now()->format('Y-m-d').'.xlsx';
    }

    /**
     * @param  array{sheet: Worksheet, ranges: array<string, string>}  $lists
     */
    private function buildDataSheet(Spreadsheet $spreadsheet, string $sheet, int $index, array $lists): void
    {
        $worksheet = new Worksheet($spreadsheet, __("imports.sheets.{$sheet}"));
        $spreadsheet->addSheet($worksheet, $index);

        $column = 1;
        foreach (ImportSchema::FIELDS[$sheet] as $field => $required) {
            $letter = Coordinate::stringFromColumnIndex($column++);
            $worksheet->setCellValue($letter.'1', __("imports.fields.{$sheet}.{$field}").($required ? ' *' : ''));
            $worksheet->getColumnDimension($letter)->setWidth(in_array($field, ['notes', 'progress', 'diseases', 'care_items'], true) ? 32 : 20);
            $range = "{$letter}2:{$letter}".self::PREPARED_ROWS;

            if (in_array($field, self::DATE_FIELDS, true)) {
                $worksheet->getStyle($range)->getNumberFormat()->setFormatCode('dd/mm/yyyy');
            } elseif (in_array($field, self::TEXT_FIELDS, true)) {
                // Text, so Excel keeps the leading zero of phones and codes.
                $worksheet->getStyle($range)->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_TEXT);
            }

            $listRange = match (true) {
                isset(self::CHOICE_FIELDS[$field]) => $lists['ranges'][self::CHOICE_FIELDS[$field]] ?? null,
                $field === 'practitioner' => $lists['ranges']['practitioners'] ?? null,
                default => null,
            };

            if ($listRange !== null) {
                $validation = $worksheet->getCell($letter.'2')->getDataValidation();
                $validation->setType(DataValidation::TYPE_LIST)
                    ->setErrorStyle(DataValidation::STYLE_WARNING)
                    ->setAllowBlank(true)
                    ->setShowDropDown(true)
                    ->setShowErrorMessage(true)
                    ->setFormula1($listRange);
                $worksheet->setDataValidation($range, $validation);
            }
        }

        $last = Coordinate::stringFromColumnIndex($column - 1);
        $header = $worksheet->getStyle("A1:{$last}1");
        $header->getFont()->setBold(true)->getColor()->setARGB('FFFFFFFF');
        $header->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FF0F766E');
        $worksheet->freezePane('A2');
        $worksheet->setRightToLeft(app()->getLocale() === 'ar');
    }

    /**
     * Codes of the center and accepted values. Returns the sheet and the
     * ranges the drop-downs point to.
     *
     * @return array{sheet: Worksheet, ranges: array<string, string>}
     */
    private function buildLists(Spreadsheet $spreadsheet, Center $center): array
    {
        // Attached right away: styling a sheet needs it to belong to the
        // workbook. The data sheets are inserted before it afterwards.
        $worksheet = new Worksheet($spreadsheet, __('imports.sheets.lists'));
        $spreadsheet->addSheet($worksheet);
        $title = "'".str_replace("'", "''", $worksheet->getTitle())."'";
        $ranges = [];
        $column = 1;

        $writeBlock = function (string $heading, array $headers, array $rows, ?string $rangeKey = null) use ($worksheet, $title, &$ranges, &$column) {
            $first = Coordinate::stringFromColumnIndex($column);
            $worksheet->setCellValue($first.'1', $heading);
            $worksheet->getStyle($first.'1')->getFont()->setBold(true)->setSize(12);

            foreach ($headers as $offset => $header) {
                $letter = Coordinate::stringFromColumnIndex($column + $offset);
                $worksheet->setCellValue($letter.'2', $header);
                $worksheet->getStyle($letter.'2')->getFont()->setBold(true);
                $worksheet->getColumnDimension($letter)->setWidth($offset === 0 ? 18 : 34);
            }

            foreach (array_values($rows) as $line => $values) {
                foreach (array_values($values) as $offset => $value) {
                    $letter = Coordinate::stringFromColumnIndex($column + $offset);
                    $worksheet->setCellValueExplicit($letter.($line + 3), (string) $value, DataType::TYPE_STRING);
                }
            }

            if ($rangeKey !== null && $rows !== []) {
                $ranges[$rangeKey] = "{$title}!\${$first}\$3:\${$first}\$".(count($rows) + 2);
            }

            $column += count($headers) + 1;
        };

        $practitioners = Practitioner::query()->visibleOnCenter($center->id)->orderBy('last_name')->get()
            ->map(fn (Practitioner $practitioner) => [$practitioner->full_code, trim("{$practitioner->first_name} {$practitioner->last_name}")])
            ->all();
        $writeBlock(__('imports.lists.practitioners'), [__('imports.lists.code'), __('imports.lists.name')], $practitioners, 'practitioners');

        $diseases = Disease::query()->where('active', true)->with('category')->orderBy('code')->get()
            ->map(fn (Disease $disease) => [$disease->code, $disease->label, $disease->category->label ?? ''])
            ->all();
        $writeBlock(__('imports.lists.diseases'), [__('imports.lists.code'), __('imports.lists.label'), __('imports.lists.category')], $diseases);

        $careItems = CareItem::query()->where('active', true)->with('category')->get()
            ->sortBy(fn (CareItem $item) => ImportReferenceData::careItemCode($item))
            ->map(fn (CareItem $item) => [ImportReferenceData::careItemCode($item), $item->label, $item->category->label ?? ''])
            ->all();
        $writeBlock(__('imports.lists.care_items'), [__('imports.lists.code'), __('imports.lists.label'), __('imports.lists.category')], $careItems);

        foreach (ImportSchema::VALUES as $list => $values) {
            $rows = array_map(fn (string $value) => [__("imports.values.{$list}.{$value}")], array_keys($values));
            if ($list === 'outcome') {
                $rows[] = [__('imports.lists.percentage')];
            }
            $writeBlock(__('imports.fields.'.match ($list) {
                'gender' => 'patients.gender',
                'modality' => 'sessions.modality',
                'status' => 'treatments.status',
                'closure_reason' => 'treatments.closure_reason',
                default => 'sessions.progress',
            }), [__('imports.lists.values')], $rows, $list === 'outcome' ? null : $list);
        }

        $worksheet->setRightToLeft(app()->getLocale() === 'ar');

        return ['sheet' => $worksheet, 'ranges' => $ranges];
    }

    private function buildHelp(Spreadsheet $spreadsheet, Center $center): void
    {
        $worksheet = new Worksheet($spreadsheet, __('imports.sheets.help'));
        $spreadsheet->addSheet($worksheet);

        $worksheet->setCellValue('A1', __('imports.help.title'));
        $worksheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        $worksheet->setCellValue('A2', __('imports.help.center', [
            'center' => $center->name,
            'date' => now()->translatedFormat(__('formats.date')),
        ]));

        /** @var array<int, string> $lines */
        $lines = __('imports.help.lines', ['max' => ImportSchema::MAX_ROWS]);
        foreach ($lines as $index => $line) {
            $worksheet->setCellValue('A'.($index + 4), ($index + 1).'. '.$line);
        }

        $worksheet->getColumnDimension('A')->setWidth(140);
        $worksheet->setRightToLeft(app()->getLocale() === 'ar');
    }

    private function buildMeta(Spreadsheet $spreadsheet, Center $center): void
    {
        $worksheet = new Worksheet($spreadsheet, self::META_SHEET);
        $spreadsheet->addSheet($worksheet);

        $worksheet->fromArray([
            ['center_id', $center->id],
            ['template_version', ImportSchema::TEMPLATE_VERSION],
            ['generated_at', now()->toIso8601String()],
        ]);
        $worksheet->setSheetState(Worksheet::SHEETSTATE_VERYHIDDEN);
    }
}
