<?php

namespace App\Services;

use App\Models\DownloadedLegalDecision;
use App\Models\LegalDecisionDownloadFailure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use XMLWriter;
use ZipArchive;

/**
 * Rekap Excel status unduhan Putusan MA per halaman portal (dari cache halaman Putusan MA langsung, tanpa request ke portal).
 */
class LegalDecisionRecapExporter
{
    /** Portal MA hanya bisa dinavigasi sampai halaman ini. */
    private const MAX_PAGE = 499;

    private const PER_PAGE = 20;

    public function __construct(private LegalDecisionPdfService $pdfService) {}

    /**
     * @param  array{kategori?: string, peradilan?: string, periode?: string, tahun?: mixed}  $filters
     * @param  Collection<int, object>  $userStats  baris rekap pengunduh yang boleh dilihat user (dari buildRecapStats)
     */
    public function download(array $filters, Collection $userStats, string $userPeriodLabel): BinaryFileResponse
    {
        ['pages' => $pages, 'details' => $details] = $this->collect($filters);

        $summary = [
            ['Filter', $this->filterLabel($filters)],
            ['Dibuat', now()->format('Y-m-d H:i:s')],
            ['Halaman ter-cache', (string) collect($pages)->where(3, '!=', '')->count()],
            ['Total putusan (halaman ter-cache)', (string) count($details)],
            ['Sudah di-download', (string) collect($details)->filter(fn (array $row): bool => str_starts_with($row[2], 'Sudah'))->count()],
            ['Belum di-download', (string) collect($details)->where(2, 'Belum')->count()],
            ['Periode rekap pengunduh', $userPeriodLabel],
            ['Catatan', 'Data diambil dari halaman Putusan MA (langsung) yang sudah pernah dibuka/ter-cache. Halaman "Belum ter-cache" perlu dibuka dulu agar ikut terekap.'],
        ];

        return $this->writeWorkbook('rekap-putusan-ma-'.now()->format('Ymd-His').'.xlsx', [
            ['name' => 'Rekap Direktori', 'header' => ['Direktori', 'Total di Portal MA', 'Bisa Diakses (maks '.number_format(self::MAX_PAGE * self::PER_PAGE, 0, ',', '.').')', 'Tercatat Di-download', 'PDF Tersedia', 'Antrian', 'PDF Tidak Ada', 'Belum Di-download', 'Persentase', 'Status'], 'rows' => $this->directoryRecap($filters), 'widths' => [32, 20, 24, 22, 15, 11, 16, 20, 13, 14]],
            ['name' => 'Rekap Pengunduh', 'header' => ['Nama', 'Email', 'Berhasil', 'Gagal', 'Total', 'Antrian', 'Diunduh Ulang', 'Berhasil (Jam Ini)', 'Gagal (Jam Ini)', 'Rata-rata / Menit'], 'rows' => $this->userRecap($userStats), 'widths' => [24, 30, 12, 10, 12, 10, 14, 17, 15, 17]],
            ['name' => 'Pengunduh per Direktori', 'header' => ['Nama', 'Direktori', 'Klasifikasi', 'Berhasil', 'PDF Tidak Ada', 'Total'], 'rows' => $this->userDirectoryRecap($userStats), 'widths' => [24, 26, 50, 12, 12, 12]],
            ['name' => 'Ringkasan', 'header' => ['Keterangan', 'Nilai'], 'rows' => $summary, 'widths' => [36, 100]],
            ['name' => 'Rekap per Halaman', 'header' => ['Halaman', 'Jumlah Putusan', 'Sudah', 'Belum', 'Status Halaman'], 'rows' => $pages, 'widths' => [10, 16, 10, 10, 24]],
            ['name' => 'Detail', 'header' => ['Halaman', 'No', 'Status', 'Nomor / Judul', 'Pengadilan', 'Klasifikasi', 'Tgl Register', 'Tgl Putus', 'Tgl Upload', 'Diunduh Oleh', 'Waktu Unduh', 'URL'], 'rows' => $details, 'widths' => [9, 6, 18, 60, 30, 30, 13, 13, 13, 20, 19, 60]],
        ]);
    }

    /**
     * @param  array{kategori?: string, peradilan?: string, periode?: string, tahun?: mixed}  $filters
     * @return array{pages: array<int, array<int, string>>, details: array<int, array<int, string>>}
     */
    public function collect(array $filters): array
    {
        $params = $this->pdfService->livePageParams([...$filters, 'page' => 1]);
        $summary = $this->pdfService->latestFilterSummary($params);
        $maxPage = (int) ($summary['max_page'] ?? 0);
        if ($maxPage < 1 && ! empty($summary['total_count'])) {
            $maxPage = (int) ceil($summary['total_count'] / self::PER_PAGE);
        }

        $pages = [];
        $details = [];
        // Tanpa angka halaman dari portal: telusuri halaman ter-cache sampai halaman kosong pertama.
        for ($page = 1; $page <= min($maxPage ?: self::MAX_PAGE, self::MAX_PAGE); $page++) {
            $items = collect($this->pdfService->cachedLivePage([...$params, 'page' => $page])['data']['items'] ?? []);
            if ($items->isEmpty()) {
                if ($maxPage < 1) {
                    break;
                }
                $pages[] = [(string) $page, '', '', '', 'Belum ter-cache'];

                continue;
            }

            $statuses = $this->statuses($items->pluck('url')->filter()->values());
            $done = 0;
            foreach ($items->values() as $index => $item) {
                $status = $statuses[$item['url'] ?? ''] ?? ['Belum', '', ''];
                $done += str_starts_with($status[0], 'Sudah') ? 1 : 0;
                $details[] = [
                    (string) $page,
                    (string) ($index + 1),
                    $status[0],
                    (string) ($item['judul'] ?? ''),
                    (string) ($item['pengadilan'] ?? ''),
                    (string) ($item['klasifikasi'] ?? ''),
                    (string) ($item['tgl_register'] ?? ''),
                    (string) ($item['tgl_putus'] ?? ''),
                    (string) ($item['tgl_upload'] ?? ''),
                    $status[1],
                    $status[2],
                    (string) ($item['url'] ?? ''),
                ];
            }
            $pages[] = [(string) $page, (string) $items->count(), (string) $done, (string) ($items->count() - $done), $done === $items->count() ? 'Lengkap' : 'Ada yang belum'];
        }

        return ['pages' => $pages, 'details' => $details];
    }

    /**
     * Status per URL: [status, diunduh oleh, waktu unduh]. URL yang tidak ada di sini berarti belum di-download.
     *
     * @param  Collection<int, string>  $urls
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    private function statuses(Collection $urls): array
    {
        $statuses = [];
        $hashToUrl = $urls->mapWithKeys(fn (string $url): array => [md5($url) => $url]);
        $failedHashes = LegalDecisionDownloadFailure::query()->whereIn('url_hash', $hashToUrl->keys())->pluck('url_hash')
            ->merge($hashToUrl->keys()->filter(fn (string $hash): bool => Cache::has('legal-decision-download-failed:'.$hash)));
        foreach ($failedHashes as $hash) {
            $statuses[$hashToUrl[$hash]] = ['Gagal di-download', '', ''];
        }

        DownloadedLegalDecision::query()->with('user:id,name')->whereIn('source_url', $urls)->get()
            ->each(function (DownloadedLegalDecision $row) use (&$statuses): void {
                $status = match (true) {
                    $row->isQueued() => 'Sudah (antrian)',
                    $row->isPdfMissing() => 'Sudah (PDF gagal)',
                    default => 'Sudah',
                };
                $statuses[$row->source_url] = [$status, (string) $row->user?->name, $row->created_at?->format('Y-m-d H:i:s') ?? ''];
            });

        return $statuses;
    }

    /**
     * Jumlah per direktori di portal (kartu "Direktori" halaman Putusan MA langsung) dibandingkan jumlah yang sudah di-download.
     *
     * Mengikuti filter aktif (peradilan, periode, tahun); kategori diabaikan karena sheet ini merinci per direktori.
     *
     * @param  array{kategori?: string, peradilan?: string, periode?: string, tahun?: mixed}  $filters
     * @return array<int, array<int, string>>
     */
    public function directoryRecap(array $filters = []): array
    {
        $mainParams = $this->pdfService->livePageParams([...$filters, 'kategori' => '', 'page' => 1]);
        $portalItems = collect($this->pdfService->cachedLivePage($mainParams)['data']['sidebar_filters']
            ?? $this->pdfService->latestFilterSummary($mainParams)['sidebar_filters'] ?? [])
            ->first(fn (array $card): bool => strtolower($card['title'] ?? '') === 'direktori')['items'] ?? [];
        if ($portalItems === []) {
            return [['Data direktori portal belum ter-cache. Buka halaman Putusan MA (langsung) dulu.', '', '', '', '', '', '', '', '', '']];
        }
        // Rumus sama dengan sidebar Direktori halaman Download (count(*) per direktori teratas), dirinci per status PDF.
        $year = $mainParams['tahun'];
        $peradilan = Str::after($mainParams['peradilan'], 'pengadilan/');
        // Filter tahun sama dengan downloadedRowsForFilter di LegalDecisionController.
        $countBy = fn (Builder $query): Collection => $query
            ->when($year > 0, fn (Builder $q) => match ($mainParams['periode']) {
                'upload' => $q->where('tgl_upload', 'like', "%{$year}%"),
                'regis' => $q->where('tgl_register', 'like', "%{$year}%"),
                default => $q->where(fn (Builder $sq) => $sq->where('tgl_putus', 'like', "%{$year}%")->orWhere('year', $year)),
            })
            ->selectRaw('classification, court_name, count(*) as total')->groupBy('classification', 'court_name')->get()
            ->filter(fn ($row): bool => $peradilan === '' || Str::slug((string) $row->court_name) === $peradilan)
            ->groupBy(fn ($row): string => Str::slug(explode('>', (string) $row->classification)[0]))
            ->map(fn ($rows): int => (int) $rows->sum('total'));
        $recorded = $countBy(DownloadedLegalDecision::query());
        $available = $countBy(DownloadedLegalDecision::query()->pdfAvailable());
        $queued = $countBy(DownloadedLegalDecision::query()->queued());

        return collect($portalItems)->map(function (array $item) use ($recorded, $available, $queued): array {
            $label = trim((string) ($item['label'] ?? ''));
            $isAll = empty($item['kategori']) || str_starts_with(strtolower($label), 'semua');
            $pick = fn (Collection $counts): int => $isAll ? (int) $counts->sum() : (int) $counts->get(Str::slug($label), 0);
            $portal = (int) preg_replace('/\D/', '', (string) ($item['count'] ?? ''));
            [$done, $pdf, $wait] = [$pick($recorded), $pick($available), $pick($queued)];
            // Portal hanya bisa dinavigasi sampai MAX_PAGE halaman, jadi sisa di atas batas itu tidak bisa di-download dari daftar ini.
            $reachable = min($portal, self::MAX_PAGE * self::PER_PAGE);
            $missing = max(0, $reachable - $done);

            return [
                $label,
                (string) $portal,
                (string) $reachable,
                (string) $done,
                (string) $pdf,
                (string) $wait,
                (string) max(0, $done - $pdf - $wait),
                (string) $missing,
                $reachable > 0 ? number_format(min(100, $done / $reachable * 100), 2, ',', '.').'%' : '',
                $missing === 0 ? 'Sudah semua' : 'Belum',
            ];
        })->values()->all();
    }

    /**
     * @param  Collection<int, object>  $userStats
     * @return array<int, array<int, string>>
     */
    private function userRecap(Collection $userStats): array
    {
        $rows = $userStats->map(fn (object $stat): array => [
            (string) $stat->name, (string) $stat->email, (string) $stat->success_count, (string) $stat->failure_count, (string) $stat->total_count,
            (string) $stat->queued_count, (string) $stat->redownload_count, (string) $stat->hour_success_count, (string) $stat->hour_failure_count, (string) $stat->per_minute,
        ])->all();
        $sum = fn (string $key): string => (string) $userStats->sum($key);
        $rows[] = ['TOTAL', '', $sum('success_count'), $sum('failure_count'), $sum('total_count'), $sum('queued_count'), $sum('redownload_count'), $sum('hour_success_count'), $sum('hour_failure_count'), ''];

        return $rows;
    }

    /**
     * Rincian unduhan tiap pengguna per direktori dan klasifikasi (semua waktu).
     *
     * @param  Collection<int, object>  $userStats
     * @return array<int, array<int, string>>
     */
    public function userDirectoryRecap(Collection $userStats): array
    {
        $names = $userStats->pluck('name', 'user_id');

        $grouped = fn (Builder $query) => $query->whereIn(DB::raw('COALESCE(user_id, 0)'), $names->keys())
            ->selectRaw('COALESCE(user_id, 0) as user_key, classification, count(*) as total')
            ->groupBy('user_key', 'classification')->get()
            ->mapWithKeys(fn ($row): array => [$row->user_key.'|'.$row->classification => (int) $row->total]);
        $totals = $grouped(DownloadedLegalDecision::query());
        $available = $grouped(DownloadedLegalDecision::query()->pdfAvailable());

        return $totals->sortKeysUsing(fn (string $a, string $b): int => strcmp($names[(int) $a].'|'.Str::after($a, '|'), $names[(int) $b].'|'.Str::after($b, '|')))
            ->map(function (int $total, string $key) use ($names, $available): array {
                $classification = Str::after($key, '|');
                $success = $available[$key] ?? 0;

                return [
                    (string) $names[(int) $key],
                    trim(explode('>', $classification)[0]) ?: '(tanpa klasifikasi)',
                    $classification,
                    (string) $success,
                    (string) ($total - $success),
                    (string) $total,
                ];
            })->values()->all();
    }

    /** @param array{kategori?: string, peradilan?: string, periode?: string, tahun?: mixed} $filters */
    private function filterLabel(array $filters): string
    {
        $parts = collect([
            'Kategori' => $filters['kategori'] ?? '',
            'Peradilan' => $filters['peradilan'] ?? '',
            'Tahun '.($filters['periode'] ?? 'putus') => $filters['tahun'] ?? '',
        ])->filter()->map(fn ($value, string $label): string => "{$label}: {$value}");

        return $parts->isEmpty() ? 'Semua putusan' : $parts->implode(' | ');
    }

    /**
     * @param  array<int, array{name: string, header: array<int, string>, rows: array<int, array<int, string>>, widths: array<int, int>}>  $sheets
     */
    private function writeWorkbook(string $fileName, array $sheets): BinaryFileResponse
    {
        $path = tempnam(sys_get_temp_dir(), 'lawco-ma-recap-');
        if ($path === false) {
            throw new RuntimeException('Tidak dapat membuat file Excel.');
        }

        try {
            $zip = new ZipArchive;
            if ($zip->open($path, ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('Tidak dapat membuka file Excel.');
            }
            $overrides = $sheetEntries = $rels = '';
            foreach ($sheets as $i => $sheet) {
                $n = $i + 1;
                $overrides .= '<Override PartName="/xl/worksheets/sheet'.$n.'.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
                $sheetEntries .= '<sheet name="'.htmlspecialchars($sheet['name'], ENT_XML1).'" sheetId="'.$n.'" r:id="rId'.$n.'"/>';
                $rels .= '<Relationship Id="rId'.$n.'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet'.$n.'.xml"/>';
                $zip->addFromString('xl/worksheets/sheet'.$n.'.xml', $this->worksheet($sheet));
            }
            $rels .= '<Relationship Id="rIdStyles" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>';
            $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'.$overrides.'</Types>');
            $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
            $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>'.$sheetEntries.'</sheets></workbook>');
            $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'.$rels.'</Relationships>');
            // Style: 0 normal, 1 header (tebal, latar navy, teks putih), 2 "Sudah" hijau, 3 "Belum" merah, 4 "Gagal" kuning.
            $zip->addFromString('xl/styles.xml', '<?xml version="1.0" encoding="UTF-8"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
                .'<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font></fonts>'
                .'<fills count="6"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill>'
                .'<fill><patternFill patternType="solid"><fgColor rgb="FF071833"/></patternFill></fill>'
                .'<fill><patternFill patternType="solid"><fgColor rgb="FFD1FAE5"/></patternFill></fill>'
                .'<fill><patternFill patternType="solid"><fgColor rgb="FFFEE2E2"/></patternFill></fill>'
                .'<fill><patternFill patternType="solid"><fgColor rgb="FFFEF3C7"/></patternFill></fill></fills>'
                .'<borders count="2"><border/><border><left style="thin"><color rgb="FFCBD5E1"/></left><right style="thin"><color rgb="FFCBD5E1"/></right><top style="thin"><color rgb="FFCBD5E1"/></top><bottom style="thin"><color rgb="FFCBD5E1"/></bottom></border></borders>'
                .'<cellStyleXfs count="1"><xf/></cellStyleXfs><cellXfs count="5">'
                .'<xf borderId="1" applyBorder="1"><alignment vertical="top" wrapText="1"/></xf>'
                .'<xf fontId="1" fillId="2" borderId="1" applyFont="1" applyFill="1" applyBorder="1"><alignment horizontal="center" vertical="center"/></xf>'
                .'<xf fillId="3" borderId="1" applyFill="1" applyBorder="1"><alignment vertical="top"/></xf>'
                .'<xf fillId="4" borderId="1" applyFill="1" applyBorder="1"><alignment vertical="top"/></xf>'
                .'<xf fillId="5" borderId="1" applyFill="1" applyBorder="1"><alignment vertical="top"/></xf>'
                .'</cellXfs></styleSheet>');
            if (! $zip->close()) {
                throw new RuntimeException('Tidak dapat menyimpan file Excel.');
            }

            return response()->download($path, $fileName, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            ])->deleteFileAfterSend(true);
        } catch (\Throwable $exception) {
            if (is_file($path)) {
                unlink($path);
            }
            throw $exception;
        }
    }

    /** @param array{name: string, header: array<int, string>, rows: array<int, array<int, string>>, widths: array<int, int>} $sheet */
    private function worksheet(array $sheet): string
    {
        $lastColumn = chr(64 + count($sheet['header']));
        $xml = new XMLWriter;
        $xml->openMemory();
        $xml->startDocument('1.0', 'UTF-8');
        $xml->startElementNS(null, 'worksheet', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
        $xml->writeRaw('<sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>');
        $xml->startElement('cols');
        foreach ($sheet['widths'] as $index => $width) {
            $xml->writeRaw('<col min="'.($index + 1).'" max="'.($index + 1).'" width="'.$width.'" customWidth="1"/>');
        }
        $xml->endElement();
        $xml->startElement('sheetData');
        $this->writeRow($xml, 1, $sheet['header'], fn (): int => 1);
        foreach ($sheet['rows'] as $index => $values) {
            $this->writeRow($xml, $index + 2, $values, fn (string $value): int => match (true) {
                str_starts_with($value, 'Sudah'), $value === 'Lengkap' => 2,
                $value === 'Belum', $value === 'Ada yang belum' => 3,
                str_starts_with($value, 'Gagal'), $value === 'Belum ter-cache' => 4,
                default => 0,
            });
        }
        $xml->endElement();
        $xml->writeRaw('<autoFilter ref="A1:'.$lastColumn.(count($sheet['rows']) + 1).'"/>');
        $xml->endElement();
        $xml->endDocument();

        return $xml->outputMemory();
    }

    /**
     * @param  array<int, string>  $values
     * @param  callable(string): int  $styleFor
     */
    private function writeRow(XMLWriter $xml, int $row, array $values, callable $styleFor): void
    {
        $xml->startElement('row');
        $xml->writeAttribute('r', (string) $row);
        foreach ($values as $index => $value) {
            $value = preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $value) ?? '';
            $xml->startElement('c');
            $xml->writeAttribute('r', chr(65 + $index).$row);
            $xml->writeAttribute('s', (string) $styleFor($value));
            if (is_numeric($value) && ! str_starts_with($value, '0') && strlen($value) < 10) {
                $xml->writeElement('v', $value);
            } else {
                $xml->writeAttribute('t', 'inlineStr');
                $xml->startElement('is');
                $xml->startElement('t');
                $xml->writeAttribute('xml:space', 'preserve');
                $xml->text(mb_substr($value, 0, 32767));
                $xml->endElement();
                $xml->endElement();
            }
            $xml->endElement();
        }
        $xml->endElement();
    }
}
