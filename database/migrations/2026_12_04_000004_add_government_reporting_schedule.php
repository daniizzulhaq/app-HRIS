<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('compliance_reports', function (Blueprint $table) {
            $table->date('opens_at')->nullable();
            $table->unsignedSmallInteger('reporting_year')->nullable();
            $table->string('reporting_slot', 10)->nullable();
            $table->string('schedule_key', 64)->nullable()->unique();
        });
    }

    public function down(): void
    {
        Schema::table('compliance_reports', function (Blueprint $table) {
            $table->dropUnique(['schedule_key']);
            $table->dropColumn(['opens_at', 'reporting_year', 'reporting_slot', 'schedule_key']);
        });
    }
};
