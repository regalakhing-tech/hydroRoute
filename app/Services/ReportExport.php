<?php
declare(strict_types=1);
namespace App\Services;

use DateTimeImmutable;
use DateTimeZone;
use Dompdf\Dompdf;
use Dompdf\Options;

/**
 * One description of a station report (headline numbers, a chart, tables) that the CSV, Excel and PDF exports share.
 * Money values are integer centavos; 'money' and 'percent' list the columns that hold them.
 */
final class ReportExport
{
    public const TITLES = ['sales' => 'Sales report', 'orders' => 'Orders report', 'deliveries' => 'Deliveries report'];

    public static function sections(string $kind, array $r): array
    {
        $day = static fn (string $d): string => (new DateTimeImmutable($d))->format('M j, Y');
        $short = static fn (string $d): string => (new DateTimeImmutable($d))->format('M j');
        $int = static fn (mixed $v): int => (int) $v;
        return match ($kind) {
            'sales' => [
                'kpis' => [['Verified collections', ['money', $r['cash_verified_centavos']]], ['Cash collected', ['money', $r['cash_collected_centavos']]], ['Unverified now', ['money', $r['unverified_now_centavos']]],
                    ['Completed orders', $int($r['completed_orders'])], ['Completed order totals', ['money', $r['completed_total_centavos']]], ['Delivery fees', ['money', $r['delivery_fee_centavos']]]],
                'chart' => ['title' => 'Verified collections per day', 'money' => true, 'bars' => array_map(static fn (array $d): array => [$short($d['date']), $int($d['verified_centavos'])], $r['daily'])],
                'tables' => [['title' => 'Daily sales', 'head' => ['Date', 'Completed orders', 'Completed totals', 'Cash collected', 'Cash verified'], 'money' => [2, 3, 4],
                    'rows' => array_map(static fn (array $d): array => [$day($d['date']), $int($d['completed_orders']), $int($d['completed_total_centavos']), $int($d['collected_centavos']), $int($d['verified_centavos'])], $r['daily']),
                    'total' => ['Total', $int($r['completed_orders']), $int($r['completed_total_centavos']), $int($r['cash_collected_centavos']), $int($r['cash_verified_centavos'])]]],
                'basis' => $r['date_basis']],
            'orders' => self::orders($r, $day, $int),
            default => [
                'kpis' => [['Trips', $int($r['trips'])], ['Orders delivered', $int($r['delivered'])], ['Failed stops', $int($r['failed'])],
                    ['Planned km', (float) $r['planned_km']], ['Travelled km', (float) $r['traveled_km']], ['Average delivery', $r['avg_delivery_minutes'] === null ? '—' : $int($r['avg_delivery_minutes']) . ' min']],
                'chart' => ['title' => 'Orders delivered per day', 'money' => false, 'bars' => array_map(static fn (array $d): array => [$short($d['date']), $int($d['delivered'])], $r['daily'])],
                'tables' => [
                    ['title' => 'Daily deliveries', 'head' => ['Date', 'Trips', 'Delivered stops', 'Failed stops'], 'money' => [],
                        'rows' => array_map(static fn (array $d): array => [$day($d['date']), $int($d['trips']), $int($d['delivered']), $int($d['failed'])], $r['daily']),
                        'total' => ['Total', $int($r['trips']), $int($r['delivered']), $int($r['failed'])]],
                    ['title' => 'Riders', 'head' => ['Rider', 'Trips', 'Delivered', 'Failed', 'Items delivered', 'Cash collected'], 'money' => [5],
                        'rows' => array_map(static fn (array $x): array => [(string) $x['rider'], $int($x['trips']), $int($x['delivered']), $int($x['failed']), $int($x['units']), $int($x['cash_centavos'])], $r['by_rider'])],
                    ['title' => 'Failure reasons', 'head' => ['Reason', 'Attempts'], 'money' => [], 'rows' => array_map(static fn (array $f): array => [(string) $f['reason'], $int($f['attempts'])], $r['failure_reasons'])]],
                'basis' => $r['date_basis']],
        };
    }

    // Feature [Barangay analytics]: Orders per barangay, ranked, with each barangay's share; the top one leads the report.
    private static function orders(array $r, callable $day, callable $int): array
    {
        // Pickup orders have no delivery barangay (the database groups them as "Pickup"), so the ranking covers delivery orders.
        $rows = array_values(array_filter($r['by_barangay'], static fn (array $b): bool => $b['barangay'] !== 'Pickup'));
        $delivered = max(1, array_sum(array_map(static fn (array $b): int => (int) $b['orders'], $rows)));
        $areas = array_map(static fn (array $b): array => [(string) $b['barangay'], $int($b['orders']), $int($b['orders']) / $delivered], $rows);
        usort($areas, static fn (array $a, array $b): int => [$b[1], $a[0]] <=> [$a[1], $b[0]]);
        $st = $r['by_status'];
        return [
            'kpis' => [['Orders placed', $int($r['placed'])], ['Completed', $int($st['completed'] ?? 0)], ['Cancelled', $int($st['cancelled'] ?? 0)],
                ['Delivery orders', $int($r['by_fulfillment']['delivery'] ?? 0)], ['Pickup orders', $int($r['by_fulfillment']['pickup'] ?? 0)], ['Top barangay', $areas[0][0] ?? '—']],
            'chart' => ['title' => 'Orders by barangay', 'money' => false, 'top' => true, 'bars' => array_map(static fn (array $a): array => [$a[0], $a[1]], $areas)],
            'tables' => [
                ['title' => 'Barangays', 'head' => ['Rank', 'Barangay', 'Orders', 'Share'], 'money' => [], 'percent' => [3], 'bars' => 2,
                    'rows' => array_map(static fn (array $a, int $i): array => [$i + 1, $a[0], $a[1], $a[2]], $areas, array_keys($areas))],
                ['title' => 'Daily orders', 'head' => ['Date', 'Placed', 'Completed', 'Cancelled', 'Items (not cancelled)'], 'money' => [],
                    'rows' => array_map(static fn (array $d): array => [$day($d['date']), $int($d['placed']), $int($d['completed']), $int($d['cancelled']), $int($d['units'])], $r['daily']),
                    'total' => ['Total', $int($r['placed']), $int($st['completed'] ?? 0), $int($st['cancelled'] ?? 0), array_sum(array_map($int, array_column($r['daily'], 'units')))]],
                ['title' => 'Products', 'head' => ['Product', 'Quantity', 'Amount'], 'money' => [2],
                    'rows' => array_map(static fn (array $p): array => [(string) $p['name'], $int($p['quantity']), $int($p['amount_centavos'])], $r['by_product'])],
                ['title' => 'Cancellations', 'head' => ['Reason', 'Orders'], 'money' => [], 'rows' => array_map(static fn (array $c): array => [(string) $c['reason'], $int($c['orders'])], $r['cancel_reasons'])]],
            'basis' => $r['date_basis']];
    }

    /** Display text for a cell or headline value. */
    public static function text(mixed $v, bool $money = false, bool $percent = false): string
    {
        if (is_array($v)) return self::text($v[1], true);
        if ($money && is_numeric($v)) return 'PHP ' . number_format($v / 100, 2);
        if ($percent && is_numeric($v)) return round($v * 100) . '%';
        if (is_float($v)) return number_format($v, 1);
        if (is_int($v)) return number_format($v);
        return (string) $v;
    }

    public static function csv(array $report, string $title, string $station, string $range): string
    {
        $out = fopen('php://temp', 'r+');
        fwrite($out, "\xEF\xBB\xBF");
        $put = static fn (array $row) => fputcsv($out, array_map(self::cell(...), $row), ',', '"', '');
        $put([$station . ' — ' . $title, $range]);
        foreach ($report['kpis'] as [$label, $value]) $put([$label, is_array($value) ? number_format($value[1] / 100, 2, '.', '') : $value]);
        foreach ($report['tables'] as $t) {
            $put([]);
            $put([$t['title']]);
            $put(array_map(static fn (string $h, int $c): string => in_array($c, $t['money'], true) ? $h . ' (PHP)' : $h, $t['head'], array_keys($t['head'])));
            foreach (array_merge($t['rows'], isset($t['total']) ? [$t['total']] : []) as $row) {
                $put(array_map(static fn (mixed $v, int $c): mixed => in_array($c, $t['money'], true) ? number_format($v / 100, 2, '.', '') : (in_array($c, $t['percent'] ?? [], true) ? round($v * 100) . '%' : $v), $row, array_keys($row)));
            }
        }
        $put([]);
        $put(['Date basis', $report['basis']]);
        rewind($out);
        $csv = (string) stream_get_contents($out);
        fclose($out);
        return $csv;
    }

    public static function xlsx(array $report, string $title, string $station, string $range): string
    {
        $subtitle = $range . ' · Generated ' . self::now();
        $summary = ['name' => 'Summary', 'title' => 'HydroRoute · ' . $station . ' — ' . $title, 'subtitle' => $subtitle, 'head' => ['Measure', 'Value'], 'money' => [], 'note' => $report['basis'],
            'rows' => array_map(static fn (array $k): array => [$k[0], is_array($k[1]) ? self::text($k[1]) : $k[1]], $report['kpis'])];
        $sheets = [$summary];
        foreach ($report['tables'] as $t) $sheets[] = $t + ['name' => $t['title'], 'title' => $t['title'] . ' · ' . $station, 'subtitle' => $subtitle];
        return Xlsx::build($sheets);
    }

    public static function pdf(array $report, string $title, string $station, string $range): string
    {
        $options = new Options();
        $options->setIsRemoteEnabled(false);
        $options->setDefaultFont('DejaVu Sans');
        $options->setChroot(dirname(__DIR__, 2));
        $pdf = new Dompdf($options);
        $pdf->loadHtml(self::html($report, $title, $station, $range));
        $pdf->setPaper('A4', 'portrait');
        $pdf->render();
        $pdf->getCanvas()->page_text(40, 812, 'HydroRoute · ' . $station . ' · Generated ' . self::now(), 'DejaVu Sans', 7, [0.33, 0.44, 0.52]);
        $pdf->getCanvas()->page_text(500, 812, 'Page {PAGE_NUM} of {PAGE_COUNT}', 'DejaVu Sans', 7, [0.33, 0.44, 0.52]);
        return (string) $pdf->output();
    }

    /** The PDF page as HTML (Dompdf supports tables and CSS 2.1, so the layout uses tables, not flex or grid). */
    public static function html(array $report, string $title, string $station, string $range): string
    {
        $e = static fn (mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $chart = $report['chart'];
        $bars = array_slice($chart['bars'], 0, 31);
        $max = max(1, ...array_map(static fn (array $b): int => (int) $b[1], $bars ?: [[0, 0]]));
        $total = array_sum(array_map(static fn (array $b): int => (int) $b[1], $chart['bars']));
        $html = '<!doctype html><html><head><meta charset="utf-8"><style>
@page { margin: 26px 34px 46px; }
body { font-family: "DejaVu Sans", sans-serif; color: #083c53; font-size: 9.5px; }
.band { background: #00779a; color: #fff; border-radius: 10px; padding: 16px 18px; }
.band td { color: #fff; vertical-align: middle; }
.brand { font-size: 20px; font-weight: bold; letter-spacing: .5px; }
.tag { font-size: 8.5px; opacity: .85; }
.rtitle { font-size: 15px; font-weight: bold; text-align: right; }
.rsub { font-size: 9px; text-align: right; }
h2 { font-size: 11.5px; margin: 18px 0 8px; color: #083c53; }
h2 span { display: inline-block; width: 4px; height: 11px; background: #00779a; margin-right: 6px; }
.kpis { width: 100%; border-collapse: separate; border-spacing: 6px; margin: 10px -6px 0; }
.kpi { background: #f3fafd; border: 1px solid #d8e9f1; border-left: 4px solid #00779a; padding: 9px 10px; width: 33%; }
.kpi .l { font-size: 7.5px; text-transform: uppercase; letter-spacing: .6px; color: #557185; }
.kpi .v { font-size: 14px; font-weight: bold; margin-top: 3px; }
.top { background: #e3f4fa; border-radius: 8px; padding: 10px 12px; margin-bottom: 8px; }
.top b { font-size: 13px; }
.bars { width: 100%; border-collapse: collapse; }
.bars td { padding: 3px 4px; vertical-align: middle; }
.bars .name { width: 26%; }
.bars .val { width: 18%; text-align: right; color: #557185; }
.track { background: #e3f4fa; border-radius: 4px; height: 10px; }
.fill { background: #00779a; border-radius: 4px; height: 10px; }
.pill { background: #00779a; color: #fff; border-radius: 6px; padding: 1px 5px; font-size: 7px; font-weight: bold; }
table.data { width: 100%; border-collapse: collapse; margin-bottom: 4px; }
table.data th { background: #00779a; color: #fff; text-align: left; padding: 6px 7px; font-size: 8.5px; }
table.data .num { text-align: right; }
table.data td { padding: 5px 7px; border-bottom: 1px solid #d8e9f1; }
table.data tr.alt td { background: #f3fafd; }
table.data tr.total td { background: #e3f4fa; font-weight: bold; border-top: 1.5px solid #00779a; }
.num { text-align: right; }
.empty { color: #557185; font-style: italic; padding: 6px 0; }
.note { color: #557185; font-size: 8px; margin-top: 14px; }
</style></head><body>';
        $html .= '<div class="band"><table width="100%"><tr><td><div class="brand">HydroRoute</div><div class="tag">Water refilling station report</div></td>'
            . '<td><div class="rtitle">' . $e($title) . '</div><div class="rsub">' . $e($station) . ' · ' . $e($range) . '</div></td></tr></table></div>';
        $html .= '<table class="kpis"><tr>';
        foreach ($report['kpis'] as $i => [$label, $value]) {
            if ($i > 0 && $i % 3 === 0) $html .= '</tr><tr>';
            $html .= '<td class="kpi"><div class="l">' . $e($label) . '</div><div class="v">' . $e(self::text($value)) . '</div></td>';
        }
        $html .= '</tr></table>';
        $html .= '<h2><span></span>' . $e($chart['title']) . '</h2>';
        if ($bars === [] || $total === 0) {
            $html .= '<div class="empty">No data in this period.</div>';
        } else {
            if (!empty($chart['top'])) $html .= '<div class="top">Top barangay: <b>' . $e($bars[0][0]) . '</b> · ' . $e(number_format($bars[0][1])) . ' orders (' . round($bars[0][1] / $total * 100) . '% of delivery orders)</div>';
            $html .= '<table class="bars">';
            foreach ($bars as $i => [$label, $value]) {
                $width = max(1, (int) round($value / $max * 100));
                $html .= '<tr><td class="name">' . $e($label) . (!empty($chart['top']) && $i === 0 ? ' <span class="pill">TOP</span>' : '') . '</td>'
                    . '<td><div class="track"><div class="fill" style="width:' . $width . '%"></div></div></td>'
                    . '<td class="val">' . $e(self::text($value, $chart['money'])) . (!empty($chart['top']) ? ' · ' . round($value / $total * 100) . '%' : '') . '</td></tr>';
            }
            $html .= '</table>';
            if (count($chart['bars']) > count($bars)) $html .= '<div class="note">Chart shows the first ' . count($bars) . ' rows; the tables list everything.</div>';
        }
        foreach ($report['tables'] as $t) {
            $html .= '<h2><span></span>' . $e($t['title']) . '</h2>';
            if ($t['rows'] === []) { $html .= '<div class="empty">Nothing in this period.</div>'; continue; }
            $numeric = static fn (int $c): bool => is_int($t['rows'][0][$c] ?? null) || is_float($t['rows'][0][$c] ?? null);
            $html .= '<table class="data"><thead><tr>' . implode('', array_map(static fn (string $h, int $c): string => '<th' . ($numeric($c) ? ' class="num"' : '') . '>' . $e($h) . '</th>', $t['head'], array_keys($t['head']))) . '</tr></thead><tbody>';
            $cells = static fn (array $row): string => implode('', array_map(static fn (mixed $v, int $c): string => '<td' . ($numeric($c) ? ' class="num"' : '') . '>'
                . $e(self::text($v, in_array($c, $t['money'], true), in_array($c, $t['percent'] ?? [], true))) . '</td>', $row, array_keys($row)));
            foreach ($t['rows'] as $i => $row) $html .= '<tr' . ($i % 2 ? ' class="alt"' : '') . '>' . $cells($row) . '</tr>';
            if (isset($t['total'])) $html .= '<tr class="total">' . $cells($t['total']) . '</tr>';
            $html .= '</tbody></table>';
        }
        return $html . '<div class="note">' . $e($report['basis']) . '</div></body></html>';
    }

    private static function now(): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->format('M j, Y g:i A');
    }

    /** Spreadsheet formula injection: text starting with = + - @ is prefixed with an apostrophe. */
    private static function cell(mixed $value): string
    {
        $text = (string) $value;
        return preg_match('/^[=+\-@\t\r]/', $text) === 1 ? "'" . $text : $text;
    }
}
