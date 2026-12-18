@extends('layouts.master-blank')

@php($isEdit = !is_null($task))
@php($kind = $kind ?? 'record')
@php($childrenInit = $isEdit ? (bool) $task->has_children : (string) old('has_children', $kind === 'children' ? '1' : '0') === '1')

@section('css')
    <link href="{{ URL::asset('css/cerah-portal.css') }}?v=2" rel="stylesheet" type="text/css" />
    <link href="{{ URL::asset('css/work-log.css') }}?v=32" rel="stylesheet" type="text/css" />
@endsection

@section('content')
@include('layouts.user-navbar', ['active' => 'worklog'])

<div class="home-wrap">
    <div class="home-shell wl">
        <div class="wl-head">
            <div>
                <h2 class="wl-title">{{ $isEdit ? 'Edit tugas' : ($type === 'daily' ? 'Tambah tugas harian' : 'Tambah tugas proyek') }}</h2>
                <p class="wl-sub">
                    {{ $isEdit ? 'Tugas hanya bisa diedit sebelum tenggat. Pembuat tugas dan rekan kolaborasi sama-sama bisa mengeditnya.' : 'Catat pekerjaan yang sudah kamu kerjakan. Mentor akan memeriksanya.' }}
                </p>
            </div>
        </div>

        <form method="POST" enctype="multipart/form-data" data-wl-picker
            action="{{ $isEdit ? route('user.work-logs.update', $task) : route('user.work-logs.store') }}"
            @if ($isEdit) data-confirm="Menyimpan perubahan akan mengembalikan status menjadi Belum. Lampiranmu tetap tersimpan." data-confirm-title="Simpan perubahan?" data-confirm-ok="Ya, simpan" data-confirm-level="warning" data-confirm-tone="normal" @endif>
            @csrf
            @if ($isEdit) @method('PUT') @endif
            <input type="hidden" name="type" value="{{ $type }}">

            <div class="wl-card">
                @if ($type === 'daily')
                    @php($me = auth()->user())
                    @include('includes.work-daily-fields', [
                        'task' => $task, 'isEdit' => $isEdit, 'categoryGroups' => ['-' => $categories], 'categoryRequired' => false, 'kind' => $kind,
                        'startLimit' => $me->internship_start_date ? \Carbon\Carbon::parse($me->internship_start_date) : null,
                    ])
                @else
                <div class="wl-field">
                    <label class="wl-label" for="title">Judul tugas <span class="req">*</span></label>
                    <input type="text" id="title" name="title" class="wl-input" maxlength="150" required
                        value="{{ old('title', optional($task)->title) }}" placeholder="Contoh: Rekap data inventaris">
                    @error('title') <div class="wl-error">{{ $message }}</div> @enderror
                </div>

                <div class="wl-field">
                    <label class="wl-label" for="description">Deskripsi <span class="req">*</span></label>
                    <textarea id="description" name="description" class="wl-textarea" maxlength="5000" required
                        placeholder="Jelaskan pekerjaan yang kamu lakukan.">{{ old('description', optional($task)->description) }}</textarea>
                    @error('description') <div class="wl-error">{{ $message }}</div> @enderror
                </div>

                @if (!$isEdit || $task->is_self)
                    @php($startLimit = ($me = auth()->user())->internship_start_date ? \Carbon\Carbon::parse($me->internship_start_date) : null)
                    @php($defaultStart = optional($isEdit ? $task->workedDate() : now())->toDateString())
                    @php($defaultEnd = $isEdit ? optional($task->endDate() ?: $task->workedDate())->toDateString() : now()->toDateString())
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
                                min="{{ old('start_date', $defaultStart) }}"
                                value="{{ old('end_date', $defaultEnd) }}">
                            @error('end_date') <div class="wl-error">{{ $message }}</div> @enderror
                            <div class="wl-end-note" data-wl-end-note data-today="{{ now()->toDateString() }}" hidden><i class="mdi mdi-clock-alert-outline"></i> Tanggal selesai setelah hari ini menjadi tenggat tugas.</div>
                        </div>
                        <div class="wl-hint full" style="grid-column: 1 / -1; margin-top: -6px;">Tanggal mulai otomatis hari ini dan bisa diubah ke tanggal sebelumnya. Jika tanggal selesai diatur setelah hari ini, tanggal itu menjadi tenggat dan tugas diajukan setelah selesai dikerjakan.</div>
                    </div>
                @endif

                @endif

                @if ($isEdit)
                    <div class="wl-note">Setiap perubahan mengembalikan status menjadi <b>Belum</b>. Lampiran yang sudah ada tetap tersimpan;
                        kelola lampiran dan ajukan tandai selesai lagi dari halaman detail.</div>
                @endif

                {{-- Lampiran referensi tugas, lampiran hasil pengerjaan, dan wajib melampirkan bukti (sama dengan form mentor). --}}
                @include('includes.work-attach-fields', ['isEdit' => $isEdit, 'requireDefault' => $isEdit ? ($task->require_attachment ? '1' : '0') : '0'])

                @if (!$isEdit)
                <div @if ($type === 'daily') data-children-only @if (! $childrenInit) hidden @endif @endif>
                    <hr class="wl-divider">
                    <div class="wl-section-head">
                        <div>
                            <h3 class="wl-section-title" style="margin-bottom: 4px;">Dikerjakan bersama <small style="font-weight: 500; color: var(--cs-soft);">(opsional)</small></h3>
                            <div class="wl-sub">
                                Pilih teman satu divisi. Mereka akan menerima permintaan untuk mengonfirmasi.
                                @if ($type === 'daily') Setelah menerima, tiap teman mencatat progres hariannya sendiri (boleh untuk tanggal sebelum bergabung) dan Total selesai dijumlahkan. @endif
                            </div>
                        </div>
                        <span class="wl-pill-count" data-wl-count>0 dipilih</span>
                    </div>

                    @if ($partners->isEmpty())
                        <div class="wl-empty">Belum ada teman satu divisi yang bisa dipilih.</div>
                    @else
                        <div class="pc-pick-grid" data-pc-pick data-logo="{{ asset('assets/images/logo-plnsc.png') }}">
                            @php($picked = array_map('intval', (array) old('partners', [])))
                            @foreach ($partners as $p)
                                @php($on = in_array($p->id, $picked, true))
                                {{-- Kartu dari User::directoryCard(): hanya isian yang diizinkan pemiliknya yang ikut dikirim. --}}
                                <label class="pc-pick {{ $on ? 'is-selected' : '' }}"
                                    data-person="{{ json_encode($p->directoryCard(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}">
                                    <input type="checkbox" name="partners[]" value="{{ $p->id }}" {{ $on ? 'checked' : '' }}>
                                    <span class="pc-pick-card"><span class="pc-pick-fallback">{{ $p->name }}</span></span>
                                </label>
                            @endforeach
                        </div>
                    @endif
                    @error('partners') <div class="wl-error">{{ $message }}</div> @enderror
                </div>
                @endif
            </div>

            <div style="display: flex; gap: 10px; justify-content: flex-end;">
                <a href="{{ $isEdit ? route('user.work-logs.show', $task) : route('user.work-logs.index', ['type' => $type]) }}" class="wl-btn">Batal</a>
                <button type="submit" class="wl-btn wl-btn--primary"
                    @if (!$isEdit && $type === 'daily') data-submit-label data-label-children="Buat tugas" data-label-record="Kirim untuk disetujui" @endif
                    @if (!$isEdit && $type !== 'daily') data-project-submit data-label-future="Buat tugas" data-label-past="Kirim untuk disetujui" @endif>{{ $isEdit ? 'Simpan perubahan' : ($type === 'daily' ? ($childrenInit ? 'Buat tugas' : 'Kirim untuk disetujui') : 'Kirim untuk disetujui') }}</button>
            </div>
        </form>
    </div>
</div>

@endsection

@section('script')
    <script src="{{ URL::asset('js/work-log.js') }}?v=21"></script>
@endsection
