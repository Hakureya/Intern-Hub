<?php

namespace App\Http\Controllers;

use App\Models\Division;
use App\Models\Mentor;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use App\Models\Attendance;
use App\Models\Leave;
use App\Models\MonthlyReport;
use App\Models\FinalReport;
use App\Models\AbsenceRequest;
use App\Models\AttendanceDraftDocument;
use App\Exports\UsersDetailExport;
use Maatwebsite\Excel\Facades\Excel;
use App\Support\ParticipantListReport;

/**
 * Daftar dan detail peserta magang (hanya baca).
 * Membuat, mengubah, dan menghapus peserta dilakukan lewat akun di Manajemen Akun,
 * karena peserta adalah akun di tabel users.
 */
class UserController extends Controller
{
    public function index()
    {
        $users = User::peserta()->inScope()->with('division')->get();

        return view('admin.users')->with(['users' => $users]);
    }

    /** Alamat /users/{nama} dicari hanya di antara peserta (akun berperan "user"). */
    public function show(string $name)
    {
        $user = User::peserta()->inScope()->where((new User)->getRouteKeyName(), $name)->firstOrFail();

        $stats = [
            'attendance_count' => Attendance::where('user_id', $user->id)->count(),
            'leave_count' => Leave::where('user_id', $user->id)->count(),
            'absence_request_count' => AbsenceRequest::where('user_id', $user->id)->count(),
            'monthly_report_count' => MonthlyReport::where('user_id', $user->id)->count(),
            'final_report_count' => FinalReport::where('user_id', $user->id)->count(),
            'draft_document_count' => AttendanceDraftDocument::where('user_id', $user->id)->count(),
        ];

        return view('admin.user-show', compact('user', 'stats'));
    }

    /** Form ubah informasi peserta (khusus admin). */
    public function edit(string $name)
    {
        $user = $this->findPeserta($name);

        return view('admin.user-edit', [
            'user' => $user,
            'divisions' => Division::orderBy('name')->get(),
            'mentors' => Mentor::orderBy('name')->get(),
        ]);
    }

    public function update(Request $request, string $name)
    {
        $user = $this->findPeserta($name);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            'phone_number' => ['required', 'string', 'max:25'],
            'birth_date' => ['nullable', 'date'],
            'address' => ['nullable', 'string', 'max:500'],
            'institution' => ['nullable', 'string', 'max:255'],
            'major' => ['required', 'string', 'max:255'],
            'division_id' => ['nullable', 'exists:divisions,id'],
            'mentor_id' => ['nullable', 'exists:mentors,id'],
            'internship_start_date' => ['nullable', 'date'],
            'internship_end_date' => ['nullable', 'date', 'after_or_equal:internship_start_date'],
            'emergency_contact_name' => ['nullable', 'string', 'max:255'],
            'emergency_contact_phone' => ['nullable', 'string', 'max:25'],
            'emergency_contact_relation' => ['nullable', 'string', 'max:255'],
            'bank_name' => ['nullable', 'string', 'max:255'],
            'bank_account_number' => ['nullable', 'string', 'max:50'],
        ], [
            'required' => ':attribute wajib diisi.',
            'email' => 'Format :attribute tidak valid.',
            'unique' => ':attribute sudah digunakan akun lain.',
            'max' => ':attribute terlalu panjang (maksimal :max karakter).',
            'date' => ':attribute bukan tanggal yang valid.',
            'exists' => ':attribute yang dipilih tidak valid.',
            'after_or_equal' => ':attribute tidak boleh lebih awal dari tanggal mulai.',
        ], [
            'name' => 'Nama',
            'email' => 'Email',
            'phone_number' => 'Nomor HP',
            'birth_date' => 'Tanggal lahir',
            'address' => 'Alamat',
            'institution' => 'Asal kampus',
            'major' => 'Jurusan',
            'division_id' => 'Divisi',
            'mentor_id' => 'Mentor',
            'internship_start_date' => 'Tanggal mulai magang',
            'internship_end_date' => 'Tanggal selesai magang',
            'emergency_contact_name' => 'Nama kontak darurat',
            'emergency_contact_phone' => 'Telepon kontak darurat',
            'emergency_contact_relation' => 'Hubungan kontak darurat',
            'bank_name' => 'Nama bank',
            'bank_account_number' => 'Nomor rekening',
        ]);

        // Mentor harus berada di divisi yang dipilih; bila kosong, ikut mentor pertama divisi itu.
        $mentorId = $data['mentor_id'] ?? null;
        if ($mentorId && ! empty($data['division_id'])) {
            $mentor = Mentor::find($mentorId);
            if ($mentor && (int) $mentor->division_id !== (int) $data['division_id']) {
                return back()->withErrors(['mentor_id' => 'Mentor tidak berada di divisi yang dipilih.'])->withInput();
            }
        }
        if (! $mentorId && ! empty($data['division_id'])) {
            $mentorId = Mentor::where('division_id', $data['division_id'])->orderBy('name')->value('id');
        }
        $data['mentor_id'] = $mentorId ?: null;

        $user->forceFill($data)->save();

        flash()->success('Berhasil', 'Informasi ' . $user->name . ' berhasil diperbarui.');

        return redirect()->route('users.show', $user->name);
    }

    private function findPeserta(string $name): User
    {
        return User::peserta()->inScope()->where((new User)->getRouteKeyName(), $name)->firstOrFail();
    }

    /**
     * Ekspor daftar peserta ke dokumen Word (.docx) mengikuti templat Daftar Peserta Magang.
     * Baris dan kolom mengikuti tampilan tabel saat ini (pencarian, filter status, urutan, kolom yang ditampilkan):
     * halaman mengirim id peserta berurutan dan kunci kolom. Mentor hanya bisa mengekspor peserta divisinya (inScope).
     */
    public function exportWord(Request $request)
    {
        $data = $request->validate([
            'ids' => ['nullable', 'array', 'max:5000'],
            'ids.*' => ['integer'],
            'cols' => ['nullable', 'array'],
            'cols.*' => ['string', \Illuminate\Validation\Rule::in(array_keys(ParticipantListReport::COLUMNS))],
        ]);

        $ids = array_values(array_unique(array_map('intval', $data['ids'] ?? [])));
        $users = $ids
            ? User::peserta()->inScope()->with('division')->whereIn('users.id', $ids)->get()->keyBy('id')
            : collect();

        $rows = [];
        foreach ($ids as $id) { // pertahankan urutan tabel di layar
            if ($users->has($id)) {
                $rows[] = ParticipantListReport::row($users[$id]);
            }
        }

        $tmp = tempnam(sys_get_temp_dir(), 'plx');
        try {
            ParticipantListReport::render($rows, $data['cols'] ?? [], now()->locale('id')->translatedFormat('d F Y, H:i'), $tmp);
        } catch (\Throwable $e) {
            @unlink($tmp);
            report($e);

            return back()->withErrors(['export' => 'Dokumen gagal dibuat. Pastikan ekstensi zip PHP aktif di server.']);
        }

        return response()->download($tmp, 'peserta-magang-' . now()->format('Ymd-His') . '.docx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        ])->deleteFileAfterSend(true);
    }

    public function exportDetail()
    {
        return Excel::download(
            new UsersDetailExport,
            'peserta-magang-detail-' . now()->format('Ymd-His') . '.xlsx'
        );
    }
}
