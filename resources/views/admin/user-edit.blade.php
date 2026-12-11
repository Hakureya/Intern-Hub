@extends('layouts.master')

@section('css')
    <style>
        .edit-card { border-radius: 16px; border: 1px solid #d9e7ef; box-shadow: 0 16px 32px rgba(15, 23, 42, .06); overflow: hidden; }
        .edit-card .card-body { padding: 24px; }
        .edit-section { font-weight: 700; color: #2c3243; margin: 6px 0 14px; padding-bottom: 8px; border-bottom: 1px dashed #d9e7ef; }
        .edit-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 0 20px; }
        .edit-grid .full { grid-column: 1 / -1; }
        .edit-card label { font-size: 12px; font-weight: 700; color: #4b5563; text-transform: uppercase; letter-spacing: .04em; margin-bottom: 4px; }
        .edit-card .req { color: #c0566f; }
        .edit-card .form-control { border-radius: 10px; border-color: #d9e7ef; }
        .edit-card .form-control:focus { border-color: #2f7fbc; box-shadow: 0 0 0 3px rgba(47, 127, 188, .15); }
        .edit-card .form-control.is-invalid { border-color: #c0566f; }
        .edit-actions { display: flex; gap: 10px; justify-content: flex-end; margin-top: 8px; padding-top: 16px; border-top: 1px solid #eef2f5; }
        @media (max-width: 991px) { .edit-grid { grid-template-columns: 1fr; } }
    </style>
@endsection

@section('breadcrumb')
    <div class="col-sm-6">
        <h4 class="page-title text-left">Edit Informasi Peserta</h4>
        <ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="/admin">{{ __('global.home') }}</a></li>
            <li class="breadcrumb-item"><a href="{{ route('users.index') }}">{{ __('global.users') }}</a></li>
            <li class="breadcrumb-item"><a href="{{ route('users.show', $user->name) }}">Detail</a></li>
            <li class="breadcrumb-item active">Edit</li>
        </ol>
    </div>
@endsection

@section('button')
    <a href="{{ route('users.show', $user->name) }}" class="btn btn-secondary btn-sm btn-flat">
        <i class="mdi mdi-arrow-left mr-2"></i>Kembali
    </a>
@endsection


@section('content')
@php
    $dateVal = function ($v) { return $v ? \Carbon\Carbon::parse($v)->toDateString() : ''; };
    $field = function ($key) use ($user, $dateVal) {
        $current = in_array($key, ['birth_date', 'internship_start_date', 'internship_end_date'], true)
            ? $dateVal($user->{$key}) : $user->{$key};
        return old($key, $current);
    };
@endphp
    @include('includes.flash')

    @if ($errors->any())
        <div class="alert alert-danger">
            <ul class="mb-0">
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <div class="row">
        <div class="col-12">
            <div class="card edit-card mb-4">
                <div class="card-body">
                    <form method="POST" action="{{ route('users.update', $user->name) }}"
                        data-confirm="Simpan perubahan informasi {{ $user->name }}?" data-confirm-title="Simpan perubahan?"
                        data-confirm-ok="Ya, simpan" data-confirm-tone="normal">
                        @csrf
                        @method('PATCH')

                        <h6 class="edit-section">Data Profil</h6>
                        <div class="edit-grid">
                            <div class="form-group">
                                <label for="name">Nama <span class="req">*</span></label>
                                <input type="text" id="name" name="name" maxlength="255" required
                                    class="form-control @error('name') is-invalid @enderror" value="{{ $field('name') }}">
                            </div>
                            <div class="form-group">
                                <label for="email">Email <span class="req">*</span></label>
                                <input type="email" id="email" name="email" maxlength="255" required
                                    class="form-control @error('email') is-invalid @enderror" value="{{ $field('email') }}">
                            </div>
                            <div class="form-group">
                                <label for="phone_number">Nomor HP <span class="req">*</span></label>
                                <input type="text" id="phone_number" name="phone_number" maxlength="25" required
                                    class="form-control @error('phone_number') is-invalid @enderror" value="{{ $field('phone_number') }}">
                            </div>
                            <div class="form-group">
                                <label for="birth_date">Tanggal Lahir</label>
                                <input type="date" id="birth_date" name="birth_date"
                                    class="form-control @error('birth_date') is-invalid @enderror" value="{{ $field('birth_date') }}">
                            </div>
                            <div class="form-group">
                                <label for="institution">Asal Kampus</label>
                                <input type="text" id="institution" name="institution" maxlength="255"
                                    class="form-control @error('institution') is-invalid @enderror" value="{{ $field('institution') }}">
                            </div>
                            <div class="form-group">
                                <label for="major">Jurusan <span class="req">*</span></label>
                                <input type="text" id="major" name="major" maxlength="255" required
                                    class="form-control @error('major') is-invalid @enderror" value="{{ $field('major') }}">
                            </div>
                            <div class="form-group full">
                                <label for="address">Alamat</label>
                                <textarea id="address" name="address" rows="2" maxlength="500"
                                    class="form-control @error('address') is-invalid @enderror">{{ $field('address') }}</textarea>
                            </div>
                        </div>

                        <h6 class="edit-section mt-3">Penempatan &amp; Periode Magang</h6>
                        <div class="edit-grid">
                            <div class="form-group">
                                <label for="division_id">Divisi</label>
                                <select id="division_id" name="division_id" class="form-control @error('division_id') is-invalid @enderror">
                                    <option value="">- Pilih divisi -</option>
                                    @foreach ($divisions as $division)
                                        <option value="{{ $division->id }}" {{ (string) $field('division_id') === (string) $division->id ? 'selected' : '' }}>{{ $division->name }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="form-group">
                                <label for="mentor_id">Mentor</label>
                                <select id="mentor_id" name="mentor_id" class="form-control @error('mentor_id') is-invalid @enderror">
                                    <option value="">- Otomatis (mentor divisi) -</option>
                                    @foreach ($mentors as $mentor)
                                        <option value="{{ $mentor->id }}" data-division="{{ $mentor->division_id }}"
                                            {{ (string) $field('mentor_id') === (string) $mentor->id ? 'selected' : '' }}>{{ $mentor->name }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="form-group">
                                <label for="internship_start_date">Tanggal Mulai Magang</label>
                                <input type="date" id="internship_start_date" name="internship_start_date"
                                    class="form-control @error('internship_start_date') is-invalid @enderror" value="{{ $field('internship_start_date') }}">
                            </div>
                            <div class="form-group">
                                <label for="internship_end_date">Tanggal Selesai Magang</label>
                                <input type="date" id="internship_end_date" name="internship_end_date"
                                    class="form-control @error('internship_end_date') is-invalid @enderror" value="{{ $field('internship_end_date') }}">
                            </div>
                        </div>

                        <h6 class="edit-section mt-3">Kontak Darurat</h6>
                        <div class="edit-grid">
                            <div class="form-group">
                                <label for="emergency_contact_name">Nama</label>
                                <input type="text" id="emergency_contact_name" name="emergency_contact_name" maxlength="255"
                                    class="form-control @error('emergency_contact_name') is-invalid @enderror" value="{{ $field('emergency_contact_name') }}">
                            </div>
                            <div class="form-group">
                                <label for="emergency_contact_phone">Nomor HP</label>
                                <input type="text" id="emergency_contact_phone" name="emergency_contact_phone" maxlength="25"
                                    class="form-control @error('emergency_contact_phone') is-invalid @enderror" value="{{ $field('emergency_contact_phone') }}">
                            </div>
                            <div class="form-group">
                                <label for="emergency_contact_relation">Hubungan</label>
                                <input type="text" id="emergency_contact_relation" name="emergency_contact_relation" maxlength="255"
                                    class="form-control @error('emergency_contact_relation') is-invalid @enderror" value="{{ $field('emergency_contact_relation') }}">
                            </div>
                        </div>

                        <h6 class="edit-section mt-3">Data Bank</h6>
                        <div class="edit-grid">
                            <div class="form-group">
                                <label for="bank_name">Nama Bank</label>
                                <input type="text" id="bank_name" name="bank_name" maxlength="255"
                                    class="form-control @error('bank_name') is-invalid @enderror" value="{{ $field('bank_name') }}">
                            </div>
                            <div class="form-group">
                                <label for="bank_account_number">Nomor Rekening</label>
                                <input type="text" id="bank_account_number" name="bank_account_number" maxlength="50" inputmode="numeric"
                                    class="form-control @error('bank_account_number') is-invalid @enderror" value="{{ $field('bank_account_number') }}">
                            </div>
                        </div>

                        <div class="edit-actions">
                            <a href="{{ route('users.show', $user->name) }}" class="btn btn-light btn-flat">Batal</a>
                            <button type="submit" class="btn btn-primary btn-flat"><i class="mdi mdi-content-save mr-1"></i>Simpan Perubahan</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>
@endsection

@section('script')
    <script>
        $(function() {
            var $div = $('#division_id'), $mentor = $('#mentor_id'), $end = $('#internship_end_date'), $start = $('#internship_start_date');

            // Mentor hanya yang berada di divisi terpilih
            function filterMentors() {
                var div = $div.val();
                $mentor.find('option[data-division]').each(function() {
                    var ok = !div || String($(this).data('division')) === String(div);
                    $(this).prop('hidden', !ok).prop('disabled', !ok);
                });
                var sel = $mentor.find('option:selected');
                if (sel.data('division') !== undefined && div && String(sel.data('division')) !== String(div)) {
                    $mentor.val('');
                }
            }
            $div.on('change', filterMentors);
            filterMentors();

            // Tanggal selesai tidak boleh lebih awal dari tanggal mulai
            function syncDates() { $end.attr('min', $start.val() || ''); }
            $start.on('change', syncDates);
            syncDates();
        });
    </script>
@endsection
