<?php
/**
 * API: Get Netwatch Bandwidth History (Hourly, Monthly, Yearly & CSV Export)
 */
require_once '../includes/config.php';
require_once '../includes/db.php';

session_start();
if (!isset($_SESSION['user_id'])) {
    json_response(['error' => 'Unauthorized'], 401);
}
session_write_close();

$id     = (int)($_GET['id'] ?? 0);
$hours  = (int)($_GET['hours'] ?? 24);
$month  = trim((string)($_GET['month'] ?? ''));
$year   = trim((string)($_GET['year'] ?? ''));
$export = trim((string)($_GET['export'] ?? ''));

if ($id <= 0) {
    json_response(['error' => 'Missing target id'], 400);
}

function nw_format_bytes($bytes) {
    $bytes = (float)$bytes;
    if ($bytes <= 0) return '0 B';
    $units = ['B', 'KB', 'MB', 'GB', 'TB', 'PB'];
    $i = (int)floor(log($bytes, 1024));
    $i = min($i, count($units) - 1);
    return round($bytes / pow(1024, $i), 2) . ' ' . $units[$i];
}

$db = get_db_connection();

try {
    $tStmt = $db->prepare("SELECT name, host, bw_if_name FROM netwatch WHERE id = ?");
    $tStmt->execute([$id]);
    $tInfo = $tStmt->fetch(PDO::FETCH_ASSOC);
    $targetName = $tInfo ? ($tInfo['name'] ?: $tInfo['host']) : ('host_' . $id);

    $labels = [];
    $rx = [];
    $tx = [];
    $peak_rx_series = [];
    $peak_tx_series = [];
    $report_rows = [];
    $total_rx_bytes = 0;
    $total_tx_bytes = 0;
    $mode = 'hours';
    $period_label = $hours . 'h';

    if ($month !== '' && preg_match('/^\d{4}-\d{2}$/', $month)) {
        $mode = 'month';
        $period_label = date('M Y', strtotime($month . '-01'));
        $start_date = $month . '-01';
        $end_date   = date('Y-m-t', strtotime($start_date));

        $stmt = $db->prepare("
            SELECT stat_date, avg_rx_bps, avg_tx_bps, peak_rx_bps, peak_tx_bps, total_rx_bytes, total_tx_bytes
            FROM netwatch_bw_daily_stats
            WHERE netwatch_id = ? AND stat_date BETWEEN ? AND ?
            ORDER BY stat_date ASC
        ");
        $stmt->execute([$id, $start_date, $end_date]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $avg_rx = round((float)$row['avg_rx_bps'] / 1000000, 2);
            $avg_tx = round((float)$row['avg_tx_bps'] / 1000000, 2);
            $pk_rx  = round((float)$row['peak_rx_bps'] / 1000000, 2);
            $pk_tx  = round((float)$row['peak_tx_bps'] / 1000000, 2);
            $b_rx   = (float)$row['total_rx_bytes'];
            $b_tx   = (float)$row['total_tx_bytes'];

            $labels[] = date('d M', strtotime($row['stat_date']));
            $rx[] = $avg_rx;
            $tx[] = $avg_tx;
            $peak_rx_series[] = $pk_rx;
            $peak_tx_series[] = $pk_tx;
            $total_rx_bytes += $b_rx;
            $total_tx_bytes += $b_tx;
            $report_rows[] = [
                'period' => $row['stat_date'],
                'avg_rx' => $avg_rx, 'avg_tx' => $avg_tx,
                'peak_rx' => $pk_rx, 'peak_tx' => $pk_tx,
                'rx_gb' => round($b_rx / 1073741824, 3),
                'tx_gb' => round($b_tx / 1073741824, 3)
            ];
        }
    } elseif ($year !== '' && preg_match('/^\d{4}$/', $year)) {
        $mode = 'year';
        $period_label = 'Year ' . $year;

        $stmt = $db->prepare("
            SELECT
                DATE_FORMAT(stat_date, '%Y-%m') as ym,
                ROUND(SUM(avg_rx_bps * sample_count) / GREATEST(1, SUM(sample_count))) as avg_rx_bps,
                ROUND(SUM(avg_tx_bps * sample_count) / GREATEST(1, SUM(sample_count))) as avg_tx_bps,
                MAX(peak_rx_bps) as peak_rx_bps,
                MAX(peak_tx_bps) as peak_tx_bps,
                SUM(total_rx_bytes) as total_rx_bytes,
                SUM(total_tx_bytes) as total_tx_bytes
            FROM netwatch_bw_daily_stats
            WHERE netwatch_id = ? AND YEAR(stat_date) = ?
            GROUP BY DATE_FORMAT(stat_date, '%Y-%m')
            ORDER BY ym ASC
        ");
        $stmt->execute([$id, (int)$year]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $avg_rx = round((float)$row['avg_rx_bps'] / 1000000, 2);
            $avg_tx = round((float)$row['avg_tx_bps'] / 1000000, 2);
            $pk_rx  = round((float)$row['peak_rx_bps'] / 1000000, 2);
            $pk_tx  = round((float)$row['peak_tx_bps'] / 1000000, 2);
            $b_rx   = (float)$row['total_rx_bytes'];
            $b_tx   = (float)$row['total_tx_bytes'];

            $labels[] = date('M Y', strtotime($row['ym'] . '-01'));
            $rx[] = $avg_rx;
            $tx[] = $avg_tx;
            $peak_rx_series[] = $pk_rx;
            $peak_tx_series[] = $pk_tx;
            $total_rx_bytes += $b_rx;
            $total_tx_bytes += $b_tx;
            $report_rows[] = [
                'period' => $row['ym'],
                'avg_rx' => $avg_rx, 'avg_tx' => $avg_tx,
                'peak_rx' => $pk_rx, 'peak_tx' => $pk_tx,
                'rx_gb' => round($b_rx / 1073741824, 3),
                'tx_gb' => round($b_tx / 1073741824, 3)
            ];
        }
    } elseif ($hours > 48) {
        $stmt = $db->prepare("
            SELECT
                DATE_FORMAT(recorded_at, '%Y-%m-%d %H:00:00') as bucket_time,
                ROUND(AVG(rx_bps)) as rx_bps,
                ROUND(AVG(tx_bps)) as tx_bps,
                MAX(rx_bps) as peak_rx_bps,
                MAX(tx_bps) as peak_tx_bps
            FROM netwatch_bw_history
            WHERE netwatch_id = ? AND recorded_at >= DATE_SUB(NOW(), INTERVAL ? HOUR)
            GROUP BY DATE_FORMAT(recorded_at, '%Y-%m-%d %H:00:00')
            ORDER BY bucket_time ASC
        ");
        $stmt->execute([$id, $hours]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $avg_rx = round((float)$row['rx_bps'] / 1000000, 2);
            $avg_tx = round((float)$row['tx_bps'] / 1000000, 2);
            $pk_rx  = round((float)$row['peak_rx_bps'] / 1000000, 2);
            $pk_tx  = round((float)$row['peak_tx_bps'] / 1000000, 2);
            $labels[] = date('d/m H:i', strtotime($row['bucket_time']));
            $rx[] = $avg_rx;
            $tx[] = $avg_tx;
            $peak_rx_series[] = $pk_rx;
            $peak_tx_series[] = $pk_tx;
            $report_rows[] = [
                'period' => $row['bucket_time'],
                'avg_rx' => $avg_rx, 'avg_tx' => $avg_tx,
                'peak_rx' => $pk_rx, 'peak_tx' => $pk_tx,
                'rx_gb' => '-', 'tx_gb' => '-'
            ];
        }
        $days = max(1, (int)ceil($hours / 24));
        $vStmt = $db->prepare("
            SELECT COALESCE(SUM(total_rx_bytes), 0) as rx_b, COALESCE(SUM(total_tx_bytes), 0) as tx_b
            FROM netwatch_bw_daily_stats
            WHERE netwatch_id = ? AND stat_date >= DATE_SUB(CURDATE(), INTERVAL ? DAY)
        ");
        $vStmt->execute([$id, $days]);
        $vol = $vStmt->fetch(PDO::FETCH_ASSOC);
        $total_rx_bytes = (float)($vol['rx_b'] ?? 0);
        $total_tx_bytes = (float)($vol['tx_b'] ?? 0);
    } else {
        $stmt = $db->prepare("
            SELECT rx_bps, tx_bps, recorded_at
            FROM netwatch_bw_history
            WHERE netwatch_id = ? AND recorded_at >= DATE_SUB(NOW(), INTERVAL ? HOUR)
            ORDER BY recorded_at ASC
        ");
        $stmt->execute([$id, max(1, $hours)]);
        $fmt = ($hours > 24) ? 'd/m H:i' : 'H:i';
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $r_val = round((float)$row['rx_bps'] / 1000000, 3);
            $t_val = round((float)$row['tx_bps'] / 1000000, 3);
            $labels[] = date($fmt, strtotime($row['recorded_at']));
            $rx[] = $r_val;
            $tx[] = $t_val;
            $report_rows[] = [
                'period' => $row['recorded_at'],
                'avg_rx' => $r_val, 'avg_tx' => $t_val,
                'peak_rx' => $r_val, 'peak_tx' => $t_val,
                'rx_gb' => '-', 'tx_gb' => '-'
            ];
        }
    }

    if ($export === 'csv') {
        $safe_name = preg_replace('/[^a-zA-Z0-9_\-]/', '_', $targetName);
        $safe_period = preg_replace('/[^a-zA-Z0-9_\-]/', '_', $period_label);
        header('Content-Type: text/csv; charset=utf-8');
        header("Content-Disposition: attachment; filename=\"netwatch_bw_{$safe_name}_{$safe_period}.csv\"");
        $out = fopen('php://output', 'w');
        fputcsv($out, ['Period', 'Avg Download (Mbps)', 'Avg Upload (Mbps)', 'Peak Download (Mbps)', 'Peak Upload (Mbps)', 'Total Download (GB)', 'Total Upload (GB)']);
        foreach ($report_rows as $rr) {
            fputcsv($out, [$rr['period'], $rr['avg_rx'], $rr['avg_tx'], $rr['peak_rx'], $rr['peak_tx'], $rr['rx_gb'], $rr['tx_gb']]);
        }
        fclose($out);
        exit;
    }

    $count = count($rx);
    json_response([
        'mode' => $mode,
        'period_label' => $period_label,
        'interface' => $tInfo['bw_if_name'] ?? '',
        'labels' => $labels,
        'rx' => $rx,
        'tx' => $tx,
        'stats' => [
            'current_rx' => $count > 0 ? end($rx) : 0.0,
            'current_tx' => $count > 0 ? end($tx) : 0.0,
            'peak_rx' => !empty($peak_rx_series) ? max($peak_rx_series) : ($count > 0 ? max($rx) : 0.0),
            'peak_tx' => !empty($peak_tx_series) ? max($peak_tx_series) : ($count > 0 ? max($tx) : 0.0),
            'avg_rx' => $count > 0 ? round(array_sum($rx) / $count, 2) : 0.0,
            'avg_tx' => $count > 0 ? round(array_sum($tx) / $count, 2) : 0.0,
            'total_rx_human' => nw_format_bytes($total_rx_bytes),
            'total_tx_human' => nw_format_bytes($total_tx_bytes)
        ]
    ]);
} catch (Exception $e) {
    json_response(['error' => $e->getMessage()], 500);
}
