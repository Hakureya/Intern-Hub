{{--
    Isian tugas harian (dipakai form peserta dan form mentor). Bentuk tugas dipilih lewat tab:
      - Dicatat setelah selesai (tanpa progres harian): judul, deskripsi, kategori aktivitas, total selesai, jenis satuan, tanggal mulai, tanggal selesai.
        Tidak ada tenggat.
      - Dicatat bertahap (dengan progres harian): judul, kategori, deskripsi, target (opsional), jenis satuan, tenggat (opsional).
        Tanggal pengerjaan + Total selesai diisi per progres harian di halaman detail.
    Param: $task (nullable), $isEdit, $categoryGroups (grup => daftar nama), $categoryRequired (bool), $startLimit (Carbon|null), $kind (record|children, tab awal saat membuat).
    Blok khusus tab memakai atribut data-children-only / data-record-only (bisa dipakai juga di luar partial ini).
--}}
<?php
    $kind = $kind ?? 'record';
    $childrenOn = $isEdit ? (bool) $task->has_children : (string) old('has_children', $kind === 'children' ? '1' : '0') === '1';
    $startLimit = $startLimit ?? null;
    $defaultStart = $isEdit && ! $childrenOn ? $task->workedDate()->toDateString() : now()->toDateString();
    $defaultEnd = $isEdit && ! $childrenOn ? optional($task->endDate() ?: $task->workedDate())->toDateString() : now()->toDateString();
?>

{{-- Tab bentuk tugas harian --}}
@if ($isEdit)
    <div class="wl-note wl-note--blue" style="margin-bottom: 14px;">
        <b>{{ $childrenOn ? 'Dicatat bertahap' : 'Dicatat setelah selesai' }}</b> &mdash; jenis tugas tidak dapat diubah setelah dibuat.
    </div>
@else
    <input type="hidden" name="has_children" value="{{ $childrenOn ? '1' : '0' }}">
    <div class="wl-kindtabs wl-kindtabs--form" role="tablist" aria-label="Bentuk tugas harian">
        <button type="button" role="tab" class="wl-kindtab {{ $childrenOn ? '' : 'is-active' }}" data-kind-tab="record" aria-selected="{{ $childrenOn ? 'false' : 'true' }}">
            <i class="mdi mdi-pencil-box-outline"></i> Dicatat setelah selesai</button>
        <button type="button" role="tab" class="wl-kindtab {{ $childrenOn ? 'is-active' : '' }}" data-kind-tab="children" aria-selected="{{ $childrenOn ? 'true' : 'false' }}">
            <i class="mdi mdi-calendar-multiple-check"></i> Dicatat bertahap</button>
    </div>
    <div class="wl-hint">
        <span data-record-only @if ($childrenOn) hidden @endif>Catat pekerjaan harian yang sudah dikerjakan: satu tugas dengan tanggal mulai, tanggal selesai, dan total selesai.</span>
        <span data-children-only @if (! $childrenOn) hidden @endif>Untuk pekerjaan yang sama yang dikerjakan beberapa hari. Tanggal pengerjaan dan Total selesai diisi per hari (progres harian) di halaman detail.</span>
    </div>
@endif

<div class="wl-daily-fields" data-daily-fields data-kind="{{ $childrenOn ? 'children' : 'record' }}">
<div class="wl-field wl-field-title">
    <label class="wl-label" for="title">Judul tugas <span class="req">*</span></label>
    <input type="text" id="title" name="title" class="wl-input" maxlength="150" required
        value="{{ old('title', optional($task)->title) }}" placeholder="Contoh: Mengemas bantex ke dalam boks arsip">
    @error('title') <div class="wl-error">{{ $message }}</div> @enderror
</div>

<div class="wl-field wl-field-category">
    <label class="wl-label" for="category">Kategori aktivitas @if ($categoryRequired) <span class="req">*</span> @else <small>(opsional)</small> @endif</label>
    <select id="category" name="category" class="wl-select" @if ($categoryRequired) required @endif>
        <option value="">- Pilih kategori -</option>
        @foreach ($categoryGroups as $group => $names)
            @if (count($categoryGroups) > 1) <optgroup label="{{ $group }}"> @endif
            @foreach ($names as $name)
                <option value="{{ $name }}" {{ old('category', optional($task)->category) === $name ? 'selected' : '' }}>{{ $name }}</option>
            @endforeach
            @if (count($categoryGroups) > 1) </optgroup> @endif
        @endforeach
    </select>
    @error('category') <div class="wl-error">{{ $message }}</div> @enderror

</div>

<div class="wl-field wl-field-description">
    <label class="wl-label" for="description">Deskripsi / rincian pekerjaan <span class="req">*</span></label>
    <textarea id="description" name="description" class="wl-textarea" maxlength="5000" required
        placeholder="Apa yang dikerjakan, sumber datanya, atau hasil penyusunannya.">{{ old('description', optional($task)->description) }}</textarea>
    @error('description') <div class="wl-error">{{ $message }}</div> @enderror
</div>

{{-- Total selesai (kiri) + Jenis satuan (kanan) --}}
<style>
    .wl-qty-row .wl-unit-right { grid-column: 2; }
    @media (max-width: 900px) { .wl-qty-row .wl-unit-right { grid-column: auto; } }
</style>
<div class="wl-form-grid wl-qty-row wl-qty-block">
    @if (! $isEdit || ! $childrenOn)
        <div class="wl-field" data-record-only @if ($childrenOn) hidden @endif>
            <label class="wl-label" for="quantity">Total selesai <small>(disarankan)</small></label>
            <input type="number" id="quantity" name="quantity" class="wl-input" min="0" max="1000000" step="1" placeholder="Contoh: 150"
                value="{{ old('quantity', optional($task)->quantity) }}">
            @error('quantity') <div class="wl-error">{{ $message }}</div> @enderror
        </div>
    @endif
    @if (! $isEdit || $childrenOn)
        <div class="wl-field" data-children-only @if (! $childrenOn) hidden @endif>
            <label class="wl-label" for="target_quantity">Target jumlah total <small>(opsional)</small></label>
            <input type="number" id="target_quantity" name="target_quantity" class="wl-input" min="1" max="1000000" step="1"
                placeholder="Contoh: 500" value="{{ old('target_quantity', optional($task)->target_quantity) }}">
            @error('target_quantity') <div class="wl-error">{{ $message }}</div> @enderror
        </div>
    @endif
    <div class="wl-field wl-unit-right">
        <label class="wl-label" for="quantity_unit">Jenis satuan <span class="req" data-children-only @if (! $childrenOn) hidden @endif>*</span></label>
        <input type="text" id="quantity_unit" name="quantity_unit" class="wl-input" maxlength="40" list="wl-units" data-req-children
            @if ($childrenOn) required @endif
            placeholder="Dokumen / Baris Data / Bantex" value="{{ old('quantity_unit', optional($task)->quantity_unit) }}">
        <datalist id="wl-units"><option value="Dokumen"><option value="Baris Data"><option value="Invoice"><option value="Bantex"><option value="Boks"><option value="PO"><option value="Item"></datalist>
        @error('quantity_unit') <div class="wl-error">{{ $message }}</div> @enderror
    </div>
</div>

{{-- Pencatatan: tanggal mulai, tanggal selesai --}}
@if (! $isEdit || ! $childrenOn)
    <div class="wl-date-block" data-record-only @if ($childrenOn) hidden @endif>
        <div class="wl-form-grid">
            <div class="wl-field">
                <label class="wl-label" for="start_date">Tanggal mulai <span class="req">*</span></label>
                <input type="date" id="start_date" name="start_date" class="wl-input" required data-wl-date-start
                    max="{{ now()->toDateString() }}"
                    @if ($startLimit && $startLimit->lte(now())) min="{{ $startLimit->toDateString() }}" @endif
                    value="{{ old('start_date', $defaultStart) }}">
                @error('start_date') <div class="wl-error">{{ $message }}</div> @enderror
            </div>
            <div class="wl-field">
                <label class="wl-label" for="end_date">Tanggal selesai <span class="req">*</span></label>
                <input type="date" id="end_date" name="end_date" class="wl-input" required data-wl-date-end
                    max="{{ now()->toDateString() }}" min="{{ old('start_date', $defaultStart) }}"
                    value="{{ old('end_date', $defaultEnd) }}">
                @error('end_date') <div class="wl-error">{{ $message }}</div> @enderror
            </div>
            <div class="wl-hint full" style="grid-column: 1 / -1; margin-top: -6px;">Jika hanya satu hari, isi kedua tanggal sama.</div>
        </div>
    </div>
@endif

{{-- Dengan progres harian: target total opsional; tanggal & jumlah diisi di progres harian --}}
@if (! $isEdit || $childrenOn)
    <div class="wl-date-block" data-children-only @if (! $childrenOn) hidden @endif>
        <div class="wl-hint" style="margin: -4px 0 12px;">Target total bersifat opsional. Bila diisi, bar progres tampil di daftar dan detail tugas. Tanpa target, hanya Total selesai yang ditampilkan.</div>
        @unless ($isEdit)
            <div class="wl-note wl-note--blue" style="margin-bottom: 12px;">Setelah tugas dibuat, catat progres harian (tanggal pengerjaan + Total selesai) dari halaman detail. Bisa ditambah lagi untuk hari berikutnya.</div>
        @endunless
    </div>
@endif

{{-- Tenggat: hanya dicatat bertahap (dicatat setelah selesai tidak punya tenggat) --}}
@if (! $isEdit || $childrenOn)
    <div class="wl-field wl-deadline-block" data-children-only @if (! $childrenOn) hidden @endif>
        <label class="wl-label" for="deadline">Tenggat <small>(opsional)</small></label>
        <input type="date" id="deadline" name="deadline" class="wl-input"
            min="{{ $isEdit ? $task->workedDate()->toDateString() : now()->toDateString() }}"
            value="{{ old('deadline', optional(optional($task)->deadline)->toDateString()) }}"
            @if (! $childrenOn) disabled @endif>
        @error('deadline') <div class="wl-error">{{ $message }}</div> @enderror
    </div>
@endif
</div>{{-- /wl-daily-fields --}}

@unless ($isEdit)
<script>
    document.addEventListener('DOMContentLoaded', function () {
        var tabs = document.querySelectorAll('[data-kind-tab]');
        var input = document.querySelector('input[name="has_children"]');
        var fields = document.querySelector('[data-daily-fields]');
        if (!tabs.length || !input) { return; }
        function show(el, on) {
            el.hidden = !on;
            el.querySelectorAll('input, select, textarea').forEach(function (i) { i.disabled = !on; });
        }
        function apply(on) {
            [].forEach.call(tabs, function (t) {
                var active = (t.getAttribute('data-kind-tab') === 'children') === on;
                t.classList.toggle('is-active', active);
                t.setAttribute('aria-selected', active ? 'true' : 'false');
            });
            input.value = on ? '1' : '0';
            if (fields) { fields.setAttribute('data-kind', on ? 'children' : 'record'); }
            document.querySelectorAll('[data-children-only]').forEach(function (el) {
                if (el.tagName === 'SPAN') { el.hidden = !on; } else { show(el, on); }
            });
            document.querySelectorAll('[data-record-only]').forEach(function (el) {
                if (el.tagName === 'SPAN') { el.hidden = on; } else { show(el, !on); }
            });
            document.querySelectorAll('[data-pc-pick][data-mode-pick]').forEach(function (g) {
                g.setAttribute('data-single', on ? '0' : '1');
                var checked = g.querySelectorAll('input:checked');
                for (var k = 1; !on && k < checked.length; k++) { // pencatatan: hanya satu peserta
                    checked[k].checked = false;
                    checked[k].closest('.pc-pick').classList.remove('is-selected');
                }
                var count = document.querySelector('[data-wl-count]');
                if (count) { count.textContent = g.querySelectorAll('input:checked').length + ' dipilih'; }
            });
            document.querySelectorAll('[data-req-children]').forEach(function (i) { i.required = on; });
            document.querySelectorAll('[data-submit-label]').forEach(function (b) { b.textContent = on ? b.getAttribute('data-label-children') : b.getAttribute('data-label-record'); });
        }
        [].forEach.call(tabs, function (t) {
            t.addEventListener('click', function () { apply(t.getAttribute('data-kind-tab') === 'children'); });
        });
        apply(input.value === '1');
    });
</script>
@endunless
