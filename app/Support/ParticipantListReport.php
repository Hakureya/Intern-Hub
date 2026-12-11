<?php

namespace App\Support;

use App\Models\User;
use Carbon\Carbon;

/**
 * Dokumen Word "Daftar Peserta Magang" (mengikuti templat Template_Peserta_Magang):
 * identitas perusahaan, judul, jumlah peserta, tabel (No, Nama, Jurusan, Periode Magang, Divisi, Status), dan catatan cetak.
 * Kolom yang disembunyikan di halaman Peserta Magang ikut tidak dicetak.
 */
class ParticipantListReport
{
    /** Kolom tabel (selain No): kunci => [judul, lebar DXA pada templat, rata]. */
    public const COLUMNS = [
        'name' => ['Nama', 1842, 'left'],
        'major' => ['Jurusan', 1985, 'center'],
        'period' => ['Periode Magang', 2882, 'center'],
        'division' => ['Divisi', 2126, 'left'],
        'status' => ['Status', 1134, 'left'],
    ];

    /** Lebar kolom No pada templat. */
    private const NO_WIDTH = 426;

    /** Aktif = hari ini berada di antara tanggal mulai dan tanggal selesai magang (sama dengan halaman Peserta Magang). */
    public static function isActiveIntern(User $u): bool
    {
        if (! $u->internship_start_date || ! $u->internship_end_date) {
            return false;
        }

        return Carbon::now()->between(
            Carbon::parse($u->internship_start_date)->startOfDay(),
            Carbon::parse($u->internship_end_date)->endOfDay()
        );
    }

    /** Teks periode sesuai templat: "dd/mm/yyyy – dd/mm/yyyy". */
    public static function periodText(User $u): string
    {
        if (! $u->internship_start_date || ! $u->internship_end_date) {
            return '-';
        }

        return Carbon::parse($u->internship_start_date)->format('d/m/Y') . ' – ' . Carbon::parse($u->internship_end_date)->format('d/m/Y');
    }

    /** Satu baris data peserta, berkunci sesuai COLUMNS. */
    public static function row(User $u): array
    {
        $dash = function ($v) {
            return filled($v) ? (string) $v : '-';
        };

        return [
            'name' => $dash($u->name),
            'major' => $dash($u->major),
            'period' => self::periodText($u),
            'division' => $dash(optional($u->division)->name),
            'status' => self::isActiveIntern($u) ? 'Aktif' : 'Tidak Aktif',
        ];
    }

    /**
     * @param array  $rows      keluaran row() per peserta (sudah berurutan)
     * @param array  $cols      kunci kolom yang dicetak (subset COLUMNS, urutan tetap mengikuti COLUMNS)
     * @param string $printedAt contoh "27 November 2026, 08:53"
     */
    public static function render(array $rows, array $cols, string $printedAt, string $path): void
    {
        $cols = array_values(array_filter(array_keys(self::COLUMNS), function ($k) use ($cols) {
            return in_array($k, $cols, true);
        }));
        if (! $cols) {
            $cols = array_keys(self::COLUMNS);
        }

        // Lebar kolom: proporsional terhadap templat, total sama dengan lebar tabel templat (10395).
        $total = self::NO_WIDTH;
        foreach (self::COLUMNS as $c) {
            $total += $c[1];
        }
        $dataTotal = 0;
        foreach ($cols as $k) {
            $dataTotal += self::COLUMNS[$k][1];
        }
        $avail = $total - self::NO_WIDTH;
        $widths = [self::NO_WIDTH];
        foreach ($cols as $k) {
            $widths[] = (int) floor($avail * self::COLUMNS[$k][1] / $dataTotal);
        }
        $widths[count($widths) - 1] += $total - array_sum($widths); // sisa pembulatan ke kolom terakhir

        $doc = new DocxBuilder('Roboto', 16);
        $doc->paragraph('PT. PRIMA LAYANAN NIAGA SUKU CADANG (PLNSC)');
        $doc->spacer(160);
        $doc->paragraph(['text' => 'DAFTAR PESERTA MAGANG DI PT PLN SUKU CADANG', 'b' => true, 'sz' => 20, 'align' => 'center']);
        $doc->spacer(120);
        $doc->paragraph('Total Peserta: ' . count($rows));
        $doc->spacer(120);

        $head = ['No'];
        foreach ($cols as $k) {
            $head[] = self::COLUMNS[$k][0];
        }
        $table = [['header' => true, 'cells' => $head]];

        foreach ($rows as $i => $row) {
            $cells = [['text' => (string) ($i + 1), 'align' => 'center', 'valign' => 'center']];
            foreach ($cols as $k) {
                $cells[] = ['text' => (string) $row[$k], 'align' => self::COLUMNS[$k][2], 'valign' => 'center'];
            }
            $table[] = ['cells' => $cells];
        }
        if (! $rows) {
            $table[] = ['cells' => [['text' => 'Tidak ada peserta.', 'span' => count($widths), 'align' => 'center']]];
        }

        $doc->table($widths, $table);

        $doc->spacer(200);
        $doc->paragraph(['text' => 'Dokumen ini dicetak otomatis oleh Sistem Pengelolaan Magang PT PLNSC pada ' . $printedAt, 'i' => true, 'sz' => 14, 'color' => '595959', 'after' => 240]);

        $doc->save($path);
    }
}
