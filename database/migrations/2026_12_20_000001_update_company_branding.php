<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('company_settings')
            ->where('name', 'PT Nusa Karya')
            ->update(['name' => 'PT INDONESIA BAHARI LESTARI', 'updated_at' => now()]);

        DB::table('notifications')
            ->where('title', 'Selamat datang di PeopleOS. Profil dan akses Anda sudah siap.')
            ->update(['title' => 'Selamat datang di IBL-HRIS. Profil dan akses Anda sudah siap.']);
    }

    public function down(): void
    {
        DB::table('company_settings')
            ->where('name', 'PT INDONESIA BAHARI LESTARI')
            ->update(['name' => 'PT Nusa Karya', 'updated_at' => now()]);

        DB::table('notifications')
            ->where('title', 'Selamat datang di IBL-HRIS. Profil dan akses Anda sudah siap.')
            ->update(['title' => 'Selamat datang di PeopleOS. Profil dan akses Anda sudah siap.']);
    }
};
