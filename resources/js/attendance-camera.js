// Absensi foto + lokasi: kamera depan untuk selfie, GPS untuk dicek terhadap area kantor di server.
const form = document.querySelector('[data-clock-form]');
if (form) {
    const dialog = form.closest('dialog');
    const video = form.querySelector('[data-camera-video]');
    const preview = form.querySelector('[data-camera-preview]');
    const input = form.querySelector('[data-camera-input]');
    const fallback = form.querySelector('[data-camera-fallback]');
    const snap = form.querySelector('[data-camera-snap]');
    const retake = form.querySelector('[data-camera-retake]');
    const submit = form.querySelector('[data-clock-submit]');
    const geoStatus = form.querySelector('[data-geo-status]');
    let stream = null;
    let watch = null;
    let located = false;

    const ready = () => { submit.disabled = !(located && input.files.length); };
    const stopCamera = () => { stream?.getTracks().forEach(track => track.stop()); stream = null; };
    const useFallback = () => {
        stopCamera();
        video.hidden = true;
        snap.hidden = true;
        fallback.hidden = false;
    };
    const startCamera = async () => {
        preview.hidden = true;
        retake.hidden = true;
        if (!navigator.mediaDevices?.getUserMedia) return useFallback();
        try {
            stream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: 'user', width: { ideal: 720 } }, audio: false });
            video.srcObject = stream;
            video.hidden = false;
            snap.hidden = false;
            await video.play();
        } catch {
            useFallback();
        }
    };
    const startLocation = () => {
        if (!navigator.geolocation) {
            geoStatus.textContent = 'Browser tidak mendukung lokasi. Gunakan browser lain di HP Anda.';
            return;
        }
        geoStatus.textContent = 'Membaca lokasi…';
        watch = navigator.geolocation.watchPosition(position => {
            form.latitude.value = position.coords.latitude;
            form.longitude.value = position.coords.longitude;
            form.accuracy.value = Math.round(position.coords.accuracy);
            located = true;
            geoStatus.textContent = `Lokasi terbaca (akurasi ±${Math.round(position.coords.accuracy)} m).`;
            ready();
        }, error => {
            located = false;
            geoStatus.textContent = error.code === 1 ? 'Akses lokasi ditolak. Izinkan lokasi untuk situs ini lalu buka ulang.' : 'Lokasi belum terbaca. Pastikan GPS aktif.';
            ready();
        }, { enableHighAccuracy: true, maximumAge: 0, timeout: 20000 });
    };

    snap.addEventListener('click', () => {
        if (!stream || !video.videoWidth) return;
        const canvas = document.createElement('canvas');
        canvas.width = video.videoWidth;
        canvas.height = video.videoHeight;
        canvas.getContext('2d').drawImage(video, 0, 0);
        canvas.toBlob(blob => {
            const transfer = new DataTransfer();
            transfer.items.add(new File([blob], 'absensi.jpg', { type: 'image/jpeg' }));
            input.files = transfer.files;
            preview.src = URL.createObjectURL(blob);
            preview.hidden = false;
            video.hidden = true;
            snap.hidden = true;
            retake.hidden = false;
            stopCamera();
            ready();
        }, 'image/jpeg', 0.85);
    });
    retake.addEventListener('click', () => { input.value = ''; ready(); startCamera(); });
    input.addEventListener('change', ready);
    form.addEventListener('submit', () => { submit.disabled = true; submit.textContent = 'Mengirim…'; });

    const open = () => { startCamera(); startLocation(); };
    const close = () => { stopCamera(); if (watch !== null) navigator.geolocation.clearWatch(watch); watch = null; };
    new MutationObserver(() => (dialog.open ? open() : close())).observe(dialog, { attributes: true, attributeFilter: ['open'] });
    if (dialog.open) open();
}

// Persetujuan absensi: pilih semua.
document.querySelector('[data-check-all]')?.addEventListener('change', event => {
    event.target.closest('table').querySelectorAll('input[name="ids[]"]').forEach(box => { box.checked = event.target.checked; });
});

// Form lokasi absensi: isi koordinat dari posisi perangkat saat ini.
const latitude = document.getElementById('field-latitude');
const longitude = document.getElementById('field-longitude');
if (latitude && longitude && navigator.geolocation) {
    const button = document.createElement('button');
    button.type = 'button';
    button.className = 'button small';
    button.textContent = 'Pakai lokasi saya saat ini';
    button.addEventListener('click', () => {
        button.textContent = 'Membaca lokasi…';
        navigator.geolocation.getCurrentPosition(position => {
            latitude.value = position.coords.latitude.toFixed(7);
            longitude.value = position.coords.longitude.toFixed(7);
            button.textContent = `Terisi (akurasi ±${Math.round(position.coords.accuracy)} m)`;
        }, () => { button.textContent = 'Lokasi tidak terbaca, isi manual'; }, { enableHighAccuracy: true, timeout: 20000 });
    });
    longitude.closest('label').after(button);
}
