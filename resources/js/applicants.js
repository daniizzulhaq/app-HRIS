const platforms = document.getElementById('applicant-platforms');
if (platforms) {
    const accounts = JSON.parse(platforms.textContent);
    const source = document.getElementById('field-source');
    const account = document.getElementById('field-account_number');
    const stage = document.getElementById('field-stage');
    const decision = document.getElementById('field-decision');
    let suggested = accounts[source.value] ?? '';
    if (!stage.value) stage.value = 'Lamaran';
    source.addEventListener('change', () => {
        if (!account.value || account.value === suggested) account.value = accounts[source.value] ?? '';
        suggested = accounts[source.value] ?? '';
    });
    decision.addEventListener('change', () => {
        if (decision.value) stage.value = decision.value;
        else if (['Diterima', 'Ditolak'].includes(stage.value)) stage.value = 'Interview';
    });
    stage.addEventListener('change', () => {
        decision.value = ['Diterima', 'Ditolak'].includes(stage.value) ? stage.value : '';
    });
}
