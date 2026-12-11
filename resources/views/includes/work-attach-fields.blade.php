{{--
    Lampiran pada form buat tugas (sama untuk peserta dan mentor/admin, proyek maupun harian):
    lampiran referensi tugas, lampiran hasil pengerjaan, dan pilihan wajib melampirkan bukti.
    Param: $isEdit (bool; saat edit hanya pilihan wajib bukti, lampiran dikelola di halaman detail), $requireDefault ('0'|'1').
    Tiap uploader punya modal tautan sendiri (#wl-ref-modal, #wl-link-modal); modal dirender di akhir partial.
--}}
<?php
    $reqVal = (string) old('require_attachment', $requireDefault ?? '0');
    $oldRefLinks = [];
    foreach ((array) old('reference_links', []) as $i => $u) {
        if ($u) { $oldRefLinks[] = ['url' => $u, 'label' => old('reference_link_labels.' . $i)]; }
    }
    $oldResLinks = [];
    foreach ((array) old('link_urls', []) as $i => $u) {
        if ($u) { $oldResLinks[] = ['url' => $u, 'label' => old('link_labels.' . $i)]; }
    }
    $attachErrors = function (array $keys) use ($errors) {
        $all = collect();
        foreach ($keys as $k) {
            $all = $all->merge($errors->get($k))->merge(collect($errors->get($k . '.*'))->flatten());
        }
        return $all->unique();
    };
?>

@unless ($isEdit)
    {{-- Lampiran referensi tugas --}}
    <div class="wl-field" data-wl-attach data-wl-attach-modal="#wl-ref-modal"
        data-wl-link-name="reference_links" data-wl-label-name="reference_link_labels"
        data-wl-links="{{ json_encode($oldRefLinks, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}">
        <label class="wl-label">Lampiran referensi tugas <small>(opsional)</small></label>
        <div class="wl-attach">
            <div class="wl-menu-wrap">
                <button type="button" class="wl-attach-btn" data-wl-menu><i class="mdi mdi-paperclip"></i> Lampirkan <i class="mdi mdi-chevron-down"></i></button>
                <div class="wl-menu wl-menu--left">
                    <button type="button" data-wl-open="#wl-ref-modal"><i class="mdi mdi-link-variant"></i> Tautan</button>
                    <hr>
                    <button type="button" data-wl-upload="#reference_files"><i class="mdi mdi-paperclip"></i> Unggah dari perangkat</button>
                </div>
            </div>
        </div>
        <input type="file" id="reference_files" name="reference_files[]" multiple hidden data-wl-attach-files>
        <div data-wl-attach-out hidden></div>
        <div class="wl-attach-list" data-wl-attach-list></div>
        <div class="wl-hint">Materi pendukung untuk mengerjakan tugas (maksimal 10 MB per file; boleh lebih dari satu file dan tautan).</div>
        @foreach ($attachErrors(['reference_files', 'reference_links']) as $msg) <div class="wl-error">{{ $msg }}</div> @endforeach
    </div>

    {{-- Lampiran hasil pengerjaan --}}
    <div class="wl-field" data-wl-attach data-wl-attach-modal="#wl-link-modal"
        data-wl-link-name="link_urls" data-wl-label-name="link_labels"
        data-wl-links="{{ json_encode($oldResLinks, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}">
        <label class="wl-label">Lampiran hasil pengerjaan <small>(opsional)</small></label>
        <div class="wl-attach">
            <div class="wl-menu-wrap">
                <button type="button" class="wl-attach-btn" data-wl-menu><i class="mdi mdi-paperclip"></i> Lampirkan <i class="mdi mdi-chevron-down"></i></button>
                <div class="wl-menu wl-menu--left">
                    <button type="button" data-wl-open="#wl-link-modal"><i class="mdi mdi-link-variant"></i> Tautan</button>
                    <hr>
                    <button type="button" data-wl-upload="#files"><i class="mdi mdi-paperclip"></i> Unggah dari perangkat</button>
                </div>
            </div>
        </div>
        <input type="file" id="files" name="files[]" multiple hidden data-wl-attach-files>
        <div data-wl-attach-out hidden></div>
        <div class="wl-attach-list" data-wl-attach-list></div>
        <div class="wl-hint">Bukti atau hasil pekerjaan (jpg, png, pdf, doc, xls, ppt, zip, maksimal 10 MB per file; boleh lebih dari satu file dan tautan).
            @if ($errors->any()) File perlu dipilih ulang. @endif</div>
        @foreach ($attachErrors(['files', 'link_urls', 'link_url']) as $msg) <div class="wl-error">{{ $msg }}</div> @endforeach
    </div>
@endunless

{{-- Wajib melampirkan bukti atau tidak --}}
<div class="wl-field">
    <label class="wl-label">Wajib melampirkan bukti pengerjaan? <span class="req">*</span></label>
    <div class="wl-radio-group">
        <label class="wl-radio"><input type="radio" name="require_attachment" value="1" {{ $reqVal === '1' ? 'checked' : '' }}> Wajib ada lampiran</label>
        <label class="wl-radio"><input type="radio" name="require_attachment" value="0" {{ $reqVal === '0' ? 'checked' : '' }}> Lampiran opsional</label>
    </div>
    @error('require_attachment') <div class="wl-error">{{ $message }}</div> @enderror
</div>

@unless ($isEdit)
    @foreach ([['wl-ref-modal', 'Tambah tautan referensi'], ['wl-link-modal', 'Tambah tautan hasil pengerjaan']] as [$mid, $mtitle])
        <div class="wl-modal wl" id="{{ $mid }}">
            <div class="wl-modal-box" style="width: min(480px, 100%);">
                <div class="wl-modal-head">
                    <h5>{{ $mtitle }}</h5>
                    <button type="button" class="wl-modal-x" data-wl-close aria-label="Tutup">&times;</button>
                </div>
                <div class="wl-modal-body">
                    <div class="wl-field">
                        <label class="wl-label" for="{{ $mid }}-url">Alamat tautan <span class="req">*</span></label>
                        <input type="url" id="{{ $mid }}-url" class="wl-input" maxlength="500" placeholder="https://..." data-wl-modal-url>
                    </div>
                    <div class="wl-field">
                        <label class="wl-label" for="{{ $mid }}-label">Nama tampilan <small>(opsional)</small></label>
                        <input type="text" id="{{ $mid }}-label" class="wl-input" maxlength="120" data-wl-modal-label>
                    </div>
                    <div style="display: flex; gap: 8px; justify-content: flex-end;">
                        <button type="button" class="wl-btn" data-wl-close>Batal</button>
                        <button type="button" class="wl-btn wl-btn--primary" data-wl-modal-add>Tambahkan</button>
                    </div>
                </div>
            </div>
        </div>
    @endforeach
@endunless
