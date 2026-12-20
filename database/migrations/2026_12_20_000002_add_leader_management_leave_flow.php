<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leave_requests', function (Blueprint $t) {
            $t->string('category')->nullable()->after('type');
            $t->foreignId('management_employee_id')->nullable()->constrained('employees');
            $t->foreignId('management_by')->nullable()->constrained('users');
            $t->timestamp('management_at')->nullable();
            $t->text('management_note')->nullable();
        });
    }

    public function down(): void
    {
        DB::table('leave_requests')->where('status', 'Menunggu persetujuan manajemen')->update(['status' => 'Menunggu verifikasi HRD']);
        Schema::table('leave_requests', function (Blueprint $t) {
            $t->dropConstrainedForeignId('management_employee_id');
            $t->dropConstrainedForeignId('management_by');
            $t->dropColumn(['category', 'management_at', 'management_note']);
        });
    }
};
