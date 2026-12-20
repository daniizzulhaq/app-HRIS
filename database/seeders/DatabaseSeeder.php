<?php

namespace Database\Seeders;

use App\Models\Employee;
use App\Models\PayrollPeriod;
use App\Models\User;
use App\Support\Access;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // Do not replace operational data when the seeder is run again.
        if (DB::table('employees')->exists()) {
            $this->command?->info('Data sudah tersedia; seeder tidak mengubah data operasional.');

            return;
        }
        DB::transaction(function () {
            $stamp = ['created_at' => now(), 'updated_at' => now()];
            DB::table('company_settings')->insert(['name' => config('app.company_name'), 'address' => 'Jl. Jenderal Sudirman No. 28, Jakarta Selatan', 'email' => 'hello@nusakarya.test', 'phone' => '021-555-0128', 'npwp' => '00.000.000.0-000.000', 'director' => 'Aditya Pratama'] + $stamp);
            foreach (['Human Resources', 'Finance & Accounting', 'Technology', 'Marketing', 'Operations', 'Business Development'] as $i => $name) {
                $dept = DB::table('departments')->insertGetId(['name' => $name, 'code' => ['HR', 'FIN', 'TECH', 'MKT', 'OPS', 'BD'][$i], 'description' => 'Departemen '.$name] + $stamp);
                DB::table('positions')->insert(['name' => ['HR Specialist', 'Finance Specialist', 'Software Engineer', 'Marketing Specialist', 'Operations Staff', 'Business Executive'][$i], 'department_id' => $dept, 'level' => 2] + $stamp);
            }
            DB::table('shifts')->insert(['name' => 'Reguler · Senin–Jumat', 'start_time' => '08:00', 'end_time' => '17:00', 'grace_minutes' => 10] + $stamp);
            $names = ['Nadia Putri', 'Rizky Ramadhan', 'Dewi Anggraini', 'Fajar Maulana', 'Aditya Pratama', 'Alya Safira', 'Bima Saputra', 'Citra Lestari', 'Dimas Prakoso', 'Elena Wijaya', 'Farhan Akbar', 'Gita Permata', 'Hana Amelia', 'Ilham Fadilah', 'Jessica Tan', 'Kevin Putra', 'Laras Utami', 'Muhammad Reza', 'Nabila Zahra', 'Oscar Hartono', 'Putri Maharani', 'Raka Wicaksono', 'Salsabila Azzahra', 'Taufik Hidayat', 'Vania Kusuma', 'Wahyu Setiawan', 'Yasmin Arini', 'Zaki Alfarizi', 'Amelia Rahma', 'Bagas Adinata', 'Clara Olivia', 'Daniel Santoso'];
            $roleEmails = ['hrd.payroll', 'hrd.legal', 'spv.hrd', 'manager', 'owner', 'karyawan'];
            $roles = array_keys(Access::ROLES);
            foreach ($names as $i => $name) {
                $dept = match ($i) {
                    0,1,2 => 1,3,5,6,7,8,9,10,11 => 3,4 => 6,default => (($i - 12) % 6) + 1
                };
                $joined = $i < 27 ? Carbon::create(now()->year, 1, 5) : today()->subDays((32 - $i) * 4);
                $e = Employee::create(['employee_number' => 'NK-'.str_pad((string) ($i + 1), 4, '0', STR_PAD_LEFT), 'name' => $name, 'email' => ($i < 6 ? $roleEmails[$i] : 'team'.($i + 1)).'@peopleos.test', 'phone' => '080000'.str_pad((string) $i, 6, '0', STR_PAD_LEFT), 'gender' => $i % 2 ? 'Laki-laki' : 'Perempuan', 'marital_status' => $i % 3 ? 'Belum menikah' : 'Menikah', 'address' => 'Alamat contoh · Jakarta', 'bank_name' => 'BCA', 'bank_account' => '00000'.str_pad((string) $i, 5, '0', STR_PAD_LEFT), 'bank_holder' => $name, 'tax_status' => $i % 3 ? 'TK/0' : 'K/1', 'department_id' => $dept, 'position_id' => $dept, 'shift_id' => 1, 'manager_id' => null, 'joined_at' => $joined->toDateString(), 'employment_type' => $i % 4 === 0 ? 'PKWT' : 'PKWTT', 'status' => 'Aktif', 'leave_quota' => 12]);
                DB::table('compensations')->insert(['employee_id' => $e->id, 'basic_salary' => 6500000 + ($i % 7) * 750000, 'fixed_allowance' => 500000, 'meal_allowance' => 450000, 'transport_allowance' => 350000] + $stamp);
                if ($i < 6) {
                    User::create(['name' => $name, 'email' => $e->email, 'password' => Hash::make('PeopleOS!2026'), 'role' => $roles[$i], 'employee_id' => $e->id]);
                }
                DB::table('contracts')->insert(['employee_id' => $e->id, 'number' => 'NK/HR/'.now()->year.'/'.str_pad((string) $e->id, 4, '0', STR_PAD_LEFT), 'type' => $e->employment_type, 'start_date' => $joined->toDateString(), 'end_date' => $e->employment_type === 'PKWT' ? today()->addDays(8 + $i)->toDateString() : null, 'status' => 'Aktif', 'notes' => 'Contoh data kontrak untuk eksplorasi aplikasi.'] + $stamp);
                DB::table('career_histories')->insert(['employee_id' => $e->id, 'type' => 'Pengangkatan', 'new_position' => DB::table('positions')->where('id', $dept)->value('name'), 'effective_date' => $joined->toDateString(), 'notes' => 'Pengangkatan awal'] + $stamp);
                DB::table('family_members')->insert(['employee_id' => $e->id, 'name' => 'Kontak keluarga '.$name, 'relationship' => 'Ibu', 'phone' => '080000000000'] + $stamp);
                $attendances = [];
                for ($day = $joined->copy(); $day->lte(today()); $day->addDay()) {
                    if ($day->isWeekend()) {
                        continue;
                    }
                    $seed = ($day->day + $i * 3) % 23;
                    $status = match ($seed) {
                        0 => 'Izin',1 => 'Sakit',2 => 'Cuti',default => 'Hadir'
                    };
                    $late = $seed % 8 === 0 ? 12 + ($i % 4) * 3 : 0;
                    $attendances[] = ['employee_id' => $e->id, 'date' => $day->toDateString(), 'clock_in' => $status === 'Hadir' ? $day->copy()->setTime(8, $late ? 10 + $late : 0)->toDateTimeString() : null, 'clock_out' => $status === 'Hadir' ? $day->copy()->setTime(17, 0)->toDateTimeString() : null, 'late_minutes' => $status === 'Hadir' ? $late : 0, 'status' => $status, 'notes' => 'Data contoh kehadiran'] + $stamp;
                }
                foreach (array_chunk($attendances, 300) as $chunk) {
                    DB::table('attendances')->insert($chunk);
                }
            }
            // Struktur contoh: Karyawan → Leader (Alya) → Manager (Fajar) → Direktur (Aditya).
            $leader = Employee::findOrFail(7);
            $leader->update(['email' => 'leader@peopleos.test']);
            User::create(['name' => $leader->name, 'email' => $leader->email, 'password' => Hash::make('PeopleOS!2026'), 'role' => 'leader', 'employee_id' => $leader->id]);
            Employee::whereKey(4)->update(['manager_id' => 5]);
            Employee::whereKey(7)->update(['manager_id' => 4]);
            Employee::whereIn('id', [6, 8, 9, 10, 11, 12])->update(['manager_id' => 7]);
            foreach ([['Cuti', 6, 2, 3, 'Keperluan keluarga'], ['Lembur', 7, 1, 1, 'Penyelesaian implementasi proyek'], ['Izin', 8, 3, 3, 'Keperluan administrasi pribadi'], ['Cuti', 10, 5, 6, 'Acara keluarga']] as [$type,$employee,$start,$end,$reason]) {
                DB::table('leave_requests')->insert(['employee_id' => $employee, 'type' => $type, 'start_date' => today()->addDays($start)->toDateString(), 'end_date' => today()->addDays($end)->toDateString(), 'hours' => $type === 'Lembur' ? 2 : 0, 'reason' => $reason, 'status' => 'Menunggu'] + $stamp);
            }
            foreach (['BPJS Kesehatan', 'BPJS Ketenagakerjaan', 'PPh 21', 'WLKP', 'Disnaker', 'UMP / UMK', 'Pendataan tenaga kerja'] as $i => $type) {
                DB::table('compliance_reports')->insert(['type' => $type, 'period' => now()->translatedFormat('F Y'), 'deadline' => today()->addDays(3 + $i * 2)->toDateString(), 'status' => $i % 3 === 0 ? 'Diproses' : 'Belum dilaporkan', 'notes' => 'Pelaporan melalui kanal instansi terkait secara manual.'] + $stamp);
            }
            $vacancy = DB::table('vacancies')->insertGetId(['title' => 'Frontend Developer', 'department_id' => 3, 'slots' => 2, 'deadline' => today()->addDays(30), 'status' => 'Dibuka', 'description' => 'Mengembangkan aplikasi web. Menguasai JavaScript, HTML, CSS dan integrasi API.'] + $stamp);
            foreach (['Ananda Wijaya', 'Sarah Amelia', 'Yoga Pradana', 'Tasya Putri'] as $i => $name) {
                DB::table('applicants')->insert(['vacancy_id' => $vacancy, 'name' => $name, 'email' => 'kandidat'.($i + 1).'@example.test', 'phone' => '080000000000', 'stage' => ['Interview', 'Screening', 'Penawaran', 'Lamaran'][$i], 'interview_at' => $i === 0 ? now()->addDays(2)->setTime(10, 0) : null, 'notes' => 'Data contoh pelamar.'] + $stamp);
            }
            for ($i = 6; $i <= 12; $i++) {
                DB::table('performance_reviews')->insert(['employee_id' => $i, 'period' => now()->translatedFormat('F Y'), 'kpi' => 'Penyelesaian target bulanan', 'target' => 100, 'actual' => 80 + $i, 'score' => 80 + $i, 'category' => $i === 10 ? 'Prestasi' : 'KPI', 'notes' => 'Evaluasi contoh untuk demonstrasi fitur.', 'reviewer_id' => 4] + $stamp);
            }
            DB::table('letters')->insert(['employee_id' => 6, 'number' => 'NK/HR/SK/'.now()->year.'/001', 'type' => 'Pengangkatan', 'date' => today(), 'subject' => 'Pengangkatan karyawan', 'body' => 'Dengan ini perusahaan mengangkat {nama}, ID {nik}, sebagai {jabatan} pada departemen {departemen}. Karyawan telah bergabung sejak {tanggal_masuk}.\n\nSurat ini digunakan sebagai contoh format dan dapat disesuaikan dengan ketentuan perusahaan.', 'signer' => 'Aditya Pratama'] + $stamp);
            $this->policy($stamp);
            PayrollPeriod::create(['month' => today()->subMonthNoOverflow()->format('Y-m')]);
            foreach (User::all() as $u) {
                DB::table('notifications')->insert(['user_id' => $u->id, 'title' => 'Selamat datang di '.config('app.name').'. Profil dan akses Anda sudah siap.', 'url' => '/profile'] + $stamp);
            }
            foreach (['hrd_payroll', 'spv_hrd', 'owner', 'hrd_legal'] as $role) {
                $u = User::where('role', $role)->first();
                DB::table('notifications')->insert(['user_id' => $u->id, 'title' => $role === 'hrd_legal' ? 'Tinjau tenggat administrasi pemerintah bulan ini.' : 'Kebijakan payroll contoh perlu diverifikasi sebelum perhitungan.', 'url' => $role === 'hrd_legal' ? '/data/compliance' : ($role === 'hrd_payroll' ? '/attendance' : '/data/policies')] + $stamp);
            }
            DB::table('audit_logs')->insert(['action' => 'Inisialisasi data contoh', 'subject' => 'Seeder', 'ip' => '127.0.0.1'] + $stamp);
        });
        $pdf = Pdf::loadHTML('<h1>Contoh Dokumen Karyawan</h1><p>Dokumen demonstrasi '.e(config('app.name')).'. Tidak memuat identitas asli.</p>')->output();
        foreach ([1, 2, 6] as $id) {
            $path = 'documents/sample-'.$id.'.pdf';
            Storage::disk('local')->put($path, $pdf);
            DB::table('documents')->insert(['employee_id' => $id, 'title' => 'Sertifikat pelatihan (contoh)', 'type' => 'Sertifikat', 'file_path' => $path, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    private function policy(array $stamp): void
    {
        // PP 58/2023 tables, recorded as upper bound and decimal rate.
        $a = [5400000, 5650000, 5950000, 6300000, 6750000, 7500000, 8550000, 9650000, 10050000, 10350000, 10700000, 11050000, 11600000, 12500000, 13750000, 15100000, 16950000, 19750000, 24150000, 26450000, 28000000, 30050000, 32400000, 35400000, 39100000, 43850000, 47800000, 51400000, 56300000, 62200000, 68600000, 77500000, 89000000, 103000000, 125000000, 157000000, 206000000, 337000000, 454000000, 550000000, 695000000, 910000000, 1400000000, 999999999999];
        $ar = [0, .25, .5, .75, 1, 1.25, 1.5, 1.75, 2, 2.25, 2.5, 3, 3.5, 4, 5, 6, 7, 8, 9, 10, 11, 12, 13, 14, 15, 16, 17, 18, 19, 20, 21, 22, 23, 24, 25, 26, 27, 28, 29, 30, 31, 32, 33, 34];
        $b = [6200000, 6500000, 6850000, 7300000, 9200000, 10750000, 11250000, 11600000, 12600000, 13600000, 14950000, 16400000, 18450000, 21850000, 26000000, 27700000, 29350000, 31450000, 33950000, 37100000, 41100000, 45800000, 49500000, 53800000, 58500000, 64000000, 71000000, 80000000, 93000000, 109000000, 129000000, 163000000, 211000000, 374000000, 459000000, 555000000, 704000000, 957000000, 1405000000, 999999999999];
        $br = [0, .25, .5, .75, 1, 1.5, 2, 2.5, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 13, 14, 15, 16, 17, 18, 19, 20, 21, 22, 23, 24, 25, 26, 27, 28, 29, 30, 31, 32, 33, 34];
        $c = [6600000, 6950000, 7350000, 7800000, 8850000, 9800000, 10950000, 11200000, 12050000, 12950000, 14150000, 15550000, 17050000, 19500000, 22700000, 26600000, 28100000, 30100000, 32600000, 35400000, 38900000, 43000000, 47400000, 51200000, 55800000, 60400000, 66700000, 74500000, 83200000, 95600000, 110000000, 134000000, 169000000, 221000000, 390000000, 463000000, 561000000, 709000000, 965000000, 1419000000, 999999999999];
        $cr = [0, .25, .5, .75, 1, 1.25, 1.5, 1.75, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 13, 14, 15, 16, 17, 18, 19, 20, 21, 22, 23, 24, 25, 26, 27, 28, 29, 30, 31, 32, 33, 34];
        $make = fn ($bounds, $rates) => array_map(fn ($bound, $rate) => [$bound, $rate / 100], $bounds, $rates);
        DB::table('payroll_policies')->insert(['name' => 'Kebijakan contoh '.now()->year, 'region' => 'Contoh wilayah · sesuaikan UMP / UMK', 'effective_from' => now()->startOfYear()->toDateString(), 'effective_until' => now()->endOfYear()->toDateString(), 'minimum_wage' => 5000000, 'health_cap' => 12000000, 'pension_cap' => 10000000, 'ptkp_base' => 54000000, 'ptkp_dependent' => 4500000, 'job_cost_cap' => 500000, 'health_employee_rate' => .01, 'health_employer_rate' => .04, 'jht_employee_rate' => .02, 'jht_employer_rate' => .037, 'jp_employee_rate' => .01, 'jp_employer_rate' => .02, 'jkk_rate' => .0024, 'jkm_rate' => .003, 'job_cost_rate' => .05, 'late_penalty' => 0, 'absence_penalty' => 100000, 'overtime_divisor' => 173, 'overtime_first' => 1.5, 'overtime_next' => 2, 'thr_multiplier' => 1, 'ter_brackets' => json_encode(['A' => $make($a, $ar), 'B' => $make($b, $br), 'C' => $make($c, $cr)]), 'annual_brackets' => json_encode([[60000000, .05], [250000000, .15], [500000000, .25], [5000000000, .30], [999999999999, .35]]), 'holidays' => '[]', 'overtime_rest_tiers' => '[[8,2],[9,3],[24,4]]', 'verified' => false, 'source' => 'KONFIGURASI CONTOH. Upah minimum, batas JP dan kalender libur harus disesuaikan sebelum verifikasi. Skema pegawai tetap dalam negeri dengan gaji bulanan, 5 hari kerja. TER: PP 58/2023, DJP https://static.pajak.go.id/download/kalkulator/Buku_PPh2126_Release_20240108.pdf . PPh 21: PMK 168/2023. THR: Permenaker 6/2016. BPJS: https://www.bpjsketenagakerjaan.go.id/landing-pages/pu . Periksa ketentuan dan plafon pada periode operasional.'] + $stamp);
    }
}
