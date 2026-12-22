<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Area kantor tempat absensi diterima (titik + radius).
        Schema::create('attendance_locations', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->decimal('latitude', 10, 7);
            $t->decimal('longitude', 10, 7);
            $t->unsignedInteger('radius');
            $t->string('status')->default('Aktif');
            $t->timestamps();
        });

        // Absensi mandiri: foto + lokasi, lalu Leader → HRD Payroll → SPV HRD.
        Schema::table('attendances', function (Blueprint $t) {
            $t->string('verification', 40)->nullable()->index();
            $t->foreignId('approver_employee_id')->nullable()->constrained('employees')->nullOnDelete();
            $t->foreignId('location_id')->nullable()->constrained('attendance_locations')->nullOnDelete();
            foreach (['in', 'out'] as $side) {
                $t->string('photo_'.$side)->nullable();
                $t->decimal('lat_'.$side, 10, 7)->nullable();
                $t->decimal('lng_'.$side, 10, 7)->nullable();
                $t->unsignedInteger('accuracy_'.$side)->nullable();
                $t->unsignedInteger('distance_'.$side)->nullable();
            }
            foreach (['leader', 'payroll', 'spv'] as $step) {
                $t->foreignId($step.'_by')->nullable()->constrained('users')->nullOnDelete();
                $t->timestamp($step.'_at')->nullable();
            }
            $t->text('review_note')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('attendances', function (Blueprint $t) {
            foreach (['approver_employee_id', 'location_id', 'leader_by', 'payroll_by', 'spv_by'] as $column) $t->dropConstrainedForeignId($column);
            $t->dropIndex(['verification']);
            $t->dropColumn(['verification', 'photo_in', 'lat_in', 'lng_in', 'accuracy_in', 'distance_in', 'photo_out', 'lat_out', 'lng_out', 'accuracy_out', 'distance_out', 'leader_at', 'payroll_at', 'spv_at', 'review_note']);
        });
        Schema::dropIfExists('attendance_locations');
    }
};
