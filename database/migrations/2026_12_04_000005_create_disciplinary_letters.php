<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('disciplinary_letters', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->string('number')->unique();
            $table->string('type');
            $table->date('date');
            $table->string('subject');
            $table->text('body');
            $table->string('signer');
            $table->string('status')->default('Draft');
            $table->decimal('deduction_amount', 14, 2)->default(0);
            $table->string('payroll_month', 7)->nullable();
            $table->foreignId('payroll_adjustment_id')->nullable()->unique()->constrained('payroll_adjustments')->restrictOnDelete();
            $table->string('file_path')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('disciplinary_letters');
    }
};
