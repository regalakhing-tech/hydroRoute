<?php
declare(strict_types=1);
namespace App\Controllers;

use App\Core\Response;
use App\Services\ReportExport;
use App\Services\Workspace;
use Throwable;

/** CSV export of a station report. The same scoped RPC and filters as the report page. */
final class ReportController extends LiveController
{
    // Feature [Report exports]: GET /station-admin/reports/export?format=xlsx|pdf|csv: the same scoped report as the page, as a download.
    public function export(): Response
    {
        $user = $this->member('station-admin');
        if ($user instanceof Response) return $user;
        [$kind, $start, $end] = self::range($_GET);
        $format = in_array($_GET['format'] ?? '', ['xlsx', 'pdf'], true) ? $_GET['format'] : 'csv';
        try {
            $report = ReportExport::sections($kind, Workspace::get()->report($kind, $start, $end));
            $title = ReportExport::TITLES[$kind];
            $station = (string) ($user['station']['name'] ?? 'Station');
            $range = (new \DateTimeImmutable($start))->format('M j, Y') . ' – ' . (new \DateTimeImmutable($end))->format('M j, Y');
            $body = match ($format) {
                'xlsx' => ReportExport::xlsx($report, $title, $station, $range),
                'pdf' => ReportExport::pdf($report, $title, $station, $range),
                default => ReportExport::csv($report, $title, $station, $range),
            };
        } catch (Throwable $error) {
            error_log('Report export failed: ' . $error::class);
            return $this->back('/station-admin/reports', 'error', 'The report could not be exported. Please try again.');
        }
        $type = ['xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'pdf' => 'application/pdf', 'csv' => 'text/csv; charset=utf-8'][$format];
        return new Response($body, 200, ['Content-Type' => $type, 'Content-Disposition' => 'attachment; filename="hydroroute-' . $kind . '-' . $start . '-to-' . $end . '.' . $format . '"', 'Cache-Control' => 'no-store']);
    }

    /** [kind, start, end] from the query; defaults to the last 7 days in Manila. */
    public static function range(array $query): array
    {
        $kind = in_array($query['kind'] ?? '', ['sales', 'orders', 'deliveries'], true) ? $query['kind'] : 'sales';
        $today = new \DateTimeImmutable('now', new \DateTimeZone('Asia/Manila'));
        $valid = static fn (mixed $d): bool => is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $d) === 1 && \DateTimeImmutable::createFromFormat('!Y-m-d', $d)?->format('Y-m-d') === $d;
        $end = $valid($query['end'] ?? null) ? $query['end'] : $today->format('Y-m-d');
        $start = $valid($query['start'] ?? null) ? $query['start'] : $today->modify('-6 days')->format('Y-m-d');
        return [$kind, $start, $end];
    }
}
