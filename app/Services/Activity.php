<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class Activity
{
    public static function log(string $action, string $subject, int|string|null $id = null): void
    {
        DB::table('audit_logs')->insert(['user_id' => auth()->id(), 'action' => $action, 'subject' => $subject, 'record_id' => $id, 'ip' => request()->ip(), 'created_at' => now(), 'updated_at' => now()]);
    }

    public static function notify(array $roles, string $title, string $url, ?int $employee = null): void
    {
        $users = DB::table('users')->when($employee, fn ($q) => $q->where('employee_id', $employee), fn ($q) => $q->whereIn('role', $roles))->pluck('id');
        foreach ($users as $id) {
            DB::table('notifications')->insert(['user_id' => $id, 'title' => $title, 'url' => $url, 'created_at' => now(), 'updated_at' => now()]);
        }
    }
}
