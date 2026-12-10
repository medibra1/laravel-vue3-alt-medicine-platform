<?php

namespace App\Domains\Patients\Import;

use App\Domains\Patients\Models\ImportBatch;
use App\Domains\Patients\Models\ImportRow;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * The uploaded file again, with every problem on its cell: red for an
 * error, orange for a warning, the messages as a cell comment (in the
 * downloader's language). The user fixes this copy and uploads it again.
 */
class ImportAnnotator
{
    private const ERROR_COLOR = 'FFFCA5A5';

    private const WARNING_COLOR = 'FFFDE68A';

    /** Writes the annotated copy to a temporary file and returns its path. */
    public function build(ImportBatch $batch): ?string
    {
        $source = $batch->getFirstMedia('source');

        if ($source === null) {
            return null;
        }

        $spreadsheet = IOFactory::load($source->getPath());
        $sheets = $batch->layout['sheets'] ?? [];

        $batch->rows()->orderBy('id')->get()
            ->filter(fn (ImportRow $row) => ($row->errors ?? []) !== [] || ($row->warnings ?? []) !== [])
            ->each(function (ImportRow $row) use ($spreadsheet, $sheets) {
                $layout = $sheets[$row->sheet] ?? null;
                $worksheet = $layout ? $spreadsheet->getSheetByName($layout['title']) : null;

                if ($worksheet === null) {
                    return;
                }

                $byCell = [];
                foreach (['error' => $row->errors ?? [], 'warning' => $row->warnings ?? []] as $level => $messages) {
                    foreach ($messages as $message) {
                        $letter = $layout['columns'][$message['field'] ?? ''] ?? 'A';
                        $byCell[$letter.$row->row_number][$level][] = ImportMessages::render($message);
                    }
                }

                foreach ($byCell as $coordinate => $levels) {
                    $color = isset($levels['error']) ? self::ERROR_COLOR : self::WARNING_COLOR;
                    $worksheet->getStyle($coordinate)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB($color);

                    $comment = $worksheet->getComment($coordinate);
                    $comment->setWidth('320pt')->setHeight('120pt');
                    $comment->getText()->createText(implode("\n", [...($levels['error'] ?? []), ...($levels['warning'] ?? [])]));
                }
            });

        $path = tempnam(sys_get_temp_dir(), 'import-annotated-').'.xlsx';
        (new Xlsx($spreadsheet))->save($path);

        return $path;
    }

    public function fileName(ImportBatch $batch): string
    {
        return pathinfo($batch->original_name, PATHINFO_FILENAME).'-'.__('imports.annotated_suffix').'.xlsx';
    }
}
