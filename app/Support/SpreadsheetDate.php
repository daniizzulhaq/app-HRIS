<?php

namespace App\Support;

use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;

class SpreadsheetDate
{
    public static function parse(mixed $value): ?string
    {
        if ($value === null || trim((string)$value) === '' || trim((string)$value) === '-') return null;
        if (is_numeric($value)) {
            if ((float)$value < 1 || (float)$value > 2958465) throw new \InvalidArgumentException('Tanggal Excel tidak valid.');
            return ExcelDate::excelToDateTimeObject((float)$value)->format('Y-m-d');
        }
        $value = mb_strtolower(trim((string)$value));
        $months = ['januari'=>1,'februari'=>2,'maret'=>3,'april'=>4,'mei'=>5,'juni'=>6,'juli'=>7,'agustus'=>8,'september'=>9,'oktober'=>10,'november'=>11,'desember'=>12];
        if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})$/', $value, $matches)) {
            [$year,$month,$day] = array_map('intval',array_slice($matches,1));
        } elseif (preg_match('/^(\d{1,2})[\/-](\d{1,2})[\/-](\d{4})$/', $value, $matches)) {
            [$day,$month,$year] = array_map('intval',array_slice($matches,1));
        } elseif (preg_match('/^(\d{1,2})\s+([a-z]+)\s+(\d{4})$/', $value, $matches) && isset($months[$matches[2]])) {
            [$day,$month,$year] = [(int)$matches[1],$months[$matches[2]],(int)$matches[3]];
        } else {
            throw new \InvalidArgumentException('Gunakan tanggal Excel, tanggal/bulan/tahun, atau contoh 1 Oktober 2026.');
        }
        if (!checkdate($month,$day,$year)) throw new \InvalidArgumentException('Tanggal tidak valid.');
        return sprintf('%04d-%02d-%02d',$year,$month,$day);
    }
}
