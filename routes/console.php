<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

Artisan::command('hris:remind', function () {
    $count = 0;
    $send = function (array $roles, string $title, string $url) use (&$count) {
        foreach (DB::table('users')->whereIn('role', $roles)->pluck('id') as $user) {
            if (DB::table('notifications')->where('user_id', $user)->where('title', $title)->whereDate('created_at', today())->exists()) {
                continue;
            }
            DB::table('notifications')->insert(['user_id' => $user, 'title' => $title, 'url' => $url, 'created_at' => now(), 'updated_at' => now()]);
            $count++;
        }
    };
    foreach (DB::table('contracts')->where('status', 'Aktif')->whereNotNull('end_date')->where('end_date', '<=', today()->addDays(30)->toDateString())->get() as $c) {
        $send(['hrd_payroll'], 'Kontrak '.$c->number.' berakhir '.$c->end_date, '/data/contracts/'.$c->id);
    }
    foreach (DB::table('compliance_reports')->where('status', '!=', 'Dilaporkan')->where('deadline', '<=', today()->addDays(14)->toDateString())->get() as $r) {
        $send(['hrd_legal'], 'Tenggat '.$r->type.' ('.$r->period.'): '.$r->deadline, '/data/compliance/'.$r->id);
    }
    foreach (DB::table('documents')->whereNotNull('expires_at')->where('expires_at', '<=', today()->addDays(30)->toDateString())->get() as $d) {
        $send(['hrd_payroll'], 'Dokumen '.$d->title.' berakhir '.$d->expires_at, '/data/documents/'.$d->id);
    }
    foreach (DB::table('legal_reports')->where('status', '!=', 'Selesai')->where('deadline', '<=', today()->addDays(14)->toDateString())->get() as $l) {
        $send(['hrd_legal'], 'Tindak lanjut legalitas '.$l->title.': '.$l->deadline, '/data/legal/'.$l->id);
    }
    foreach (DB::table('legal_reports')->whereNotNull('expires_at')->where('expires_at', '<=', today()->addDays(30)->toDateString())->get() as $l) {
        $send(['hrd_legal'], 'Masa berlaku legalitas '.$l->title.': '.$l->expires_at, '/data/legal/'.$l->id);
    }
    $this->info($count.' pengingat baru tersimpan.');
})->purpose('Pengingat internal kontrak, dokumen dan tenggat administrasi pemerintah.');
Schedule::command('hris:remind')->dailyAt('08:00')->withoutOverlapping();
