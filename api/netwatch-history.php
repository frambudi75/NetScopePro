<?php
/**
 * API: Get Netwatch Latency & Availability History (Hourly, Monthly, Yearly & CSV Export)
 */
require_once '../includes/config.php';
require_once '../includes/db.php';

session_start();
if (!isset($_SESSION['user_id'])) {
    json_response(['error' => 'Unauthorized'], 401);
}
session_write_close();

$id     = (int)($_GET['id'] ?? 0);
$period = trim((string)($_GET['period'] ?? '24h'));
$month  = trim((string)($_GET['month'] ?? ''));
$year   = trim((string)($_GET['year'] ?? ''));
$export = trim((string)($_GET['export'] ?? ''));

if ($id <= 0) {
    json_response(['error' => 'Missing target id'], 400);
}

$db = get_db_connection();

try {
    $tStmt = $db->prepare("SELECT name, host FROM netwatch WHERE id = ?");
    $tStmt->execute([$id]);
    $targetInfo = $tStmt->fetch(PDO::FETCH_ASSOC);
    $targetName = $targetInfo ? ($targetInfo['name'] ?: $targetInfo['host']) : ('target_' . $id);

    $labels = [];
    $data = [];
    $peak_series = [];
    $statuses = [];
    $report_rows = [];
    $mode = 'hours';
    $period_label = $period;

    $total_checks = 0;
    $up_checks = 0;
    $down_checks = 0;

    if ($month !== '' && preg_match('/^\d{4}-\d{2}$/', $month)) {
        // --- MONTHLY REPORT MODE ---
        $mode = 'month';
        $period_label = date('M Y', strtotime($month . '-01'));
        $start_date = $month . '-01';
        $end_date   = date('Y-m-t', strtotime($start_date));

        $stmt = $db->prepare("
            SELECT stat_date, total_checks, up_checks, down_checks, avg_latency, peak_latency
            FROM netwatch_daily_stats
            WHERE netwatch_id = ? AND stat_date BETWEEN ? AND ?
            ORDER BY stat_date ASC
        ");
        $stmt->execute([$id, $start_date, $end_date]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($rows as $row) {
            $tc = (int)$row['total_checks'];
            $uc = (int)$row['up_checks'];
            $dc = (int)$row['down_checks'];
            $avg_ms = round((float)$row['avg_latency'], 2);
            $pk_ms  = round((float)$row['peak_latency'], 2);
            $upt = $tc > 0 ? round(($uc / $tc) * 100, 2) : 0.0;

            $labels[] = date('d M', strtotime($row['stat_date']));
            $data[] = $avg_ms;
            $peak_series[] = $pk_ms;
            $statuses[] = ($dc > 0 && $uc === 0) ? 'down' : ($dc > 0 ? 'intermittent' : 'up');

            $total_checks += $tc;
            $up_checks += $uc;
            $down_checks += $dc;

            $report_rows[] = [
                'period' => $row['stat_date'],
                'avg_ms' => $avg_ms,
                'peak_ms' => $pk_ms,
                'uptime_pct' => $upt,
                'total_checks' => $tc,
                'down_checks' => $dc
            ];
        }
    } elseif ($year !== '' && preg_match('/^\d{4}$/', $year)) {
        // --- YEARLY REPORT MODE ---
        $mode = 'year';
        $period_label = 'Year ' . $year;

        $stmt = $db->prepare("
            SELECT
                DATE_FORMAT(stat_date, '%Y-%m') as ym,
                SUM(total_checks) as total_checks,
                SUM(up_checks) as up_checks,
                SUM(down_checks) as down_checks,
                ROUND(SUM(avg_latency * GREATEST(1, up_checks)) / GREATEST(1, SUM(up_checks)), 2) as avg_latency,
                MAX(peak_latency) as peak_latency
            FROM netwatch_daily_stats
            WHERE netwatch_id = ? AND YEAR(stat_date) = ?
            GROUP BY DATE_FORMAT(stat_date, '%Y-%m')
            ORDER BY ym ASC
        ");
        $stmt->execute([$id, (int)$year]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($rows as $row) {
            $tc = (int)$row['total_checks'];
            $uc = (int)$row['up_checks'];
            $dc = (int)$row['down_checks'];
            $avg_ms = round((float)$row['avg_latency'], 2);
            $pk_ms  = round((float)$row['peak_latency'], 2);
            $upt = $tc > 0 ? round(($uc / $tc) * 100, 2) : 0.0;

            $labels[] = date('M Y', strtotime($row['ym'] . '-01'));
            $data[] = $avg_ms;
            $peak_series[] = $pk_ms;
            $statuses[] = ($dc > 0 && $uc === 0) ? 'down' : ($dc > 0 ? 'intermittent' : 'up');

            $total_checks += $tc;
            $up_checks += $uc;
            $down_checks += $dc;

            $report_rows[] = [
                'period' => $row['ym'],
                'avg_ms' => $avg_ms,
                'peak_ms' => $pk_ms,
                'uptime_pct' => $upt,
                'total_checks' => $tc,
                'down_checks' => $dc
            ];
        }
    } elseif ($period === '7d' || $period === '30d') {
        // --- MULTI-DAY MODE (hourly aggregated) ---
        $mode = 'hours';
        $days = ($period === '30d') ? 30 : 7;
        $stmt = $db->prepare("
            SELECT
                DATE_FORMAT(recorded_at, '%Y-%m-%d %H:00:00') as bucket_time,
                COUNT(*) as total_checks,
                SUM(CASE WHEN status = 'up' THEN 1 ELSE 0 END) as up_checks,
                SUM(CASE WHEN status = 'down' THEN 1 ELSE 0 END) as down_checks,
                ROUND(COALESCE(AVG(CASE WHEN latency > 0 THEN latency END), 0), 2) as avg_latency,
                ROUND(COALESCE(MAX(latency), 0), 2) as peak_latency
            FROM netwatch_history
            WHERE netwatch_id = ? AND recorded_at >= DATE_SUB(NOW(), INTERVAL ? DAY)
            GROUP BY DATE_FORMAT(recorded_at, '%Y-%m-%d %H:00:00')
            ORDER BY bucket_time ASC
        ");
        $stmt->execute([$id, $days]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($rows as $row) {
            $tc = (int)$row['total_checks'];
            $uc = (int)$row['up_checks'];
            $dc = (int)$row['down_checks'];
            $avg_ms = round((float)$row['avg_latency'], 2);
            $pk_ms  = round((float)$row['peak_latency'], 2);
            $upt = $tc > 0 ? round(($uc / $tc) * 100, 2) : 0.0;

            $labels[] = date('d/m H:i', strtotime($row['bucket_time']));
            $data[] = $avg_ms;
            $peak_series[] = $pk_ms;
            $statuses[] = ($dc > 0 && $uc === 0) ? 'down' : ($dc > 0 ? 'intermittent' : 'up');

            $total_checks += $tc;
            $up_checks += $uc;
            $down_checks += $dc;

            $report_rows[] = [
                'period' => $row['bucket_time'],
                'avg_ms' => $avg_ms,
                'peak_ms' => $pk_ms,
                'uptime_pct' => $upt,
                'total_checks' => $tc,
                'down_checks' => $dc
            ];
        }
    } else {
        // --- HIGH-RESOLUTION MODE (1h, 6h, 24h, 48h) ---
        $hours = match($period) {
            '1h'  => 1,
            '6h'  => 6,
            '48h' => 48,
            default => 24
        };
        $stmt = $db->prepare("
            SELECT latency, status, recorded_at
            FROM netwatch_history
            WHERE netwatch_id = ? AND recorded_at >= DATE_SUB(NOW(), INTERVAL ? HOUR)
            ORDER BY recorded_at ASC
        ");
        $stmt->execute([$id, $hours]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $fmt = ($hours > 24) ? 'd/m H:i' : 'H:i';
        foreach ($rows as $h) {
            $lat = round((float)$h['latency'], 2);
            $st = $h['status'];
            $labels[] = date($fmt, strtotime($h['recorded_at']));
            $data[] = $lat;
            $statuses[] = $st;
            $total_checks++;
            if ($st === 'up') $up_checks++;
            if ($st === 'down') $down_checks++;
            $report_rows[] = [
                'period' => $h['recorded_at'],
                'avg_ms' => $lat,
                'peak_ms' => $lat,
                'uptime_pct' => ($st === 'up' ? 100 : 0),
                'total_checks' => 1,
                'down_checks' => ($st === 'down' ? 1 : 0)
            ];
        }
    }

    if ($export === 'csv') {
        $safe_name = preg_replace('/[^a-zA-Z0-9_\-]/', '_', $targetName);
        $safe_period = preg_replace('/[^a-zA-Z0-9_\-]/', '_', $period_label);
        header('Content-Type: text/csv; charset=utf-8');
        header("Content-Disposition: attachment; filename=\"netwatch_report_{$safe_name}_{$safe_period}.csv\"");
        $out = fopen('php://output', 'w');
        fputcsv($out, ['Period', 'Avg Latency (ms)', 'Peak Latency (ms)', 'Uptime (%)', 'Total Checks', 'Down Checks']);
        foreach ($report_rows as $rr) {
            fputcsv($out, [$rr['period'], $rr['avg_ms'], $rr['peak_ms'], $rr['uptime_pct'], $rr['total_checks'], $rr['down_checks']]);
        }
        fclose($out);
        exit;
    }

    $count = count($data);
    $nonZero = array_values(array_filter($data, fn($v) => $v > 0));
    $current_ms = $count > 0 ? end($data) : 0.0;
    $avg_ms = count($nonZero) > 0 ? round(array_sum($nonZero) / count($nonZero), 2) : 0.0;
    $peak_ms = !empty($peak_series) ? max($peak_series) : ($count > 0 ? max($data) : 0.0);
    $uptime_pct = $total_checks > 0 ? round(($up_checks / $total_checks) * 100, 2) : 0.0;

    json_response([
        'mode' => $mode,
        'period_label' => $period_label,
        'labels' => $labels,
        'data' => $data,
        'peak_series' => $peak_series,
        'status' => $statuses,
        'stats' => [
            'current_ms' => $current_ms,
            'avg_ms' => $avg_ms,
            'peak_ms' => $peak_ms,
            'uptime_pct' => $uptime_pct,
            'total_checks' => $total_checks,
            'down_checks' => $down_checks
        ]
    ]);
} catch (Exception $e) {
    json_response(['error' => $e->getMessage()], 500);
}
