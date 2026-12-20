<script type="application/json" id="recruitment-structure">@json($recruitmentStructure, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)</script>
<p class="muted" data-structure-status role="status" aria-live="polite"></p>
<dialog id="structure-dialog" class="structure-dialog" aria-labelledby="structure-title">
    <div class="dialog-heading">
        <h2 id="structure-title">Tambah departemen</h2>
        <button class="icon-button" type="button" data-dialog-close aria-label="Tutup"><x-icon name="x" /></button>
    </div>
    <p class="muted">Data ini digunakan bersama dalam daftar departemen dan jabatan perusahaan.</p>
    <form data-structure-form method="post">
        @csrf
        <div class="alert error" data-structure-error role="alert" hidden></div>
        <label for="structure-name">Nama <span class="required">*</span><input id="structure-name" name="name" required maxlength="255" autocomplete="off"></label>
        <div data-department-fields>
            <label for="structure-code">Kode departemen <span class="required">*</span><input id="structure-code" name="code" required maxlength="255" autocomplete="off"></label>
            <label for="structure-description">Deskripsi<textarea id="structure-description" name="description" rows="3" maxlength="10000"></textarea></label>
        </div>
        <div data-position-fields hidden>
            <p class="muted" data-position-department></p>
            <label for="structure-level">Level jabatan <span class="required">*</span><input id="structure-level" name="level" type="number" min="1" max="20" step="1" value="1" required disabled></label>
        </div>
        <div class="vacancy-field-actions">
            <button type="button" class="button" data-dialog-close>Batal</button>
            <button type="submit" class="button primary" data-structure-save>Simpan departemen</button>
        </div>
    </form>
</dialog>
