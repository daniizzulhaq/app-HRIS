<?php

namespace App\Support;

class VacancyData
{
    public static function text(?string $value): string
    {
        return mb_strtolower(preg_replace('/\s+/u',' ',trim($value ?? '')));
    }

    public static function fingerprint(array $data): string
    {
        return hash('sha256',json_encode([
            self::text($data['title'] ?? ''), (int)($data['department_id'] ?? 0),
            (int)($data['position_id'] ?? 0), $data['deadline'] ?? '',
        ],JSON_UNESCAPED_UNICODE));
    }
}
