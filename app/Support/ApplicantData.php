<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ApplicantData
{
    public static function prepare(array $data): array
    {
        if (array_key_exists('source', $data)) $data['source'] = RecruitmentPlatforms::normalize($data['source']);
        foreach (['name', 'phone', 'division', 'account_number'] as $field) {
            if (array_key_exists($field, $data)) $data[$field] = trim((string)($data[$field] ?? '')) ?: null;
        }
        if (empty($data['account_number']) && !empty($data['source'])) {
            $data['account_number'] = RecruitmentPlatforms::account($data['source']);
        }
        if (empty($data['division']) && !empty($data['vacancy_id'])) {
            $data['division'] = DB::table('vacancies')->where('id', $data['vacancy_id'])->value('title');
        }
        if (!empty($data['decision'])) {
            $data['stage'] = $data['decision'];
        } elseif (in_array($data['stage'] ?? null, ['Diterima', 'Ditolak'], true)) {
            $data['decision'] = $data['stage'];
        }
        return $data;
    }

    public static function fingerprint(array $data): string
    {
        $identity = [];
        foreach (['call_date', 'name', 'division', 'phone', 'source', 'account_number'] as $field) {
            $value = trim((string)($data[$field] ?? ''));
            if ($field === 'phone') $value = preg_replace('/[\s()\-]+/', '', $value);
            $identity[] = mb_strtolower(preg_replace('/\s+/u', ' ', $value));
        }
        return hash('sha256', json_encode($identity, JSON_UNESCAPED_UNICODE));
    }

    public static function query(Request $request)
    {
        $query = DB::table('applicants')->leftJoin('vacancies', 'vacancies.id', '=', 'applicants.vacancy_id')
            ->select('applicants.*', DB::raw("COALESCE(NULLIF(applicants.division, ''), vacancies.title) as division"));
        if ($request->filled('q')) {
            $term = mb_substr($request->string('q')->toString(), 0, 100);
            $query->where(function ($query) use ($term) {
                foreach (config('modules.applicants.fields') as $field => $definition) {
                    if (in_array($definition['type'], ['text', 'email', 'select', 'textarea'])) {
                        $query->orWhere('applicants.'.$field, 'like', '%'.$term.'%');
                    }
                }
            });
        }
        return $query;
    }
}
