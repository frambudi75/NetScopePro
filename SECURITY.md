# Security Policy

## Supported Versions

Security updates and patches are actively provided for the latest release branch of **NetScope Pro Community Edition**.

| Version | Supported |
| :--- | :--- |
| `2.36.x` (latest `main`) | :white_check_mark: Yes |
| `< 2.36.0` | :x: No (Please upgrade) |

---

## Reporting a Vulnerability

If you discover a security vulnerability in **NetScope Pro**, please **do not** disclose it publicly via GitHub Issues or Pull Requests.

Instead, please report it privately using one of the following channels:

1. **GitHub Security Advisories:** Use the **Report a vulnerability** button in the **Security** tab of this repository.
2. **Email:** Send details directly to **frambudihabib@gmail.com** with the subject `[NetScopePro Security] <brief description>`.

### Please Include
- A clear description of the vulnerability and its potential impact.
- Step-by-step instructions or a proof-of-concept to reproduce the issue.
- Affected file(s), endpoint(s), or configuration details (Docker / XAMPP / PHP version).

### Response Timeline
- **Acknowledgment:** Within 48 hours of receiving your report.
- **Triage & Assessment:** Within 5 business days.
- **Fix & Disclosure:** A patch will be prepared and released on `main`, with credit given to the reporter if desired.

---

## Deployment Security Recommendations

- **Change Default Credentials:** Immediately update the default `admin` password after initial login.
- **Restrict Network Exposure:** Do not expose MariaDB (`3309`), Redis (`6379`), or SNMP ports directly to the public internet; place the web console behind HTTPS/VPN or a reverse proxy.
- **Keep Runtime Patched:** Periodically rebuild Docker containers (`docker compose build --pull --no-cache && docker compose up -d`) to receive upstream PHP and OS security patches.
- **Protect Configuration & Backups:** Never commit `.env` or `backups/*.json` snapshots to version control.
