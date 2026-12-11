<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Models\WorkTask;
use App\Support\WorkLogReport;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use ZipArchive;

/** Export hasil pekerjaan peserta ke dokumen Word oleh admin & mentor (mentor hanya divisinya). */
class WorkLogExportController extends Controller
{
    public function export(Request $request)
    {
        $viewer = auth()->user();

        $data = $request->validate([
            'scope' => 'required|in:one,all',
            'user_id' => 'required_if:scope,one|nullable|integer',
            'type' => 'required|in:project,daily,both',
            'period' => 'required|in:day,week,month',
            'categories' => 'required_unless:type,project|nullable|array',
            'categories.*' => 'string|max:100',
        ], [
            'scope.required' => 'Pilih peserta yang ingin diexport.',
            'user_id.required_if' => 'Pilih peserta magang.',
            'type.required' => 'Pilih jenis tugas yang ingin diexport.',
            'period.required' => 'Pilih format tanggal export.',
            'categories.required' => 'Pilih minimal satu kategori.',
        ]);

        // Mentor hanya boleh mengekspor peserta divisinya (dibatasi inScope).
        $participants = User::peserta()->inScope($viewer)->with(['division', 'mentor'])->orderByName()->get();

        if ($data['scope'] === 'one') {
            $participants = $participants->where('id', (int) $data['user_id'])->values();
            if ($participants->isEmpty()) {
                return back()->withInput()->withErrors(['export' => 'Peserta tidak ditemukan atau bukan peserta divisi Anda.']);
            }
        }

        $types = $data['type'] === 'both' ? [WorkTask::TYPE_PROJECT, WorkTask::TYPE_DAILY] : [$data['type']];
        $categories = array_values(array_unique($data['categories'] ?? []));

        $files = []; // [nama file => path sementara]
        $cleanup = function () use (&$files) {
            foreach ($files as $path) {
                @unlink($path);
            }
        };

        try {
            foreach ($participants as $user) {
                $items = WorkLogReport::collect($user, $types, $categories);
                if (! $items) {
                    continue; // peserta tanpa pekerjaan selesai dilewati
                }

                $tmp = tempnam(sys_get_temp_dir(), 'wlx');
                WorkLogReport::render($this->meta($user, $data, $types), $items, $tmp);

                $name = 'Log_Pekerjaan_' . Str::slug($user->name, '_') . '_' . $data['period'];
                if (isset($files[$name . '.docx'])) {
                    $name .= '_' . $user->id;
                }
                $files[$name . '.docx'] = $tmp;
            }
        } catch (\Throwable $e) {
            $cleanup();
            report($e);

            return back()->withInput()->withErrors(['export' => 'Dokumen gagal dibuat. Pastikan ekstensi zip PHP aktif di server.']);
        }

        if (! $files) {
            return back()->withInput()->withErrors([
                'export' => 'Tidak ada pekerjaan berstatus selesai pada peserta, jenis tugas, dan kategori yang dipilih.',
            ]);
        }

        $docx = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';

        // Satu peserta -> langsung .docx
        if (count($files) === 1) {
            $name = array_key_first($files);
            $path = $files[$name];

            return response()->download($path, $name, ['Content-Type' => $docx])->deleteFileAfterSend(true);
        }

        // Banyak peserta -> ZIP berisi satu dokumen per peserta
        $zipPath = tempnam(sys_get_temp_dir(), 'wlz');
        $zip = new ZipArchive();
        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            $cleanup();
            @unlink($zipPath);

            return back()->withInput()->withErrors(['export' => 'Arsip ZIP gagal dibuat. Pastikan ekstensi zip PHP aktif di server.']);
        }
        foreach ($files as $name => $path) {
            $zip->addFile($path, $name);
        }
        $zip->close();
        $cleanup(); // ZipArchive sudah membaca file saat close()

        $label = $viewer->isMentor() ? optional($viewer->division)->name : 'Semua_Peserta';
        $zipName = 'Log_Pekerjaan_' . Str::slug((string) ($label ?: 'Semua_Peserta'), '_') . '_' . $data['period'] . '.zip';

        return response()->download($zipPath, $zipName, ['Content-Type' => 'application/zip'])->deleteFileAfterSend(true);
    }

    private function meta(User $user, array $data, array $types): array
    {
        return [
            'name' => $user->name,
            'institution' => $user->institution,
            'division' => optional($user->division)->name,
            'mentor' => optional($user->mentor)->name,
            'kind' => WorkLogReport::PERIODS[$data['period']],
            'period' => $data['period'],
            'typeLabel' => WorkLogReport::TYPES[$data['type']],
            'types' => $types,
            'internship' => $this->internshipPeriod($user),
            'printedAt' => now()->locale('id')->translatedFormat('d F Y, H:i'),
        ];
    }

    private function internshipPeriod(User $user): ?string
    {
        if (! $user->internship_start_date && ! $user->internship_end_date) {
            return null;
        }
        $fmt = function ($d) {
            return $d ? \Carbon\Carbon::parse($d)->format('d/m/Y') : '?';
        };

        return $fmt($user->internship_start_date) . ' – ' . $fmt($user->internship_end_date);
    }
}
