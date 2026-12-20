<div class="applicant-transfer-actions">
    <div><strong>Lowongan dari spreadsheet</strong><p class="muted">Tambahkan banyak lowongan sekaligus, lengkap dengan departemen dan jabatan.</p></div>
    <div class="heading-actions">
        <a class="button" href="{{ route('vacancies.template') }}"><x-icon name="download" /> Unduh template</a>
        @if(\App\Support\Access::can('recruitment',true))<a class="button primary" href="{{ route('vacancies.import') }}"><x-icon name="file" /> Import data</a>@endif
    </div>
</div>
