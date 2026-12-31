<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attendances', function (Blueprint $table) {
            $table->foreignId('director_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('director_at')->nullable();
        });

        // Alihkan hanya absensi yang belum final; riwayat keputusan tetap disimpan.
        $pending = ['Menunggu leader', 'Menunggu verifikasi payroll', 'Menunggu verifikasi SPV'];
        DB::table('attendances')->whereIn('verification', $pending)
            ->whereIn('employee_id', DB::table('users')->select('employee_id')->whereIn('role', ['leader', 'hrd_legal', 'hrd_payroll', 'manager', 'owner']))
            ->update(['verification' => 'Menunggu verifikasi SPV', 'approver_employee_id' => null, 'updated_at' => now()]);

        $director = DB::table('users')->join('employees', 'employees.id', '=', 'users.employee_id')
            ->where('users.role', 'owner')->where('employees.status', 'Aktif')->orderBy('users.id')->value('employees.id');
        DB::table('attendances')->whereIn('verification', $pending)
            ->whereIn('employee_id', DB::table('users')->select('employee_id')->where('role', 'spv_hrd'))
            ->update(['verification' => 'Menunggu persetujuan direktur', 'approver_employee_id' => $director, 'updated_at' => now()]);
    }

    public function down(): void
    {
        DB::table('attendances')->where('verification', 'Menunggu persetujuan direktur')
            ->update(['verification' => 'Menunggu leader']);
        Schema::table('attendances', function (Blueprint $table) {
            $table->dropConstrainedForeignId('director_by');
            $table->dropColumn('director_at');
        });
    }
};
