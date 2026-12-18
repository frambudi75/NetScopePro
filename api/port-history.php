<?php
/**
 * NetScope Pro - Port Traffic History & Monthly/Yearly Reporting API
 */
require_once '../includes/config.php';
require_once '../includes/db.php';

session_start();
if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    header('Content-Type: application/json');
    echo json_encode(['error' => 'Unauthorized']);
    exit;
}
session_write_close();

$db = get_db_connection();
$switch_id = (int)($_GET['id'] ?? 0);
$port_name = $_GET['port'] ?? '';
$hours     = (int)($_GET['hours'] ?? 6);
$month     = trim((string)($_GET['month'] ?? ''));
$year      = trim((string)($_GET['year'] ?? ''));
$export    = trim((string)($_GET['export'] ?? ''));

if (!$switch_id || !$port_name) {
    json_response(['error' => 'Missing parameters'], 400);
}

function format_bytes_human($bytes) {
    $bytes = (float)$bytes;
    if ($bytes <= 0) return '0 B';
    $units = ['B', 'KB', 'MB', 'GB', 'TB', 'PB'];
    $i = (int)floor(log($bytes, 1024));
    $i = min($i, count($units) - 1);
    return round($bytes / pow(1024, $i), 2) . ' ' . $units[$i];
}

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
    // --- MONTHLY REPORT MODE (uses permanent switch_port_daily_stats) ---
    $mode = 'month';
    $period_label = date('M Y', strtotime($month . '-01'));
    $start_date = $month . '-01';
    $end_date   = date('Y-m-t', strtotime($start_date));

    $stmt = $db->prepare("
        SELECT stat_date, avg_rx_bps, avg_tx_bps, peak_rx_bps, peak_tx_bps, total_rx_bytes, total_tx_bytes, sample_count
        FROM switch_port_daily_stats
        WHERE switch_id = ? AND port_name = ? AND stat_date BETWEEN ? AND ?
        ORDER BY stat_date ASC
    ");
    $stmt->execute([$switch_id, $port_name, $start_date, $end_date]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($rows as $row) {
        $d_label = date('d M', strtotime($row['stat_date']));
        $avg_rx = round((float)$row['avg_rx_bps'] / 1000000, 2);
        $avg_tx = round((float)$row['avg_tx_bps'] / 1000000, 2);
        $pk_rx  = round((float)$row['peak_rx_bps'] / 1000000, 2);
        $pk_tx  = round((float)$row['peak_tx_bps'] / 1000000, 2);
        $b_rx   = (float)$row['total_rx_bytes'];
        $b_tx   = (float)$row['total_tx_bytes'];

        $labels[] = $d_label;
        $rx[] = $avg_rx;
        $tx[] = $avg_tx;
        $peak_rx_series[] = $pk_rx;
        $peak_tx_series[] = $pk_tx;
        $total_rx_bytes += $b_rx;
        $total_tx_bytes += $b_tx;

        $report_rows[] = [
            'period' => $row['stat_date'],
            'avg_rx' => $avg_rx,
            'avg_tx' => $avg_tx,
            'peak_rx' => $pk_rx,
            'peak_tx' => $pk_tx,
            'rx_gb' => round($b_rx / 1073741824, 3),
            'tx_gb' => round($b_tx / 1073741824, 3)
        ];
    }
} elseif ($year !== '' && preg_match('/^\d{4}$/', $year)) {
    // --- YEARLY REPORT MODE (12-month aggregation from switch_port_daily_stats) ---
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
        FROM switch_port_daily_stats
        WHERE switch_id = ? AND port_name = ? AND YEAR(stat_date) = ?
        GROUP BY DATE_FORMAT(stat_date, '%Y-%m')
        ORDER BY ym ASC
    ");
    $stmt->execute([$switch_id, $port_name, (int)$year]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($rows as $row) {
        $m_label = date('M Y', strtotime($row['ym'] . '-01'));
        $avg_rx = round((float)$row['avg_rx_bps'] / 1000000, 2);
        $avg_tx = round((float)$row['avg_tx_bps'] / 1000000, 2);
        $pk_rx  = round((float)$row['peak_rx_bps'] / 1000000, 2);
        $pk_tx  = round((float)$row['peak_tx_bps'] / 1000000, 2);
        $b_rx   = (float)$row['total_rx_bytes'];
        $b_tx   = (float)$row['total_tx_bytes'];

        $labels[] = $m_label;
        $rx[] = $avg_rx;
        $tx[] = $avg_tx;
        $peak_rx_series[] = $pk_rx;
        $peak_tx_series[] = $pk_tx;
        $total_rx_bytes += $b_rx;
        $total_tx_bytes += $b_tx;

        $report_rows[] = [
            'period' => $row['ym'],
            'avg_rx' => $avg_rx,
            'avg_tx' => $avg_tx,
            'peak_rx' => $pk_rx,
            'peak_tx' => $pk_tx,
            'rx_gb' => round($b_rx / 1073741824, 3),
            'tx_gb' => round($b_tx / 1073741824, 3)
        ];
    }
} elseif ($hours > 48) {
    // --- MULTI-DAY MODE (7d / 30d): hourly downsampled for fast Chart.js rendering ---
    $mode = 'hours';
    $stmt = $db->prepare("
        SELECT
            DATE_FORMAT(recorded_at, '%Y-%m-%d %H:00:00') as bucket_time,
            ROUND(AVG(rx_bps)) as rx_bps,
            ROUND(AVG(tx_bps)) as tx_bps,
            MAX(rx_bps) as peak_rx_bps,
            MAX(tx_bps) as peak_tx_bps
        FROM switch_port_history
        WHERE switch_id = ? AND port_name = ?
          AND recorded_at >= DATE_SUB(NOW(), INTERVAL ? HOUR)
        GROUP BY DATE_FORMAT(recorded_at, '%Y-%m-%d %H:00:00')
        ORDER BY bucket_time ASC
    ");
    $stmt->execute([$switch_id, $port_name, $hours]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($rows as $row) {
        $labels[] = date('d/m H:i', strtotime($row['bucket_time']));
        $avg_rx = round((float)$row['rx_bps'] / 1000000, 2);
        $avg_tx = round((float)$row['tx_bps'] / 1000000, 2);
        $pk_rx  = round((float)$row['peak_rx_bps'] / 1000000, 2);
        $pk_tx  = round((float)$row['peak_tx_bps'] / 1000000, 2);
        $rx[] = $avg_rx;
        $tx[] = $avg_tx;
        $peak_rx_series[] = $pk_rx;
        $peak_tx_series[] = $pk_tx;
        $report_rows[] = [
            'period' => $row['bucket_time'],
            'avg_rx' => $avg_rx,
            'avg_tx' => $avg_tx,
            'peak_rx' => $pk_rx,
            'peak_tx' => $pk_tx,
            'rx_gb' => '-',
            'tx_gb' => '-'
        ];
    }

    // Fetch exact total volume from daily stats for the same day window
    try {
        $days = max(1, (int)ceil($hours / 24));
        $vStmt = $db->prepare("
            SELECT COALESCE(SUM(total_rx_bytes), 0) as rx_b, COALESCE(SUM(total_tx_bytes), 0) as tx_b
            FROM switch_port_daily_stats
            WHERE switch_id = ? AND port_name = ? AND stat_date >= DATE_SUB(CURDATE(), INTERVAL ? DAY)
        ");
        $vStmt->execute([$switch_id, $port_name, $days]);
        $vol = $vStmt->fetch(PDO::FETCH_ASSOC);
        $total_rx_bytes = (float)($vol['rx_b'] ?? 0);
        $total_tx_bytes = (float)($vol['tx_b'] ?? 0);
    } catch (Exception $e) {}
} else {
    // --- HIGH-RESOLUTION MODE (1h - 48h) ---
    $mode = 'hours';
    $stmt = $db->prepare("
        SELECT rx_bps, tx_bps, recorded_at
        FROM switch_port_history
        WHERE switch_id = ? AND port_name = ?
          AND recorded_at >= DATE_SUB(NOW(), INTERVAL ? HOUR)
        ORDER BY recorded_at ASC
    ");
    $stmt->execute([$switch_id, $port_name, max(1, $hours)]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $label_format = ($hours > 24) ? 'd/m H:i' : 'H:i';
    foreach ($rows as $row) {
        $r_val = round((float)$row['rx_bps'] / 1000000, 2);
        $t_val = round((float)$row['tx_bps'] / 1000000, 2);
        $labels[] = date($label_format, strtotime($row['recorded_at']));
        $rx[] = $r_val;
        $tx[] = $t_val;
        $report_rows[] = [
            'period' => $row['recorded_at'],
            'avg_rx' => $r_val,
            'avg_tx' => $t_val,
            'peak_rx' => $r_val,
            'peak_tx' => $t_val,
            'rx_gb' => '-',
            'tx_gb' => '-'
        ];
    }
}

// Handle CSV Export download
if ($export === 'csv') {
    $safe_port = preg_replace('/[^a-zA-Z0-9_\-]/', '_', $port_name);
    $safe_period = preg_replace('/[^a-zA-Z0-9_\-]/', '_', $period_label);
    header('Content-Type: text/csv; charset=utf-8');
    header("Content-Disposition: attachment; filename=\"traffic_report_{$safe_port}_{$safe_period}.csv\"");
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Period', 'Avg Download (Mbps)', 'Avg Upload (Mbps)', 'Peak Download (Mbps)', 'Peak Upload (Mbps)', 'Total Download (GB)', 'Total Upload (GB)']);
    foreach ($report_rows as $rr) {
        fputcsv($out, [$rr['period'], $rr['avg_rx'], $rr['avg_tx'], $rr['peak_rx'], $rr['peak_tx'], $rr['rx_gb'], $rr['tx_gb']]);
    }
    fclose($out);
    exit;
}

header('Content-Type: application/json');

$count = count($rx);
$current_rx = $count > 0 ? end($rx) : 0.0;
$current_tx = $count > 0 ? end($tx) : 0.0;
$peak_rx    = !empty($peak_rx_series) ? max($peak_rx_series) : ($count > 0 ? max($rx) : 0.0);
$peak_tx    = !empty($peak_tx_series) ? max($peak_tx_series) : ($count > 0 ? max($tx) : 0.0);
$avg_rx     = $count > 0 ? round(array_sum($rx) / $count, 2) : 0.0;
$avg_tx     = $count > 0 ? round(array_sum($tx) / $count, 2) : 0.0;

json_response([
    'mode' => $mode,
    'period_label' => $period_label,
    'labels' => $labels,
    'rx' => $rx,
    'tx' => $tx,
    'peak_rx_series' => $peak_rx_series,
    'peak_tx_series' => $peak_tx_series,
    'port' => $port_name,
    'hours' => $hours,
    'count' => $count,
    'stats' => [
        'current_rx' => $current_rx,
        'current_tx' => $current_tx,
        'peak_rx' => $peak_rx,
        'peak_tx' => $peak_tx,
        'avg_rx' => $avg_rx,
        'avg_tx' => $avg_tx,
        'total_rx_human' => format_bytes_human($total_rx_bytes),
        'total_tx_human' => format_bytes_human($total_tx_bytes)
    ]
]);
