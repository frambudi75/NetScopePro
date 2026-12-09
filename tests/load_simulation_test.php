<?php
/**
 * NetScope Pro - Multi-Device Monitoring Simulation & Load Test
 *
 * Non-destructive stress & scalability test:
 * 1. Simulates polling 50 switches x 48 ports (2,400 ports + history) via DB transactions
 * 2. Simulates 2,000 IPAM hosts and measures subnet usage & topology query speed
 * 3. Benchmarks concurrent Netwatch ping batching across 50 hosts (mix of localhost + unreachable)
 * 4. Runs live HTTP smoke & 20-request concurrent burst load test against a target URL
 *
 * Usage:
 *   php tests/load_simulation_test.php --url=http://192.168.5.13:2025
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/network.php';

$baseUrl = 'http://localhost/netscopepro';
$appUser = 'admin';
$appPass = 'admin';
foreach ($argv ?? [] as $arg) {
    if (strpos($arg, '--url=') === 0) $baseUrl = rtrim(substr($arg, 6), '/');
    if (strpos($arg, '--user=') === 0) $appUser = substr($arg, 7);
    if (strpos($arg, '--pass=') === 0) $appPass = substr($arg, 7);
}

echo "====================================================================\n";
echo "  NetScope Pro - Multi-Device Simulation & Load Test\n";
echo "  Target HTTP: {$baseUrl}\n";
echo "====================================================================\n\n";

$db = get_db_connection();
$failures = 0;

// -------------------------------------------------------------------------
// SIM 1: 50 Switches x 48 Ports (2,400 ports) DB Polling Throughput
// -------------------------------------------------------------------------
echo "[SIM 1] Polling 50 Switches x 48 Ports (2,400 port records + history)...\n";
$createdSwitchIds = [];
try {
    $t0 = microtime(true);
    $insSw = $db->prepare("INSERT INTO switches (name, ip_addr, community, snmp_version, model, status) VALUES (?, ?, 'public', '2c', 'Cisco', 'up')");
    for ($s = 1; $s <= 50; $s++) {
        $insSw->execute(["SIM-SW-{$s}", "10.255.0.{$s}"]);
        $createdSwitchIds[] = (int)$db->lastInsertId();
    }

    $insMap = $db->prepare("
        INSERT INTO switch_port_map (mac_addr, switch_id, port_name, vlan_id, vlan_name, port_status, stp_state, port_type, port_speed)
        VALUES (?, ?, ?, 10, 'DATA', 'up', 'forwarding', 'ethernetCsmacd', 1000)
        ON DUPLICATE KEY UPDATE port_status = VALUES(port_status), updated_at = CURRENT_TIMESTAMP
    ");
    $insHist = $db->prepare("INSERT INTO switch_port_history (switch_id, port_name, rx_bps, tx_bps) VALUES (?, ?, ?, ?)");

    $totalPorts = 0;
    foreach ($createdSwitchIds as $idx => $swId) {
        $db->beginTransaction();
        for ($p = 1; $p <= 48; $p++) {
            $mac = sprintf("02:FF:%02X:%02X:%02X:%02X", ($idx >> 8) & 0xFF, $idx & 0xFF, ($p >> 8) & 0xFF, $p & 0xFF);
            $portName = "Gi1/0/{$p}";
            $insMap->execute([$mac, $swId, $portName]);
            $insHist->execute([$swId, $portName, rand(1000, 50000000), rand(1000, 50000000)]);
            $totalPorts++;
        }
        $db->commit();
    }
    $elapsed = round(microtime(true) - $t0, 3);
    $rate = $elapsed > 0 ? round($totalPorts / $elapsed) : $totalPorts;
    $memMb = round(memory_get_peak_usage(true) / 1048576, 2);
    echo "  -> Inserted {$totalPorts} ports + {$totalPorts} history rows across 50 switches in {$elapsed}s ({$rate} ports/sec, peak RAM {$memMb} MB)\n";
    if ($elapsed > 15.0) {
        echo "  [WARN] Slow DB throughput (>15s)\n";
        $failures++;
    } else {
        echo "  [PASS] Multi-switch transactional polling well within 240s cron budget\n";
    }
} finally {
    if ($db->inTransaction()) $db->rollBack();
    if (!empty($createdSwitchIds)) {
        $in = implode(',', array_map('intval', $createdSwitchIds));
        $db->exec("DELETE FROM switch_port_history WHERE switch_id IN ($in)");
        $db->exec("DELETE FROM switch_port_map WHERE switch_id IN ($in)");
        $db->exec("DELETE FROM switches WHERE id IN ($in)");
    }
}

// -------------------------------------------------------------------------
// SIM 2: 2,000 IPAM Hosts Query & Lookup Scale Test
// -------------------------------------------------------------------------
echo "\n[SIM 2] 2,000 IPAM Hosts Scale & Lookup Speed...\n";
$simSubnetId = 0;
try {
    $db->prepare("INSERT INTO subnets (subnet, mask, description) VALUES ('10.254.0.0', 20, 'SIM_LOAD_TEST')")->execute();
    $simSubnetId = (int)$db->lastInsertId();

    $t0 = microtime(true);
    $db->beginTransaction();
    $insIp = $db->prepare("INSERT INTO ip_addresses (subnet_id, ip_addr, mac_addr, hostname, state, confidence_score) VALUES (?, ?, ?, ?, 'active', 80)");
    for ($i = 1; $i <= 2000; $i++) {
        $third = (int)floor($i / 254);
        $fourth = ($i % 254) + 1;
        $ip = "10.254.{$third}.{$fourth}";
        $mac = sprintf("02:AA:00:%02X:%02X:%02X", $third, $fourth, $i & 0xFF);
        $insIp->execute([$simSubnetId, $ip, $mac, "sim-host-{$i}.local"]);
    }
    $db->commit();
    $insertMs = round((microtime(true) - $t0) * 1000, 2);

    $t1 = microtime(true);
    $usage = get_ip_usage_count($db, $simSubnetId);
    $found = find_subnet_for_ip($db, '10.254.3.100');
    $queryMs = round((microtime(true) - $t1) * 1000, 2);

    echo "  -> Seeded {$usage} IPs in {$insertMs} ms | Usage count + CIDR match took {$queryMs} ms\n";
    if ($usage === 2000 && (int)$found === $simSubnetId && $queryMs < 200) {
        echo "  [PASS] 2,000-host IPAM query fast ({$queryMs} ms)\n";
    } else {
        echo "  [FAIL] Unexpected count/lookup or slow query ({$queryMs} ms)\n";
        $failures++;
    }
} finally {
    if ($db->inTransaction()) $db->rollBack();
    if ($simSubnetId > 0) {
        $db->prepare("DELETE FROM ip_addresses WHERE subnet_id = ?")->execute([$simSubnetId]);
        $db->prepare("DELETE FROM subnets WHERE id = ?")->execute([$simSubnetId]);
    }
}

// -------------------------------------------------------------------------
// SIM 3: 50-Host Concurrent Netwatch Ping Batch Simulation
// -------------------------------------------------------------------------
echo "\n[SIM 3] Concurrent Ping Batch (50 hosts: localhost + 48 unreachable TEST-NET IPs)...\n";
$hosts = ['127.0.0.1', '127.0.0.1'];
for ($i = 1; $i <= 48; $i++) {
    $hosts[] = "192.0.2.{$i}"; // RFC 5737 TEST-NET-1 (unreachable/timeout)
}
$isWin = (strtoupper(substr(PHP_OS, 0, 3)) === 'WIN');
$t0 = microtime(true);
$completed = 0;
foreach (array_chunk($hosts, 25) as $chunk) {
    $procs = [];
    foreach ($chunk as $idx => $h) {
        $cmd = $isWin ? "ping -n 1 -w 800 " . escapeshellarg($h) . " 2>&1" : "ping -c 1 -W 1 " . escapeshellarg($h) . " 2>&1";
        $p = @proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (is_resource($p)) {
            fclose($pipes[0]);
            stream_set_blocking($pipes[1], false);
            stream_set_blocking($pipes[2], false);
            $procs[$idx] = ['p' => $p, 'pipes' => $pipes];
        }
    }
    while (!empty($procs)) {
        foreach ($procs as $idx => $item) {
            stream_get_contents($item['pipes'][1]);
            stream_get_contents($item['pipes'][2]);
            $st = proc_get_status($item['p']);
            if (!$st['running']) {
                fclose($item['pipes'][1]);
                fclose($item['pipes'][2]);
                proc_close($item['p']);
                unset($procs[$idx]);
                $completed++;
            }
        }
        if (!empty($procs)) usleep(20000);
    }
}
$pingSec = round(microtime(true) - $t0, 2);
echo "  -> Pinged {$completed}/50 hosts concurrently in {$pingSec}s (sequential would take ~48-50s)\n";
if ($pingSec < 12.0 && $completed === 50) {
    echo "  [PASS] Concurrent ping batching achieved massive speedup\n";
} else {
    echo "  [FAIL] Concurrent ping batching took {$pingSec}s\n";
    $failures++;
}

// -------------------------------------------------------------------------
// SIM 4: Live HTTP Menu Smoke & 20-Request Concurrent Burst Load Test
// -------------------------------------------------------------------------
echo "\n[SIM 4] Live HTTP Smoke & Concurrent Burst Load Test ({$baseUrl})...\n";
$cookieFile = tempnam(sys_get_temp_dir(), 'ns_cookie_');
$chLogin = curl_init("{$baseUrl}/login");
curl_setopt_array($chLogin, [
    CURLOPT_POST           => true,
    CURLOPT_POSTFIELDS     => http_build_query(['username' => $appUser, 'password' => $appPass]),
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_FOLLOWLOCATION => true,
    CURLOPT_COOKIEJAR      => $cookieFile,
    CURLOPT_COOKIEFILE     => $cookieFile,
    CURLOPT_TIMEOUT        => 10,
]);
$loginBody = curl_exec($chLogin);
$loginCode = curl_getinfo($chLogin, CURLINFO_HTTP_CODE);
unset($chLogin);

if ($loginCode !== 200) {
    echo "  [SKIP] Target {$baseUrl}/login returned HTTP {$loginCode}; skipping live HTTP load test.\n";
} else {
    $pages = [
        'index', 'subnets', 'vlans', 'devices', 'switches', 'server-assets',
        'netwatch', 'conflicts', 'loop-detective', 'topology', 'topology-manager',
        'tools', 'logs', 'settings', 'about'
    ];
    $phpErrorRegex = '/(Fatal error:|Parse error:|Warning:|Deprecated:|Notice:|SQLSTATE\[)/i';
    $smokeFails = 0;

    foreach ($pages as $pg) {
        $ch = curl_init("{$baseUrl}/{$pg}");
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_COOKIEFILE     => $cookieFile,
            CURLOPT_TIMEOUT        => 15,
        ]);
        $t0 = microtime(true);
        $body = curl_exec($ch);
        $ms = round((microtime(true) - $t0) * 1000, 1);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        unset($ch);

        $hasErr = is_string($body) && preg_match($phpErrorRegex, $body, $m);
        if ($code !== 200 || $hasErr) {
            echo "  [FAIL] /{$pg} -> HTTP {$code} ({$ms} ms)" . ($hasErr ? " | Output matched: {$m[0]}" : "") . "\n";
            $smokeFails++;
        } else {
            echo "  [OK]   /{$pg} -> HTTP 200 ({$ms} ms)\n";
        }
    }

    // Concurrent 20-request burst across heavy pages
    $burstUrls = [];
    for ($i = 0; $i < 20; $i++) {
        $burstUrls[] = "{$baseUrl}/" . $pages[$i % count($pages)];
    }

    $mh = curl_multi_init();
    $handles = [];
    foreach ($burstUrls as $i => $u) {
        $ch = curl_init($u);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_COOKIEFILE     => $cookieFile,
            CURLOPT_TIMEOUT        => 20,
        ]);
        curl_multi_add_handle($mh, $ch);
        $handles[$i] = $ch;
    }

    $tBurst = microtime(true);
    do {
        $status = curl_multi_exec($mh, $active);
        if ($active) curl_multi_select($mh, 0.05);
    } while ($active && $status === CURLM_OK);
    $burstTotalMs = round((microtime(true) - $tBurst) * 1000, 1);

    $latencies = [];
    $burstErrors = 0;
    foreach ($handles as $ch) {
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $latencies[] = curl_getinfo($ch, CURLINFO_TOTAL_TIME) * 1000;
        if ($code !== 200) $burstErrors++;
        curl_multi_remove_handle($mh, $ch);
        unset($ch);
    }
    curl_multi_close($mh);
    sort($latencies);
    $p50 = round($latencies[(int)(count($latencies) * 0.50)], 1);
    $p95 = round($latencies[(int)(count($latencies) * 0.95)], 1);
    $max = round(end($latencies), 1);

    echo "  -> 20 Concurrent Burst Requests: wall={$burstTotalMs} ms | p50={$p50} ms | p95={$p95} ms | max={$max} ms | errors={$burstErrors}\n";
    if ($smokeFails > 0 || $burstErrors > 0) {
        $failures++;
    } else {
        echo "  [PASS] All 15 menus + 20-request concurrent burst clean\n";
    }
}
@unlink($cookieFile);

echo "\n--------------------------------------------------------------------\n";
if ($failures === 0) {
    echo "✅ ALL SIMULATIONS & LOAD TESTS PASSED!\n";
    exit(0);
} else {
    echo "❌ {$failures} SIMULATION CHECK(S) FAILED!\n";
    exit(1);
}
