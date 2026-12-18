<?php
/**
 * NetScope Pro Version Information
 */

if (!defined('APP_VERSION')) define('APP_VERSION', '2.36.0');
if (!defined('APP_RELEASE_DATE')) define('APP_RELEASE_DATE', '2026-12-18');
if (!defined('GITHUB_REPO')) define('GITHUB_REPO', 'frambudi75/NetScopePro');
if (!defined('GITHUB_URL')) define('GITHUB_URL', 'https://github.com/' . GITHUB_REPO);

$versions = [
    ['ver' => '2.36.0', 'date' => '2026-12-18', 'changes' => [
        'Optional Netwatch Bandwidth Monitoring (SNMP IF-MIB & MikroTik Simple Queue): Opt-in per-target bandwidth polling in cron_netwatch.php with zero impact on standard ping targets or down hosts',
        'Bandwidth Discovery & History Modal: Added api/netwatch-bw-discover.php, api/netwatch-bw-history.php, live throughput badges, 1h/6h/24h/48h/7d/30d + Month/Year charts, Total Volume (GB/TB) & CSV export, plus 30-day raw history cleanup & permanent daily rollups'
    ]],
    ['ver' => '2.35.1', 'date' => '2026-12-18', 'changes' => [
        'Monthly & Yearly Netwatch Latency & Availability Reporting: Added netwatch_daily_stats permanent daily rollup table with automatic backfill from netwatch_history',
        'Netwatch KPI Cards, Month/Year Pickers & CSV Export: Upgraded Netwatch latency modal with 48h/7d/30d ranges, Month & Year selectors, Availability %, Avg/Peak Latency, Down Checks, and 1-click CSV export'
    ]],
    ['ver' => '2.35.0', 'date' => '2026-12-18', 'changes' => [
        'Monthly & Yearly Port Traffic History & Reporting: Added switch_port_daily_stats permanent daily rollup table with automatic backfill from existing history so multi-year monthly/yearly reports load instantaneously without DB bloat',
        '7d / 30d, Month & Year Selectors + CSV Export: Added 7d, 30d, Month picker, Year selector, Total Transfer Volume (GB/TB) KPI card, and 1-click CSV report export to Port Traffic Bandwidth in switch-details.php'
    ]],
    ['ver' => '2.34.2', 'date' => '2026-12-10', 'changes' => [
        'Live Streaming Sync All Switches: Replaced output buffering in cron_switch_poll.php with real-time ob_implicit_flush streaming and X-Accel-Buffering: no, eliminating 500/504 timeouts when polling many switches from the web UI',
        'Zero Ghost MACs in Connected Hosts: Added automatic stale-MAC pruning in cron_switch_poll.php (5-minute grace window after successful FDB poll) so disconnected or moved devices no longer accumulate across months',
        'High-Speed Faceplate Inspector Pagination: Added 100-row chunked rendering with Show 100 more button and instant in-memory JS filtering in switch-details.php to prevent UI freezes on busy uplink ports',
        'Inspector Array Normalization & Sticky Header Fix: Normalized devices arrays with array_values(), cleared container before each port switch, and made sticky table headers opaque (#0d1117)'
    ]],
    ['ver' => '2.34.1', 'date' => '2026-12-09', 'changes' => [
        'Multi-Device Scalability & Parallel Netwatch Pings: Upgraded cron_netwatch.php with concurrent proc_open() ping batching (25 hosts/batch), cutting 50-host checks down to ~2s and preventing timeout stalls at 100+ devices',
        'Transactional Switch Polling & Topology Memory Optimization: Wrapped per-switch DB writes in cron_switch_poll.php inside transactions (356 ports/sec in 50-switch load test) and scoped topology.php ip_addresses queries to linked devices only',
        'PHP 8.5 Compatibility & Cron Hygiene: Replaced deprecated curl_close() calls with unset($ch) across 6 endpoints, fixed relative scanner_worker.php path and daily cleanup interval guard in cron_scanner.php, and added DB_PORT env support',
        'Automated Unit & Load Simulation Test Suites: Added tests/unit_tests.php (31 checks) and tests/load_simulation_test.php (50-switch, 2,000-IPAM host, concurrent ping, and 20-request HTTP burst tests)'
    ]],
    ['ver' => '2.34.0', 'date' => '2026-11-30', 'changes' => [
        'End Device Support in Topology Link Manager & Network Map: Connect Server Assets, Netwatch Hosts, IPAM Devices, or Custom End Devices (Server, Access Point, CCTV/NVR, Router/Firewall, Printer, Workstation) directly to any Switch or Subnet with optional port/interface labels and live status tracking',
        'End Devices Layer Toggle & Inspector Card: Added 1-click End Devices visibility toggle in Network Map toolbar, port labels on topology links, and detailed End Device inspector drawer'
    ]],
    ['ver' => '2.33.10', 'date' => '2026-11-30', 'changes' => [
        'Fixed SQLSTATE[22003] 167 Out of Range on switch_port_vlans.id: Upgraded high-frequency polling tables to BIGINT UNSIGNED AUTO_INCREMENT, reset exhausted AUTO_INCREMENT sequence, and deduplicated per-port VLAN inserts to stop InnoDB auto-increment burn',
        'LibreNMS-Style Interactive Network Topology Map: Replaced static Mermaid flowchart with Vis.js Network interactive canvas featuring drag-and-drop physics, persistent node coordinate saving, layout switcher (Force-Directed / Top-Down / Left-Right), VLAN/Subnet layer filter, search focus, and slide-in live telemetry inspector',
        'Managed Switch Online/Offline Status Tracking: Added status, fail_count, and last_down columns to switches with 2-cycle failure confirmation before marking DOWN',
        'Switch Down & Recovery Notifications: Integrated automated alerts across Telegram, Discord, Slack, and Email when a managed switch goes offline or recovers (with downtime duration)',
        'Accurate Visual Indicators Across UI: Added ONLINE / TIMEOUT (1/2) / OFFLINE badges and offline card styling on Managed Switches, live SSE status detection in Switch Details, red DOWN nodes on Topology Map, and accurate online counts on Dashboard',
        'Anti-Deadlock Background Poller & Zero-Zombie MariaDB Guard: Isolated Netwatch/Switch monitoring loop (60s) from heavy Subnet Scanner loop (300s) with graceful SIGTERM timeouts in entrypoint.sh, explicit SNMP walk timeouts, SSE DB connection release, and MariaDB SESSION wait_timeout=120'
    ]],
    ['ver' => '2.33.8', 'date' => '2026-11-27', 'changes' => [
        'Telegram Test Uses Live Form Values: The Test button now sends with the Bot Token and Chat ID currently typed in the form, no longer requiring Save first',
        'Telegram Real Error Reporting: Failed tests now show the actual reason from Telegram or the network (Unauthorized, chat not found, connection error) instead of a generic message',
        'Telegram Input Sanitizing: Bot Token and Chat ID are trimmed to prevent failures from copy-paste whitespace'
    ]],
    ['ver' => '2.33.7', 'date' => '2026-10-22', 'changes' => [
        'PHP 8.5 Container Stack & Modernization: Upgraded Docker environment to php:8.5-apache with OPcache and JIT support, enabled full extensions (pdo_mysql, mysqli, snmp, redis, gettext, mod_rewrite)',
        'Container Auto-Boot & Data Protection: Configured restart: unless-stopped across containers for auto-recovery after host reboot, backed by persistent db_data volume with non-destructive schema guards',
        'Instant Menu Navigation & Schema Version Caching: Eliminated 3-5s page load lag by caching auto-migrations with db_schema_version guard and reusing singleton PDO connections across requests (9ms - 190ms response times)',
        'Topology Manager PHP 8.1 - 8.5 Resilience: Fixed htmlspecialchars null deprecation on deleted/missing subnets, safely handled orphaned topology links, and auto-cleaned detached infrastructure records',
        'Deprecation Notice Hygiene: Excluded E_DEPRECATED from default error reporting so modern PHP runtimes never inject warning text into rendered table components'
    ]],
    ['ver' => '2.33.6', 'date' => '2026-10-18', 'changes' => [
        'MikroTik SFP Faceplate Inspector Accuracy: Separated copper and SFP deduplication scopes, preventing SFP ports from being dropped by idle copper port number collisions',
        'Physical SFP Port Filter Resilience: Prevented physical optical interfaces from being discarded when SNMP reports ifType as other (1) or unmapped IDs',
        'All-SFP & Hybrid Chassis Optimization: Added smart labeling (S1..SN when coexisting with copper, 1..N for all-SFP) and removed stray dividers on all-SFP switches',
        'Interface Poller Discovery Upgrade: Added native support for IANA ifTypes 62 (fastEther), 69 (fastEtherFX), and 117 (gigabitEthernet) for accurate total and active interface counts'
    ]],
    ['ver' => '2.33.5', 'date' => '2026-10-09', 'changes' => [
        'Discord Webhook Bug Reporting: Integrated automated issue reporting directly to Discord via webhook with AES-256-CBC encrypted webhook endpoint',
        'Screenshot & Email Attachment Support: Added reporter email and optional screenshot upload with automatic embed into rich Discord cards and local database records'
    ]],
    ['ver' => '2.33.4', 'date' => '2026-10-09', 'changes' => [
        'Asset Resolution & Base URI Resilience: Added dynamic APP_BASE_PATH detection and base href tag to header.php and login.php, guaranteeing CSS, Lucide icons, and Chart.js load cleanly regardless of trailing slashes (/tools/), reverse proxies, or subpaths',
        'Trailing Slash Rewrite Normalization: Reordered .htaccess and .htaccess.docker rules so non-directory URLs with trailing slashes (/tools/) 301 redirect to canonical extensionless paths (/tools) instead of loading relative asset 404s'
    ]],
    ['ver' => '2.33.3', 'date' => '2026-10-09', 'changes' => [
        'Alcatel Native Access VLAN Resolution: Parses vpaType (cfgDefault = 1) from ALCATEL-IND1-VLAN-MGR-MIB to extract each port\'s exact configured access VLAN ID, eliminating hardcoded fallback to VLAN 1',
        'alaVlanPortDefaultVlan Polling: Integrated Alcatel enterprise default VLAN tables to accurately populate PVIDs across all ports without active traffic',
        'Database & UI Zero-Slop Alignment: Removed arbitrary fallback to VLAN 1 across table and inspector, ensuring strictly authentic VLAN IDs reported by hardware are displayed'
    ]],
    ['ver' => '2.33.2', 'date' => '2026-10-09', 'changes' => [
        'VLAN ID Restoration & PVID Alignment: Fixed Alcatel Source Learning tuple inversion where chassis ifIndexes (1001-1052) were mistakenly swapped with low VLAN IDs (1-64), restoring native Untagged VLAN IDs across all interfaces',
        'Duplicate Port Consolidation: Automatically merges fallback unmapped records (Port 22) into canonical hardware interfaces (1/1/22), preserving all learned downstream MACs with zero duplicate faceplate buttons',
        'Physical Chassis 52-Port Cap: Strictly excludes virtual LinkAgg/LAG trunk ports (54, 56, 59, 61, 62) and non-chassis interfaces from the front-panel visualizer',
        'Optical Bay SFP Routing: Correctly isolates uplink ports 49-52 into dedicated right-side SFP+ bays, splitting copper RJ45 cleanly into 1..24 (top) and 25..48 (bottom)'
    ]],
    ['ver' => '2.33.1', 'date' => '2026-10-09', 'changes' => [
        'Collapsible Desktop Mini-Sidebar / Icon-Rail mode (68px) with persistent localStorage state & +192px workspace expansion',
        'Direct inline SVG collapse/expand icons guaranteeing zero-lag rendering without external font/icon delay',
        'Physical Front-Panel Chassis Port Filter: Strictly displays genuine hardware RJ45/SFP interfaces on the faceplate, excluding internal SVIs, loopbacks, and VLAN routing indices (> 64)',
        'Alcatel-Lucent OmniSwitch FDB Resolution Fix: Properly distinguishes VLAN IDs from physical interface indices, eliminating synthetic Port 900+ entries',
        'Cache-busting stylesheet release ensuring immediate browser hydration across all clients'
    ]],
    ['ver' => '2.33.0', 'date' => '2026-10-08', 'changes' => [
        'Interactive Switch Physical Faceplate Visualizer in switch-details.php (Dual-row RJ45 matrix & dedicated SFP optical bays with status LEDs)',
        'Click-to-Inspect Architecture: Active Port Inspector Card showing speed, duplex, PVID untagged, tagged VLAN chips, and connected hosts',
        'Hardware Temperature Polling Engine across Cisco, Alcatel, MikroTik, Huawei, Juniper, HP/Aruba, Extreme, Dell, and Fortinet',
        'Dynamic Temperature Gauge widget with real-time SSE stream telemetry in api/switch-health-stream.php',
        'Clean numbered port faceplate labels & Apache DirectorySlash fix in .htaccess'
    ]],
    ['ver' => '2.32.6', 'date' => '2026-10-08', 'changes' => [
        'Evidence Reasoning & Transparency Matrix in loop-detective.php (Correlated Evidence Checklist & Anti-Noise Disqualification Panel)',
        'L2 Multi-Evidence Correlation Engine (FDB Candidate-Only architecture: FDB table alone never triggers LOOP_DETECTED)',
        'Three Orthogonal States Framework: Detection (NORMAL/SUSPECTED/CONFIRMED), Protection (NONE/STP_BLOCKING), Impact (NORMAL/MITIGATED/ACTIVE)',
        'Automated 11-Scenario Synthetic Regression Test Suite (tests/test_loop_scenarios.php guarantees zero false alarms across all edge cases)',
        'Evidence Scoring & Telemetry Correlation (Evaluates port role, MAC bouncing density, STP states, TCN delta, and exclusion tracking)',
        'Background Switch Poller Integration with Persistence Verification across consecutive polling cycles'
    ]],
    ['ver' => '2.32.1', 'date' => '2026-10-08', 'changes' => [
        'Alcatel OmniSwitch 802.1Q Tagged VLAN Discovery (vpaTable .1.3.6.1.4.1.6486.800/801.1.2.1.3 and vlanDescription support)',
        'Direct Trunk/Tagged Interface Auto-Registration into switch_port_vlans across static configuration and dynamic traffic',
        'Compact Tagged VLAN Chips & Interactive Popover for Trunk Interfaces (+N more modal table with ID & names)',
        'Downstream Devices Drawer VLAN Column with Real-time Search Filter (IP, MAC, Vendor, VLAN)',
        'Smart Alcatel Port vs VLAN Disambiguation (Resolves inverted slMacAddressTable tuples & false Port 100 entries)',
        'Physical Port Normalization for Alcatel OmniSwitch (Maps 1..64 to 1/X and purges stale unmapped ports)',
        'Comprehensive Dummy Sequential MAC Purge & Filter (00:00:00:% eliminated across DB, Cron, and UI)',
        'False-Positive Loop Detection Fix & Flap Threshold Enforcement (Requires >= 3-5 concurrent flapping MACs & cleans stale loop flags)'
    ]],
    ['ver' => '2.32.0', 'date' => '2026-10-07', 'changes' => [
        'L2 Loop Detective & Downstream Root-Cause Investigator (Visual forensic trace: Core ➔ Switch ➔ Access Link ➔ Culprit Device)',
        'Live Telemetry Radar & Calibrated Risk Meter (Accurate 80% high-risk CAM thrashing detection & port pair tracking)',
        'Enterprise Hardware & OUI Detection (Cisco Meraki, Alcatel-Lucent, HPE Aruba, Ruijie, Grandstream, Yealink)',
        'Switch Interface Inventory & Expandable Multi-Host Drawer (Accordions for trunk links & inline SFP optical telemetry)',
        'Alcatel OmniSwitch Enterprise MIB Support (Native slMacAddressTable parsing & auto-purge of legacy fake MACs)',
        'Multi-Device Responsive Design (Optimized mobile tree view, table-responsive horizontal swiping & adaptive drawer)',
        'Apache Routing & Trailing-Slash Sanitizer (.htaccess rewrite guard preventing 403/500 collision on routes)',
        'Enterprise Discord Rich Embeds & Webhook Sentinels (Dynamic color cards, 2-column inline fields, live timestamps & test buttons)'
    ]],
    ['ver' => '2.31.3', 'date' => '2026-10-04', 'changes' => [
        'SSH Channel 1 Collision Fix (Eliminated "Please close the channel (1)" runtime exception)',
        'Target Server SSH Session Leak Prevention (Explicit $ssh->disconnect() prevents OpenSSH MaxStartups exhaustion)',
        'Client-side Polling Mutex Guard (isFetchingMetrics prevents concurrent request pileup)',
        'Resilient Telemetry Poller (Transient error tolerance keeping live charts stable during momentary spikes)'
    ]],
    ['ver' => '2.31.2', 'date' => '2026-10-04', 'changes' => [
        'Server Assets Metrics Modal Fix (Eliminated SyntaxError JSON parse crash & stuck spinner)',
        'Docker Pre-Built Vendor Package Restoration in entrypoint.sh (Guarantees phpseclib3 on volume mounts)',
        'Resilient API Error Handling (Throwable catch blocks & graceful phpseclib availability checks)',
        'Directory Path Hardening (__DIR__ resolution across all server-assets API endpoints)'
    ]],
    ['ver' => '2.31.1', 'date' => '2026-10-04', 'changes' => [
        'Zero-Touch Database Auto-Healing (Automatic schema restoration on empty or partial databases)',
        'Fresh Docker Boot Self-Recovery (Resolved MariaDB seed crash due to column mismatch on switches table)',
        'Proactive Schema Synchronization on Login Load (Guarantees users table & admin account before authentication)',
        'Resilient Multi-Query Fallback Migrations in includes/db.php & includes/db_upgrade.php'
    ]],
    ['ver' => '2.31.0', 'date' => '2026-10-02', 'changes' => ['IP Conflict & Flap Center (Dedicated NOC investigation module with dual-host forensic comparison)', '1-Click Conflict Mitigation (Resolve, Accept New Host, Ignore/Suppress, Live Prober)', 'Automated Conflict & MAC Flapping Event Logger (Scanner worker & API integration)', 'L2 Switching Loop Prober Accuracy Fix (ifOperStatus correlation eliminating false alarms on inactive ports)', 'Friendly Switch Port Labeling in Live STP Diagnostics (e.g. ether3-to-Sw)', 'Dynamic Conflict Counter Badge in Navigation Sidebar']],
    ['ver' => '2.30.0', 'date' => '2026-10-02', 'changes' => ['IP Intelligence Dossier (360-degree single-pane L2/L3 hardware and security view)', 'Executive NOC Dashboard Redesign (4-pillar metric bar, balanced telemetry grids, enhanced quick actions)', 'Universal Search integration for IP Addresses (Instant dossier trigger)', '1-Click Conflict Resolution with real-time audit logging', 'SNMP Poller Anti-Freeze & PHP Session Lock Release (session_write_close & 1s fast reachability probe)', 'MikroTik & Multi-Brand Inactive Port STP Filter (Eliminating false-positive loop alarms on unplugged ports)', 'Clean URL Routing Fix in .htaccess (Subfolder and root domain compatibility)']],
    ['ver' => '2.29.2', 'date' => '2026-10-01', 'changes' => ['Subnet Usage Bar Synchronization (Accurate active/reserved/dhcp calculation across all views)', 'Subnet CIDR Bitwise Masking Fix in cidr_to_range()', 'Auto-heal & purge orphaned/ghost IP records across subnets', 'Added switch_port_vlans & missing columns to auto-migrations']],
    ['ver' => '2.29.1', 'date' => '2026-10-01', 'changes' => ['Server Assets Decryption Fix (Multi-key fallback preventing raw ciphertext leaks)', 'Universal Live Server Metrics (Reliable Linux /proc metrics & MikroTik RouterOS support)', 'Accurate Error Reporting in Metrics Modal (No more false 0% metrics on unsupported targets)', 'Aligned Server Asset Card Checkbox inside header boundary']],
    ['ver' => '2.29.0', 'date' => '2026-09-30', 'changes' => ['IP Conflict Multi-Probe Engine (3-cycle sequential ARP & MAC stability check)', 'Loop & STP Diagnostic Prober Enhancement (TCN operational analysis & CAM table thrashing detection)', 'Multi-Layer Evidence Checklist Summary across all diagnostic tools', 'Diagnostic Confidence Scoring (Confidence Grade & Risk Percentage)', 'Realistic Non-Absolute Verdicts with Diagnostic Scope Boundaries']],
    ['ver' => '2.28.1', 'date' => '2026-09-26', 'changes' => ['L2 Loop Detection & MAC Flapping Accuracy Enhancement (Pair-Specific Thrashing Analysis)', 'State-Transition Alerting (Only alerts on new events, suppressed duplicate spamming)', 'Automatic Recovery Notification (RESOLVED: L2 Switching Loop Cleared)', 'Configurable MAC Flap Sensitivity Threshold in Settings', 'Fixed cross-switch STP blocked port leakage bug']],
    ['ver' => '2.28.0', 'date' => '2026-09-11', 'changes' => ['Enterprise Multi-Event Telegram Alert Engine (L2 Loop, Netwatch, Conflict, SFP DDM)', 'Switch Port Live Bandwidth & Throughput Graph (SNMP 64-bit In/Out Mbps)', 'Event-Specific Alert Toggles in System Settings (Loop, SFP, Conflict, Netwatch)', 'Interactive Port Traffic Section with Live KPI Cards (Current, Peak, Average)', 'Intelligent Alert Throttling & Anti-Spam Protection Engine']],
    ['ver' => '2.27.0', 'date' => '2026-09-11', 'changes' => ['L2 Switching Loop Detection Engine (STP Blocking & MAC Thrashing)', 'L2 Loop & Topology Stability Diagnostic Prober in Network Tools', 'Spanning Tree Protocol (STP / RSTP) State Discovery & Port Badges', 'Dashboard NOC Alert Banner for Active Loops and Blocked Ports', 'Dynamic Switch Port STP Status Mapping & Hardware Sidebar Integration']],
    ['ver' => '2.26.0', 'date' => '2026-09-11', 'changes' => ['IP Conflict Detection Engine with MAC Flapping Protection', 'Conflict Diagnostic Prober Tool (TTL variance & ARP integrity)', 'Dashboard NOC Alert Banner & Subnet Conflict Filter', 'Login Brute-Force Rate Limiting & Windows Background Runner', 'Database Performance Index (idx_conflict) & Idempotent Migrations', 'PHP Function Redeclaration Guards & Autoloading Stabilization']],
    ['ver' => '2.25.2', 'date' => '2026-07-20', 'changes' => ['Nmap OS Fingerprinting integrated into scanner worker (Legacy & Masscan modes)', 'MAC address enrichment for Masscan discovery path', 'Offline IP auto-cleanup reduced to 1 hour (was 24 hours)']],
    ['ver' => '2.25.1', 'date' => '2026-07-20', 'changes' => ['UI Menu Categorization & Account Labeling', 'Added Netwatch down indicator badge in sidebar', 'Smooth CSS hover transitions for sidebar navigation', 'Fixed .htaccess generic path rewrite for subfolder installations', 'Replaced missing Lucide GitHub brand icon with inline SVG']],
    ['ver' => '2.25.0', 'date' => '2026-06-24', 'changes' => ['SFP/DOM Transceiver Monitoring (MikroTik, Juniper, Generic)', 'RouterOS v7 Full SNMP Compatibility', 'Professional NOC Console Login Redesign', 'Mobile-First Responsive Grid System', 'Unified Color Palette (Legacy Indigo/Blue Cleanup)', '.htaccess RewriteBase Fix for Clean URLs', 'Ponytail Lazy Senior Dev Rules Integration']],
    ['ver' => '2.24.1', 'date' => '2026-05-22', 'changes' => ['Security hardening for all cron scripts (cron_netwatch, cron_switch_poll, cron_scanner)', 'Clean CLI log mode for switch poller by suppressing HTML wrapper', 'CLI context auth bypass with IS_CRON constant', 'SQL binding interval compatibility fixes', 'Fixed premature scanner exit preventing auto-cleanup execution', 'Improved git ignore rules for debug and check files']],
    ['ver' => '2.24.0', 'date' => '2026-05-10', 'changes' => ['Database Maintenance & Auto-Cleanup System', 'Configurable Data Retention Policy (per-table)', 'Database Health Dashboard (row count, disk usage, table stats)', 'One-click Manual Cleanup with AJAX feedback', 'Auto OPTIMIZE TABLE & AUTO_INCREMENT reset', 'Performance Indexes (audit_logs, switch_port_history)', 'Integrated daily auto-cleanup in cron scanner']],
    ['ver' => '2.23.0', 'date' => '2026-05-09', 'changes' => ['Major Rebrand to NetScope Pro', 'Cisco SNMP Engine Stability Fix', 'Ghost IP Prevention (Strict ARP/MAC)', 'Nmap Enterprise OS Fingerprinting', 'Non-blocking SSE Health Stream', 'Robust API Output Buffering']],
    ['ver' => '2.22.1', 'date' => '2026-05-02', 'changes' => ['Aggressive Autocomplete Prevention (Read-only trick)', 'Styled Terminal-UI for Switch Poller', 'Auto-Redirect after Polling Completion', 'On-Demand OS Detection in Manual Scans']],
    ['ver' => '2.22.0', 'date' => '2026-05-02', 'changes' => ['Styled Terminal-UI for Switch Poller', 'Auto-Redirect after Polling Completion', 'On-Demand OS Detection in Manual Scans', 'Privacy Hardening (Global Autocomplete: OFF)', 'Robust Multi-table ARP Discovery Fallback']],
    ['ver' => '2.21.0', 'date' => '2026-05-02', 'changes' => ['SNMP Multi-vendor Engine (30+ Vendors supported)', 'Dedicated pfSense/OPNsense/net-snmp Monitoring', 'Subnet Scan Optimization (ARP Pre-seeding)', 'Real-time Scan Progress & Elapsed Time tracking']],
    ['ver' => '2.20.0', 'date' => '2026-04-28', 'changes' => ['SNMP Switch Monitoring (VLAN names, Speed, Status)', 'Auto-Generated Topology Map Hierarchy', 'Switch Hardware Capacity Dashboard', 'Uplink/Trunk Detection Logic', 'Multi-vendor SNMP Fallback (Cisco/Alcatel/Huawei)']],
    ['ver' => '2.19.0', 'date' => '2026-04-19', 'changes' => ['Netwatch Latency History & Graphing', 'Discord & Slack Webhook Integration', 'Custom Notification Templates', 'Maintenance Mode (Snooze Alert)', 'Scanner Health Status Indicator']],
    ['ver' => '2.18.1', 'date' => '2026-04-19', 'changes' => ['Downtime Duration calculation in alerts', 'Improved Windows Ping robustness', 'Timezone synchronization logic', 'Telegram HTML Mode upgrade', 'Fixed Netwatch Form Resubmission']],
    ['ver' => '2.18.0', 'date' => '2026-04-16', 'changes' => ['Active Netwatch Monitoring Module', 'Dashboard Status Overview Widget', 'Real-time AJAX Scanner Trigger', 'Header UX/UI consistency cleanup']],
    ['ver' => '2.17.0', 'date' => '2026-04-12', 'changes' => ['Premium Visualization (Gradients & Gridless)', 'Professional Network Reports Module', 'Interactive Progress Tracking']],
    ['ver' => '2.16.0', 'date' => '2026-04-12', 'changes' => ['Global Responsive Refactor (Mobile-First)', 'Standardized CSS utility classes', 'Topology Map Responsive Fix']],
    ['ver' => '2.15.1', 'date' => '2026-04-09', 'changes' => ['Internal Bug Reporting System', 'Automated Activation Telemetry', 'Fixed .htaccess API routing']],
];
