# Contributing to NetScope Pro Community Edition

Thank you for your interest in contributing to **NetScope Pro**! Whether you are reporting a bug, improving documentation, or submitting a pull request, your help is appreciated.

## How Can I Contribute?

### Reporting Bugs
- Check existing Issues first to avoid duplicates.
- Include your deployment environment (Docker / XAMPP, PHP version, MariaDB/MySQL version), steps to reproduce, and any relevant logs (`docker logs netscope_app`).
- For **security vulnerabilities**, please follow [SECURITY.md](SECURITY.md) instead of opening a public issue.

### Suggesting Enhancements
- Open an issue describing the use case, expected behavior, and how it fits into NetScope Pro (IPAM, Netwatch, Switch SNMP Polling, L2 Loop Detective, or Topology).

### Pull Requests
1. Fork the repository and create a new branch from `main` (e.g. `fix/snmp-port-label` or `feat/new-vendor-oid`).
2. Keep changes focused and minimal; avoid unrelated formatting edits.
3. Follow the project's PHP 8.5 compatibility practices (avoid deprecated functions such as `curl_close()` or passing `null` to `htmlspecialchars()`).
4. Run the automated test suites before submitting:
   ```bash
   php tests/unit_tests.php
   php tests/test_loop_scenarios.php
   ```
5. Update `CHANGELOG.md` and `includes/version.php` only if requested, or describe your changes clearly in the PR description.

## Code of Conduct
This project adheres to the [Code of Conduct](CODE_OF_CONDUCT.md). By participating, you are expected to uphold this code.
