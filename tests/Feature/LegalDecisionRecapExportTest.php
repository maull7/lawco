<?php

namespace Tests\Feature;

use App\Models\DownloadedLegalDecision;
use App\Models\User;
use App\Services\LegalDecisionPdfService;
use App\Services\LegalDecisionRecapExporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LegalDecisionRecapExportTest extends TestCase
{
    use RefreshDatabase;

    private function storePage(int $page, array $urls, int $maxPage = 3): void
    {
        $service = app(LegalDecisionPdfService::class);
        $service->storeLivePage($service->livePageParams(['tahun' => 2024, 'page' => $page]), [
            'items' => array_map(fn (string $url): array => ['judul' => 'Putusan '.basename($url), 'url' => $url], $urls),
            'pagination' => ['max_page' => $maxPage],
            'total_count' => 60,
        ]);
    }

    public function test_recap_marks_downloaded_and_missing_decisions_per_page(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        $this->storePage(1, ['https://ma.test/a', 'https://ma.test/b']);
        $this->storePage(2, ['https://ma.test/c']);
        DownloadedLegalDecision::create(['user_id' => $user->id, 'title' => 'A', 'source_url' => 'https://ma.test/a', 'metadata' => ['r2_path' => 'x.pdf']]);

        ['pages' => $pages, 'details' => $details] = app(LegalDecisionRecapExporter::class)->collect(['tahun' => 2024]);

        $this->assertSame([
            ['1', '2', '1', '1', 'Ada yang belum'],
            ['2', '1', '0', '1', 'Ada yang belum'],
            ['3', '', '', '', 'Belum ter-cache'],
        ], $pages);
        $this->assertSame(['Sudah', $user->name], [$details[0][2], $details[0][9]]);
        $this->assertSame(['Belum', 'Belum'], [$details[1][2], $details[2][2]]);
    }

    public function test_export_endpoint_returns_xlsx(): void
    {
        $this->storePage(1, ['https://ma.test/a'], 1);

        $response = $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->get(route('legal-decisions.downloads.export', ['year' => 2024]));

        $response->assertOk()->assertDownload();
        $this->assertStringContainsString('spreadsheetml', $response->headers->get('Content-Type'));
    }

    public function test_empty_cache_without_page_count_returns_no_rows(): void
    {
        $this->assertSame(['pages' => [], 'details' => []], app(LegalDecisionRecapExporter::class)->collect(['tahun' => 2030]));
    }

    public function test_user_directory_recap_splits_available_and_missing_pdfs(): void
    {
        $adi = User::factory()->create(['name' => 'Adi']);
        DownloadedLegalDecision::create(['user_id' => $adi->id, 'title' => 'A', 'source_url' => 'https://ma.test/a', 'classification' => 'Perdata > Wanprestasi', 'metadata' => ['r2_path' => 'a.pdf']]);
        DownloadedLegalDecision::create(['user_id' => $adi->id, 'title' => 'B', 'source_url' => 'https://ma.test/b', 'classification' => 'Perdata > Wanprestasi']);

        $rows = app(LegalDecisionRecapExporter::class)->userDirectoryRecap(collect([(object) ['user_id' => $adi->id, 'name' => 'Adi']]));

        $this->assertSame([['Adi', 'Perdata', 'Perdata > Wanprestasi', '1', '1', '2']], $rows);
    }

    public function test_directory_recap_matches_download_sidebar_counts(): void
    {
        $user = User::factory()->create();
        $service = app(LegalDecisionPdfService::class);
        $service->storeLivePage($service->livePageParams([]), [
            'items' => [['judul' => 'X', 'url' => 'https://ma.test/x']],
            'sidebar_filters' => [['title' => 'Direktori', 'items' => [
                ['label' => 'Semua Direktori', 'kategori' => '', 'count' => '7.767.564'],
                ['label' => 'Perdata', 'kategori' => 'perdata', 'count' => '600'],
                ['label' => 'Pajak', 'kategori' => 'pajak', 'count' => '400'],
            ]]],
        ]);
        DownloadedLegalDecision::create(['user_id' => $user->id, 'title' => 'A', 'source_url' => 'https://ma.test/a', 'classification' => 'Perdata > Wanprestasi']);
        DownloadedLegalDecision::create(['user_id' => $user->id, 'title' => 'A2', 'source_url' => 'https://ma.test/a', 'classification' => 'Perdata > Wanprestasi']);
        DownloadedLegalDecision::create(['user_id' => $user->id, 'title' => 'B', 'source_url' => 'https://ma.test/b', 'classification' => 'Perdata']);
        DownloadedLegalDecision::create(['user_id' => $user->id, 'title' => 'Q', 'source_url' => 'https://ma.test/q', 'classification' => 'Pajak', 'metadata' => ['queued_at' => now()->toIso8601String()]]);

        $this->assertSame([
            ['Semua Direktori', '7767564', '9980', '4', '0', '1', '3', '9976', '0,04%', 'Belum'],
            ['Perdata', '600', '600', '3', '0', '0', '3', '597', '0,50%', 'Belum'],
            ['Pajak', '400', '400', '1', '0', '1', '0', '399', '0,25%', 'Belum'],
        ], app(LegalDecisionRecapExporter::class)->directoryRecap());
    }

    public function test_directory_recap_explains_missing_portal_cache(): void
    {
        $this->assertStringContainsString('belum ter-cache', app(LegalDecisionRecapExporter::class)->directoryRecap()[0][0]);
    }

    public function test_directory_recap_caps_portal_total_to_reachable_pages(): void
    {
        $user = User::factory()->create();
        $service = app(LegalDecisionPdfService::class);
        $service->storeLivePage($service->livePageParams([]), [
            'items' => [['judul' => 'X', 'url' => 'https://ma.test/x']],
            'sidebar_filters' => [['title' => 'Direktori', 'items' => [['label' => 'Pajak', 'kategori' => 'pajak', 'count' => '16.831']]]],
        ]);
        foreach (range(1, 9980) as $i) {
            $rows[] = ['user_id' => $user->id, 'title' => 'P', 'source_url' => "https://ma.test/{$i}", 'classification' => 'Pajak', 'created_at' => now(), 'updated_at' => now()];
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            DownloadedLegalDecision::insert($chunk);
        }

        $this->assertSame([['Pajak', '16831', '9980', '9980', '0', '0', '9980', '0', '100,00%', 'Sudah semua']], app(LegalDecisionRecapExporter::class)->directoryRecap());
    }

    public function test_directory_recap_follows_year_filter(): void
    {
        $user = User::factory()->create();
        $service = app(LegalDecisionPdfService::class);
        $service->storeLivePage($service->livePageParams(['tahun' => 2026]), [
            'items' => [['judul' => 'X', 'url' => 'https://ma.test/x']],
            'sidebar_filters' => [['title' => 'Direktori', 'items' => [['label' => 'TUN', 'kategori' => 'tun', 'count' => '2']]]],
        ]);
        DownloadedLegalDecision::create(['user_id' => $user->id, 'title' => 'A', 'source_url' => 'https://ma.test/a', 'classification' => 'TUN', 'tgl_putus' => '2026-01-05']);
        DownloadedLegalDecision::create(['user_id' => $user->id, 'title' => 'B', 'source_url' => 'https://ma.test/b', 'classification' => 'TUN', 'tgl_putus' => '2025-01-05']);

        $rows = app(LegalDecisionRecapExporter::class)->directoryRecap(['tahun' => 2026, 'periode' => 'putus']);

        $this->assertSame(['TUN', '2', '2', '1', '0', '0', '1', '1', '50,00%', 'Belum'], $rows[0]);
    }

    public function test_export_without_year_defaults_to_current_year(): void
    {
        $this->travelTo(now()->setDate(2026, 11, 30));
        $this->storePage(1, ['https://ma.test/a'], 1);
        $this->mock(LegalDecisionRecapExporter::class)->shouldReceive('download')->once()
            ->withArgs(fn (array $filters): bool => $filters['tahun'] === 2026 && $filters['periode'] === 'putus')
            ->andReturn(response()->download(__FILE__));

        $this->actingAs(User::factory()->create(['role' => 'admin']))->get(route('legal-decisions.downloads.export'))->assertOk();
    }
}
