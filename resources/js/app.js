import Chart from 'chart.js/auto';
import './recruitment.js';
import './applicants.js';
import './government-reporting.js';
import './warning-letters.js';
import './attendance-camera.js';

const qs = (s, root = document) => root.querySelector(s);
const qsa = (s, root = document) => [...root.querySelectorAll(s)];
const setSidebar = open => {
    document.body.classList.toggle('sidebar-open', open);
    qsa('[data-sidebar-toggle]').forEach(el => el.setAttribute('aria-expanded', String(open)));
};
qsa('[data-sidebar-toggle]').forEach(el => el.addEventListener('click', () => setSidebar(!document.body.classList.contains('sidebar-open'))));
qsa('[data-sidebar-close]').forEach(el => el.addEventListener('click', () => setSidebar(false)));
document.addEventListener('keydown', e => {
    if (e.key === 'Escape' && document.body.classList.contains('sidebar-open')) {
        setSidebar(false);
        qs('[data-sidebar-toggle]')?.focus();
    }
});
qs('[data-password-toggle]')?.addEventListener('click', e => {
    const button = e.currentTarget;
    const input = qs('#login-password');
    const visible = input.type === 'password';
    input.type = visible ? 'text' : 'password';
    button.setAttribute('aria-pressed', String(visible));
    button.setAttribute('aria-label', visible ? 'Sembunyikan password' : 'Tampilkan password');
});
// Label the existing cells so employee records also read naturally as mobile cards.
qsa('.employee-workspace .table-wrap > table').forEach(table => {
    const labels = qsa('thead th', table).map(th => th.textContent.trim());
    qsa('tbody > tr', table).forEach(row => {
        const cells = [...row.children];
        if (cells.some(cell => cell.colSpan > 1)) { row.classList.add('empty-row'); return; }
        cells.forEach((cell, index) => cell.dataset.label = labels[index] ?? '');
    });
});
qsa('[data-dismiss]').forEach(el => el.addEventListener('click', () => el.closest('.alert').remove()));
qsa('[data-auto-submit]').forEach(el => el.addEventListener('change', () => el.form.requestSubmit()));
qsa('[data-dialog-open]').forEach(el => el.addEventListener('click', () => document.getElementById(el.dataset.dialogOpen)?.showModal()));
qsa('[data-dialog-close]').forEach(el => el.addEventListener('click', () => el.closest('dialog').close()));
qsa('dialog').forEach(dialog => dialog.addEventListener('click', e => {
    if (dialog.dataset.busy === 'true') return;
    if (e.target === dialog) {
        const r = dialog.getBoundingClientRect();
        if (e.clientX < r.left || e.clientX > r.right || e.clientY < r.top || e.clientY > r.bottom) dialog.close();
    }
}));
qs('dialog[data-reopen]')?.showModal();
qsa('form').forEach(form => form.addEventListener('submit', e => {
    if (e.defaultPrevented) return;
    if (form.dataset.confirm && !confirm(form.dataset.confirm)) { e.preventDefault(); return; }
    if (form.method.toLowerCase() === 'post') setTimeout(() => qsa('button[type="submit"],button:not([type])', form).forEach(button => button.disabled = true), 0);
}));
const search = qs('[data-global-search]');
if (search) {
    const results = qs('[data-search-results]');
    search.addEventListener('input', () => {
        results.replaceChildren();
        const term = search.value.trim().toLowerCase();
        results.hidden = !term;
        if (!term) return;
        const links = qsa('[data-nav-label]').filter(link => link.dataset.navLabel.toLowerCase().includes(term));
        for (const link of links) { const a = document.createElement('a'); a.href = link.href; a.textContent = link.dataset.navLabel; results.append(a); }
        if (!links.length) { const p = document.createElement('span'); p.textContent = 'Menu tidak ditemukan'; p.className = 'block padded muted'; results.append(p); }
    });
    document.addEventListener('click', e => { if (!e.target.closest('.global-search')) results.hidden = true; });
    document.addEventListener('keydown', e => {
        if ((e.metaKey || e.ctrlKey) && e.key === 'k') { e.preventDefault(); search.focus(); }
        if (e.key === 'Escape') { results.hidden = true; search.blur(); }
    });
}
const clock = qs('[data-clock]');
if (clock) {
    const update = () => { clock.textContent = new Intl.DateTimeFormat('id-ID', { timeZone: 'Asia/Jakarta', hour: '2-digit', minute: '2-digit', second: '2-digit', hour12: false }).format(new Date()).replaceAll('.', ':'); };
    update(); setInterval(update, 1000);
}
const templateButton = qs('[data-letter-template]');
if (templateButton) templateButton.addEventListener('click', () => {
    const type = qs('#field-type').value;
    const templates = {
        Pengangkatan: 'Dengan ini perusahaan mengangkat {nama}, ID karyawan {nik}, sebagai {jabatan} pada departemen {departemen}, terhitung sejak tanggal yang tercantum pada surat ini.\n\nKaryawan wajib menjalankan tugas dan tanggung jawab sesuai ketentuan perusahaan.',
        Peringatan: 'Sehubungan dengan pelanggaran ketentuan perusahaan, dengan ini diberikan surat peringatan kepada {nama}, {jabatan} pada departemen {departemen}.\n\nUraian pelanggaran: [lengkapi uraian].\nTindakan perbaikan dan masa evaluasi: [lengkapi ketentuan].',
        Mutasi: 'Dengan mempertimbangkan kebutuhan organisasi, perusahaan menetapkan mutasi {nama}, ID {nik}, dari jabatan {jabatan} di departemen {departemen} ke [jabatan dan departemen tujuan], efektif [tanggal].',
        Promosi: 'Berdasarkan hasil evaluasi kinerja, perusahaan menetapkan promosi {nama}, ID {nik}, dari jabatan {jabatan} menjadi [jabatan baru], efektif [tanggal].\n\nHak dan tanggung jawab mengikuti ketentuan jabatan yang berlaku.',
        Tugas: 'Perusahaan menugaskan {nama}, {jabatan} pada departemen {departemen}, untuk melaksanakan [uraian tugas] di [lokasi], pada [tanggal mulai] sampai dengan [tanggal selesai].\n\nKaryawan diminta menyampaikan laporan setelah pelaksanaan tugas.',
        Paklaring: 'Dengan ini diterangkan bahwa {nama}, ID karyawan {nik}, telah bekerja di perusahaan sejak {tanggal_masuk} sampai dengan [tanggal berakhir], dengan jabatan terakhir {jabatan} di departemen {departemen}.\n\nKami mengucapkan terima kasih atas dedikasi dan kontribusi yang diberikan selama bekerja.'
    };
    const body = qs('#field-body');
    if (!body.value || confirm('Ganti isi surat dengan template?')) body.value = templates[type] ?? templates.Pengangkatan;
});
Chart.defaults.font.family = 'Jakarta, sans-serif';
Chart.defaults.animation = false;
Chart.defaults.color = '#898b7d';
Chart.defaults.font.size = 10;
Chart.defaults.plugins.legend.display = false;
Chart.defaults.plugins.tooltip.backgroundColor = '#716960';
Chart.defaults.plugins.tooltip.padding = 12;
const attendance = qs('#attendance-chart');
if (attendance) {
    const d = JSON.parse(attendance.dataset.chart);
    new Chart(attendance, {
        type: 'line', data: { labels: d.labels, datasets: [
            { label: 'Hadir', data: d.present, borderColor: '#8f7459', backgroundColor: '#8f74590d', fill: true, borderWidth: 2, tension: .4, pointRadius: 0, pointHoverRadius: 4 },
            { label: 'Terlambat', data: d.late, borderColor: '#c6a76a', backgroundColor: 'transparent', borderWidth: 1.8, tension: .4, pointRadius: 0 },
            { label: 'Cuti / izin / sakit', data: d.leave, borderColor: '#a7b09a', borderDash: [4, 4], backgroundColor: 'transparent', borderWidth: 1.5, tension: .4, pointRadius: 0 }
        ] }, options: { responsive: true, maintainAspectRatio: false, interaction: { mode: 'index', intersect: false }, scales: {
            x: { grid: { display: false }, border: { display: false }, ticks: { maxTicksLimit: 11, maxRotation: 0, padding: 8, font: { size: 9 } } },
            y: { beginAtZero: true, grid: { color: '#f3f2f0', drawTicks: false }, border: { display: false }, ticks: { precision: 0, padding: 10, maxTicksLimit: 5, font: { size: 9 } } }
        } }
    });
}
const departments = qs('#department-chart');
if (departments) {
    const d = JSON.parse(departments.dataset.chart);
    new Chart(departments, { type: 'doughnut', data: { labels: d.labels, datasets: [{ data: d.values, backgroundColor: ['#8f7459', '#b09a7b', '#9ca58e', '#c5bdab', '#dfdacf', '#737d6b'], borderWidth: 3, borderColor: '#fff', borderRadius: 3, hoverOffset: 3 }] }, options: { responsive: true, maintainAspectRatio: false, cutout: '78%', plugins: { tooltip: { callbacks: { label: c => `${c.label}: ${c.raw} karyawan` } } } } });
}
const report = qs('#report-chart');
if (report) {
    const d = JSON.parse(report.dataset.chart);
    new Chart(report, { type: 'bar', data: { labels: d.labels, datasets: [{ label: d.label ?? 'Ringkasan', data: d.values, backgroundColor: '#c4baae', borderRadius: 4, maxBarThickness: 45 }] }, options: { responsive: true, maintainAspectRatio: false, scales: { x: { grid: { display: false }, border: { display: false }, ticks: { maxTicksLimit: 10, maxRotation: 25 } }, y: { beginAtZero: true, border: { display: false }, grid: { color: '#f3f1ef' }, ticks: { precision: 0 } } } } });
}
