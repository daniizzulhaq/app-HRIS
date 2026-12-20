const structureData = document.getElementById('recruitment-structure');
if (structureData) {
    const structure = JSON.parse(structureData.textContent);
    const department = document.getElementById('field-department_id');
    const position = document.getElementById('field-position_id');
    const dialog = document.getElementById('structure-dialog');
    const form = dialog.querySelector('form');
    const save = form.querySelector('[data-structure-save]');
    const error = form.querySelector('[data-structure-error]');
    const status = document.querySelector('[data-structure-status]');
    let entity, editingId, selectedDepartment;
    let busy = false;

    function updateActions() {
        document.querySelector('[data-structure-open="department"][data-structure-mode="edit"]').disabled = !department.value;
        document.querySelector('[data-structure-open="position"][data-structure-mode="add"]').disabled = !department.value;
        document.querySelector('[data-structure-open="position"][data-structure-mode="edit"]').disabled = !position.value;
    }

    function updatePositions(selected = '') {
        const choices = structure.positions.filter(item => String(item.department_id) === department.value);
        position.replaceChildren(new Option(department.value ? 'Pilih posisi / jabatan' : 'Pilih departemen terlebih dahulu', ''));
        choices.forEach(item => position.add(new Option(item.name, item.id)));
        position.value = choices.some(item => String(item.id) === String(selected)) ? selected : '';
        position.disabled = !department.value;
        document.querySelector('[data-position-hint]').textContent = !department.value
            ? 'Pilih departemen terlebih dahulu untuk melihat jabatan.'
            : choices.length ? 'Jabatan mengikuti departemen yang dipilih.' : 'Belum ada jabatan. Klik Tambah jabatan untuk membuatnya.';
        updateActions();
    }

    department.addEventListener('change', () => updatePositions());
    position.addEventListener('change', updateActions);
    updatePositions(position.value);

    document.querySelectorAll('[data-structure-open]').forEach(button => button.addEventListener('click', () => {
        entity = button.dataset.structureOpen;
        editingId = button.dataset.structureMode === 'edit' ? (entity === 'department' ? department.value : position.value) : null;
        selectedDepartment = department.value;
        const item = editingId ? structure[entity === 'department' ? 'departments' : 'positions'].find(item => String(item.id) === editingId) : null;
        form.reset();
        error.hidden = true;
        status.textContent = '';
        form.elements.name.value = item?.name ?? '';
        form.elements.code.value = item?.code ?? '';
        form.elements.description.value = item?.description ?? '';
        form.elements.level.value = item?.level ?? 1;
        form.querySelector('[data-department-fields]').hidden = entity !== 'department';
        form.querySelector('[data-position-fields]').hidden = entity !== 'position';
        form.elements.code.disabled = entity !== 'department';
        form.elements.description.disabled = entity !== 'department';
        form.elements.level.disabled = entity !== 'position';
        document.getElementById('structure-title').textContent = `${editingId ? 'Edit' : 'Tambah'} ${entity === 'department' ? 'departemen' : 'jabatan'}`;
        save.textContent = `Simpan ${entity === 'department' ? 'departemen' : 'jabatan'}`;
        form.querySelector('[data-position-department]').textContent = `Departemen: ${department.selectedOptions[0]?.textContent ?? ''}`;
        dialog.showModal();
        form.elements.name.focus();
    }));

    dialog.addEventListener('cancel', event => { if (busy) event.preventDefault(); });
    form.addEventListener('submit', async event => {
        event.preventDefault();
        if (busy) return;
        busy = true;
        dialog.dataset.busy = 'true';
        error.hidden = true;
        save.disabled = true;
        dialog.querySelectorAll('[data-dialog-close]').forEach(button => button.disabled = true);
        const payload = Object.fromEntries(new FormData(form));
        if (entity === 'position') payload.department_id = selectedDepartment;
        const collection = entity === 'department' ? 'departments' : 'positions';
        try {
            const response = await fetch(`/recruitment/${collection}${editingId ? `/${editingId}` : ''}`, {
                method: editingId ? 'PUT' : 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': form.elements._token.value },
                body: JSON.stringify(payload),
            });
            const result = await response.json().catch(() => ({}));
            if (!response.ok) throw new Error(Object.values(result.errors ?? {}).flat().join(' ') || (response.status === 419 ? 'Sesi berakhir. Buka ulang aplikasi sebelum menyimpan.' : 'Data gagal disimpan. Silakan coba lagi.'));
            const item = result[entity];
            const index = structure[collection].findIndex(existing => existing.id === item.id);
            if (index < 0) structure[collection].push(item); else structure[collection][index] = item;
            structure[collection].sort((a, b) => a.name.localeCompare(b.name, 'id'));
            if (entity === 'department') {
                const previousPosition = position.value;
                department.replaceChildren(new Option('Pilih departemen', ''));
                structure.departments.forEach(item => department.add(new Option(item.name, item.id)));
                department.value = item.id;
                updatePositions(editingId ? previousPosition : '');
            } else {
                updatePositions(item.id);
            }
            status.textContent = `${entity === 'department' ? 'Departemen' : 'Jabatan'} ${item.name} berhasil disimpan dan dipilih.`;
            dialog.close();
        } catch (exception) {
            error.textContent = exception.message;
            error.hidden = false;
        } finally {
            busy = false;
            dialog.dataset.busy = 'false';
            save.disabled = false;
            dialog.querySelectorAll('[data-dialog-close]').forEach(button => button.disabled = false);
        }
    });
}
