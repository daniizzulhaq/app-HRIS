<section class="panel government-calendar mb-6">
    <div class="panel-heading"><div><h2>Jadwal pelaporan legal</h2><p class="muted">Jadwal perusahaan · 7 jenis laporan · {{ count($governmentSchedule['entries']) }} agenda per tahun periode.</p></div>
        <form method="get" action="/data/compliance" class="government-year-form">
            @foreach(request()->only(['q','status']) as $key=>$value)<input type="hidden" name="{{ $key }}" value="{{ $value }}">@endforeach
            <label for="calendar-year">Tahun periode<input type="number" id="calendar-year" name="calendar_year" value="{{ $governmentSchedule['year'] }}" min="2000" max="2100" required></label>
            <button class="button" type="submit">Tampilkan</button>
        </form>
    </div>
    <div class="table-wrap"><table><thead><tr><th>Jenis laporan</th><th>Frekuensi</th><th>Periode dan waktu pelaporan</th></tr></thead><tbody>
        @foreach(collect($governmentSchedule['entries'])->groupBy('type') as $type=>$entries)
        <tr><td><strong>{{ $type }}</strong></td><td>{{ $entries[0]['frequency'] }}</td><td><div class="government-periods">
            @if($entries[0]['frequency']==='Per bulan')<span>Setiap bulan pada tahun {{ $governmentSchedule['year'] }} <strong>tanggal 12–23</strong></span>
            @else @foreach($entries as $entry)<div><span>{{ $entry['period'] }}</span><strong>{{ $entry['window'] }}</strong></div>@endforeach @endif
        </div></td></tr>
        @endforeach
    </tbody></table></div>
    <div class="government-calendar-footer"><p class="muted">Triwulan IV dan semester II dilaporkan pada Januari tahun berikutnya. Izin Genset menggunakan tahun pelaporan yang dipilih. Laporan TKA dan Bipartit dapat dicatat dengan periode dan tenggat sendiri.</p>
        @if(\App\Support\Access::can('compliance',true))<form method="post" action="{{ route('government.agenda') }}">@csrf<input type="hidden" name="year" value="{{ $governmentSchedule['year'] }}"><button class="button primary" type="submit"><x-icon name="plus" /> Buat agenda {{ $governmentSchedule['year'] }}</button><small class="muted">Agenda yang sudah ada akan dilewati.</small></form>@endif
    </div>
</section>
