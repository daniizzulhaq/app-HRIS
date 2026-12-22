<div class="applicant-transfer-actions">
    <div><strong>Data dari spreadsheet</strong><p class="muted">Import dan export dengan susunan kolom seperti spreadsheet kandidat.</p></div>
    <div class="heading-actions">
        <a class="button" href="{{ route('applicants.template') }}"><x-icon name="download" /> Unduh template</a>
        <a class="button" href="{{ route('applicants.export', request()->only('q')) }}"><x-icon name="download" /> Export Excel</a>
        <a class="button" href="{{ route('recruitment-reports.index') }}"><x-icon name="chart" /> Laporan recruitment</a>
        @if(\App\Support\Access::can('recruitment',true))<a class="button primary" href="{{ route('applicants.import') }}"><x-icon name="file" /> Import data</a>@endif
    </div>
</div>
