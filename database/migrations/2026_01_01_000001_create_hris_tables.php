<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('departments', function (Blueprint $t) {
            $t->id();
            $t->string('name')->unique();
            $t->string('code')->unique();
            $t->text('description')->nullable();
            $t->timestamps();
        });
        Schema::create('positions', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->foreignId('department_id')->constrained()->restrictOnDelete();
            $t->unsignedSmallInteger('level')->default(1);
            $t->timestamps();
        });
        Schema::create('shifts', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->time('start_time');
            $t->time('end_time');
            $t->unsignedSmallInteger('grace_minutes')->default(0);
            $t->timestamps();
        });
        Schema::create('employees', function (Blueprint $t) {
            $t->id();
            $t->string('employee_number')->unique();
            $t->string('name');
            $t->string('email')->unique();
            $t->string('phone')->nullable();
            $t->string('nik', 16)->nullable()->unique();
            $t->string('npwp')->nullable();
            $t->string('birth_place')->nullable();
            $t->date('birth_date')->nullable();
            $t->string('gender')->default('Laki-laki');
            $t->string('marital_status')->default('Belum menikah');
            $t->text('address')->nullable();
            foreach (['bank_name', 'bank_account', 'bank_holder', 'bpjs_health', 'bpjs_labor'] as $c) {
                $t->string($c)->nullable();
            }$t->string('tax_status')->default('TK/0');
            $t->foreignId('department_id')->constrained()->restrictOnDelete();
            $t->foreignId('position_id')->constrained()->restrictOnDelete();
            $t->foreignId('shift_id')->constrained()->restrictOnDelete();
            $t->foreignId('manager_id')->nullable()->constrained('employees')->restrictOnDelete();
            $t->date('joined_at');
            $t->date('ended_at')->nullable();
            $t->string('employment_type')->default('PKWTT');
            $t->string('status')->default('Aktif');
            $t->unsignedSmallInteger('leave_quota')->default(12);
            $t->timestamps();
        });
        Schema::table('users', function (Blueprint $t) {
            $t->string('role')->default('employee');
            $t->foreignId('employee_id')->nullable()->unique()->constrained()->restrictOnDelete();
        });
        Schema::create('family_members', function (Blueprint $t) {
            $t->id();
            $t->foreignId('employee_id')->constrained()->restrictOnDelete();
            $t->string('name');
            $t->string('relationship');
            $t->date('birth_date')->nullable();
            $t->string('phone')->nullable();
            $t->timestamps();
        });
        Schema::create('career_histories', function (Blueprint $t) {
            $t->id();
            $t->foreignId('employee_id')->constrained()->restrictOnDelete();
            $t->string('type');
            $t->string('previous_position')->nullable();
            $t->string('new_position');
            $t->date('effective_date');
            $t->text('notes')->nullable();
            $t->timestamps();
        });
        Schema::create('compensations', function (Blueprint $t) {
            $t->id();
            $t->foreignId('employee_id')->unique()->constrained()->restrictOnDelete();
            foreach (['basic_salary', 'fixed_allowance', 'meal_allowance', 'transport_allowance'] as $c) {
                $t->decimal($c, 16, 2)->default(0);
            }$t->timestamps();
        });
        Schema::create('attendances', function (Blueprint $t) {
            $t->id();
            $t->foreignId('employee_id')->constrained()->restrictOnDelete();
            $t->date('date');
            $t->dateTime('clock_in')->nullable();
            $t->dateTime('clock_out')->nullable();
            $t->unsignedInteger('late_minutes')->default(0);
            $t->string('status')->default('Hadir');
            $t->text('notes')->nullable();
            $t->unique(['employee_id', 'date']);
            $t->timestamps();
        });
        Schema::create('leave_requests', function (Blueprint $t) {
            $t->id();
            $t->foreignId('employee_id')->constrained()->restrictOnDelete();
            $t->string('type');
            $t->date('start_date');
            $t->date('end_date');
            $t->decimal('hours', 6, 2)->default(0);
            $t->text('reason');
            $t->string('attachment')->nullable();
            $t->string('status')->default('Menunggu');
            $t->foreignId('reviewed_by')->nullable()->constrained('users');
            $t->timestamp('reviewed_at')->nullable();
            $t->text('review_note')->nullable();
            $t->timestamps();
        });
        Schema::create('contracts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('employee_id')->constrained()->restrictOnDelete();
            $t->string('number')->unique();
            $t->string('type');
            $t->date('start_date');
            $t->date('end_date')->nullable();
            $t->string('status')->default('Aktif');
            $t->string('file_path')->nullable();
            $t->text('notes')->nullable();
            $t->timestamps();
        });
        Schema::create('documents', function (Blueprint $t) {
            $t->id();
            $t->foreignId('employee_id')->constrained()->restrictOnDelete();
            $t->string('title');
            $t->string('type');
            $t->date('expires_at')->nullable();
            $t->string('file_path');
            $t->timestamps();
        });
        Schema::create('payroll_policies', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->date('effective_from');
            $t->date('effective_until')->nullable();
            $t->string('region');
            foreach (['minimum_wage', 'health_cap', 'pension_cap', 'ptkp_base', 'ptkp_dependent', 'job_cost_cap'] as $c) {
                $t->decimal($c, 16, 2)->default(0);
            }
            foreach (['health_employee_rate', 'health_employer_rate', 'jht_employee_rate', 'jht_employer_rate', 'jp_employee_rate', 'jp_employer_rate', 'jkk_rate', 'jkm_rate', 'job_cost_rate', 'late_penalty', 'absence_penalty', 'overtime_divisor', 'overtime_first', 'overtime_next', 'thr_multiplier'] as $c) {
                $t->decimal($c, 12, 4)->default(0);
            }
            $t->text('ter_brackets');
            $t->text('annual_brackets');
            $t->text('holidays');
            $t->text('overtime_rest_tiers');
            $t->boolean('verified')->default(false);
            $t->text('source')->nullable();
            $t->timestamps();
        });
        Schema::create('payroll_periods', function (Blueprint $t) {
            $t->id();
            $t->string('month', 7)->unique();
            $t->string('status')->default('Draft');
            $t->timestamp('attendance_validated_at')->nullable();
            $t->foreignId('validated_by')->nullable()->constrained('users');
            $t->timestamp('generated_at')->nullable();
            $t->timestamp('reviewed_at')->nullable();
            $t->foreignId('reviewed_by')->nullable()->constrained('users');
            $t->timestamp('approved_at')->nullable();
            $t->foreignId('approved_by')->nullable()->constrained('users');
            $t->timestamp('paid_at')->nullable();
            $t->timestamp('published_at')->nullable();
            $t->string('payment_reference')->nullable();
            $t->json('policy_snapshot')->nullable();
            $t->text('notes')->nullable();
            $t->timestamps();
        });
        Schema::create('payroll_adjustments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('employee_id')->constrained()->restrictOnDelete();
            $t->string('month', 7);
            $t->string('type');
            $t->decimal('amount', 16, 2);
            $t->text('notes')->nullable();
            $t->timestamps();
        });
        Schema::create('payroll_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('payroll_period_id')->constrained()->restrictOnDelete();
            $t->foreignId('employee_id')->constrained()->restrictOnDelete();
            foreach (['gross', 'deductions', 'tax', 'net', 'employer_contributions'] as $c) {
                $t->decimal($c, 16, 2);
            }$t->json('breakdown');
            $t->unique(['payroll_period_id', 'employee_id']);
            $t->timestamps();
        });
        Schema::create('compliance_reports', function (Blueprint $t) {
            $t->id();
            $t->string('type');
            $t->string('period');
            $t->date('deadline');
            $t->string('status')->default('Belum dilaporkan');
            $t->date('reported_at')->nullable();
            $t->string('reference')->nullable();
            $t->string('file_path')->nullable();
            $t->text('notes')->nullable();
            $t->timestamps();
        });
        Schema::create('letters', function (Blueprint $t) {
            $t->id();
            $t->foreignId('employee_id')->constrained()->restrictOnDelete();
            $t->string('number')->unique();
            $t->string('type');
            $t->date('date');
            $t->string('subject');
            $t->text('body');
            $t->string('signer');
            $t->timestamps();
        });
        Schema::create('performance_reviews', function (Blueprint $t) {
            $t->id();
            $t->foreignId('employee_id')->constrained()->restrictOnDelete();
            $t->string('period');
            $t->string('kpi');
            $t->decimal('target', 12, 2);
            $t->decimal('actual', 12, 2);
            $t->unsignedSmallInteger('score');
            $t->string('category');
            $t->text('notes')->nullable();
            $t->foreignId('reviewer_id')->constrained('users');
            $t->timestamps();
        });
        Schema::create('vacancies', function (Blueprint $t) {
            $t->id();
            $t->string('title');
            $t->foreignId('department_id')->constrained()->restrictOnDelete();
            $t->unsignedSmallInteger('slots')->default(1);
            $t->date('deadline');
            $t->string('status')->default('Dibuka');
            $t->text('description');
            $t->timestamps();
        });
        Schema::create('applicants', function (Blueprint $t) {
            $t->id();
            $t->foreignId('vacancy_id')->constrained()->restrictOnDelete();
            $t->string('name');
            $t->string('email');
            $t->string('phone');
            $t->string('stage')->default('Lamaran');
            $t->dateTime('interview_at')->nullable();
            $t->string('file_path')->nullable();
            $t->text('notes')->nullable();
            $t->timestamps();
        });
        Schema::create('company_settings', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->text('address');
            $t->string('email');
            $t->string('phone');
            $t->string('npwp')->nullable();
            $t->string('director');
            $t->timestamps();
        });
        Schema::create('audit_logs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->nullable()->constrained('users');
            $t->string('action');
            $t->string('subject');
            $t->string('record_id')->nullable();
            $t->string('ip')->nullable();
            $t->timestamps();
        });
        Schema::create('notifications', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained('users');
            $t->string('title');
            $t->string('url');
            $t->timestamp('read_at')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->dropConstrainedForeignId('employee_id');
            $t->dropColumn('role');
        });
        foreach (['notifications', 'audit_logs', 'company_settings', 'applicants', 'vacancies', 'performance_reviews', 'letters', 'compliance_reports', 'payroll_items', 'payroll_adjustments', 'payroll_periods', 'payroll_policies', 'documents', 'contracts', 'leave_requests', 'attendances', 'compensations', 'career_histories', 'family_members', 'employees', 'shifts', 'positions', 'departments'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
