<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One imported "LAPORAN RECRUITMENT" workbook per month (REPORT, KEHADIRAN and PRODUKSI as JSON).
        Schema::create('recruitment_reports', function (Blueprint $table) {
            $table->id();
            $table->date('period')->unique();
            $table->longText('data');
            $table->string('file_name')->nullable();
            $table->foreignId('imported_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('recruitment_reports');
    }
};
