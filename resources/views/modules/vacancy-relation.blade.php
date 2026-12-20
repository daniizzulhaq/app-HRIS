@php($entity=$key==='department_id'?'department':'position')
<div class="vacancy-relation">
    <label for="field-{{ $key }}">{{ $field['label'] }} @if($entity==='department')<span class="required">*</span>@endif
        <select name="{{ $key }}" id="field-{{ $key }}" @required($entity==='department')>
            <option value="">Pilih {{ strtolower($field['label']) }}</option>
            @foreach($lookups[$key]??[] as $option=>$label)
                <option value="{{ $option }}" @selected((string)$value===(string)$option)>{{ $label }}</option>
            @endforeach
        </select>
        @error($key)<small class="field-error">{{ $message }}</small>@enderror
    </label>
    <div class="vacancy-field-actions">
        <button type="button" class="button small" data-structure-open="{{ $entity }}" data-structure-mode="add"><x-icon name="plus" /> Tambah {{ $entity==='department'?'departemen':'jabatan' }}</button>
        <button type="button" class="button small" data-structure-open="{{ $entity }}" data-structure-mode="edit" disabled><x-icon name="edit" /> Edit {{ $entity==='department'?'departemen':'jabatan' }}</button>
    </div>
    @if($entity==='position')<small class="muted" data-position-hint>Pilih departemen terlebih dahulu untuk melihat jabatan.</small>@endif
</div>
