<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('disciplinary_letters')->where('type', 'Surat teguran')->update(['type' => 'Surat teguran 1']);
    }

    public function down(): void
    {
        DB::table('disciplinary_letters')->whereIn('type', ['Surat teguran 1', 'Surat teguran 2', 'Surat teguran 3'])->update(['type' => 'Surat teguran']);
    }
};
