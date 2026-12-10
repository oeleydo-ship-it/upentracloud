# WordPress Security & Threat Detection: user's spec

Saved verbatim from the request (2026-12-10). The design and plan build on this file.

**Added rule:** show these features only on apps where WordPress or WooCommerce is installed. Every other app shows no Security tab at all.

=== USER'S SPEC (verbatim summary of every requirement; keep all of it) ===
Goal: Upentra Cloud deploys WordPress and should also give centralized WordPress security management: vulnerability detection, malware monitoring, plugin management and infrastructure protection. It must be built into the existing architecture, not as a separate app. Inspect the codebase first and reuse its models, deployment, Docker, UI components, authorization and jobs. Add no needless dependencies.

1. Add a Security tab to the app control panel, between Cron and Settings, for WordPress apps only. Follow the existing design system: blue accent, cards, status indicators, loading skeletons, empty states, confirmations, toasts, and dark mode if supported. Don't redesign the panel.

2. Overview:
- A score from 0 to 100 built from real checks: core version, vulnerable plugins and themes, SSL, file integrity, admin security, login protection, configuration, malware results, permissions.
- Ratings: 90–100 Excellent, 75–89 Good, 50–74 Needs Attention, 25–49 High Risk, 0–24 Critical.
- Show "Not Scanned" until checks have run. Never invent a score.
- Cards: Score, Active Threats, Vulnerabilities, Security Plugins Installed, Last Scan, Firewall Status, SSL Status, WP Update Status.
- A prominent "Run Security Scan" button.

3. Security plugin manager:
- Plugins: Wordfence, Solid Security, Sucuri Security, WP Activity Log, Limit Login Attempts Reloaded, Two-Factor.
- Each shows its icon, name, description, developer, installed and available versions, install and activation status, features, and Install / Activate / Deactivate / Update / Open Settings buttons.
- Install flow:
  1. Verify ownership and permissions.
  2. Check the container or app is running.
  3. Check WordPress is installed.
  4. Check whether the plugin is already installed.
  5. Check for conflicts.
  6. Install with WP-CLI, using predefined commands and validated slugs only. No arbitrary shell.
  7. Verify the install.
  8. Allow activation.
  9. Show the real status.
  10. Write an audit log entry.
- Never auto-activate overlapping firewall or login plugins, and warn about conflicts.

4. Vulnerability scanner, independent of plugins:
- Checks core, plugins, themes and versions against a maintained advisory database such as WPScan. Store its API credentials securely.
- Each result shows: title, component, installed version, affected range, severity, CVE, description, remediation, fixed version, detected time, references.
- Actions: view, update the component, ignore with a justification, mark resolved only after re-verifying, view the advisory.

5. Malware and file integrity:
- Scans core, wp-content, plugins, themes, uploads, PHP files and executables for core modifications, PHP in uploads, known signatures, web shells, obfuscation, unexpected executables and config changes.
- Separates confirmed malware from suspicious findings.
- Shows status, files scanned, threats, suspicious files, modified core files, duration and last scan.
- Remediation: inspect, view the path and details, quarantine, restore verified core files, re-scan.
- Destructive actions need explicit confirmation and a backup or rollback point first. Never auto-delete.

6. Hardening checks:
- Auth: admin accounts, 2FA, login limits, suspicious logins.
- Config: DISALLOW_FILE_EDIT, debug, auth salts, exposed config files, REST API, XML-RPC.
- Filesystem: permissions, wp-config permissions, writable directories, suspicious files.
- Database: privileges, connection settings, exposure.
- SSL: HTTPS, certificate validity and expiry, insecure HTTP.
- Each check shows status, risk, explanation, recommended action, and a Fix button where it is safe. Warn and confirm before any risky change.

7. Login threat detection:
- Covers failed logins, admin logins, repeated failures, unusual activity, admin creation and privilege changes.
- An activity feed shows type, time, IP, username, severity, source and app.
- Events come from an authorized integration or plugin. Never claim monitoring is on without a working event source.

8. Alerts:
- Use the existing Alerts system for critical vulnerabilities, malware, suspicious modifications, WP security updates, repeated failed logins, SSL expiry, failed scans and disabled protection.
- Severities: Critical, High, Medium, Low, Info.
- Channels: in-app, email, and webhook where they exist.
- Dedupe unresolved issues; allow acknowledge, mute and resolve.

9. Scheduled scans:
- Frequency: Manual, every 6 hours, daily or weekly.
- Lightweight vulnerability checks are separate from heavy malware scans.
- Use the existing queue, with progress, timeouts, retries, resource limits, cancellation and failure reporting, and minimal impact on the site.
- Keep scan history (type, start and finish, duration, status, findings, trigger) and let users inspect past scans.

10. Infrastructure:
- Trivy image and OS package scanning with severities.
- Runtime threat detection, shown as active only when it really is deployed.
- Never give WordPress containers the Docker socket and never run them privileged. Keep scanner permissions minimal, isolate tenants and apply resource limits.

11. Tab sub-navigation: Overview, Vulnerabilities, Malware Scanner, Security Plugins, Hardening, Activity & Alerts, Settings (schedules, notifications, integrations, retention).

12. Backend:
- Services for: plugin management, version detection, vulnerability intel, malware scan, file integrity, score, hardening, container scan, event collection, alerts, scheduling.
- Models and migrations for: scans, findings, vulnerabilities, events, alerts, settings, plugin installs, remediation history. Every record is scoped to tenant, project and app, with indexes and retention.
- Endpoints for: overview, start scan, progress, history, vulnerabilities, plugins, remediation, events and settings. All use the existing auth and policies, with tenant isolation.

13. Lifecycle:
- While deploying, show "Security monitoring will become available after WordPress deployment is completed." and disable actions.
- After deploying, verify the container or app is running, WordPress is installed, WP-CLI is available, the database is connected and the site is reachable before enabling.
- Redeploys keep the config and history and reconcile plugin status. Never assume plugins survived recreated storage.

14. Security requirements: tenant authorization, input validation, no command injection, restricted execution, no credentials in logs, encrypted integration credentials, audit of admin actions, rate limits on expensive operations, no concurrent conflicting scans, confirmation for destructive actions, recoverable remediation, graceful handling of unavailable scanners, never fabricated findings, no disruption to running sites.

15. Phases:
- Phase 1: tab, overview, version detection, plugin management, vulnerability scan, scan history, basic alerts.
- Phase 2: malware, file integrity, hardening, login monitoring, automated scans, recommendations.
- Phase 3: container scanning, runtime security, advanced detection, analytics, advanced remediation.

16. Tests cover: tenant isolation, plugin install, activate and deactivate, failed installs, conflicts, vulnerability matching, score calculation, scan jobs, scan failures, alerts, authorization, destructive confirmations and lifecycle transitions. Test against a disposable WordPress before enabling in production. Existing deploy, runtime, logging and app management must stay unaffected.

17. Expected outcome: a customer deploys WordPress, opens the app's Security tab, sees the status, runs scans, reviews threats, installs plugins, applies fixes, configures automated scans, gets notifications and reviews history over time.

Final instructions: real backend functionality, not mockups or fake data. Document the external integrations and configuration needed. Never claim an unsupported capability. Report completed functionality, outstanding integrations and test results.
=== END SPEC ===
