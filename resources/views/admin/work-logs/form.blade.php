@extends('layouts.master')

@php($isEdit = !is_null($task))
@php($isSelf = $isEdit && $task->is_self)

@section('css')
    <link href="{{ URL::asset('css/work-log.css') }}?v=32" rel="stylesheet" type="text/css" />
@endsection

@section('breadcrumb')
    <div class="col-sm-6">
        <h4 class="page-title text-left">{{ $isEdit ? 'Edit tugas' : 'Tambah tugas' }}</h4>
        <ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="/admin">{{ __('global.home') }}</a></li>
            <li class="breadcrumb-item"><a href="{{ route('work-logs.index') }}">Log Pekerjaan</a></li>
            <li class="breadcrumb-item active">{{ $isEdit ? 'Edit' : 'Tambah' }}</li>
        </ol>
    </div>
@endsection

@section('content')
    <div class="wl">
        <div class="wl-head">
            <div>
                <h2 class="wl-title">{{ $isEdit ? 'Edit tugas' : 'Tambah tugas baru' }}</h2>
                <p class="wl-sub">
                    @if ($isEdit)
                        @if ($isSelf)
                            Tugas ini dicatat sendiri oleh peserta. Anda dapat mengubah judul, deskripsi, dan tanggal mulai/selesainya. Setiap perubahan mengembalikan status peserta menjadi Belum.
                        @else
                            Tugas dapat diedit kapan saja, termasuk yang sudah lewat tenggat (tanggal selesai setelah hari ini menjadi tenggat). Setiap perubahan mengembalikan status seluruh peserta menjadi Belum.
                        @endif
                    @else
                        Isi detail pekerjaan, lalu pilih satu atau beberapa peserta magang yang akan mengerjakannya.
                    @endif
                </p>
            </div>
        </div>

        <form method="POST" enctype="multipart/form-data" data-wl-picker
            action="{{ $isEdit ? route('work-logs.update', $task) : route('work-logs.store') }}"
            @if ($isEdit) data-confirm="Menyimpan perubahan akan mengembalikan status semua peserta menjadi Belum. Lampiran mereka tetap tersimpan." data-confirm-title="Simpan perubahan?" data-confirm-ok="Ya, simpan" data-confirm-level="warning" data-confirm-tone="normal" @endif>
            @csrf
            @if ($isEdit) @method('PUT') @endif

            <div class="wl-card">
                <div class="wl-field">
                    <label class="wl-label" for="title">Judul tugas <span class="req">*</span></label>
                    <input type="text" id="title" name="title" class="wl-input" maxlength="150" required
                        value="{{ old('title', optional($task)->title) }}" placeholder="Contoh: Buat dokumentasi API">
                    @error('title') <div class="wl-error">{{ $message }}</div> @enderror
                </div>

                <div class="wl-field">
                    <label class="wl-label" for="description">Deskripsi <span class="req">*</span></label>
                    <textarea id="description" name="description" class="wl-textarea" maxlength="5000" required
                        placeholder="Jelaskan ruang lingkup dan hasil yang diharapkan.">{{ old('description', optional($task)->description) }}</textarea>
                    @error('description') <div class="wl-error">{{ $message }}</div> @enderror
                </div>

                <div class="wl-form-grid">
                    {{-- Tanggal mulai (bawaan hari ini, boleh sebelumnya) dan tanggal selesai: sama dengan form peserta.
                         Tanggal selesai setelah hari ini otomatis menjadi tenggat. --}}
                    <?php
                        $dateDaily = $isEdit && $task->isDaily(); // tugas harian yang dicatat peserta: tanggal tidak boleh melewati hari ini
                        $startVal = old('start_date', $isEdit ? $task->workedDate()->toDateString() : now()->toDateString());
                        $endVal = old('end_date', $isEdit ? optional($task->endDate() ?: $task->workedDate())->toDateString() : now()->toDateString());
                    ?>
                    <div class="wl-field">
                        <label class="wl-label" for="start_date">Tanggal mulai <span class="req">*</span></label>
                        <input type="date" id="start_date" name="start_date" class="wl-input" required data-wl-date-start
                            max="{{ now()->toDateString() }}" value="{{ $startVal }}">
                        @error('start_date') <div class="wl-error">{{ $message }}</div> @enderror
                    </div>
                    <div class="wl-field">
                        <label class="wl-label" for="end_date">Tanggal selesai <span class="req">*</span></label>
                        <input type="date" id="end_date" name="end_date" class="wl-input" required data-wl-date-end
                            @if ($dateDaily) max="{{ now()->toDateString() }}" @endif
                            min="{{ $startVal }}" value="{{ $endVal }}">
                        @error('end_date') <div class="wl-error">{{ $message }}</div> @enderror
                        @unless ($dateDaily)
                            <div class="wl-end-note" data-wl-end-note data-today="{{ now()->toDateString() }}" hidden><i class="mdi mdi-clock-alert-outline"></i> Tanggal selesai setelah hari ini menjadi tenggat tugas.</div>
                        @endunless
                    </div>
                    <div class="wl-field full">
                        <div class="wl-hint">Tanggal mulai otomatis hari ini dan bisa diubah ke tanggal sebelumnya.@unless ($dateDaily) Jika tanggal selesai diatur setelah hari ini, tanggal itu menjadi tenggat tugas. @endunless</div>
                    </div>

                    <div style="grid-column: 1 / -1;">
                        @if ($isEdit)
                            <div class="wl-field full">
                                <div class="wl-hint"><i class="mdi mdi-information-outline"></i> Referensi tugas ditambah atau dihapus langsung di halaman detail tugas.</div>
                            </div>
                        @endif
                        {{-- Lampiran referensi, lampiran hasil pengerjaan, dan wajib bukti: sama dengan form peserta. --}}
                        @unless ($isSelf)
                            @include('includes.work-attach-fields', ['isEdit' => $isEdit, 'requireDefault' => $isEdit ? ($task->require_attachment ? '1' : '0') : '0'])
                        @endunless
                    </div>
                </div>

                @if ($isSelf && ! $task->has_children)
                    <div class="wl-hint" style="margin-top: 6px;">Peserta pada tugas ini diatur sendiri oleh peserta (pembuat dan rekan kolaborasinya), sehingga tidak dapat diubah dari sini.</div>
                @else
                <hr class="wl-divider">

                    <div class="wl-section-head">
                        <div>
                            <h3 class="wl-section-title" style="margin-bottom: 4px;">Pilih peserta magang <span class="req" style="color: var(--cs-rose)">*</span></h3>
                            <div class="wl-sub">{{ $isEdit ? 'Centang untuk menambah peserta, hapus centang untuk mengeluarkan peserta dari tugas ini.' . ($isSelf ? ' Catatan progres (progres harian) peserta yang dikeluarkan tetap tersimpan.' : '') : 'Klik kartu untuk memilih peserta. Pekerjaan akan dibuat untuk setiap peserta terpilih.' }}</div>
                        </div>
                        <span class="wl-pill-count" data-wl-count>0 dipilih</span>
                    </div>

                    @if ($participants->isEmpty())
                        <div class="wl-empty">Tidak ada peserta magang{{ $isMentor ? ' di divisi Anda' : '' }}.</div>
                    @else
                        <div class="wl-field">
                            <input type="text" class="wl-input" data-wl-psearch placeholder="Cari nama, divisi, jurusan, atau kampus...">
                        </div>
                        <div class="pc-pick-grid" data-pc-pick data-logo="{{ asset('assets/images/logo-plnsc.png') }}">
                            @php($picked = array_map('intval', (array) old('participants', $currentIds ?? [])))
                            @foreach ($participants as $p)
                                @php($on = in_array($p->id, $picked, true))
                                {{-- Kartu people-card untuk mentor/admin: data lengkap (directoryCard(true)), tidak mengikuti centang pemilik kartu. --}}
                                <label class="pc-pick {{ $on ? 'is-selected' : '' }}"
                                    data-person="{{ json_encode($p->directoryCard(true), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}">
                                    <input type="checkbox" name="participants[]" value="{{ $p->id }}" {{ $on ? 'checked' : '' }}>
                                    <span class="pc-pick-card"><span class="pc-pick-fallback">{{ $p->name }}</span></span>
                                </label>
                            @endforeach
                        </div>
                    @endif
                    @error('participants') <div class="wl-error">{{ $message }}</div> @enderror
                @endif
            </div>

            <div style="display: flex; gap: 10px; justify-content: flex-end;">
                <a href="{{ $isEdit ? route('work-logs.show', $task) : route('work-logs.index') }}" class="wl-btn">Batal</a>
                <button type="submit" class="wl-btn wl-btn--primary">{{ $isEdit ? 'Simpan perubahan' : 'Buat tugas' }}</button>
            </div>
        </form>
    </div>

@endsection

@section('script')
    <script src="{{ URL::asset('js/work-log.js') }}?v=21"></script>
@endsection
