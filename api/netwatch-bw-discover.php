<?php
/**
 * API: Discover SNMP Interfaces or MikroTik Simple Queues for Netwatch Bandwidth Monitoring
 */
require_once '../includes/config.php';
require_once '../includes/db.php';

session_start();
if (!isset($_SESSION['user_id']) || !is_admin()) {
    json_response(['ok' => false, 'error' => 'Unauthorized'], 403);
}
session_write_close();

$host = trim((string)($_GET['host'] ?? ''));
$comm = trim((string)($_GET['community'] ?? 'public'));
$mode = trim((string)($_GET['mode'] ?? 'snmp_if'));

if ($host === '') {
    json_response(['ok' => false, 'error' => 'SNMP Host IP is required'], 400);
}
if (!extension_loaded('snmp')) {
    json_response(['ok' => false, 'error' => 'PHP SNMP extension is not loaded'], 500);
}

snmp_set_quick_print(1);
snmp_set_valueretrieval(SNMP_VALUE_PLAIN);

$items = [];
if ($mode === 'mikrotik_queue') {
    // mtxrQueueSimpleName (.1.3.6.1.4.1.14988.1.1.2.1.1.2)
    $names = @snmp2_real_walk($host, $comm, '.1.3.6.1.4.1.14988.1.1.2.1.1.2', 1500000, 1);
    if ($names && is_array($names)) {
        // Optional target IP walk (.1.3.6.1.4.1.14988.1.1.2.1.1.3)
        $targets = @snmp2_real_walk($host, $comm, '.1.3.6.1.4.1.14988.1.1.2.1.1.3', 1000000, 1) ?: [];
        $targetMap = [];
        foreach ($targets as $oid => $val) {
            $parts = explode('.', $oid);
            $idx = (int)end($parts);
            $targetMap[$idx] = trim(str_replace('"', '', (string)$val));
        }
        foreach ($names as $oid => $val) {
            $parts = explode('.', $oid);
            $idx = (int)end($parts);
            $qName = trim(str_replace('"', '', (string)$val));
            $qTarget = $targetMap[$idx] ?? '';
            $items[] = [
                'index' => $idx,
                'name'  => $qName,
                'label' => $qName . ($qTarget ? " ({$qTarget})" : '')
            ];
        }
    }
} else {
    // Standard IF-MIB: ifName (.1.3.6.1.2.1.31.1.1.1.1) with ifDescr (.1.3.6.1.2.1.2.2.1.2) fallback
    $ifWalk = @snmp2_real_walk($host, $comm, '.1.3.6.1.2.1.31.1.1.1.1', 1500000, 1);
    if (!$ifWalk) {
        $ifWalk = @snmp2_real_walk($host, $comm, '.1.3.6.1.2.1.2.2.1.2', 1500000, 1);
    }
    if ($ifWalk && is_array($ifWalk)) {
        foreach ($ifWalk as $oid => $val) {
            $parts = explode('.', $oid);
            $idx = (int)end($parts);
            $ifName = trim(str_replace('"', '', (string)$val));
            if ($ifName !== '') {
                $items[] = [
                    'index' => $idx,
                    'name'  => $ifName,
                    'label' => "[#{$idx}] {$ifName}"
                ];
            }
        }
    }
}

if (empty($items)) {
    json_response([
        'ok' => false,
        'error' => "No " . ($mode === 'mikrotik_queue' ? 'Simple Queues' : 'interfaces') . " returned from {$host} (check SNMP v2c & community)."
    ]);
}

json_response(['ok' => true, 'items' => $items]);
