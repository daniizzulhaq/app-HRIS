<p class="recruitment-report-note muted">Periode mengikuti tanggal panggilan; jika kosong, tanggal pencatatan digunakan. Pilih semua departemen untuk menyertakan kandidat yang belum ditautkan ke lowongan.</p>
<div class="recruitment-report-stats mb-6">
    @foreach(['total'=>'Total kandidat','present'=>'Hadir','absent'=>'Tidak hadir','accepted'=>'Diterima','rejected'=>'Ditolak','pending'=>'Belum ada keputusan'] as $key=>$label)
        <div class="panel recruitment-report-stat"><span class="muted">{{ $label }}</span><strong>{{ $recruitmentAnalytics[$key] }}</strong></div>
    @endforeach
</div>
@if($rows->isNotEmpty())<section class="panel report-chart-panel mb-6"><div class="panel-heading"><h2>Kandidat per platform</h2><span class="count-pill">{{ $recruitmentAnalytics['total'] }} kandidat</span></div><div class="report-chart"><canvas id="report-chart" data-chart='@json($recruitmentAnalytics["chart"], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)' role="img" aria-label="Jumlah kandidat per platform lamaran"></canvas></div></section>@endif
