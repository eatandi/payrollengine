<?php

namespace App\Payroll;

use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;
use PhpOffice\PhpSpreadsheet\Spreadsheet;

final class AgencyTemplate
{
    public function fill(Spreadsheet $source, string $template, array $map): Spreadsheet
    {
        PayInput::check(strtolower(pathinfo($template, PATHINFO_EXTENSION)) === 'xlsx' && isset($map['sha256']) && hash_equals(hash_file('sha256', $template), $map['sha256']), 'Check the reviewed template SHA-256 and file type.');
        $target = (new Xlsx)->load($template);
        PayInput::check(! $target->hasMacros() && ! empty($map['blocks']) && is_array($map['blocks']), 'Expected a macro-free workbook and mapping blocks.');
        foreach ($map['blocks'] as $block) {
            $src = $source->getSheetByName($block['from'] ?? '');
            $dest = $target->getSheetByName($block['to'] ?? '');
            PayInput::check($src && $dest && ! empty($block['columns']) && is_array($block['columns']), 'Check mapped sheets and columns.');
            $first = PayInput::amount($block, 'first', 1048576);
            $start = PayInput::amount($block, 'start', 1048576);
            $limit = PayInput::amount($block, 'last_target', 1048576);
            $end = $block['last_source'] ?? $src->getHighestDataRow();
            PayInput::check($first > 0 && $start > 0 && is_int($end) && $end >= $first && $end <= $src->getHighestDataRow() && $start + $end - $first <= $limit, 'Review template row capacity.');
            foreach ($block['columns'] as $from => $to) {
                PayInput::check(preg_match('/^[A-Z]{1,3}$/D', $from) && preg_match('/^[A-Z]{1,3}$/D', $to), 'Use Excel column letters.');
                for ($i = $first; $i <= $end; $i++) {
                    $value = $src->getCell($from.$i);
                    $cell = $dest->getCell($to.($start + $i - $first));
                    PayInput::check($cell->getValue() === null && ! $cell->isFormula(), 'Destination must be empty. Check the mapping.');
                    if ($value->getValue() === null || $value->getValue() === '') {
                        PayInput::check(in_array($from, $block['optional'] ?? [], true), "Missing required $from$i on ".$src->getTitle());

                        continue;
                    }
                    PayInput::check(in_array($value->getDataType(), [DataType::TYPE_STRING, DataType::TYPE_NUMERIC], true), 'Unexpected cell type.');
                    $cell->setValueExplicit($value->getValue(), $value->getDataType());
                }
            }
        }

        return $target;
    }
}
