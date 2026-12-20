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
            $t->foreignId('approver_employee_id')->nullable()->constrained('employees');
            $t->foreignId('leader_by')->nullable()->constrained('users');
            $t->timestamp('leader_at')->nullable();
            $t->text('leader_note')->nullable();
            $t->boolean('legacy_approval')->default(false);
        });
        DB::table('leave_requests')->where('status', 'Disetujui')->update(['legacy_approval' => true]);
        DB::table('leave_requests')->where('status', 'Menunggu')->orderBy('id')->each(function ($row) {
            DB::table('leave_requests')->where('id', $row->id)->update([
                'status' => 'Menunggu atasan',
                'approver_employee_id' => DB::table('employees')->where('id', $row->employee_id)->value('manager_id'),
            ]);
        });
        Schema::create('legal_reports', function (Blueprint $t) {
            $t->id();
            $t->string('title');
            $t->string('type');
            $t->string('number')->nullable();
            $t->string('issuer');
            $t->date('issued_at')->nullable();
            $t->date('expires_at')->nullable();
            $t->date('deadline');
            $t->string('responsible');
            $t->string('status')->default('Draft');
            $t->text('activity');
            $t->text('obstacles')->nullable();
            $t->text('follow_up')->nullable();
            $t->string('file_path')->nullable();
            $t->timestamps();
        });
        Schema::create('kpi_indicators', function (Blueprint $t) {
            $t->id();
            $t->foreignId('position_id')->constrained()->restrictOnDelete();
            $t->string('name');
            $t->string('unit');
            $t->string('direction');
            $t->decimal('target', 12, 2);
            $t->decimal('weight', 5, 2);
            $t->text('evidence_rule');
            $t->string('status')->default('Aktif');
            $t->timestamps();
        });
        Schema::table('performance_reviews', function (Blueprint $t) {
            $t->foreignId('indicator_id')->nullable()->constrained('kpi_indicators')->restrictOnDelete();
            $t->string('unit')->nullable();
            $t->string('direction')->default('higher');
            $t->decimal('weight', 5, 2)->default(0);
            $t->text('evidence_rule')->nullable();
            $t->text('evidence')->nullable();
            $t->string('file_path')->nullable();
            $t->string('status')->default('Draft');
            $t->timestamp('submitted_at')->nullable();
            $t->foreignId('verified_by')->nullable()->constrained('users');
            $t->timestamp('verified_at')->nullable();
            $t->text('verification_note')->nullable();
        });
        // Existing scores remain explicitly historical; they are not presented as verified KPI.
        DB::table('performance_reviews')->update(['status' => 'Historis']);
    }

    public function down(): void
    {
        Schema::table('performance_reviews', function (Blueprint $t) {
            $t->dropConstrainedForeignId('indicator_id');
            $t->dropConstrainedForeignId('verified_by');
            $t->dropColumn(['unit', 'direction', 'weight', 'evidence_rule', 'evidence', 'file_path', 'status', 'submitted_at', 'verified_at', 'verification_note']);
        });
        Schema::dropIfExists('kpi_indicators');
        Schema::dropIfExists('legal_reports');
        DB::table('leave_requests')->whereIn('status', ['Menunggu atasan', 'Menunggu verifikasi HRD'])->update(['status' => 'Menunggu']);
        Schema::table('leave_requests', function (Blueprint $t) {
            $t->dropConstrainedForeignId('approver_employee_id');
            $t->dropConstrainedForeignId('leader_by');
            $t->dropColumn(['leader_at', 'leader_note', 'legacy_approval']);
        });
    }
};
