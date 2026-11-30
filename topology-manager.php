<?php
require_once 'includes/config.php';
require_once 'includes/db.php';
require_once 'includes/audit.helper.php';

session_start();
if (!isset($_SESSION['user_id'])) {
    header('Location: login');
    exit;
}

if (!is_admin()) {
    header('Location: index');
    exit;
}

$db = get_db_connection();

// Ensure topology_links columns are upgraded for End Device support
try {
    $tl_cols = $db->query("SHOW COLUMNS FROM topology_links")->fetchAll(PDO::FETCH_COLUMN);
    $db->exec("ALTER TABLE topology_links MODIFY COLUMN target_type VARCHAR(30) NOT NULL DEFAULT 'subnet'");
    if (!in_array('source_type', $tl_cols)) {
        $db->exec("ALTER TABLE topology_links ADD COLUMN source_type VARCHAR(20) NOT NULL DEFAULT 'switch' AFTER id");
    }
    if (!in_array('device_name', $tl_cols)) {
        $db->exec("ALTER TABLE topology_links ADD COLUMN device_name VARCHAR(100) DEFAULT NULL AFTER target_id");
    }
    if (!in_array('device_ip', $tl_cols)) {
        $db->exec("ALTER TABLE topology_links ADD COLUMN device_ip VARCHAR(45) DEFAULT NULL AFTER device_name");
    }
    if (!in_array('device_category', $tl_cols)) {
        $db->exec("ALTER TABLE topology_links ADD COLUMN device_category VARCHAR(50) DEFAULT NULL AFTER device_ip");
    }
    if (!in_array('port_label', $tl_cols)) {
        $db->exec("ALTER TABLE topology_links ADD COLUMN port_label VARCHAR(50) DEFAULT NULL AFTER device_category");
    }
} catch (Exception $e) {}

$message = '';
$error = '';

// Handle Link Actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['add_link'])) {
        $source_raw = $_POST['source_node'] ?? '';
        $source_parts = explode(':', $source_raw, 2);
        $source_type = ($source_parts[0] === 'subnet') ? 'subnet' : 'switch';
        $parent_id = (int)($source_parts[1] ?? ($_POST['parent_switch_id'] ?? 0));

        $mode = $_POST['target_type'] ?? 'subnet';
        $port_label = trim((string)($_POST['port_label'] ?? '')) ?: null;

        $target_type = $mode;
        $target_id = 0;
        $dev_name = null;
        $dev_ip = null;
        $dev_cat = null;

        if ($mode === 'subnet') {
            $target_id = (int)($_POST['target_id_subnet'] ?? 0);
        } elseif ($mode === 'switch') {
            $target_id = (int)($_POST['target_id_switch'] ?? 0);
        } elseif ($mode === 'existing_device') {
            $ex_raw = $_POST['existing_device_ref'] ?? '';
            $ex_parts = explode(':', $ex_raw, 2);
            if (count($ex_parts) === 2 && in_array($ex_parts[0], ['server_asset', 'netwatch', 'ip_device'], true)) {
                $target_type = $ex_parts[0];
                $target_id = (int)$ex_parts[1];
                $dev_cat = trim((string)($_POST['existing_device_category'] ?? '')) ?: null;
            }
        } elseif ($mode === 'custom_device') {
            $target_type = 'custom_device';
            $dev_name = trim((string)($_POST['custom_device_name'] ?? ''));
            $dev_ip = trim((string)($_POST['custom_device_ip'] ?? '')) ?: null;
            $dev_cat = trim((string)($_POST['custom_device_category'] ?? 'Device')) ?: 'Device';
            $target_id = (abs(crc32(strtolower($source_type . '|' . $parent_id . '|' . $dev_name . '|' . ($dev_ip ?? '')))) % 2000000000) + 1;
        }

        if ($parent_id <= 0) {
            $error = "Please select a valid source switch or subnet.";
        } elseif ($source_type === 'switch' && $target_type === 'switch' && $parent_id === $target_id) {
            $error = "A switch cannot be linked to itself.";
        } elseif ($source_type === 'subnet' && $target_type === 'subnet' && $parent_id === $target_id) {
            $error = "A subnet cannot be linked to itself.";
        } elseif ($target_type === 'custom_device' && empty($dev_name)) {
            $error = "Please enter a name for the custom end device.";
        } elseif ($target_id <= 0) {
            $error = "Please select a valid target.";
        } else {
            try {
                $stmt = $db->prepare("
                    INSERT INTO topology_links (source_type, parent_switch_id, target_type, target_id, device_name, device_ip, device_category, port_label)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?)
                ");
                $stmt->execute([$source_type, $parent_id, $target_type, $target_id, $dev_name, $dev_ip, $dev_cat, $port_label]);
                AuditLogHelper::log("add_topo_link", "topology", $db->lastInsertId(), "Linked {$source_type} #{$parent_id} to {$target_type} #{$target_id}");
                $message = "Topology link added successfully!";
            } catch (Exception $e) {
                $error = "This link already exists.";
            }
        }
    }

    if (isset($_POST['delete_link'])) {
        $id = (int)$_POST['id'];
        $db->prepare("DELETE FROM topology_links WHERE id = ?")->execute([$id]);
        AuditLogHelper::log("delete_topo_link", "topology", $id, "Deleted topology link ID $id");
        $message = "Link removed.";
    }
}

// Fetch Data for selectors
$switches = $db->query("SELECT id, name, ip_addr FROM switches ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);
$subnets = $db->query("SELECT id, subnet, mask, description FROM subnets ORDER BY subnet ASC")->fetchAll(PDO::FETCH_ASSOC);

$server_assets = [];
try {
    $server_assets = $db->query("SELECT id, hostname, ip_address, category, status FROM server_assets ORDER BY hostname ASC")->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {}

$netwatch_hosts = [];
try {
    $netwatch_hosts = $db->query("SELECT id, name, host, status FROM netwatch ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {}

$ip_devices = [];
try {
    $ip_devices = $db->query("
        SELECT id, ip_addr, hostname, mac_addr, vendor, state
        FROM ip_addresses
        WHERE state IN ('active', 'reserved', 'dhcp')
        ORDER BY INET_ATON(ip_addr) ASC
        LIMIT 500
    ")->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {}

// Build lookup maps for rendering Active Connections cleanly
$sw_lookup = [];
foreach ($switches as $sw) $sw_lookup[(int)$sw['id']] = $sw;
$sub_lookup = [];
foreach ($subnets as $sub) $sub_lookup[(int)$sub['id']] = $sub;
$srv_lookup = [];
foreach ($server_assets as $sa) $srv_lookup[(int)$sa['id']] = $sa;
$nw_lookup = [];
foreach ($netwatch_hosts as $nw) $nw_lookup[(int)$nw['id']] = $nw;
$ip_lookup = [];
foreach ($ip_devices as $ipd) $ip_lookup[(int)$ipd['id']] = $ipd;

$raw_links = $db->query("SELECT * FROM topology_links ORDER BY source_type ASC, parent_switch_id ASC, id DESC")->fetchAll(PDO::FETCH_ASSOC);

$page_title = "Topology Link Manager";
include 'includes/header.php';
?>

<div class="page-header">
    <div>
        <h1 style="font-size: 1.5rem;">Topology Link Manager</h1>
        <p style="color: var(--text-muted); font-size: 0.875rem;">Connect switches, VLAN subnets, and end devices (Servers, Access Points, CCTV, Routers, Workstations).</p>
    </div>
    <a href="topology" class="btn btn-secondary">
        <i data-lucide="map" style="width: 16px;"></i> View Map
    </a>
</div>

<?php if ($message): ?>
    <div style="padding: 1rem; background: rgba(16, 185, 129, 0.1); border: 1px solid var(--success); color: var(--success); border-radius: 8px; margin-bottom: 1.5rem;">
        <?php echo htmlspecialchars($message); ?>
    </div>
<?php endif; ?>

<?php if ($error): ?>
    <div style="padding: 1rem; background: rgba(239, 68, 68, 0.1); border: 1px solid var(--danger); color: var(--danger); border-radius: 8px; margin-bottom: 1.5rem;">
        <?php echo htmlspecialchars($error); ?>
    </div>
<?php endif; ?>

<div class="grid-side-detail" style="grid-template-columns: 420px 1fr;">
    <!-- Add Link Form -->
    <div class="card">
        <h2 style="font-size: 1.125rem; margin-bottom: 1.25rem; display: flex; align-items: center; gap: 8px;">
            <i data-lucide="plus-circle" style="width: 20px;"></i> Add New Link
        </h2>
        <form action="" method="POST" id="linkForm" autocomplete="off">
            <div class="input-group">
                <label>Source (Switch or Subnet)</label>
                <select name="source_node" id="sourceNode" class="input-control" required>
                    <option value="">-- Choose Source --</option>
                    <optgroup label="Managed Switches">
                        <?php foreach ($switches as $sw): ?>
                            <option value="switch:<?php echo (int)$sw['id']; ?>"><?php echo htmlspecialchars($sw['name']); ?> (<?php echo htmlspecialchars($sw['ip_addr']); ?>)</option>
                        <?php endforeach; ?>
                    </optgroup>
                    <?php if (!empty($subnets)): ?>
                    <optgroup label="IPAM Subnets (For End Devices)">
                        <?php foreach ($subnets as $sub): ?>
                            <option value="subnet:<?php echo (int)$sub['id']; ?>"><?php echo htmlspecialchars($sub['subnet'] . '/' . $sub['mask']); ?><?php echo !empty($sub['description']) ? ' — ' . htmlspecialchars($sub['description']) : ''; ?></option>
                        <?php endforeach; ?>
                    </optgroup>
                    <?php endif; ?>
                </select>
            </div>

            <div class="input-group">
                <label>Target Type</label>
                <select name="target_type" id="targetType" class="input-control" onchange="toggleTopoTargetFields()" required>
                    <option value="subnet">Subnet (VLAN Group)</option>
                    <option value="switch">Managed Switch (Stack / Bridge)</option>
                    <option value="existing_device">End Device (From Inventory / Netwatch / IPAM)</option>
                    <option value="custom_device">Custom End Device (Manual Name &amp; IP)</option>
                </select>
            </div>

            <!-- 1. Target Subnet -->
            <div class="input-group" id="boxTargetSubnet">
                <label>Target Subnet</label>
                <select name="target_id_subnet" class="input-control">
                    <?php foreach ($subnets as $sub): ?>
                        <option value="<?php echo (int)$sub['id']; ?>"><?php echo htmlspecialchars($sub['subnet'] . '/' . $sub['mask']); ?><?php echo !empty($sub['description']) ? ' (' . htmlspecialchars($sub['description']) . ')' : ''; ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <!-- 2. Target Switch -->
            <div class="input-group" id="boxTargetSwitch" style="display: none;">
                <label>Target Switch</label>
                <select name="target_id_switch" class="input-control">
                    <?php foreach ($switches as $sw): ?>
                        <option value="<?php echo (int)$sw['id']; ?>"><?php echo htmlspecialchars($sw['name']); ?> (<?php echo htmlspecialchars($sw['ip_addr']); ?>)</option>
                    <?php endforeach; ?>
                </select>
            </div>

            <!-- 3. Existing End Device (Server Assets / Netwatch / IPAM) -->
            <div id="boxTargetExistingDevice" style="display: none;">
                <div class="input-group">
                    <label>Select Monitored / Discovered Device</label>
                    <select name="existing_device_ref" class="input-control">
                        <?php if (!empty($server_assets)): ?>
                        <optgroup label="Server Assets">
                            <?php foreach ($server_assets as $sa): ?>
                                <option value="server_asset:<?php echo (int)$sa['id']; ?>">
                                    [Server] <?php echo htmlspecialchars($sa['hostname']); ?> (<?php echo htmlspecialchars($sa['ip_address']); ?>)
                                </option>
                            <?php endforeach; ?>
                        </optgroup>
                        <?php endif; ?>

                        <?php if (!empty($netwatch_hosts)): ?>
                        <optgroup label="Netwatch Monitored Hosts">
                            <?php foreach ($netwatch_hosts as $nw): ?>
                                <option value="netwatch:<?php echo (int)$nw['id']; ?>">
                                    [Netwatch] <?php echo htmlspecialchars($nw['name']); ?> (<?php echo htmlspecialchars($nw['host']); ?>)
                                </option>
                            <?php endforeach; ?>
                        </optgroup>
                        <?php endif; ?>

                        <?php if (!empty($ip_devices)): ?>
                        <optgroup label="IPAM Active Devices">
                            <?php foreach ($ip_devices as $ipd): ?>
                                <option value="ip_device:<?php echo (int)$ipd['id']; ?>">
                                    <?php echo htmlspecialchars($ipd['ip_addr']); ?> — <?php echo htmlspecialchars($ipd['hostname'] ?: ($ipd['vendor'] ?: ($ipd['mac_addr'] ?: 'Active Host'))); ?>
                                </option>
                            <?php endforeach; ?>
                        </optgroup>
                        <?php endif; ?>
                    </select>
                </div>
                <div class="input-group">
                    <label>Device Role / Category</label>
                    <select name="existing_device_category" class="input-control">
                        <option value="Server">Server / VM</option>
                        <option value="Access Point">Access Point / WiFi</option>
                        <option value="CCTV / NVR">CCTV / NVR</option>
                        <option value="Router / Firewall">Router / Firewall</option>
                        <option value="Printer">Printer</option>
                        <option value="Workstation">PC / Workstation</option>
                        <option value="IoT / Other">IoT / Other</option>
                    </select>
                </div>
            </div>

            <!-- 4. Custom End Device -->
            <div id="boxTargetCustomDevice" style="display: none;">
                <div class="input-group">
                    <label>Device Name</label>
                    <input type="text" name="custom_device_name" class="input-control" placeholder="e.g. NVR CCTV Utama / AP Lobby / Server ERP">
                </div>
                <div class="input-group">
                    <label>IP Address / Hostname (Optional — Auto-links live status if monitored)</label>
                    <input type="text" name="custom_device_ip" class="input-control" placeholder="e.g. 10.10.0.50">
                </div>
                <div class="input-group">
                    <label>Device Category</label>
                    <select name="custom_device_category" class="input-control">
                        <option value="Server">Server / VM</option>
                        <option value="Access Point">Access Point / WiFi</option>
                        <option value="CCTV / NVR">CCTV / NVR</option>
                        <option value="Router / Firewall">Router / Firewall</option>
                        <option value="Printer">Printer</option>
                        <option value="Workstation">PC / Workstation</option>
                        <option value="IoT / Other">IoT / Other</option>
                    </select>
                </div>
            </div>

            <div class="input-group">
                <label>Port / Interface Label (Optional)</label>
                <input type="text" name="port_label" class="input-control" placeholder="e.g. Gi1/0/24, ether2, or sfp-sfpplus1">
            </div>

            <button type="submit" name="add_link" class="btn btn-primary" style="width: 100%; margin-top: 0.75rem; justify-content: center; padding: 0.9rem;">
                Save Link
            </button>
        </form>
    </div>

    <!-- Links List -->
    <div class="card" style="padding: 0; overflow: hidden;">
        <h2 style="font-size: 1.125rem; padding: 1.5rem; border-bottom: 1px solid var(--border);">Active Connections (<?php echo count($raw_links); ?>)</h2>
        <div class="table-responsive">
            <table style="width: 100%; border-collapse: collapse; text-align: left;">
                <thead>
                    <tr style="border-bottom: 1px solid var(--border); background: rgba(255,255,255,0.02);">
                        <th style="padding: 1rem; color: var(--text-muted); font-size: 0.8rem;">Source</th>
                        <th style="padding: 1rem; color: var(--text-muted); text-align: center; font-size: 0.8rem; width: 90px;">Port / Link</th>
                        <th style="padding: 1rem; color: var(--text-muted); font-size: 0.8rem;">Destination</th>
                        <th style="padding: 1rem; color: var(--text-muted); text-align: right; font-size: 0.8rem;">Action</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($raw_links)): ?>
                        <tr>
                            <td colspan="4" style="padding: 4rem; text-align: center; color: var(--text-muted);">
                                No links defined. Start by adding one from the left panel.
                            </td>
                        </tr>
                    <?php endif; ?>

                    <?php foreach ($raw_links as $link):
                        $src_type = $link['source_type'] ?? 'switch';
                        $src_id = (int)$link['parent_switch_id'];
                        if ($src_type === 'subnet') {
                            $s_obj = $sub_lookup[$src_id] ?? null;
                            $src_name = $s_obj ? ($s_obj['subnet'] . '/' . $s['mask']) : "Subnet #{$src_id}";
                            if ($s_obj) $src_name = $s_obj['subnet'] . '/' . $s_obj['mask'];
                            $src_sub = $s_obj['description'] ?? 'IPAM Subnet';
                            $src_badge = 'NET';
                            $src_color = 'var(--warning)';
                        } else {
                            $sw_obj = $sw_lookup[$src_id] ?? null;
                            $src_name = $sw_obj['name'] ?? "Switch #{$src_id}";
                            $src_sub = $sw_obj['ip_addr'] ?? '';
                            $src_badge = 'SW';
                            $src_color = 'var(--primary)';
                        }

                        $tt = $link['target_type'] ?? 'subnet';
                        $tid = (int)$link['target_id'];
                        $t_badge = 'DEV';
                        $t_badge_style = 'background: rgba(139, 148, 158, 0.15); color: var(--text);';
                        $t_name = null;
                        $t_info = null;

                        if ($tt === 'switch') {
                            $t_badge = 'SW';
                            $t_badge_style = 'background: rgba(59, 130, 246, 0.12); color: var(--primary);';
                            if (isset($sw_lookup[$tid])) {
                                $t_name = $sw_lookup[$tid]['name'];
                                $t_info = $sw_lookup[$tid]['ip_addr'];
                            }
                        } elseif ($tt === 'subnet') {
                            $t_badge = 'NET';
                            $t_badge_style = 'background: rgba(16, 185, 129, 0.12); color: var(--success);';
                            if (isset($sub_lookup[$tid])) {
                                $t_name = $sub_lookup[$tid]['subnet'] . '/' . $sub_lookup[$tid]['mask'];
                                $t_info = $sub_lookup[$tid]['description'] ?: 'IPAM Subnet';
                            }
                        } elseif ($tt === 'server_asset') {
                            $t_badge = strtoupper($link['device_category'] ?: 'SERVER');
                            $t_badge_style = 'background: rgba(139, 92, 246, 0.15); color: #a78bfa;';
                            if (isset($srv_lookup[$tid])) {
                                $t_name = $srv_lookup[$tid]['hostname'];
                                $t_info = $srv_lookup[$tid]['ip_address'] . ' • ' . ($srv_lookup[$tid]['category'] ?: 'Server Asset');
                            }
                        } elseif ($tt === 'netwatch') {
                            $t_badge = strtoupper($link['device_category'] ?: 'HOST');
                            $t_badge_style = 'background: rgba(56, 189, 248, 0.15); color: #38bdf8;';
                            if (isset($nw_lookup[$tid])) {
                                $t_name = $nw_lookup[$tid]['name'];
                                $t_info = $nw_lookup[$tid]['host'] . ' • Netwatch (' . strtoupper($nw_lookup[$tid]['status']) . ')';
                            }
                        } elseif ($tt === 'ip_device') {
                            $t_badge = strtoupper($link['device_category'] ?: 'DEVICE');
                            $t_badge_style = 'background: rgba(56, 189, 248, 0.15); color: #38bdf8;';
                            if (isset($ip_lookup[$tid])) {
                                $ipd = $ip_lookup[$tid];
                                $t_name = $ipd['hostname'] ?: $ipd['ip_addr'];
                                $t_info = $ipd['ip_addr'] . (!empty($ipd['vendor']) ? ' • ' . $ipd['vendor'] : '');
                            }
                        } elseif ($tt === 'custom_device') {
                            $t_badge = strtoupper($link['device_category'] ?: 'CUSTOM');
                            $t_badge_style = 'background: rgba(245, 158, 11, 0.15); color: #fbbf24;';
                            $t_name = $link['device_name'] ?: 'Custom Device';
                            $t_info = ($link['device_ip'] ?: 'No IP') . ' • ' . ($link['device_category'] ?: 'End Device');
                        }
                    ?>
                        <tr style="border-bottom: 1px solid var(--border);">
                            <td style="padding: 1rem;">
                                <div style="display: flex; align-items: center; gap: 6px;">
                                    <span style="background: rgba(255,255,255,0.06); color: <?php echo $src_color; ?>; padding: 1px 5px; border-radius: 3px; font-size: 0.62rem; font-weight: 800;"><?php echo $src_badge; ?></span>
                                    <span style="font-weight: 700; color: <?php echo $src_color; ?>;"><?php echo htmlspecialchars((string)$src_name); ?></span>
                                </div>
                                <div style="font-size: 0.75rem; color: var(--text-muted); font-family: monospace; margin-top: 2px;"><?php echo htmlspecialchars((string)$src_sub); ?></div>
                            </td>
                            <td style="padding: 1rem; text-align: center;">
                                <?php if (!empty($link['port_label'])): ?>
                                    <div style="font-size: 0.68rem; font-family: 'JetBrains Mono', monospace; color: var(--text); background: var(--surface-light); border: 1px solid var(--border); border-radius: 4px; padding: 2px 6px; display: inline-block; margin-bottom: 3px;">
                                        <?php echo htmlspecialchars($link['port_label']); ?>
                                    </div><br>
                                <?php endif; ?>
                                <i data-lucide="arrow-right-circle" style="width: 18px; color: var(--text-muted); opacity: 0.45;"></i>
                            </td>
                            <td style="padding: 1rem;">
                                <div style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">
                                    <span style="<?php echo $t_badge_style; ?> padding: 2px 6px; border-radius: 4px; font-size: 0.65rem; font-weight: 800;">
                                        <?php echo htmlspecialchars($t_badge); ?>
                                    </span>
                                    <div style="font-weight: 700;">
                                        <?php if (!empty($t_name)): ?>
                                            <?php echo htmlspecialchars((string)$t_name); ?>
                                        <?php else: ?>
                                            <span style="color: var(--danger); font-style: italic;">[Missing / Deleted <?php echo htmlspecialchars(ucfirst($tt)); ?> #<?php echo $tid; ?>]</span>
                                        <?php endif; ?>
                                    </div>
                                </div>
                                <div style="font-size: 0.75rem; color: var(--text-muted); margin-top: 2px;">
                                    <?php echo htmlspecialchars((string)($t_info ?? '')); ?>
                                </div>
                            </td>
                            <td style="padding: 1rem; text-align: right;">
                                <form action="" method="POST" onsubmit="return confirm('Remove this link?');">
                                    <input type="hidden" name="id" value="<?php echo (int)$link['id']; ?>">
                                    <button type="submit" name="delete_link" class="btn" style="padding: 6px; color: var(--danger); background: rgba(239,68,68,0.1);" title="Remove Link">
                                        <i data-lucide="trash-2" style="width: 14px;"></i>
                                    </button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<script>
function toggleTopoTargetFields() {
    const type = document.getElementById('targetType').value;
    document.getElementById('boxTargetSubnet').style.display = (type === 'subnet' ? 'block' : 'none');
    document.getElementById('boxTargetSwitch').style.display = (type === 'switch' ? 'block' : 'none');
    document.getElementById('boxTargetExistingDevice').style.display = (type === 'existing_device' ? 'block' : 'none');
    document.getElementById('boxTargetCustomDevice').style.display = (type === 'custom_device' ? 'block' : 'none');
}
document.addEventListener('DOMContentLoaded', toggleTopoTargetFields);
</script>

<?php include 'includes/footer.php'; ?>
