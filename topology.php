<?php
require_once 'includes/config.php';
require_once 'includes/db.php';
require_once 'includes/network.php';

session_start();
if (!isset($_SESSION['user_id'])) {
    header('Location: login');
    exit;
}

$db = get_db_connection();

// Handle AJAX Save / Reset Node Positions (Admin saves globally to settings table)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['topo_action'])) {
    header('Content-Type: application/json');
    if (!is_admin()) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'Admin permission required to save global layout.']);
        exit;
    }
    $action = $_POST['topo_action'];
    if ($action === 'save_positions') {
        $raw = $_POST['positions'] ?? '{}';
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'Invalid position payload.']);
            exit;
        }
        $clean = [];
        foreach ($decoded as $nodeId => $coords) {
            if (is_string($nodeId) && isset($coords['x'], $coords['y']) && is_numeric($coords['x']) && is_numeric($coords['y'])) {
                $clean[$nodeId] = [
                    'x' => round((float)$coords['x'], 1),
                    'y' => round((float)$coords['y'], 1)
                ];
            }
        }
        $stmt = $db->prepare("INSERT INTO settings (`key`, `value`) VALUES ('topology_node_positions', ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)");
        $stmt->execute([json_encode($clean)]);
        echo json_encode(['ok' => true, 'count' => count($clean)]);
        exit;
    }
    if ($action === 'reset_positions') {
        $stmt = $db->prepare("DELETE FROM settings WHERE `key` = 'topology_node_positions'");
        $stmt->execute();
        echo json_encode(['ok' => true]);
        exit;
    }
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Unknown action.']);
    exit;
}

$page_title = "Network Topology Map";

// Fetch switches with full operational telemetry
$switches = $db->query("SELECT * FROM switches ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);

// Fetch subnets with VLAN info and real active host counts
$subnets = $db->query("
    SELECT s.id, s.subnet, s.mask, s.description, s.vlan_id,
           v.number as vlan_number, v.name as vlan_name,
           (SELECT COUNT(*) FROM ip_addresses ip WHERE ip.subnet_id = s.id AND ip.state IN ('active', 'reserved', 'dhcp')) as active_ips
    FROM subnets s
    LEFT JOIN vlans v ON s.vlan_id = v.id
    ORDER BY v.number ASC, s.subnet ASC
")->fetchAll(PDO::FETCH_ASSOC);

// Fetch manual links from Link Manager
$manual_links = $db->query("SELECT * FROM topology_links")->fetchAll(PDO::FETCH_ASSOC);

// Fetch end-device inventories for live status & enrichment
$server_assets_by_id = [];
$server_assets_by_ip = [];
try {
    foreach ($db->query("SELECT * FROM server_assets")->fetchAll(PDO::FETCH_ASSOC) as $sa) {
        $server_assets_by_id[(int)$sa['id']] = $sa;
        if (!empty($sa['ip_address'])) $server_assets_by_ip[$sa['ip_address']] = $sa;
    }
} catch (Exception $e) {}

$netwatch_by_id = [];
$netwatch_by_ip = [];
try {
    foreach ($db->query("SELECT * FROM netwatch")->fetchAll(PDO::FETCH_ASSOC) as $nw) {
        $netwatch_by_id[(int)$nw['id']] = $nw;
        if (!empty($nw['host'])) $netwatch_by_ip[$nw['host']] = $nw;
    }
} catch (Exception $e) {}

$ip_devices_by_id = [];
$ip_devices_by_ip = [];
try {
    // Only fetch IPAM devices actually linked or referenced by IP in topology_links
    $linked_ip_ids = [];
    $linked_ip_addrs = [];
    foreach ($manual_links as $ml) {
        if (($ml['target_type'] ?? '') === 'ip_device' && !empty($ml['target_id'])) {
            $linked_ip_ids[] = (int)$ml['target_id'];
        }
        if (!empty($ml['device_ip'])) {
            $linked_ip_addrs[] = trim((string)$ml['device_ip']);
        }
    }
    $linked_ip_ids = array_values(array_unique($linked_ip_ids));
    $linked_ip_addrs = array_values(array_unique(array_filter($linked_ip_addrs)));
    if (!empty($linked_ip_ids) || !empty($linked_ip_addrs)) {
        $conds = [];
        $params = [];
        if (!empty($linked_ip_ids)) {
            $conds[] = "id IN (" . implode(',', array_fill(0, count($linked_ip_ids), '?')) . ")";
            $params = array_merge($params, $linked_ip_ids);
        }
        if (!empty($linked_ip_addrs)) {
            $conds[] = "ip_addr IN (" . implode(',', array_fill(0, count($linked_ip_addrs), '?')) . ")";
            $params = array_merge($params, $linked_ip_addrs);
        }
        $stmt_ipd = $db->prepare("SELECT id, subnet_id, ip_addr, hostname, mac_addr, vendor, os, state, last_seen FROM ip_addresses WHERE " . implode(' OR ', $conds));
        $stmt_ipd->execute($params);
        foreach ($stmt_ipd->fetchAll(PDO::FETCH_ASSOC) as $ipd) {
            $ip_devices_by_id[(int)$ipd['id']] = $ipd;
            if (!empty($ipd['ip_addr'])) $ip_devices_by_ip[$ipd['ip_addr']] = $ipd;
        }
    }
} catch (Exception $e) {}

// Fetch saved node positions
$saved_positions_raw = Settings::get('topology_node_positions', '{}');
$saved_positions = json_decode($saved_positions_raw ?: '{}', true);
if (!is_array($saved_positions)) {
    $saved_positions = [];
}

// Summary counters for top bar
$total_switches = count($switches);
$online_switches = 0;
$down_switches = 0;
$loop_switches = 0;
foreach ($switches as $sw) {
    $st = $sw['status'] ?? (!empty($sw['last_poll']) ? 'up' : 'unknown');
    if ($st === 'down') {
        $down_switches++;
    } elseif ($st === 'up') {
        $online_switches++;
    }
    if (!empty($sw['loop_detected'])) {
        $loop_switches++;
    }
}

// Build structured graph data for Vis.js Network
$graph_nodes = [];
$graph_edges = [];
$switch_map = [];
$has_children = [];

foreach ($switches as $sw) {
    $switch_map[(int)$sw['id']] = $sw;
    if (!empty($sw['parent_switch_id'])) {
        $has_children[(int)$sw['parent_switch_id']] = true;
    }
}
foreach ($manual_links as $lnk) {
    $has_children[(int)$lnk['parent_switch_id']] = true;
}

// 1. Switch Nodes
foreach ($switches as $sw) {
    $sid = (int)$sw['id'];
    $node_id = 'SW_' . $sid;
    $st = $sw['status'] ?? (!empty($sw['last_poll']) ? 'up' : 'unknown');
    $fails = (int)($sw['fail_count'] ?? 0);
    $has_loop = !empty($sw['loop_detected']);
    $is_root_or_core = empty($sw['parent_switch_id']) && !empty($has_children[$sid]);

    $state_tag = 'ONLINE';
    if ($st === 'down') {
        $state_tag = 'DOWN';
    } elseif ($fails === 1) {
        $state_tag = 'TIMEOUT 1/2';
    } elseif ($st === 'unknown') {
        $state_tag = 'UNPOLLED';
    }
    if ($has_loop) {
        $state_tag .= ' • LOOP';
    }

    $ports_label = ((int)$sw['total_ports'] > 0)
        ? ((int)$sw['active_ports'] . '/' . (int)$sw['total_ports'] . ' ports')
        : ($sw['model'] ?: 'Switch');

    $graph_nodes[] = [
        'id'          => $node_id,
        'kind'        => 'switch',
        'raw_id'      => $sid,
        'name'        => $sw['name'],
        'ip'          => $sw['ip_addr'],
        'status'      => $st,
        'fail_count'  => $fails,
        'state_tag'   => $state_tag,
        'is_core'     => $is_root_or_core,
        'loop'        => $has_loop,
        'loop_details'=> $sw['loop_details'] ?? '',
        'model'       => $sw['model'] ?: 'Generic Switch',
        'uptime'      => $sw['uptime'] ?: '-',
        'cpu'         => (int)($sw['cpu_usage'] ?? 0),
        'mem'         => (int)($sw['memory_usage'] ?? 0),
        'active_ports'=> (int)($sw['active_ports'] ?? 0),
        'total_ports' => (int)($sw['total_ports'] ?? 0),
        'ports_label' => $ports_label,
        'stp_proto'   => !empty($sw['stp_enabled']) ? ($sw['stp_protocol'] ?: 'STP Enabled') : 'Disabled',
        'last_poll'   => !empty($sw['last_poll']) ? date('d M Y H:i', strtotime($sw['last_poll'])) : 'Never',
        'last_down'   => !empty($sw['last_down']) ? date('d M Y H:i', strtotime($sw['last_down'])) : null,
        'url'         => 'switch-details?id=' . $sid
    ];
}

// 2. VLAN Nodes
$vlan_seen = [];
foreach ($subnets as $s) {
    if (!empty($s['vlan_id'])) {
        $vid = (int)$s['vlan_id'];
        if (!isset($vlan_seen[$vid])) {
            $vlan_seen[$vid] = true;
            $graph_nodes[] = [
                'id'        => 'VLAN_' . $vid,
                'kind'      => 'vlan',
                'raw_id'    => $vid,
                'name'      => 'VLAN ' . ($s['vlan_number'] ?? $vid),
                'vlan_num'  => $s['vlan_number'] ?? $vid,
                'vlan_name' => $s['vlan_name'] ?: 'VLAN Segment',
                'url'       => 'vlans'
            ];
        }
    }
}

// 3. Subnet Nodes
$subnet_map = [];
foreach ($subnets as $s) {
    $sub_id = (int)$s['id'];
    $subnet_map[$sub_id] = $s;
    $cidr = $s['subnet'] . '/' . $s['mask'];
    $graph_nodes[] = [
        'id'          => 'SUB_' . $sub_id,
        'kind'        => 'subnet',
        'raw_id'      => $sub_id,
        'name'        => $cidr,
        'cidr'        => $cidr,
        'description' => $s['description'] ?: 'IPAM Subnet',
        'vlan_id'     => !empty($s['vlan_id']) ? (int)$s['vlan_id'] : null,
        'vlan_label'  => !empty($s['vlan_number']) ? ('VLAN ' . $s['vlan_number'] . (!empty($s['vlan_name']) ? ' (' . $s['vlan_name'] . ')' : '')) : 'Untagged / Native',
        'active_ips'  => (int)($s['active_ips'] ?? 0),
        'url'         => 'subnet-details?id=' . $sub_id
    ];
}

// 4. Edges: Parent Switch -> Child Switch Hierarchy
$edge_seen = [];
foreach ($switches as $sw) {
    $sid = (int)$sw['id'];
    $pid = !empty($sw['parent_switch_id']) ? (int)$sw['parent_switch_id'] : 0;
    if ($pid > 0 && isset($switch_map[$pid])) {
        $ekey = "SW_{$pid}->SW_{$sid}";
        $edge_seen[$ekey] = true;
        $child_down = (($sw['status'] ?? '') === 'down');
        $child_loop = !empty($sw['loop_detected']);
        $graph_edges[] = [
            'id'        => 'E_' . $ekey,
            'from'      => 'SW_' . $pid,
            'to'        => 'SW_' . $sid,
            'edge_type' => 'uplink',
            'is_down'   => $child_down,
            'is_loop'   => $child_loop
        ];
    }
}

// 5. Edges & End-Device Nodes: Manual Topology Links (Switch/Subnet -> Switch, VLAN/Subnet, or End Device)
$rendered_vlan_sub = [];
$end_device_nodes_added = [];
foreach ($manual_links as $link) {
    $src_type = $link['source_type'] ?? 'switch';
    $psid = (int)$link['parent_switch_id'];
    if ($src_type === 'subnet') {
        if (!isset($subnet_map[$psid])) continue;
        $source = 'SUB_' . $psid;
    } else {
        if (!isset($switch_map[$psid])) continue;
        $source = 'SW_' . $psid;
    }
    $port_lbl = trim((string)($link['port_label'] ?? ''));

    $tt = $link['target_type'] ?? 'subnet';
    if ($tt === 'switch') {
        $tsid = (int)$link['target_id'];
        if (!isset($switch_map[$tsid])) continue;
        $ekey = "{$source}->SW_{$tsid}";
        if (isset($edge_seen[$ekey])) continue;
        $edge_seen[$ekey] = true;

        $t_sw = $switch_map[$tsid];
        $graph_edges[] = [
            'id'        => 'E_' . $ekey,
            'from'      => $source,
            'to'        => 'SW_' . $tsid,
            'edge_type' => 'redundant_switch',
            'label'     => $port_lbl,
            'is_down'   => (($t_sw['status'] ?? '') === 'down'),
            'is_loop'   => !empty($t_sw['loop_detected'])
        ];
    } elseif ($tt === 'subnet') {
        $sub_id = (int)$link['target_id'];
        if (!isset($subnet_map[$sub_id])) continue;
        $target_sub = $subnet_map[$sub_id];

        if (!empty($target_sub['vlan_id']) && $src_type === 'switch') {
            $vid = (int)$target_sub['vlan_id'];
            $ekey1 = "{$source}->VLAN_{$vid}";
            if (!isset($edge_seen[$ekey1])) {
                $edge_seen[$ekey1] = true;
                $graph_edges[] = [
                    'id'        => 'E_' . $ekey1,
                    'from'      => $source,
                    'to'        => 'VLAN_' . $vid,
                    'edge_type' => 'vlan_link',
                    'label'     => $port_lbl,
                    'is_down'   => false,
                    'is_loop'   => false
                ];
            }
            $ekey2 = "VLAN_{$vid}->SUB_{$sub_id}";
            if (!isset($edge_seen[$ekey2])) {
                $edge_seen[$ekey2] = true;
                $rendered_vlan_sub[$ekey2] = true;
                $graph_edges[] = [
                    'id'        => 'E_' . $ekey2,
                    'from'      => 'VLAN_' . $vid,
                    'to'        => 'SUB_' . $sub_id,
                    'edge_type' => 'subnet_link',
                    'is_down'   => false,
                    'is_loop'   => false
                ];
            }
        } else {
            $ekey = "{$source}->SUB_{$sub_id}";
            if (!isset($edge_seen[$ekey])) {
                $edge_seen[$ekey] = true;
                $graph_edges[] = [
                    'id'        => 'E_' . $ekey,
                    'from'      => $source,
                    'to'        => 'SUB_' . $sub_id,
                    'edge_type' => 'subnet_link',
                    'label'     => $port_lbl,
                    'is_down'   => false,
                    'is_loop'   => false
                ];
            }
        }
    } elseif (in_array($tt, ['server_asset', 'netwatch', 'ip_device', 'custom_device'], true)) {
        $tid = (int)$link['target_id'];
        $dev_node_id = 'DEV_' . $tt . '_' . $tid;
        $dev_name = $link['device_name'] ?: '';
        $dev_ip = $link['device_ip'] ?: '';
        $dev_cat = $link['device_category'] ?: 'End Device';
        $dev_status = 'up';
        $dev_mac = '';
        $dev_vendor = '';
        $dev_url = 'devices';

        if ($tt === 'server_asset') {
            if (!isset($server_assets_by_id[$tid])) continue;
            $sa = $server_assets_by_id[$tid];
            $dev_name = $sa['hostname'];
            $dev_ip = $sa['ip_address'];
            $dev_cat = $link['device_category'] ?: ($sa['category'] ?: 'Server');
            $st_raw = strtolower((string)($sa['status'] ?? 'unknown'));
            $dev_status = ($st_raw === 'offline' || $st_raw === 'down') ? 'down' : 'up';
            $dev_url = 'server-assets';
        } elseif ($tt === 'netwatch') {
            if (!isset($netwatch_by_id[$tid])) continue;
            $nw = $netwatch_by_id[$tid];
            $dev_name = $nw['name'];
            $dev_ip = $nw['host'];
            $dev_cat = $link['device_category'] ?: 'Monitored Host';
            $dev_status = (($nw['status'] ?? 'up') === 'down') ? 'down' : 'up';
            $dev_url = 'netwatch';
        } elseif ($tt === 'ip_device') {
            if (!isset($ip_devices_by_id[$tid])) continue;
            $ipd = $ip_devices_by_id[$tid];
            $dev_ip = $ipd['ip_addr'];
            $dev_name = $ipd['hostname'] ?: $ipd['ip_addr'];
            $dev_cat = $link['device_category'] ?: 'Host';
            $dev_mac = $ipd['mac_addr'] ?? '';
            $dev_vendor = $ipd['vendor'] ?? '';
            $dev_status = (($ipd['state'] ?? 'active') === 'offline') ? 'down' : 'up';
            $dev_url = !empty($ipd['subnet_id']) ? ('subnet-details?id=' . (int)$ipd['subnet_id']) : 'devices';
        } else {
            // Custom device: enrich live status automatically if IP matches Netwatch, Server Assets, or IPAM
            if ($dev_ip && isset($netwatch_by_ip[$dev_ip])) {
                $dev_status = (($netwatch_by_ip[$dev_ip]['status'] ?? 'up') === 'down') ? 'down' : 'up';
            } elseif ($dev_ip && isset($server_assets_by_ip[$dev_ip])) {
                $st_raw = strtolower((string)($server_assets_by_ip[$dev_ip]['status'] ?? 'up'));
                $dev_status = ($st_raw === 'offline' || $st_raw === 'down') ? 'down' : 'up';
            }
            if ($dev_ip && isset($ip_devices_by_ip[$dev_ip])) {
                $ipd = $ip_devices_by_ip[$dev_ip];
                $dev_mac = $ipd['mac_addr'] ?? '';
                $dev_vendor = $ipd['vendor'] ?? '';
                if (!empty($ipd['subnet_id'])) $dev_url = 'subnet-details?id=' . (int)$ipd['subnet_id'];
            }
        }

        if (!isset($end_device_nodes_added[$dev_node_id])) {
            $end_device_nodes_added[$dev_node_id] = true;
            $graph_nodes[] = [
                'id'        => $dev_node_id,
                'kind'      => 'device',
                'raw_id'    => $tid,
                'name'      => $dev_name ?: ($dev_ip ?: 'End Device'),
                'ip'        => $dev_ip ?: '-',
                'category'  => $dev_cat,
                'status'    => $dev_status,
                'mac'       => $dev_mac,
                'vendor'    => $dev_vendor,
                'port_label'=> $port_lbl,
                'url'       => $dev_url
            ];
        }

        $ekey = "{$source}->{$dev_node_id}";
        if (!isset($edge_seen[$ekey])) {
            $edge_seen[$ekey] = true;
            $graph_edges[] = [
                'id'        => 'E_' . $ekey,
                'from'      => $source,
                'to'        => $dev_node_id,
                'edge_type' => 'device_link',
                'label'     => $port_lbl,
                'is_down'   => ($dev_status === 'down'),
                'is_loop'   => false
            ];
        }
    }
}

// 6. Connect remaining VLAN-tagged subnets to their VLAN node
foreach ($subnets as $sub) {
    if (!empty($sub['vlan_id'])) {
        $vid = (int)$sub['vlan_id'];
        $sub_id = (int)$sub['id'];
        $ekey = "VLAN_{$vid}->SUB_{$sub_id}";
        if (!isset($rendered_vlan_sub[$ekey]) && !isset($edge_seen[$ekey])) {
            $edge_seen[$ekey] = true;
            $graph_edges[] = [
                'id'        => 'E_' . $ekey,
                'from'      => 'VLAN_' . $vid,
                'to'        => 'SUB_' . $sub_id,
                'edge_type' => 'subnet_link',
                'is_down'   => false,
                'is_loop'   => false
            ];
        }
    }
}

include 'includes/header.php';
?>

<style>
    .topo-header-bar {
        display: flex;
        justify-content: space-between;
        align-items: flex-start;
        gap: 1rem;
        margin-bottom: 1rem;
        flex-wrap: wrap;
    }
    .topo-status-strip {
        display: flex;
        align-items: center;
        gap: 0.75rem;
        flex-wrap: wrap;
        margin-top: 0.35rem;
        font-size: 0.78rem;
        color: var(--text-muted);
    }
    .topo-stat-chip {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        padding: 3px 9px;
        background: var(--surface);
        border: 1px solid var(--border);
        border-radius: var(--radius-sm);
        font-family: 'JetBrains Mono', monospace;
        font-size: 0.74rem;
        color: var(--text);
    }
    .topo-stat-dot {
        width: 7px;
        height: 7px;
        border-radius: 50%;
        display: inline-block;
    }
    .topo-toolbar {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 0.65rem;
        padding: 0.65rem 0.9rem;
        background: var(--surface);
        border: 1px solid var(--border);
        border-bottom: none;
        border-radius: var(--radius) var(--radius) 0 0;
        flex-wrap: wrap;
    }
    .topo-toolbar-group {
        display: flex;
        align-items: center;
        gap: 0.5rem;
        flex-wrap: wrap;
    }
    .topo-ctrl-btn {
        min-height: 36px;
        padding: 0.4rem 0.75rem;
        font-size: 0.78rem;
        font-weight: 500;
        color: var(--text);
        background: var(--surface-light);
        border: 1px solid var(--border);
        border-radius: var(--radius-sm);
        display: inline-flex;
        align-items: center;
        gap: 6px;
        cursor: pointer;
        transition: background 0.15s ease, border-color 0.15s ease;
    }
    .topo-ctrl-btn:hover {
        background: #2b313a;
        border-color: var(--secondary);
    }
    .topo-ctrl-btn:focus-visible,
    .topo-search-input:focus-visible,
    .topo-select:focus-visible {
        outline: 2px solid var(--primary);
        outline-offset: 2px;
    }
    .topo-ctrl-btn.active {
        background: var(--brand-soft);
        border-color: var(--primary);
        color: var(--primary);
    }
    .topo-ctrl-btn.primary-action {
        background: #1f6feb;
        border-color: rgba(240, 246, 252, 0.1);
        color: #ffffff;
    }
    .topo-ctrl-btn.primary-action:hover {
        background: #388bfd;
    }
    .topo-search-wrap {
        position: relative;
        display: flex;
        align-items: center;
    }
    .topo-search-input {
        height: 36px;
        width: 220px;
        padding: 0.35rem 0.7rem 0.35rem 2rem;
        font-size: 0.78rem;
        color: var(--text);
        background: var(--background);
        border: 1px solid var(--border);
        border-radius: var(--radius-sm);
    }
    .topo-select {
        height: 36px;
        padding: 0 0.65rem;
        font-size: 0.78rem;
        color: var(--text);
        background: var(--surface-light);
        border: 1px solid var(--border);
        border-radius: var(--radius-sm);
        cursor: pointer;
    }
    .topo-stage {
        position: relative;
        width: 100%;
        height: calc(100vh - 235px);
        min-height: 540px;
        background: var(--background);
        border: 1px solid var(--border);
        border-radius: 0 0 var(--radius) var(--radius);
        overflow: hidden;
    }
    #topo-network {
        width: 100%;
        height: 100%;
        cursor: grab;
    }
    #topo-network:active {
        cursor: grabbing;
    }
    .topo-legend {
        position: absolute;
        bottom: 12px;
        left: 12px;
        display: flex;
        align-items: center;
        gap: 12px;
        padding: 7px 12px;
        background: rgba(22, 27, 34, 0.94);
        border: 1px solid var(--border);
        border-radius: var(--radius-sm);
        font-size: 0.72rem;
        color: var(--text-muted);
        z-index: 5;
        flex-wrap: wrap;
        pointer-events: none;
    }
    .topo-legend-item {
        display: inline-flex;
        align-items: center;
        gap: 6px;
    }
    .topo-legend-swatch {
        width: 11px;
        height: 11px;
        border-radius: 2px;
        display: inline-block;
    }
    .topo-inspector {
        position: absolute;
        top: 12px;
        right: 12px;
        width: 320px;
        max-width: calc(100% - 24px);
        max-height: calc(100% - 24px);
        overflow-y: auto;
        background: var(--surface);
        border: 1px solid var(--border);
        border-radius: var(--radius);
        box-shadow: 0 8px 24px rgba(1, 4, 9, 0.65);
        padding: 1rem;
        z-index: 10;
        display: none;
    }
    .topo-inspector.open {
        display: block;
    }
    .topo-insp-row {
        display: flex;
        justify-content: space-between;
        align-items: center;
        padding: 0.4rem 0;
        border-bottom: 1px solid rgba(48, 54, 61, 0.6);
        font-size: 0.78rem;
        gap: 0.5rem;
    }
    .topo-insp-row:last-of-type {
        border-bottom: none;
    }
    .topo-insp-label {
        color: var(--text-muted);
    }
    .topo-insp-val {
        color: var(--text);
        font-weight: 600;
        font-family: 'JetBrains Mono', monospace;
        text-align: right;
    }
    .topo-toast {
        position: absolute;
        top: 12px;
        left: 50%;
        transform: translateX(-50%);
        padding: 6px 14px;
        background: var(--surface);
        border: 1px solid var(--primary);
        border-radius: var(--radius-sm);
        color: var(--text);
        font-size: 0.78rem;
        font-weight: 500;
        z-index: 15;
        display: none;
        box-shadow: 0 4px 12px rgba(0, 0, 0, 0.5);
    }
    .topo-state-overlay {
        position: absolute;
        inset: 0;
        display: flex;
        flex-direction: column;
        align-items: center;
        justify-content: center;
        gap: 0.75rem;
        background: var(--background);
        z-index: 12;
        padding: 2rem;
        text-align: center;
    }
    @media (max-width: 768px) {
        .topo-ctrl-btn {
            min-height: 44px;
        }
        .topo-search-input,
        .topo-select {
            height: 44px;
            width: 100%;
        }
        .topo-search-wrap {
            width: 100%;
        }
        .topo-stage {
            height: 520px;
        }
        .topo-inspector {
            top: auto;
            bottom: 0;
            left: 0;
            right: 0;
            width: 100%;
            max-width: 100%;
            border-radius: var(--radius) var(--radius) 0 0;
        }
    }
</style>

<div class="topo-header-bar">
    <div>
        <h1 style="font-size: 1.5rem; font-weight: 700;">Network Topology Map</h1>
        <div class="topo-status-strip">
            <span class="topo-stat-chip">
                <span class="topo-stat-dot" style="background: #3fb950;"></span>
                <?php echo $online_switches; ?> / <?php echo $total_switches; ?> Online
            </span>
            <?php if ($down_switches > 0): ?>
            <span class="topo-stat-chip" style="border-color: rgba(248, 81, 73, 0.45); color: #f85149;">
                <span class="topo-stat-dot" style="background: #f85149;"></span>
                <?php echo $down_switches; ?> Offline
            </span>
            <?php endif; ?>
            <?php if ($loop_switches > 0): ?>
            <span class="topo-stat-chip" style="border-color: rgba(210, 153, 34, 0.5); color: #d29922;">
                <span class="topo-stat-dot" style="background: #d29922;"></span>
                <?php echo $loop_switches; ?> Loop Alert
            </span>
            <?php endif; ?>
            <span>Drag nodes to arrange layout. Click a node to inspect live telemetry, or double-click to open details.</span>
        </div>
    </div>
    <div style="display: flex; gap: 0.5rem; flex-wrap: wrap;">
        <a href="switches" class="btn btn-secondary">
            <i data-lucide="server" style="width: 15px;"></i> Managed Switches
        </a>
        <?php if (is_admin()): ?>
        <a href="topology-manager" class="btn btn-secondary">
            <i data-lucide="settings" style="width: 15px;"></i> Link Manager
        </a>
        <?php endif; ?>
    </div>
</div>

<!-- Interactive Map Control Toolbar -->
<div class="topo-toolbar" role="toolbar" aria-label="Network Map Controls">
    <div class="topo-toolbar-group">
        <div class="topo-search-wrap">
            <i data-lucide="search" style="width: 14px; color: var(--text-muted); position: absolute; left: 9px; pointer-events: none;"></i>
            <input type="text" id="topo-search" class="topo-search-input" placeholder="Find switch, IP, or subnet..." aria-label="Find switch, IP, or subnet">
        </div>

        <label for="topo-layout-mode" style="font-size: 0.75rem; color: var(--text-muted); margin-left: 4px;">Layout:</label>
        <select id="topo-layout-mode" class="topo-select" aria-label="Topology layout mode">
            <option value="force">Force-Directed (LibreNMS)</option>
            <option value="hier_UD">Hierarchy (Top-Down)</option>
            <option value="hier_LR">Hierarchy (Left-Right)</option>
        </select>

        <button type="button" id="btn-toggle-subnets" class="topo-ctrl-btn active" title="Show or hide VLAN and Subnet nodes">
            <i data-lucide="layers" style="width: 14px;"></i>
            <span>VLANs &amp; Subnets</span>
        </button>

        <button type="button" id="btn-toggle-devices" class="topo-ctrl-btn active" title="Show or hide End Device nodes">
            <i data-lucide="monitor" style="width: 14px;"></i>
            <span>End Devices</span>
        </button>

        <button type="button" id="btn-toggle-physics" class="topo-ctrl-btn" title="Toggle auto-spacing physics simulation">
            <i data-lucide="orbit" style="width: 14px;"></i>
            <span id="lbl-physics">Unlock Physics</span>
        </button>
    </div>

    <div class="topo-toolbar-group">
        <button type="button" id="btn-zoom-in" class="topo-ctrl-btn" title="Zoom In (+)" aria-label="Zoom In">
            <i data-lucide="zoom-in" style="width: 14px;"></i>
        </button>
        <button type="button" id="btn-zoom-out" class="topo-ctrl-btn" title="Zoom Out (-)" aria-label="Zoom Out">
            <i data-lucide="zoom-out" style="width: 14px;"></i>
        </button>
        <button type="button" id="btn-fit" class="topo-ctrl-btn" title="Fit entire map to screen">
            <i data-lucide="maximize-2" style="width: 14px;"></i>
            <span>Fit</span>
        </button>
        <button type="button" id="btn-reset-layout" class="topo-ctrl-btn" title="Clear pinned coordinates and re-align automatically">
            <i data-lucide="rotate-ccw" style="width: 14px;"></i>
            <span>Reset Layout</span>
        </button>
        <?php if (is_admin()): ?>
        <button type="button" id="btn-save-layout" class="topo-ctrl-btn primary-action" title="Save current node positions for all users">
            <i data-lucide="save" style="width: 14px;"></i>
            <span>Save Layout</span>
        </button>
        <?php endif; ?>
    </div>
</div>

<!-- Canvas Stage -->
<div class="topo-stage">
    <div id="topo-toast" class="topo-toast" role="status" aria-live="polite"></div>

    <?php if (empty($switches) && empty($subnets)): ?>
        <!-- Empty State (R-27) -->
        <div class="topo-state-overlay">
            <i data-lucide="network" style="width: 42px; height: 42px; color: var(--text-muted);"></i>
            <h3 style="font-size: 1.05rem;">No Infrastructure Nodes Yet</h3>
            <p style="font-size: 0.85rem; color: var(--text-muted); max-width: 420px;">
                Add your managed switches or IPAM subnets first so NetScope Pro can map your Layer-2 and Layer-3 topology.
            </p>
            <div style="display: flex; gap: 0.5rem; margin-top: 0.5rem;">
                <a href="switches" class="btn btn-primary">Add Managed Switch</a>
                <a href="subnets" class="btn btn-secondary">Add Subnet</a>
            </div>
        </div>
    <?php else: ?>
        <!-- Loading & Error Overlay (R-27) -->
        <div id="topo-loader" class="topo-state-overlay">
            <div style="width: 36px; height: 36px; border: 3px solid var(--border); border-top-color: var(--primary); border-radius: 50%; animation: topoSpin 0.8s linear infinite;"></div>
            <div id="topo-loader-text" style="font-size: 0.82rem; color: var(--text-muted);">Building interactive topology canvas...</div>
        </div>

        <div id="topo-network" tabindex="0" aria-label="Interactive network topology graph"></div>

        <!-- Legend -->
        <div class="topo-legend">
            <span class="topo-legend-item"><span class="topo-legend-swatch" style="background: #1f6feb; border: 1px solid #58a6ff;"></span> Core / Root Switch</span>
            <span class="topo-legend-item"><span class="topo-legend-swatch" style="background: #161b22; border: 2px solid #3fb950;"></span> Switch Online</span>
            <span class="topo-legend-item"><span class="topo-legend-swatch" style="background: #3d1316; border: 2px solid #f85149;"></span> Switch Down / Loop</span>
            <span class="topo-legend-item"><span class="topo-legend-swatch" style="background: #1f242c; border: 1px solid #8b949e;"></span> VLAN</span>
            <span class="topo-legend-item"><span class="topo-legend-swatch" style="background: #2b2111; border: 1px solid #d29922;"></span> Subnet</span>
            <span class="topo-legend-item"><span class="topo-legend-swatch" style="background: #1a162b; border: 1px solid #a371f7;"></span> End Device</span>
        </div>

        <!-- Slide-in Node Inspector -->
        <aside id="topo-inspector" class="topo-inspector" aria-label="Selected Node Details">
            <div style="display: flex; justify-content: space-between; align-items: flex-start; gap: 0.5rem; margin-bottom: 0.75rem; padding-bottom: 0.6rem; border-bottom: 1px solid var(--border);">
                <div>
                    <div id="insp-kind" style="font-size: 0.68rem; font-weight: 700; color: var(--text-muted); text-transform: uppercase; letter-spacing: 0.4px;">SWITCH</div>
                    <h3 id="insp-title" style="font-size: 1rem; font-weight: 700; margin-top: 2px; word-break: break-word;">-</h3>
                </div>
                <button type="button" id="btn-close-inspector" class="topo-ctrl-btn" style="min-height: 28px; padding: 4px 7px;" title="Close Inspector (Esc)" aria-label="Close Inspector">
                    <i data-lucide="x" style="width: 14px;"></i>
                </button>
            </div>
            <div id="insp-body"></div>
            <div id="insp-actions" style="display: flex; flex-direction: column; gap: 0.5rem; margin-top: 0.9rem;"></div>
        </aside>
    <?php endif; ?>
</div>

<style>
    @keyframes topoSpin { to { transform: rotate(360deg); } }
</style>

<?php if (!empty($switches) || !empty($subnets)): ?>
<script src="https://cdn.jsdelivr.net/npm/vis-network@9.1.9/standalone/umd/vis-network.min.js"></script>
<script>
(function() {
    const RAW_NODES = <?php echo json_encode($graph_nodes, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); ?>;
    const RAW_EDGES = <?php echo json_encode($graph_edges, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); ?>;
    const SERVER_POSITIONS = <?php echo json_encode($saved_positions, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); ?>;
    const IS_ADMIN = <?php echo is_admin() ? 'true' : 'false'; ?>;
    const LOCAL_STORAGE_KEY = 'netscope_topo_positions_v1';

    const loaderEl = document.getElementById('topo-loader');
    const loaderTextEl = document.getElementById('topo-loader-text');
    const containerEl = document.getElementById('topo-network');
    const toastEl = document.getElementById('topo-toast');
    const inspectorEl = document.getElementById('topo-inspector');
    const inspKindEl = document.getElementById('insp-kind');
    const inspTitleEl = document.getElementById('insp-title');
    const inspBodyEl = document.getElementById('insp-body');
    const inspActionsEl = document.getElementById('insp-actions');

    if (typeof vis === 'undefined' || !vis.Network) {
        if (loaderTextEl) {
            loaderTextEl.innerHTML = '<strong style="color:#f85149;">Failed to load Vis.js Network engine.</strong><br>Check internet/CDN connectivity or reload the page.';
        }
        return;
    }

    // Merge server-saved positions with local viewer overrides
    let savedPositions = Object.assign({}, SERVER_POSITIONS);
    try {
        const localRaw = localStorage.getItem(LOCAL_STORAGE_KEY);
        if (localRaw) {
            const localParsed = JSON.parse(localRaw);
            if (localParsed && typeof localParsed === 'object' && Object.keys(savedPositions).length === 0) {
                savedPositions = localParsed;
            }
        }
    } catch (e) {}

    let showSubnets = true;
    let showDevices = true;
    let physicsEnabled = false;
    let currentLayout = 'force';
    const nodeMetaMap = {};

    function showToast(msg, borderColor) {
        if (!toastEl) return;
        toastEl.textContent = msg;
        toastEl.style.borderColor = borderColor || 'var(--primary)';
        toastEl.style.display = 'block';
        clearTimeout(showToast._timer);
        showToast._timer = setTimeout(() => {
            toastEl.style.display = 'none';
        }, 2600);
    }

    function escapeHtml(str) {
        return String(str ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    function buildVisNode(n) {
        nodeMetaMap[n.id] = n;
        const pos = savedPositions[n.id];
        const hasPos = pos && typeof pos.x === 'number' && typeof pos.y === 'number';

        if (n.kind === 'switch') {
            const isDown = (n.status === 'down');
            const isWarn = (n.fail_count === 1 || n.loop);

            let bg = '#161b22';
            let border = '#3fb950';
            let highlightBg = '#1f2937';
            let highlightBorder = '#56d364';

            if (isDown) {
                bg = '#3d1316';
                border = '#f85149';
                highlightBg = '#4c181c';
                highlightBorder = '#ff7b72';
            } else if (isWarn) {
                bg = '#2d210f';
                border = '#d29922';
                highlightBg = '#3b2b13';
                highlightBorder = '#e3b341';
            } else if (n.is_core) {
                bg = '#13233a';
                border = '#58a6ff';
                highlightBg = '#192f4d';
                highlightBorder = '#79c0ff';
            }

            const statusLine = isDown ? '[DOWN]' : (n.loop ? '[LOOP]' : n.ports_label);
            const label = `<b>${n.name}</b>\n<code>${n.ip}</code>\n<i>${statusLine}</i>`;

            const item = {
                id: n.id,
                label: label,
                shape: 'box',
                margin: { top: 9, right: 13, bottom: 9, left: 13 },
                borderWidth: (isDown || n.is_core || n.loop) ? 2.5 : 1.8,
                color: {
                    background: bg,
                    border: border,
                    highlight: { background: highlightBg, border: highlightBorder },
                    hover: { background: highlightBg, border: highlightBorder }
                },
                font: {
                    color: '#e6edf3',
                    face: 'Inter, -apple-system, sans-serif',
                    size: 12,
                    multi: 'html',
                    bold: { color: '#ffffff', size: 13, face: 'Inter, sans-serif' },
                    mono: { color: '#8b949e', size: 11, face: 'JetBrains Mono, monospace' },
                    ital: { color: isDown ? '#ff7b72' : (isWarn ? '#e3b341' : '#58a6ff'), size: 10, face: 'JetBrains Mono, monospace' }
                },
                shapeProperties: { borderRadius: 6 }
            };
            if (hasPos) {
                item.x = pos.x;
                item.y = pos.y;
            }
            return item;
        }

        if (n.kind === 'vlan') {
            const item = {
                id: n.id,
                label: `<b>${n.name}</b>\n<i>${n.vlan_name}</i>`,
                shape: 'box',
                margin: { top: 6, right: 10, bottom: 6, left: 10 },
                borderWidth: 1.2,
                color: {
                    background: '#1f242c',
                    border: '#6e7681',
                    highlight: { background: '#2b313a', border: '#8b949e' },
                    hover: { background: '#2b313a', border: '#8b949e' }
                },
                font: {
                    color: '#e6edf3',
                    face: 'Inter, sans-serif',
                    size: 11,
                    multi: 'html',
                    bold: { color: '#e6edf3', size: 11 },
                    ital: { color: '#8b949e', size: 10 }
                },
                shapeProperties: { borderRadius: 4 },
                hidden: !showSubnets
            };
            if (hasPos) {
                item.x = pos.x;
                item.y = pos.y;
            }
            return item;
        }

        if (n.kind === 'device') {
            const isDown = (n.status === 'down');
            const bg = isDown ? '#3d1316' : '#1a162b';
            const border = isDown ? '#f85149' : '#a371f7';
            const hiBg = isDown ? '#4c181c' : '#272042';
            const hiBorder = isDown ? '#ff7b72' : '#d2a8ff';
            const subLine = (n.ip && n.ip !== '-') ? n.ip : n.category;
            const catLine = isDown ? `${n.category} [DOWN]` : n.category;
            const item = {
                id: n.id,
                label: `<b>${n.name}</b>\n<code>${subLine}</code>\n<i>${catLine}</i>`,
                shape: 'box',
                margin: { top: 7, right: 11, bottom: 7, left: 11 },
                borderWidth: isDown ? 2.2 : 1.5,
                color: {
                    background: bg,
                    border: border,
                    highlight: { background: hiBg, border: hiBorder },
                    hover: { background: hiBg, border: hiBorder }
                },
                font: {
                    color: '#e6edf3',
                    face: 'Inter, sans-serif',
                    size: 11,
                    multi: 'html',
                    bold: { color: '#ffffff', size: 12, face: 'Inter, sans-serif' },
                    mono: { color: '#8b949e', size: 10, face: 'JetBrains Mono, monospace' },
                    ital: { color: isDown ? '#ff7b72' : '#d2a8ff', size: 10, face: 'Inter, sans-serif' }
                },
                shapeProperties: { borderRadius: 5 },
                hidden: !showDevices
            };
            if (hasPos) {
                item.x = pos.x;
                item.y = pos.y;
            }
            return item;
        }

        // Subnet node
        const item = {
            id: n.id,
            label: `<b>${n.cidr}</b>\n<i>${n.active_ips} active hosts</i>`,
            shape: 'box',
            margin: { top: 6, right: 10, bottom: 6, left: 10 },
            borderWidth: 1.4,
            color: {
                background: '#2b2111',
                border: '#d29922',
                highlight: { background: '#382b16', border: '#e3b341' },
                hover: { background: '#382b16', border: '#e3b341' }
            },
            font: {
                color: '#f0f6fc',
                face: 'JetBrains Mono, monospace',
                size: 11,
                multi: 'html',
                bold: { color: '#f0f6fc', size: 11, face: 'JetBrains Mono, monospace' },
                ital: { color: '#e3b341', size: 10, face: 'Inter, sans-serif' }
            },
            shapeProperties: { borderRadius: 4 },
            hidden: !showSubnets
        };
        if (hasPos) {
            item.x = pos.x;
            item.y = pos.y;
        }
        return item;
    }

    function buildVisEdge(e) {
        let color = '#388bfd';
        let width = 2;
        let dashes = false;

        if (e.is_down) {
            color = '#f85149';
            width = 2.4;
            dashes = [6, 5];
        } else if (e.is_loop) {
            color = '#d29922';
            width = 2.4;
            dashes = [4, 4];
        } else if (e.edge_type === 'redundant_switch') {
            color = '#58a6ff';
            width = 1.8;
            dashes = [5, 5];
        } else if (e.edge_type === 'vlan_link') {
            color = '#6e7681';
            width = 1.4;
        } else if (e.edge_type === 'subnet_link') {
            color = '#9e6a03';
            width = 1.3;
        } else if (e.edge_type === 'device_link') {
            color = '#8957e5';
            width = 1.5;
        }

        const isLayer3Edge = (e.edge_type === 'vlan_link' || e.edge_type === 'subnet_link');
        const isDeviceEdge = (e.edge_type === 'device_link');
        return {
            id: e.id,
            from: e.from,
            to: e.to,
            label: e.label || undefined,
            font: e.label ? { color: '#8b949e', size: 10, face: 'JetBrains Mono, monospace', background: '#0d1117', strokeWidth: 0 } : undefined,
            width: width,
            dashes: dashes,
            hidden: (isLayer3Edge && !showSubnets) || (isDeviceEdge && !showDevices),
            arrows: (e.edge_type === 'uplink') ? { to: { enabled: true, scaleFactor: 0.55 } } : undefined,
            color: { color: color, highlight: color, hover: color },
            smooth: { enabled: true, type: 'dynamic' }
        };
    }

    const nodesDataset = new vis.DataSet(RAW_NODES.map(buildVisNode));
    const edgesDataset = new vis.DataSet(RAW_EDGES.map(buildVisEdge));

    const hasSavedCoordinates = Object.keys(savedPositions).length > 0;

    const options = {
        autoResize: true,
        interaction: {
            hover: true,
            navigationButtons: false,
            keyboard: { enabled: false },
            multiselect: false,
            tooltipDelay: 120
        },
        physics: {
            enabled: !hasSavedCoordinates,
            solver: 'barnesHut',
            barnesHut: {
                gravitationalConstant: -4200,
                centralGravity: 0.25,
                springLength: 135,
                springConstant: 0.04,
                damping: 0.18,
                avoidOverlap: 0.65
            },
            stabilization: {
                enabled: true,
                iterations: 180,
                updateInterval: 25
            }
        },
        layout: {
            improvedLayout: true,
            hierarchical: { enabled: false }
        }
    };

    const network = new vis.Network(containerEl, { nodes: nodesDataset, edges: edgesDataset }, options);

    function syncPhysicsButton(enabled) {
        physicsEnabled = enabled;
        const btn = document.getElementById('btn-toggle-physics');
        const lbl = document.getElementById('lbl-physics');
        if (btn && lbl) {
            btn.classList.toggle('active', enabled);
            lbl.textContent = enabled ? 'Lock Physics' : 'Unlock Physics';
        }
    }

    network.once('stabilizationIterationsDone', function() {
        if (loaderEl) loaderEl.style.display = 'none';
        // Stop endless motion after layout settles (R-19)
        network.setOptions({ physics: { enabled: false } });
        syncPhysicsButton(false);
        network.fit({ animation: { duration: 350, easingFunction: 'easeInOutQuad' } });
    });

    // If saved coordinates exist, hide loader immediately and fit
    if (hasSavedCoordinates) {
        setTimeout(() => {
            if (loaderEl) loaderEl.style.display = 'none';
            syncPhysicsButton(false);
            network.fit({ animation: { duration: 250, easingFunction: 'easeInOutQuad' } });
        }, 120);
    }

    function openInspector(nodeId) {
        const meta = nodeMetaMap[nodeId];
        if (!meta || !inspectorEl) return;

        if (meta.kind === 'switch') {
            inspKindEl.textContent = meta.is_core ? 'CORE / ROOT SWITCH' : 'MANAGED SWITCH';
            inspTitleEl.textContent = meta.name;

            const badgeColor = meta.status === 'down'
                ? 'background:rgba(248,81,73,0.18);color:#f85149;border:1px solid rgba(248,81,73,0.4);'
                : (meta.fail_count === 1 || meta.loop
                    ? 'background:rgba(210,153,34,0.18);color:#d29922;border:1px solid rgba(210,153,34,0.4);'
                    : 'background:rgba(63,185,80,0.15);color:#3fb950;border:1px solid rgba(63,185,80,0.35);');

            let html = `
                <div class="topo-insp-row">
                    <span class="topo-insp-label">Status</span>
                    <span style="padding:2px 7px;border-radius:4px;font-size:0.7rem;font-weight:700;${badgeColor}">${escapeHtml(meta.state_tag)}</span>
                </div>
                <div class="topo-insp-row">
                    <span class="topo-insp-label">Management IP</span>
                    <span class="topo-insp-val">${escapeHtml(meta.ip)}</span>
                </div>
                <div class="topo-insp-row">
                    <span class="topo-insp-label">Model</span>
                    <span class="topo-insp-val">${escapeHtml(meta.model)}</span>
                </div>
                <div class="topo-insp-row">
                    <span class="topo-insp-label">Active Ports</span>
                    <span class="topo-insp-val">${meta.status === 'down' ? 'Offline' : (meta.active_ports + ' / ' + meta.total_ports + ' up')}</span>
                </div>
                <div class="topo-insp-row">
                    <span class="topo-insp-label">CPU / Memory</span>
                    <span class="topo-insp-val">${meta.cpu}% / ${meta.mem}%</span>
                </div>
                <div class="topo-insp-row">
                    <span class="topo-insp-label">Uptime</span>
                    <span class="topo-insp-val">${escapeHtml(meta.uptime)}</span>
                </div>
                <div class="topo-insp-row">
                    <span class="topo-insp-label">STP Protocol</span>
                    <span class="topo-insp-val">${escapeHtml(meta.stp_proto)}</span>
                </div>
                <div class="topo-insp-row">
                    <span class="topo-insp-label">Last Poll</span>
                    <span class="topo-insp-val">${escapeHtml(meta.last_poll)}</span>
                </div>
            `;
            if (meta.status === 'down' && meta.last_down) {
                html += `
                    <div class="topo-insp-row">
                        <span class="topo-insp-label">Down Since</span>
                        <span class="topo-insp-val" style="color:#f85149;">${escapeHtml(meta.last_down)}</span>
                    </div>
                `;
            }
            if (meta.loop && meta.loop_details) {
                html += `
                    <div style="margin-top:0.5rem;padding:0.5rem;background:rgba(248,81,73,0.12);border:1px solid rgba(248,81,73,0.35);border-radius:4px;font-size:0.74rem;color:#ff7b72;">
                        <strong>Loop Alert:</strong> ${escapeHtml(meta.loop_details)}
                    </div>
                `;
            }
            inspBodyEl.innerHTML = html;
            inspActionsEl.innerHTML = `
                <a href="${escapeHtml(meta.url)}" class="btn btn-primary" style="justify-content:center;font-size:0.8rem;">Open Switch Details</a>
                <a href="tools?action=loop&target=${encodeURIComponent(meta.ip)}" class="btn btn-secondary" style="justify-content:center;font-size:0.78rem;">Run L2 Loop Diagnostic</a>
            `;
        } else if (meta.kind === 'subnet') {
            inspKindEl.textContent = 'IPAM SUBNET';
            inspTitleEl.textContent = meta.cidr;
            inspBodyEl.innerHTML = `
                <div class="topo-insp-row">
                    <span class="topo-insp-label">Description</span>
                    <span class="topo-insp-val">${escapeHtml(meta.description)}</span>
                </div>
                <div class="topo-insp-row">
                    <span class="topo-insp-label">VLAN Segment</span>
                    <span class="topo-insp-val">${escapeHtml(meta.vlan_label)}</span>
                </div>
                <div class="topo-insp-row">
                    <span class="topo-insp-label">Active Hosts</span>
                    <span class="topo-insp-val">${meta.active_ips} hosts</span>
                </div>
            `;
            inspActionsEl.innerHTML = `
                <a href="${escapeHtml(meta.url)}" class="btn btn-primary" style="justify-content:center;font-size:0.8rem;">Open Subnet Details</a>
            `;
        } else if (meta.kind === 'device') {
            inspKindEl.textContent = (meta.category || 'END DEVICE').toUpperCase();
            inspTitleEl.textContent = meta.name;
            const isDown = (meta.status === 'down');
            const badgeColor = isDown
                ? 'background:rgba(248,81,73,0.18);color:#f85149;border:1px solid rgba(248,81,73,0.4);'
                : 'background:rgba(63,185,80,0.15);color:#3fb950;border:1px solid rgba(63,185,80,0.35);';
            let html = `
                <div class="topo-insp-row">
                    <span class="topo-insp-label">Status</span>
                    <span style="padding:2px 7px;border-radius:4px;font-size:0.7rem;font-weight:700;${badgeColor}">${isDown ? 'OFFLINE / DOWN' : 'ONLINE / ACTIVE'}</span>
                </div>
                <div class="topo-insp-row">
                    <span class="topo-insp-label">Category</span>
                    <span class="topo-insp-val">${escapeHtml(meta.category)}</span>
                </div>
                <div class="topo-insp-row">
                    <span class="topo-insp-label">IP / Host</span>
                    <span class="topo-insp-val">${escapeHtml(meta.ip)}</span>
                </div>
            `;
            if (meta.port_label) {
                html += `
                    <div class="topo-insp-row">
                        <span class="topo-insp-label">Connected Port</span>
                        <span class="topo-insp-val">${escapeHtml(meta.port_label)}</span>
                    </div>
                `;
            }
            if (meta.mac) {
                html += `
                    <div class="topo-insp-row">
                        <span class="topo-insp-label">MAC Address</span>
                        <span class="topo-insp-val">${escapeHtml(meta.mac)}</span>
                    </div>
                `;
            }
            if (meta.vendor) {
                html += `
                    <div class="topo-insp-row">
                        <span class="topo-insp-label">Vendor</span>
                        <span class="topo-insp-val">${escapeHtml(meta.vendor)}</span>
                    </div>
                `;
            }
            inspBodyEl.innerHTML = html;
            inspActionsEl.innerHTML = `
                <a href="${escapeHtml(meta.url)}" class="btn btn-primary" style="justify-content:center;font-size:0.8rem;">Open Device Inventory</a>
            `;
        } else {
            inspKindEl.textContent = 'VLAN SEGMENT';
            inspTitleEl.textContent = meta.name;
            inspBodyEl.innerHTML = `
                <div class="topo-insp-row">
                    <span class="topo-insp-label">VLAN Number</span>
                    <span class="topo-insp-val">${escapeHtml(meta.vlan_num)}</span>
                </div>
                <div class="topo-insp-row">
                    <span class="topo-insp-label">VLAN Name</span>
                    <span class="topo-insp-val">${escapeHtml(meta.vlan_name)}</span>
                </div>
            `;
            inspActionsEl.innerHTML = `
                <a href="vlans" class="btn btn-secondary" style="justify-content:center;font-size:0.8rem;">Manage VLANs</a>
            `;
        }

        inspectorEl.classList.add('open');
    }

    network.on('click', function(params) {
        if (params.nodes && params.nodes.length > 0) {
            openInspector(params.nodes[0]);
        } else if (inspectorEl) {
            inspectorEl.classList.remove('open');
        }
    });

    network.on('doubleClick', function(params) {
        if (params.nodes && params.nodes.length > 0) {
            const meta = nodeMetaMap[params.nodes[0]];
            if (meta && meta.url) {
                window.location.href = meta.url;
            }
        }
    });

    // Save coordinates locally whenever a node is dragged
    network.on('dragEnd', function(params) {
        if (params.nodes && params.nodes.length > 0) {
            const allPos = network.getPositions();
            try {
                localStorage.setItem(LOCAL_STORAGE_KEY, JSON.stringify(allPos));
            } catch (e) {}
        }
    });

    // Toolbar Controls
    const btnCloseInsp = document.getElementById('btn-close-inspector');
    if (btnCloseInsp) {
        btnCloseInsp.addEventListener('click', () => inspectorEl.classList.remove('open'));
    }

    document.addEventListener('keydown', function(e) {
        if (e.key === 'Escape' && inspectorEl && inspectorEl.classList.contains('open')) {
            inspectorEl.classList.remove('open');
        }
    });

    const layoutSelect = document.getElementById('topo-layout-mode');
    if (layoutSelect) {
        layoutSelect.addEventListener('change', function() {
            currentLayout = this.value;
            if (currentLayout === 'force') {
                network.setOptions({
                    layout: { hierarchical: { enabled: false } },
                    physics: { enabled: true, solver: 'barnesHut' }
                });
                syncPhysicsButton(true);
                setTimeout(() => {
                    network.setOptions({ physics: { enabled: false } });
                    syncPhysicsButton(false);
                    network.fit({ animation: { duration: 350 } });
                }, 1400);
            } else {
                const dir = currentLayout === 'hier_LR' ? 'LR' : 'UD';
                network.setOptions({
                    layout: {
                        hierarchical: {
                            enabled: true,
                            direction: dir,
                            sortMethod: 'directed',
                            levelSeparation: dir === 'LR' ? 210 : 130,
                            nodeSpacing: 155,
                            treeSpacing: 180
                        }
                    },
                    physics: { enabled: false }
                });
                syncPhysicsButton(false);
                setTimeout(() => network.fit({ animation: { duration: 350 } }), 200);
            }
        });
    }

    const btnToggleSubnets = document.getElementById('btn-toggle-subnets');
    if (btnToggleSubnets) {
        btnToggleSubnets.addEventListener('click', function() {
            showSubnets = !showSubnets;
            this.classList.toggle('active', showSubnets);

            const nodeUpdates = [];
            RAW_NODES.forEach(n => {
                if (n.kind === 'vlan' || n.kind === 'subnet') {
                    nodeUpdates.push({ id: n.id, hidden: !showSubnets });
                }
            });
            nodesDataset.update(nodeUpdates);

            const edgeUpdates = [];
            RAW_EDGES.forEach(e => {
                if (e.edge_type === 'vlan_link' || e.edge_type === 'subnet_link') {
                    edgeUpdates.push({ id: e.id, hidden: !showSubnets });
                }
            });
            edgesDataset.update(edgeUpdates);

            setTimeout(() => network.fit({ animation: { duration: 300 } }), 100);
        });
    }

    const btnToggleDevices = document.getElementById('btn-toggle-devices');
    if (btnToggleDevices) {
        btnToggleDevices.addEventListener('click', function() {
            showDevices = !showDevices;
            this.classList.toggle('active', showDevices);

            const nodeUpdates = [];
            RAW_NODES.forEach(n => {
                if (n.kind === 'device') {
                    nodeUpdates.push({ id: n.id, hidden: !showDevices });
                }
            });
            nodesDataset.update(nodeUpdates);

            const edgeUpdates = [];
            RAW_EDGES.forEach(e => {
                if (e.edge_type === 'device_link') {
                    edgeUpdates.push({ id: e.id, hidden: !showDevices });
                }
            });
            edgesDataset.update(edgeUpdates);

            setTimeout(() => network.fit({ animation: { duration: 300 } }), 100);
        });
    }

    const btnTogglePhysics = document.getElementById('btn-toggle-physics');
    if (btnTogglePhysics) {
        btnTogglePhysics.addEventListener('click', function() {
            const nextState = !physicsEnabled;
            network.setOptions({ physics: { enabled: nextState } });
            syncPhysicsButton(nextState);
            showToast(nextState ? 'Physics unlocked: nodes auto-space dynamically' : 'Physics locked: drag nodes to pin exact position');
        });
    }

    const btnZoomIn = document.getElementById('btn-zoom-in');
    if (btnZoomIn) {
        btnZoomIn.addEventListener('click', () => {
            network.moveTo({ scale: network.getScale() * 1.25, animation: { duration: 200 } });
        });
    }

    const btnZoomOut = document.getElementById('btn-zoom-out');
    if (btnZoomOut) {
        btnZoomOut.addEventListener('click', () => {
            network.moveTo({ scale: network.getScale() * 0.8, animation: { duration: 200 } });
        });
    }

    const btnFit = document.getElementById('btn-fit');
    if (btnFit) {
        btnFit.addEventListener('click', () => {
            network.fit({ animation: { duration: 350, easingFunction: 'easeInOutQuad' } });
        });
    }

    const btnReset = document.getElementById('btn-reset-layout');
    if (btnReset) {
        btnReset.addEventListener('click', async function() {
            try { localStorage.removeItem(LOCAL_STORAGE_KEY); } catch (e) {}
            if (IS_ADMIN) {
                const fd = new FormData();
                fd.append('topo_action', 'reset_positions');
                try { await fetch('topology', { method: 'POST', body: fd }); } catch (e) {}
            }
            if (layoutSelect) layoutSelect.value = 'force';
            network.setOptions({
                layout: { hierarchical: { enabled: false } },
                physics: { enabled: true, solver: 'barnesHut' }
            });
            syncPhysicsButton(true);
            showToast('Layout reset: auto-arranging topology...');
            setTimeout(() => {
                network.setOptions({ physics: { enabled: false } });
                syncPhysicsButton(false);
                network.fit({ animation: { duration: 350 } });
            }, 1400);
        });
    }

    const btnSave = document.getElementById('btn-save-layout');
    if (btnSave) {
        btnSave.addEventListener('click', async function() {
            const allPos = network.getPositions();
            try { localStorage.setItem(LOCAL_STORAGE_KEY, JSON.stringify(allPos)); } catch (e) {}

            const fd = new FormData();
            fd.append('topo_action', 'save_positions');
            fd.append('positions', JSON.stringify(allPos));

            try {
                const res = await fetch('topology', { method: 'POST', body: fd });
                const data = await res.json();
                if (data && data.ok) {
                    showToast('Layout saved (' + data.count + ' nodes pinned)', '#3fb950');
                } else {
                    showToast((data && data.error) ? data.error : 'Failed to save layout', '#f85149');
                }
            } catch (err) {
                showToast('Saved to browser storage', '#d29922');
            }
        });
    }

    // Search & Focus Node
    const searchInput = document.getElementById('topo-search');
    if (searchInput) {
        searchInput.addEventListener('keydown', function(e) {
            if (e.key === 'Enter') {
                e.preventDefault();
                const q = this.value.trim().toLowerCase();
                if (!q) return;
                const match = RAW_NODES.find(n =>
                    (n.name && n.name.toLowerCase().includes(q)) ||
                    (n.ip && n.ip.toLowerCase().includes(q)) ||
                    (n.cidr && n.cidr.toLowerCase().includes(q)) ||
                    (n.vlan_name && n.vlan_name.toLowerCase().includes(q))
                );
                if (match) {
                    if ((match.kind === 'vlan' || match.kind === 'subnet') && !showSubnets && btnToggleSubnets) {
                        btnToggleSubnets.click();
                    }
                    if (match.kind === 'device' && !showDevices && btnToggleDevices) {
                        btnToggleDevices.click();
                    }
                    network.selectNodes([match.id]);
                    network.focus(match.id, {
                        scale: 1.25,
                        animation: { duration: 400, easingFunction: 'easeInOutQuad' }
                    });
                    openInspector(match.id);
                } else {
                    showToast('No node matching "' + this.value.trim() + '"', '#d29922');
                }
            }
        });
    }
})();
</script>
<?php endif; ?>

<?php include 'includes/footer.php'; ?>
