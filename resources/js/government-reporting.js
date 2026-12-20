const calendarElement = document.getElementById('government-schedule');
if (calendarElement) {
    const initial = JSON.parse(calendarElement.textContent);
    const cache = new Map([[String(initial.year), initial.entries]]);
    const type = document.getElementById('field-type');
    const controls = document.querySelector('[data-government-controls]');
    const automatic = document.querySelector('[data-government-auto]');
    const year = document.getElementById('schedule-year');
    const slot = document.getElementById('schedule-slot');
    const period = document.getElementById('field-period');
    const opens = document.getElementById('field-opens_at');
    const deadline = document.getElementById('field-deadline');
    const message = document.querySelector('[data-government-window]');
    const submit = type.form.querySelector('button[type="submit"]');
    const known = new Set(initial.entries.map(entry => entry.type));
    let entries = initial.entries;
    let sequence = 0;
    let request;

    function applyDates(preserveDates = false) {
        const entry = entries.find(entry => entry.type === type.value && entry.reporting_slot === slot.value);
        if (!entry) return;
        period.value = entry.period;
        if (!preserveDates) {
            opens.value = entry.opens_at ?? '';
            deadline.value = entry.deadline;
        }
        message.textContent = `Jadwal: ${entry.window}.`;
    }

    async function refresh(preferred = '', preserveDates = false) {
        const current = ++sequence;
        request?.abort();
        const supported = known.has(type.value);
        controls.hidden = !supported;
        automatic.disabled = !supported;
        const active = supported && automatic.checked;
        year.disabled = slot.disabled = !active;
        year.required = slot.required = active;
        period.readOnly = active;
        slot.setCustomValidity('');
        submit.disabled = false;
        if (!active) { message.textContent = ''; return; }
        if (!year.checkValidity()) { slot.replaceChildren(new Option('Pilih tahun yang valid', '')); return; }
        slot.disabled = true;
        submit.disabled = true;
        message.textContent = 'Memuat jadwal…';
        try {
            if (!cache.has(year.value)) {
                request = new AbortController();
                const response = await fetch(`${calendarElement.dataset.endpoint}?year=${encodeURIComponent(year.value)}`, {headers: {'Accept': 'application/json'}, signal: request.signal});
                if (!response.ok) throw new Error('Jadwal belum dapat dimuat. Silakan coba lagi.');
                const data = await response.json();
                if (current !== sequence) return;
                cache.set(year.value, data.entries);
            }
            entries = cache.get(year.value);
            const choices = entries.filter(entry => entry.type === type.value);
            slot.replaceChildren(...choices.map(entry => new Option(entry.period, entry.reporting_slot)));
            const now = new Date();
            const guess = choices[0]?.frequency === 'Per triwulan' ? `Q${Math.floor(now.getMonth() / 3) + 1}`
                : choices[0]?.frequency === 'Per semester' ? `S${Math.floor(now.getMonth() / 6) + 1}`
                : choices[0]?.frequency === 'Per bulan' ? String(now.getMonth() + 1).padStart(2, '0') : 'YEAR';
            slot.value = choices.some(entry => entry.reporting_slot === preferred) ? preferred
                : Number(year.value) === now.getFullYear() ? guess : choices[0].reporting_slot;
            applyDates(preserveDates);
        } catch (error) {
            if (error.name !== 'AbortError' && current === sequence) {
                message.textContent = error.message;
                slot.setCustomValidity('Jadwal belum dimuat. Pilih ulang tahun atau gunakan pengisian manual.');
            }
        } finally {
            if (current === sequence) { submit.disabled = false; slot.disabled = false; }
        }
    }
    type.addEventListener('change', () => refresh());
    automatic.addEventListener('change', () => refresh(slot.value));
    year.addEventListener('change', () => refresh(slot.value));
    slot.addEventListener('change', () => applyDates());
    refresh(slot.dataset.selectedSlot, Boolean(period.value && deadline.value));
}
