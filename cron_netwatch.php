<?php
/**
 * Netwatch Background Scanner
 * Runs as a cron job to check host availability
 */
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/notifications.php';

$is_cli = (php_sapi_name() === 'cli');

// Security: Allow CLI, session-based admin auth, or secret key
if (!$is_cli) {
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
    $key = $_GET['key'] ?? '';
    $secret = Settings::get('cron_key', 'your-secret-key-change-me');
    
    if (!isset($_SESSION['user_id']) || !is_admin()) {
        if ($key !== $secret) {
            header('HTTP/1.1 403 Forbidden');
            die("Unauthorized. Run via CLI, log in as admin, or provide a valid key.");
        }
    }
    session_write_close();
}

// Set execution time limit to 5 minutes to allow for multiple pings
set_time_limit(300);

$db = get_db_connection();

// Fetch all targets that need checking based on interval
$targets = $db->query("SELECT *, TIMESTAMPDIFF(SECOND, last_bw_poll, NOW()) AS bw_dt_sec FROM netwatch WHERE last_check IS NULL OR TIMESTAMPDIFF(SECOND, last_check, NOW()) >= ping_interval")->fetchAll();

/**
 * Execute ICMP ping across multiple hosts concurrently using proc_open()
 * Prevents sequential timeout stalls when monitoring 100+ devices.
 */
function netwatch_ping_batch(array $hosts, int $concurrency = 25): array {
    $is_win = (strtoupper(substr(PHP_OS, 0, 3)) === 'WIN');
    $results = [];
    $can_proc = function_exists('proc_open');

    foreach (array_chunk($hosts, $concurrency) as $chunk) {
        $procs = [];
        foreach ($chunk as $host) {
            $cmd = $is_win
                ? "ping -n 1 -w 1000 " . escapeshellarg($host) . " 2>&1"
                : "ping -c 1 -W 1 " . escapeshellarg($host) . " 2>&1";

            if ($can_proc) {
                $spec = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
                $proc = @proc_open($cmd, $spec, $pipes);
                if (is_resource($proc)) {
                    fclose($pipes[0]);
                    stream_set_blocking($pipes[1], false);
                    stream_set_blocking($pipes[2], false);
                    $procs[$host] = ['proc' => $proc, 'pipes' => $pipes, 'out' => ''];
                    continue;
                }
            }

            // Fallback to sequential exec if proc_open is unavailable
            $output = [];
            $code = -1;
            exec($cmd, $output, $code);
            $results[$host] = ['code' => $code, 'output' => implode("\n", $output)];
        }

        // Wait and collect concurrent process outputs
        while (!empty($procs)) {
            foreach ($procs as $host => &$p) {
                $p['out'] .= stream_get_contents($p['pipes'][1]);
                $p['out'] .= stream_get_contents($p['pipes'][2]);
                $status = proc_get_status($p['proc']);
                if (!$status['running']) {
                    $p['out'] .= stream_get_contents($p['pipes'][1]);
                    $p['out'] .= stream_get_contents($p['pipes'][2]);
                    fclose($p['pipes'][1]);
                    fclose($p['pipes'][2]);
                    $exit = proc_close($p['proc']);
                    $code = ($status['exitcode'] !== -1) ? $status['exitcode'] : $exit;
                    $results[$host] = ['code' => $code, 'output' => $p['out']];
                    unset($procs[$host]);
                }
            }
            unset($p);
            if (!empty($procs)) {
                usleep(20000); // 20ms poll interval
            }
        }
    }

    return $results;
}

echo "Starting Netwatch Scan at " . date('Y-m-d H:i:s') . "\n";

$unique_hosts = array_values(array_unique(array_filter(array_map(function($t) {
    return trim($t['host']);
}, $targets))));
$ping_results = !empty($unique_hosts) ? netwatch_ping_batch($unique_hosts, 25) : [];

foreach ($targets as $t) {
    $host = trim($t['host']);
    $id = $t['id'];
    $current_status = $t['status'];
    $fail_count = (int)$t['fail_count'];
    $threshold = (int)$t['fail_threshold'];

    // Basic Ping check (from concurrent batch)
    $is_up = false;
    $ping_res = $ping_results[$host] ?? ['code' => -1, 'output' => ''];
    $result = $ping_res['code'];
    $output_str = $ping_res['output'];

    if ($result === 0) {
        if (strtoupper(substr(PHP_OS, 0, 3)) === 'WIN') {
            // Windows reply check: must have "Reply from", not "unreachable", and must contain bytes/TTL data
            if (stripos($output_str, "Reply from") !== false 
                && stripos($output_str, "unreachable") === false 
                && (stripos($output_str, "bytes=") !== false || stripos($output_str, "TTL=") !== false)) {
                $is_up = true;
            }
        } else {
            // Linux check
            if (strpos($output_str, 'bytes from') !== false) {
                $is_up = true;
            }
        }
    }

    $latency = 0;
    if (preg_match('/time[=<]\s*([\d.]+)\s*ms/i', $output_str, $matches)) {
        $latency = (float)$matches[1];
    }

    $new_status = $current_status;
    $new_fail_count = $fail_count;
    $update_fields = [];
    $update_fields[] = "last_check = NOW()";

    if ($is_up) {
        $temp_status = 'up';
        $new_fail_count = 0;
        $update_fields[] = "last_up = NOW()";
    } else {
        $new_fail_count++;
        if ($new_fail_count >= $threshold) {
            $temp_status = 'down';
            // Only update last_down if it just went down
            if ($current_status !== 'down') {
                $update_fields[] = "last_down = NOW()";
            }
        } else {
            $temp_status = 'unknown'; 
        }
    }

    // Intermittent Check based on history
    $new_status = $temp_status;
    try {
        $hist_stmt = $db->prepare("SELECT status FROM netwatch_history WHERE netwatch_id = ? ORDER BY id DESC LIMIT 9");
        $hist_stmt->execute([$id]);
        $history = $hist_stmt->fetchAll(PDO::FETCH_COLUMN);
        
        $hist_up = ($temp_status === 'up') ? 1 : 0;
        $hist_down = ($temp_status === 'down' || $temp_status === 'unknown') ? 1 : 0;
        
        foreach ($history as $h_status) {
            if ($h_status === 'up') $hist_up++;
            if ($h_status === 'down' || $h_status === 'unknown') $hist_down++;
        }
        
        // If it's fluctuating (at least 2 up and 2 down in the last 10 checks)
        if ($hist_up >= 2 && $hist_down >= 2) {
            $new_status = 'intermittent';
        }
    } catch (Exception $e) { /* silent on history fetch error */ }

    // State Change & Notifications Logic
    if ($new_status !== $current_status && $new_status !== 'unknown') {
        if ($new_status === 'up') {
            $duration_text = '';
            if (!empty($t['last_down'])) {
                $down_time = strtotime($t['last_down']);
                $up_time = time();
                $diff = $up_time - $down_time;
                $h = floor($diff / 3600);
                $m = floor(($diff % 3600) / 60);
                $s = $diff % 60;
                $duration_text = ($h > 0 ? "{$h}h " : "") . ($m > 0 ? "{$m}m " : "") . "{$s}s";
            }
            log_netwatch_change($id, $host, 'up');
            send_netwatch_notification($t, 'up', $duration_text, $latency);
        } else if ($new_status === 'down') {
            log_netwatch_change($id, $host, 'down');
            send_netwatch_notification($t, 'down', '', $latency);
        } else if ($new_status === 'intermittent') {
            log_netwatch_change($id, $host, 'intermittent');
            send_netwatch_notification($t, 'intermittent', '', $latency);
        }
    }

    $update_fields[] = "status = '$new_status'";
    $update_fields[] = "fail_count = $new_fail_count";

    $sql = "UPDATE netwatch SET " . implode(', ', $update_fields) . " WHERE id = $id";
    try {
        $db->exec($sql);
    } catch (Exception $e) {
        echo "Error updating target $host: " . $e->getMessage() . "\n";
    }

    // Recording History & Permanent Daily Summary
    try {
        $stmt = $db->prepare("INSERT INTO netwatch_history (netwatch_id, latency, status) VALUES (?, ?, ?)");
        $stmt->execute([$id, $latency, $new_status]);

        $is_up_inc = ($new_status === 'up') ? 1 : 0;
        $is_down_inc = ($new_status === 'down') ? 1 : 0;
        $db->prepare("
            INSERT INTO netwatch_daily_stats
                (netwatch_id, stat_date, total_checks, up_checks, down_checks, avg_latency, peak_latency, min_latency)
            VALUES (?, CURDATE(), 1, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE
                avg_latency = CASE WHEN VALUES(avg_latency) > 0 THEN ROUND(((avg_latency * GREATEST(1, up_checks)) + VALUES(avg_latency)) / (GREATEST(0, up_checks) + 1), 2) ELSE avg_latency END,
                peak_latency = GREATEST(peak_latency, VALUES(peak_latency)),
                min_latency = CASE WHEN VALUES(min_latency) > 0 AND (min_latency <= 0 OR VALUES(min_latency) < min_latency) THEN VALUES(min_latency) ELSE min_latency END,
                up_checks = up_checks + VALUES(up_checks),
                down_checks = down_checks + VALUES(down_checks),
                total_checks = total_checks + 1
        ")->execute([$id, $is_up_inc, $is_down_inc, $latency, $latency, $latency]);
    } catch (Exception $e) { /* silent */ }

    // Optional SNMP Bandwidth Polling (opt-in only, skipped when host is DOWN to avoid lag)
    if (!empty($t['bw_enabled']) && $is_up && extension_loaded('snmp') && !empty($t['bw_if_index'])) {
        try {
            snmp_set_quick_print(1);
            snmp_set_valueretrieval(SNMP_VALUE_PLAIN);
            $snmp_ip = trim((string)($t['bw_snmp_host'] ?: $host));
            $snmp_comm = trim((string)($t['bw_snmp_community'] ?: 'public'));
            $if_idx = (int)$t['bw_if_index'];
            $bw_mode = $t['bw_mode'] ?? 'snmp_if';

            $curr_in = false;
            $curr_out = false;
            if ($bw_mode === 'mikrotik_queue') {
                // MikroTik Simple Queue MIB: mtxrQueueSimpleBytesIn (.8) & BytesOut (.9)
                $curr_in  = @snmp2_get($snmp_ip, $snmp_comm, ".1.3.6.1.4.1.14988.1.1.2.1.1.8.{$if_idx}", 750000, 1);
                $curr_out = @snmp2_get($snmp_ip, $snmp_comm, ".1.3.6.1.4.1.14988.1.1.2.1.1.9.{$if_idx}", 750000, 1);
            } else {
                // Standard IF-MIB 64-bit HC counters with 32-bit fallback
                $curr_in  = @snmp2_get($snmp_ip, $snmp_comm, ".1.3.6.1.2.1.31.1.1.1.6.{$if_idx}", 750000, 1);
                $curr_out = @snmp2_get($snmp_ip, $snmp_comm, ".1.3.6.1.2.1.31.1.1.1.10.{$if_idx}", 750000, 1);
                if ($curr_in === false || $curr_out === false) {
                    $curr_in  = @snmp2_get($snmp_ip, $snmp_comm, ".1.3.6.1.2.1.2.2.1.10.{$if_idx}", 750000, 1);
                    $curr_out = @snmp2_get($snmp_ip, $snmp_comm, ".1.3.6.1.2.1.2.2.1.16.{$if_idx}", 750000, 1);
                }
            }

            if ($curr_in !== false && $curr_out !== false && is_numeric($curr_in) && is_numeric($curr_out)) {
                $in_val = (float)$curr_in;
                $out_val = (float)$curr_out;
                $rx_bps = 0;
                $tx_bps = 0;

                if ($t['last_bw_in_bytes'] !== null && $t['last_bw_out_bytes'] !== null && !empty($t['last_bw_poll'])) {
                    $dt = isset($t['bw_dt_sec']) && $t['bw_dt_sec'] !== null ? (int)$t['bw_dt_sec'] : (time() - strtotime($t['last_bw_poll']));
                    if ($dt > 0 && $dt <= 86400) {
                        $d_in  = ($in_val >= (float)$t['last_bw_in_bytes']) ? ($in_val - (float)$t['last_bw_in_bytes']) : 0;
                        $d_out = ($out_val >= (float)$t['last_bw_out_bytes']) ? ($out_val - (float)$t['last_bw_out_bytes']) : 0;
                        $rx_bps = (int)round(($d_in * 8) / $dt);
                        $tx_bps = (int)round(($d_out * 8) / $dt);

                        $db->prepare("INSERT INTO netwatch_bw_history (netwatch_id, rx_bps, tx_bps) VALUES (?, ?, ?)")
                           ->execute([$id, $rx_bps, $tx_bps]);

                        $db->prepare("
                            INSERT INTO netwatch_bw_daily_stats
                                (netwatch_id, stat_date, sample_count, avg_rx_bps, avg_tx_bps, peak_rx_bps, peak_tx_bps, total_rx_bytes, total_tx_bytes)
                            VALUES (?, CURDATE(), 1, ?, ?, ?, ?, ?, ?)
                            ON DUPLICATE KEY UPDATE
                                avg_rx_bps = ROUND(((avg_rx_bps * sample_count) + VALUES(avg_rx_bps)) / (sample_count + 1)),
                                avg_tx_bps = ROUND(((avg_tx_bps * sample_count) + VALUES(avg_tx_bps)) / (sample_count + 1)),
                                peak_rx_bps = GREATEST(peak_rx_bps, VALUES(peak_rx_bps)),
                                peak_tx_bps = GREATEST(peak_tx_bps, VALUES(peak_tx_bps)),
                                total_rx_bytes = total_rx_bytes + VALUES(total_rx_bytes),
                                total_tx_bytes = total_tx_bytes + VALUES(total_tx_bytes),
                                sample_count = sample_count + 1
                        ")->execute([$id, $rx_bps, $tx_bps, $rx_bps, $tx_bps, (int)round($d_in), (int)round($d_out)]);
                    }
                }

                $db->prepare("UPDATE netwatch SET last_bw_in_bytes = ?, last_bw_out_bytes = ?, last_bw_poll = NOW(), last_rx_bps = ?, last_tx_bps = ? WHERE id = ?")
                   ->execute([(int)$in_val, (int)$out_val, $rx_bps, $tx_bps, $id]);
            }
        } catch (Exception $e) { /* silent on SNMP error */ }
    }

    echo "Target $host: ". strtoupper($new_status) . " ({$latency}ms) (Fails: $new_fail_count)\n";
}

/**
 * Helper to log status changes in audit_logs
 */
function log_netwatch_change($id, $host, $status) {
    global $db;
    try {
        $message = "Netwatch: Host $host is now " . strtoupper($status);
        $stmt = $db->prepare("INSERT INTO audit_logs (action, target_type, target_id, details) VALUES (?, 'netwatch', ?, ?)");
        $stmt->execute(['STATUS_CHANGE', $id, $message]);
    } catch (Exception $e) {
        // Silently fail
    }
}

/**
 * Helper to send notifications
 */
function send_netwatch_notification($target, $status, $duration = '', $latency = null) {
    if ($target['notify'] == 1) {
        // Check Maintenance Mode
        if (!empty($target['maintenance_until']) && strtotime($target['maintenance_until']) > time()) {
            return; // SNOOZED
        }
        NotificationHelper::notifyNetwatch($target['name'], $target['host'], $status, $duration, $latency);
    }
}
