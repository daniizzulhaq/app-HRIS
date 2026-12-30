<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function () {
            // Fresh installs contain only the requested testing accounts and their masters.
            // Running db:seed again never clears operational data.
            if (! DB::table('company_settings')->exists()) {
                DB::table('company_settings')->insert([
                    'name' => config('app.company_name'),
                    'address' => '',
                    'email' => '',
                    'phone' => '',
                    'npwp' => null,
                    'director' => 'Suyanto',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            $this->call(AttendanceTestingSeeder::class);
        });
    }
}
