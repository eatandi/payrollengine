<?php

namespace App\Payroll;

use Illuminate\Http\Request;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx as Reader;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use ZipArchive;

final class LandBank
{
    public function template(Request $request): array
    {
        $data = $request->validate(['file' => 'required|string|max:1400000', 'sheet' => 'required|string|max:31', 'start' => 'required|integer|between:1,100000', 'last' => 'required|integer|gte:start|max:100000', 'account' => 'required|string|regex:/^[A-Z]{1,2}$/D', 'holder' => 'required|string|regex:/^[A-Z]{1,2}$/D', 'amount' => 'required|string|regex:/^[A-Z]{1,2}$/D', 'code' => 'nullable|string|regex:/^[A-Z]{1,2}$/D']);
        $columns = array_filter(array_intersect_key($data, array_flip(['account', 'holder', 'amount', 'code'])));
        PayInput::check(count(array_unique($columns)) === count($columns) && $data['last'] - $data['start'] < 10000, 'Use distinct columns and at most 10,000 rows.');
        $book = $this->open($data);
        $sheet = $book->getSheetByName($data['sheet']);
        PayInput::check($sheet !== null, 'Check the worksheet name.');
        foreach ($columns as $column) {
            for ($n = $data['start']; $n <= $data['last']; $n++) {
                if ($sheet->cellExists($column.$n)) {
                    PayInput::check($sheet->getCell($column.$n)->getValue() === null, "Use a blank template. Check $column$n.");
                }
            }
        }
        $book->disconnectWorksheets();

        return $data + ['hash' => hash('sha256', base64_decode($data['file'], true))];
    }

    private function open(array $data): Spreadsheet
    {
        $path = tempnam(sys_get_temp_dir(), 'lbp');
        try {
            $bytes = base64_decode($data['file'], true);
            PayInput::check($bytes !== false && file_put_contents($path, $bytes) === strlen($bytes), 'Invalid workbook.');
            $zip = new ZipArchive;
            PayInput::check($zip->open($path) === true, 'Select a blank XLSX workbook.');
            $size = 0;
            try {
                for ($i = 0; $i < $zip->numFiles; $i++) {
                    $entry = $zip->statIndex($i);
                    $size += $entry['size'];
                    PayInput::check($size < 12000000 && ! preg_match('/vbaProject|externalLinks|embeddings|activeX/i', $entry['name']), 'Use a small, standalone macro-free workbook.');
                    if (str_ends_with($entry['name'], '.rels')) {
                        PayInput::check(! preg_match('/TargetMode\s*=\s*["\x27]External/i', $zip->getFromIndex($i)), 'Remove external links first.');
                    }
                }
            } finally {
                $zip->close();
            }
            $reader = new Reader;
            PayInput::check($reader->canRead($path), 'Expected an XLSX template.');
            $book = $reader->load($path);
            PayInput::check(! $book->hasMacros(), 'Use a macro-free workbook.');

            return $book;
        } finally {
            unlink($path);
        }
    }

    public function export(array $template, array $payments, int $total): array
    {
        PayInput::check(count($payments) > 0 && array_sum(array_column($payments, 'amount')) === $total && $template['last'] >= $template['start'] + count($payments) - 1, 'Check the payment total and template capacity.');
        $book = $this->open($template);
        $sheet = $book->getSheetByName($template['sheet']);
        foreach ($payments as $index => $payment) {
            foreach (['account', 'holder', 'amount', 'code'] as $key) {
                if (! empty($template[$key])) {
                    $cell = $sheet->getCell($template[$key].($template['start'] + $index));
                    PayInput::check($cell->getValue() === null, 'Payment destination must be blank.');
                    if ($key === 'amount') {
                        $cell->setValueExplicit(bcdiv((string) $payment[$key], '100', 2), DataType::TYPE_NUMERIC);
                    } else {
                        $cell->setValueExplicit((string) $payment[$key], DataType::TYPE_STRING);
                    }
                }
            }
        }
        ob_start();
        try {
            (new Xlsx($book))->setPreCalculateFormulas(false)->save('php://output');

            return ['binary' => ob_get_contents(), 'mime' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'];
        } finally {
            ob_end_clean();
            $book->disconnectWorksheets();
        }
    }
}
