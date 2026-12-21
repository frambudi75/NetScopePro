<?php
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/audit.helper.php';

if (session_status() === PHP_SESSION_NONE) session_start();

if (!isset($_SESSION['user_id'])) {
    header('Location: ' . APP_BASE_PATH . 'login');
    exit;
}

if (!is_admin()) {
    header('Location: ' . APP_BASE_PATH . 'index');
    exit;
}

$db = get_db_connection();
$bdir = __DIR__ . '/backups';
if (!is_dir($bdir)) @mkdir($bdir, 0775, true);
if (!is_dir($bdir) || !is_writable($bdir)) {
    $bdir = rtrim(sys_get_temp_dir(), '/\\') . '/netscope_backups';
    if (!is_dir($bdir)) @mkdir($bdir, 0755, true);
}

$msg = $_SESSION['backup_msg'] ?? '';
$err = $_SESSION['backup_err'] ?? '';
unset($_SESSION['backup_msg'], $_SESSION['backup_err']);

// Core configuration, inventory, and topology tables
$tables_to_backup = [
    'settings',
    'users',
    'vlans',
    'subnets',
    'ip_addresses',
    'switches',
    'netwatch',
    'server_assets',
    'topology_links',
    'switch_port_map',
    'switch_port_vlans',
    'ip_conflict_events'
];

if (isset($_GET['download'])) {
    $bp = $bdir . '/' . basename($_GET['download']);
    if (is_file($bp)) {
        header('Content-Type: application/json');
        header('Content-Disposition: attachment; filename="' . basename($bp) . '"');
        header('Content-Length: ' . filesize($bp));
        readfile($bp);
        exit;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    if ($action === 'backup_now') {
        $snap = ['exported_at' => date('c'), 'app_version' => APP_VERSION, 'tables' => []];
        $exported_counts = [];
        foreach ($tables_to_backup as $t) {
            try {
                $rows = $db->query("SELECT * FROM `$t`")->fetchAll(PDO::FETCH_ASSOC);
                $snap['tables'][$t] = $rows;
                $exported_counts[$t] = count($rows);
            } catch (Exception $e) {}
        }
        $fname = 'netscope-backup-' . date('Y-m-d-His') . '.json';
        $json = json_encode($snap, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if (file_put_contents($bdir . '/' . $fname, $json) === false) {
            $_SESSION['backup_err'] = "Failed to write backup file to {$bdir}. Check directory permissions.";
            header('Location: ' . APP_BASE_PATH . 'system-backup');
            exit;
        }

        // Retention: keep latest 5 backups
        $files = glob($bdir . '/netscope-backup-*.json') ?: [];
        rsort($files);
        foreach (array_slice($files, 5) as $old) { @unlink($old); }

        $discord = trim($_POST['discord_webhook'] ?? '');
        if ($discord && function_exists('curl_init')) {
            $ch = curl_init($discord);
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => json_encode(['content' => "[NetScope Pro] System Backup created: `$fname`"]),
                CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 5,
            ]);
            @curl_exec($ch);
            unset($ch);
        }
        $email = trim($_POST['backup_email'] ?? '');
        if ($email && filter_var($email, FILTER_VALIDATE_EMAIL)) {
            @mail($email, "NetScope System Backup: $fname", $json, "Content-Type: application/json\r\n");
        }

        AuditLogHelper::log('system_backup', 'system', 0, "Created system config & DB snapshot: {$fname}");
        $_SESSION['backup_msg'] = "System backup saved: $fname (" . array_sum($exported_counts) . " total rows across " . count($exported_counts) . " tables).";
        header('Location: ' . APP_BASE_PATH . 'system-backup');
        exit;
    } elseif ($action === 'restore_backup') {
        $raw = '';
        $sourceLabel = 'uploaded file';
        if (!empty($_FILES['backup_file']['tmp_name'])) {
            $raw = file_get_contents($_FILES['backup_file']['tmp_name']);
            $sourceLabel = basename($_FILES['backup_file']['name'] ?? 'upload.json');
        } elseif (!empty($_POST['backup_name'])) {
            $bp = $bdir . '/' . basename($_POST['backup_name']);
            if (is_file($bp)) {
                $raw = file_get_contents($bp);
                $sourceLabel = basename($bp);
            }
        }
        $data = $raw ? json_decode($raw, true) : null;
        if ($data && !empty($data['tables']) && is_array($data['tables'])) {
            $restored_tables = 0;
            $restore_errors = [];
            $db->exec("SET FOREIGN_KEY_CHECKS = 0");
            foreach ($data['tables'] as $t => $rows) {
                if (!in_array($t, $tables_to_backup, true) || !is_array($rows)) continue;
                try {
                    // Only restore columns that exist in the current table schema
                    $tableCols = $db->query("SHOW COLUMNS FROM `$t`")->fetchAll(PDO::FETCH_COLUMN);
                    if (empty($tableCols)) continue;

                    $db->exec("TRUNCATE TABLE `$t`");
                    if (!empty($rows)) {
                        $validCols = array_values(array_intersect(array_keys($rows[0]), $tableCols));
                        if (!empty($validCols)) {
                            $placeholders = implode(',', array_fill(0, count($validCols), '?'));
                            $colList = '`' . implode('`,`', $validCols) . '`';
                            $ins = $db->prepare("INSERT INTO `$t` ($colList) VALUES ($placeholders)");
                            foreach ($rows as $r) {
                                $vals = [];
                                foreach ($validCols as $c) {
                                    $vals[] = $r[$c] ?? null;
                                }
                                $ins->execute($vals);
                            }
                        }
                    }
                    $restored_tables++;
                } catch (Exception $e) {
                    $restore_errors[] = "{$t}: " . $e->getMessage();
                }
            }
            $db->exec("SET FOREIGN_KEY_CHECKS = 1");
            AuditLogHelper::log('system_restore', 'system', 0, "Restored {$restored_tables} tables from {$sourceLabel}");
            if (empty($restore_errors)) {
                $_SESSION['backup_msg'] = "System configuration & database restored successfully ({$restored_tables} tables from {$sourceLabel}).";
            } else {
                $_SESSION['backup_err'] = "Restored {$restored_tables} tables with partial warnings: " . implode('; ', $restore_errors);
            }
        } else {
            $_SESSION['backup_err'] = "Invalid backup file format.";
        }
        header('Location: ' . APP_BASE_PATH . 'system-backup');
        exit;
    } elseif ($action === 'delete_backup' && !empty($_POST['backup_name'])) {
        $bp = $bdir . '/' . basename($_POST['backup_name']);
        if (is_file($bp) && @unlink($bp)) {
            $_SESSION['backup_msg'] = "Deleted snapshot: " . basename($bp);
        } else {
            $_SESSION['backup_err'] = "Failed to delete snapshot.";
        }
        header('Location: ' . APP_BASE_PATH . 'system-backup');
        exit;
    }
}

$saved_backups = glob($bdir . '/netscope-backup-*.json') ?: [];
rsort($saved_backups);

$page_title = 'System Backup & Restore';
include __DIR__ . '/includes/header.php';
?>
<style>
.form-control {
    width: 100%;
    background: var(--surface-light, #161b22);
    border: 1px solid var(--border, #30363d);
    color: var(--text, #e6edf3);
    padding: 0.55rem 0.75rem;
    border-radius: 6px;
    font-size: 0.875rem;
    outline: none;
    box-sizing: border-box;
}
.form-control:focus { border-color: var(--primary, #3b82f6); }
</style>

<div class="page-header" style="margin-bottom:1.5rem;">
    <div>
        <h1 style="margin:0;font-size:1.5rem;">System Backup & Restore</h1>
        <p style="margin:0.25rem 0 0;color:var(--text-muted);font-size:0.9rem;">Backup & restore system configuration, subnets, switches, netwatch, topology & inventory (Retention: 5 latest snapshots).</p>
    </div>
</div>

<?php if ($msg): ?><div style="margin-bottom:1rem;padding:0.75rem 1rem;border-radius:6px;background:rgba(16,185,129,0.15);color:#34d399;border:1px solid rgba(16,185,129,0.3);"><?php echo htmlspecialchars($msg); ?></div><?php endif; ?>
<?php if ($err): ?><div style="margin-bottom:1rem;padding:0.75rem 1rem;border-radius:6px;background:rgba(239,68,68,0.15);color:#f87171;border:1px solid rgba(239,68,68,0.3);"><?php echo htmlspecialchars($err); ?></div><?php endif; ?>

<div style="display:grid;grid-template-columns:1fr 1fr;gap:1.5rem;align-items:start;">
    <div class="card" style="padding:1.25rem;">
        <h3 style="margin-top:0;font-size:1.05rem;">Create System Backup</h3>
        <form method="POST">
            <input type="hidden" name="action" value="backup_now">
            <div style="margin-bottom:0.85rem;">
                <label style="display:block;font-size:0.85rem;margin-bottom:0.35rem;color:var(--text-muted);">Discord Webhook URL (Optional)</label>
                <input type="url" name="discord_webhook" placeholder="https://discord.com/api/webhooks/..." class="form-control">
            </div>
            <div style="margin-bottom:1rem;">
                <label style="display:block;font-size:0.85rem;margin-bottom:0.35rem;color:var(--text-muted);">Send Backup to Email (Optional)</label>
                <input type="email" name="backup_email" placeholder="admin@company.com" class="form-control">
            </div>
            <button type="submit" class="btn btn-primary" style="width:100%;">Create Backup Now</button>
        </form>
    </div>

    <div class="card" style="padding:1.25rem;">
        <h3 style="margin-top:0;font-size:1.05rem;">Restore from Backup File</h3>
        <form method="POST" enctype="multipart/form-data" style="margin-bottom:1.25rem;" onsubmit="return confirm('Restore system from uploaded file? Current configuration and inventory data will be overwritten.');">
            <input type="hidden" name="action" value="restore_backup">
            <div style="margin-bottom:0.85rem;">
                <label style="display:block;font-size:0.85rem;margin-bottom:0.35rem;color:var(--text-muted);">Upload .json Backup File</label>
                <input type="file" name="backup_file" accept=".json" required class="form-control">
            </div>
            <button type="submit" class="btn" style="width:100%;background:#d97706;color:#fff;">Upload & Restore</button>
        </form>

        <h4 style="margin:0 0 0.5rem;font-size:0.95rem;">Saved Snapshots (Max 5)</h4>
        <?php if (empty($saved_backups)): ?>
            <p style="color:var(--text-muted);font-size:0.85rem;margin:0;">No backups saved yet.</p>
        <?php else: ?>
        <ul style="margin:0;padding-left:0;list-style:none;font-size:0.85rem;">
            <?php foreach ($saved_backups as $bf): $bn = basename($bf); $kb = round(filesize($bf) / 1024, 1); ?>
            <li style="margin-bottom:0.5rem;display:flex;align-items:center;justify-content:space-between;gap:0.5rem;padding:0.45rem 0.6rem;background:var(--surface-light, rgba(255,255,255,0.03));border:1px solid var(--border);border-radius:6px;">
                <div style="overflow:hidden;text-overflow:ellipsis;white-space:nowrap;">
                    <code><?php echo htmlspecialchars($bn); ?></code>
                    <span style="color:var(--text-muted);font-size:0.75rem;">(<?php echo $kb; ?> KB)</span>
                </div>
                <div style="display:flex;gap:0.25rem;flex-shrink:0;">
                    <a href="<?php echo APP_BASE_PATH; ?>system-backup?download=<?php echo urlencode($bn); ?>" class="btn btn-sm">Download</a>
                    <form method="POST" style="display:inline;" onsubmit="return confirm('Restore <?php echo htmlspecialchars($bn); ?>? Current configuration will be overwritten.');">
                        <input type="hidden" name="action" value="restore_backup">
                        <input type="hidden" name="backup_name" value="<?php echo htmlspecialchars($bn); ?>">
                        <button type="submit" class="btn btn-sm" style="background:#d97706;color:#fff;">Restore</button>
                    </form>
                    <form method="POST" style="display:inline;" onsubmit="return confirm('Delete snapshot <?php echo htmlspecialchars($bn); ?>?');">
                        <input type="hidden" name="action" value="delete_backup">
                        <input type="hidden" name="backup_name" value="<?php echo htmlspecialchars($bn); ?>">
                        <button type="submit" class="btn btn-sm" style="background:rgba(239,68,68,0.15);color:#f87171;">Delete</button>
                    </form>
                </div>
            </li>
            <?php endforeach; ?>
        </ul>
        <?php endif; ?>
    </div>
</div>

<div class="card" style="padding:1.25rem;margin-top:1.5rem;">
    <h3 style="margin-top:0;font-size:1.05rem;">Scheduled Automatic Server Assets Backup (Cronjob)</h3>
    <p style="font-size:0.85rem;color:var(--text-muted);margin:0 0 0.75rem;">Run automated server asset backups daily at 02:00 AM using Linux Crontab or Windows Task Scheduler:</p>
    <div style="display:grid;grid-template-columns:1fr 1fr;gap:1rem;font-size:0.82rem;">
        <div>
            <strong style="display:block;margin-bottom:0.3rem;">Linux / Docker Crontab</strong>
            <code style="display:block;background:#0d1117;padding:0.6rem;border-radius:6px;overflow-x:auto;">0 2 * * * php /var/www/html/cron_backup.php --force</code>
        </div>
        <div>
            <strong style="display:block;margin-bottom:0.3rem;">Windows Task Scheduler</strong>
            <code style="display:block;background:#0d1117;padding:0.6rem;border-radius:6px;overflow-x:auto;">D:\xampp\php\php.exe <?php echo htmlspecialchars((strtoupper(substr(PHP_OS, 0, 3)) === 'WIN' ? realpath(__DIR__ . '/cron_backup.php') : 'D:\xampp\htdocs\netscopepro\cron_backup.php')); ?> --force</code>
        </div>
    </div>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
