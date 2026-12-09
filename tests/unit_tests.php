<?php
/**
 * NetScope Pro - Automated Unit & Integrity Test Suite
 *
 * Covers:
 * - PHP 8.5 deprecation & syntax hygiene
 * - Network/IPAM/MAC/OUI helper functions
 * - Database schema, BIGINT UNSIGNED safety & migration cache speed
 * - Settings helper round-trip & L2 Loop Detective regression suite
 *
 * Usage:
 *   php tests/unit_tests.php
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/network.php';
require_once __DIR__ . '/../includes/loop.helper.php';
require_once __DIR__ . '/../includes/loop.evidence.php';
require_once __DIR__ . '/../includes/conflict.helper.php';

class NetScopeUnitTestRunner {
    private int $passed = 0;
    private int $failed = 0;

    private function assertTrue(bool $cond, string $name, string $detail = ''): void {
        if ($cond) {
            $this->passed++;
            echo "  [PASS] {$name}" . ($detail ? " ({$detail})" : "") . "\n";
        } else {
            $this->failed++;
            echo "  [FAIL] {$name}" . ($detail ? " -> {$detail}" : "") . "\n";
        }
    }

    private function assertEquals($expected, $actual, string $name): void {
        $ok = ($expected === $actual);
        $detail = $ok ? '' : 'expected ' . var_export($expected, true) . ', got ' . var_export($actual, true);
        $this->assertTrue($ok, $name, $detail);
    }

    public function run(): int {
        echo "====================================================================\n";
        echo "  NetScope Pro - Automated Unit & Integrity Test Suite\n";
        echo "  PHP Runtime: " . PHP_VERSION . " | App Version: " . (defined('APP_VERSION') ? APP_VERSION : 'unknown') . "\n";
        echo "====================================================================\n\n";

        $this->testPhp85DeprecationHygiene();
        $this->testNetworkHelpers();
        $this->testDatabaseAndMigrationCache();
        $this->testSettingsHelper();
        $this->testLoopDetectiveSuite();
        $this->testIpConflictLifecycle();

        echo "\n--------------------------------------------------------------------\n";
        echo "Unit Test Summary: {$this->passed} Passed, {$this->failed} Failed (Total: " . ($this->passed + $this->failed) . ")\n";
        echo "--------------------------------------------------------------------\n";

        return $this->failed === 0 ? 0 : 1;
    }

    private function testPhp85DeprecationHygiene(): void {
        echo "[1/6] PHP 8.5 Deprecation & Code Hygiene\n";
        $root = realpath(__DIR__ . '/..');
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root));
        $deprecatedHits = [];
        $checkedFiles = 0;

        $patterns = [
            '/\bcurl_close\s*\(/i'       => 'curl_close() deprecated in PHP 8.5',
            '/\bimagedestroy\s*\(/i'     => 'imagedestroy() deprecated in PHP 8.5',
            '/\bxml_parser_free\s*\(/i'  => 'xml_parser_free() deprecated in PHP 8.5',
            '/\butf8_encode\s*\(/i'      => 'utf8_encode() deprecated in PHP 8.2+',
            '/\butf8_decode\s*\(/i'      => 'utf8_decode() deprecated in PHP 8.2+',
        ];

        foreach ($it as $file) {
            if (!$file->isFile() || strtolower($file->getExtension()) !== 'php') continue;
            $path = str_replace('\\', '/', $file->getPathname());
            if (strpos($path, '/vendor/') !== false || strpos($path, '/NetScopePro-main/') !== false) continue;
            if (in_array(basename($path), ['unit_tests.php', 'version.php'], true)) continue;

            $checkedFiles++;
            $content = file_get_contents($path);
            foreach ($patterns as $regex => $reason) {
                if (preg_match($regex, $content)) {
                    $deprecatedHits[] = basename($path) . ": {$reason}";
                }
            }
        }

        $this->assertTrue(empty($deprecatedHits), "Zero PHP 8.2-8.5 deprecated function calls across {$checkedFiles} files", implode('; ', $deprecatedHits));
        $this->assertTrue((error_reporting() & E_DEPRECATED) === 0, "E_DEPRECATED excluded from web error_reporting");
    }

    private function testNetworkHelpers(): void {
        echo "\n[2/6] Network, IPAM, MAC & Confidence Helpers\n";

        [$s24, $e24] = cidr_to_range('192.168.10.50/24');
        $this->assertEquals(ip2long('192.168.10.0'), $s24, 'cidr_to_range /24 network start');
        $this->assertEquals(ip2long('192.168.10.255'), $e24, 'cidr_to_range /24 broadcast end');

        [$s32, $e32] = cidr_to_range('10.0.0.5');
        $this->assertEquals(ip2long('10.0.0.5'), $s32, 'cidr_to_range single IP defaults to /32 start');
        $this->assertEquals(ip2long('10.0.0.5'), $e32, 'cidr_to_range single IP defaults to /32 end');

        $this->assertEquals([0, 0], cidr_to_range('invalid-ip/24'), 'cidr_to_range handles invalid IP safely');
        $this->assertEquals('172.16.0.0', normalize_subnet_address('172.16.0.45', 22), 'normalize_subnet_address /22');

        $this->assertEquals('10.20.30.40', normalize_ipv4('  10.20.30.40  '), 'normalize_ipv4 trims valid IP');
        $this->assertEquals(null, normalize_ipv4('999.1.1.1'), 'normalize_ipv4 rejects invalid IP');

        $this->assertEquals('AA:BB:CC:DD:EE:FF', normalize_mac('aa-bb-cc-dd-ee-ff'), 'normalize_mac hyphen format');
        $this->assertEquals('00:11:22:33:44:55', normalize_mac('0011.2233.4455'), 'normalize_mac Cisco dot format');
        $this->assertEquals(null, normalize_mac('invalid'), 'normalize_mac rejects invalid MAC');

        $this->assertEquals(false, is_usable_host_long($s24, $s24, $e24, 24), 'is_usable_host_long rejects /24 network address');
        $this->assertEquals(false, is_usable_host_long($e24, $s24, $e24, 24), 'is_usable_host_long rejects /24 broadcast address');
        $this->assertEquals(true, is_usable_host_long($s24 + 1, $s24, $e24, 24), 'is_usable_host_long allows .1 host');
        $this->assertEquals(true, is_usable_host_long($s32, $s32, $e32, 32), 'is_usable_host_long allows /32 host');

        $conf = calculate_discovery_confidence(['snmp' => true, 'arp' => true, 'ping' => true]);
        $this->assertEquals(85, $conf['score'], 'calculate_discovery_confidence sum');
        $this->assertEquals('snmp,arp,ping', $conf['sources'], 'calculate_discovery_confidence sources');

        $this->assertEquals('VMware', get_vendor_by_mac('00:50:56:11:22:33'), 'get_vendor_by_mac VMware OUI');
        $this->assertEquals('Cisco', get_vendor_by_mac('00:0C:41:AA:BB:CC'), 'get_vendor_by_mac Cisco OUI');

        $arp = parse_arp_table([
            '? (192.168.1.1) at aa:bb:cc:dd:ee:ff [ether] on eth0',
            '  192.168.1.50          00-15-5d-01-02-03     dynamic'
        ]);
        $this->assertEquals('AA:BB:CC:DD:EE:FF', $arp['192.168.1.1'] ?? null, 'parse_arp_table Linux format');
        $this->assertEquals('00:15:5D:01:02:03', $arp['192.168.1.50'] ?? null, 'parse_arp_table Windows format');
    }

    private function testDatabaseAndMigrationCache(): void {
        echo "\n[3/6] Database Connection, Schema & BIGINT UNSIGNED Safety\n";
        $db1 = get_db_connection();
        $db2 = get_db_connection();
        $this->assertTrue($db1 instanceof PDO, 'get_db_connection returns PDO');
        $this->assertTrue($db1 === $db2, 'get_db_connection returns singleton PDO instance');

        $t0 = microtime(true);
        run_auto_migrations($db1);
        $migMs = round((microtime(true) - $t0) * 1000, 2);
        $this->assertTrue($migMs < 50.0, "run_auto_migrations fast-path cached ({$migMs} ms)");

        $requiredTables = [
            'users', 'subnets', 'vlans', 'ip_addresses', 'switches',
            'switch_port_map', 'switch_port_history', 'switch_port_vlans',
            'switch_port_latest_counters', 'switch_health_history',
            'netwatch', 'netwatch_history', 'server_assets',
            'topology_links', 'audit_logs', 'settings', 'ip_conflict_events'
        ];
        $existing = $db1->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN);
        $missing = array_diff($requiredTables, $existing);
        $this->assertTrue(empty($missing), 'All core database tables exist', implode(', ', $missing));

        $bigintTables = [
            'switch_port_vlans', 'switch_port_map', 'switch_port_history',
            'switch_port_latest_counters', 'switch_health_history',
            'ip_addresses', 'settings', 'audit_logs'
        ];
        $nonBigint = [];
        foreach ($bigintTables as $tbl) {
            $col = $db1->query("SHOW COLUMNS FROM `{$tbl}` LIKE 'id'")->fetch(PDO::FETCH_ASSOC);
            if (!$col || stripos($col['Type'] ?? '', 'bigint') === false) {
                $nonBigint[] = "{$tbl} (" . ($col['Type'] ?? 'missing') . ")";
            }
        }
        $this->assertTrue(empty($nonBigint), 'High-frequency tables use BIGINT id (anti-22003 overflow)', implode(', ', $nonBigint));
    }

    private function testSettingsHelper(): void {
        echo "\n[4/6] Settings Helper Round-Trip\n";
        $key = '_unit_test_tmp_' . time();
        $okSet = Settings::set($key, 'ok_123');
        $val = Settings::get($key);
        $this->assertTrue($okSet, 'Settings::set succeeds');
        $this->assertEquals('ok_123', $val, 'Settings::get reads persisted value');

        $db = get_db_connection();
        $db->prepare("DELETE FROM settings WHERE `key` = ?")->execute([$key]);
    }

    private function testLoopDetectiveSuite(): void {
        echo "\n[5/6] L2 Loop Detective Regression Engine (11 Scenarios)\n";
        $out = [];
        $code = -1;
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/test_loop_scenarios.php') . ' 2>&1', $out, $code);
        $this->assertTrue($code === 0, 'All 11 L2 Loop Detective regression scenarios pass');
    }

    private function testIpConflictLifecycle(): void {
        echo "\n[6/6] IP Conflict Detection & Resolution Lifecycle\n";
        $db = get_db_connection();
        $testIp = '192.0.2.250';
        try {
            $db->prepare("DELETE FROM ip_conflict_events WHERE ip_addr = ?")->execute([$testIp]);

            ConflictHelper::logEvent($db, $testIp, '00:50:56:11:11:11', '00:0c:41:22:22:22', 'Unit test conflict', 'conflict');
            ConflictHelper::logEvent($db, $testIp, '00:50:56:11:11:11', '00:0c:41:22:22:22', 'Unit test conflict 2', 'conflict');

            $stmt = $db->prepare("SELECT * FROM ip_conflict_events WHERE ip_addr = ? ORDER BY id DESC LIMIT 1");
            $stmt->execute([$testIp]);
            $ev = $stmt->fetch(PDO::FETCH_ASSOC);

            $this->assertTrue(!empty($ev), 'ConflictHelper::logEvent creates active conflict event');
            $this->assertEquals(2, (int)($ev['flap_count'] ?? 0), 'ConflictHelper increments flap_count on repeated conflict');
            $this->assertEquals('VMware', $ev['vendor_a'] ?? null, 'ConflictHelper resolves vendor_a OUI');
            $this->assertEquals('Cisco', $ev['vendor_b'] ?? null, 'ConflictHelper resolves vendor_b OUI');
            $this->assertEquals('active', $ev['status'] ?? null, 'New conflict status is active');

            $resolved = ConflictHelper::resolveConflict($db, $testIp, 'unit_test');
            $this->assertTrue($resolved, 'ConflictHelper::resolveConflict succeeds');

            $stmt->execute([$testIp]);
            $evAfter = $stmt->fetch(PDO::FETCH_ASSOC);
            $this->assertEquals('resolved', $evAfter['status'] ?? null, 'Conflict status transitions to resolved');
        } finally {
            $db->prepare("DELETE FROM ip_conflict_events WHERE ip_addr = ?")->execute([$testIp]);
            $db->prepare("DELETE FROM audit_logs WHERE details LIKE ?")->execute(["%{$testIp}%"]);
        }
    }
}

$runner = new NetScopeUnitTestRunner();
exit($runner->run());
