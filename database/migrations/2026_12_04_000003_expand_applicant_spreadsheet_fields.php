<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('applicants', function (Blueprint $table) {
            $table->unsignedBigInteger('vacancy_id')->nullable()->change();
            $table->string('email')->nullable()->change();
            $table->string('division')->nullable();
            $table->string('account_number', 50)->nullable();
            $table->date('call_date')->nullable();
            $table->string('attendance', 20)->nullable();
            $table->date('follow_up_at')->nullable();
            $table->string('decision', 20)->nullable();
            $table->date('start_date')->nullable();
            $table->string('import_key', 64)->nullable()->unique();
        });
    }

    public function down(): void
    {
        // Existing imported rows may have no email/lowongan; retain that compatibility.
        Schema::table('applicants', function (Blueprint $table) {
            $table->dropUnique(['import_key']);
            $table->dropColumn(['division', 'account_number', 'call_date', 'attendance', 'follow_up_at', 'decision', 'start_date', 'import_key']);
        });
    }
};
