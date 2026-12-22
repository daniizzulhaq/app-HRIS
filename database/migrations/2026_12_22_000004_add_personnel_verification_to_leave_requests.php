<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // HRD Personalia (Staff HRD / Payroll) checks a request before SPV HRD verifies it.
        Schema::table('leave_requests', function (Blueprint $t) {
            $t->foreignId('personnel_by')->nullable()->constrained('users');
            $t->timestamp('personnel_at')->nullable();
            $t->text('personnel_note')->nullable();
        });
    }

    public function down(): void
    {
        DB::table('leave_requests')->where('status', 'Menunggu verifikasi personalia')->update(['status' => 'Menunggu verifikasi HRD']);
        Schema::table('leave_requests', function (Blueprint $t) {
            $t->dropConstrainedForeignId('personnel_by');
            $t->dropColumn(['personnel_at', 'personnel_note']);
        });
    }
};
