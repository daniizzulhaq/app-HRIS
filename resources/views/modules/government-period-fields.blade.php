<div class="full-width government-period-control" data-government-controls hidden>
    <input type="hidden" name="use_schedule" value="0">
    <label class="government-auto-option"><input type="checkbox" name="use_schedule" value="1" data-government-auto disabled @checked(old('use_schedule',!$row||$row?->schedule_key))><span>Isi periode dan tanggal dari jadwal pelaporan</span></label>
    <div class="government-period-inputs">
        <label for="schedule-year">Tahun periode<input type="number" id="schedule-year" name="schedule_year" min="2000" max="2100" value="{{ old('schedule_year',$governmentSchedule['year']) }}" disabled></label>
        <label for="schedule-slot">Periode<select id="schedule-slot" name="schedule_slot" data-selected-slot="{{ old('schedule_slot',$row?->reporting_slot) }}" disabled></select></label>
    </div>
    <p class="muted" data-government-window role="status"></p>
    <small class="muted">Tanggal awal dan tenggat dapat disesuaikan sebelum disimpan. Untuk Izin Genset, tahun ini adalah tahun pelaporan.</small>
</div>
