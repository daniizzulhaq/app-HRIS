<?php

namespace App\Support;

class RecruitmentPlatforms
{
    public const ACCOUNTS = [
        'Webmail' => '001', 'Email' => '002', 'Bogor Career' => '003', 'Glints' => '004',
        'JobStreet' => '005', 'WhatsApp' => '006', 'SatuKerja' => '007', 'Direct' => '008',
        'Karirhub' => '009', 'Pintarnya' => '010', 'Gmail' => '002',
    ];

    public static function options(): array
    {
        $names = [...array_keys(self::ACCOUNTS), 'LinkedIn', 'Indeed', 'Kalibrr', 'Karir.com', 'Referensi karyawan', 'Website perusahaan', 'Lainnya'];
        return array_combine($names, $names);
    }

    public static function normalize(?string $value): ?string
    {
        $value = preg_replace('/\s+/u', ' ', trim($value ?? ''));
        if ($value === '') return null;
        foreach (self::options() as $name) {
            if (mb_strtolower($value) === mb_strtolower($name)) return $name;
        }
        return $value;
    }

    public static function account(?string $platform): ?string
    {
        return self::ACCOUNTS[self::normalize($platform)] ?? null;
    }
}
