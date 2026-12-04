# Security & Privacy Architecture (`neucore-anartel`)

This document summarizes the threat model, data handling, and security controls of `neucore-anartel` for alliance IT review.

---

## 1. Personal Information (PII) & Data Minimization

`neucore-anartel` stores **no personal identifiable information (PII)**:
- **Not collected or stored:** email addresses, IP addresses, HTTP user agents, Discord/Mumble IDs, real names, character locations, wallet/contract/asset data, or personal EVE Mail inbox contents.
- **Stored in the isolated plugin database (`anartel` MariaDB schema or SQLite fallback):**
  - Public EVE universe planet/system metadata (`planet_id`, `type_id`, `solar_system`, `security`).
  - Corporation skyhook structure IDs and workforce baselines (`expected_workforce`, `last_actual_workforce`).
  - Operational audit logs (`triggered_by_player_id` [Neucore numeric ID], `triggered_by_name` [EVE main character name], `sender_character_id/name`, configured alert recipient strings, and scan statistics).
  - Background scan queue & job records (`enqueue` queue table and `anartel_scan_jobs`).

---

## 2. OAuth Token & Privilege Isolation

- **No token access in plugin code:** AnarTEL never reads, decrypts, or caches CCP OAuth refresh tokens or access tokens. All authenticated requests pass through Neucore's `Neucore\Plugin\Core\EsiClientInterface::request()`, which handles token storage, refresh, and Memcached rate/error-limit enforcement inside Neucore core.
- **Dedicated login profile (`anartel.director`):**
  - Only tokens authorized explicitly under the `anartel.director` EVE Login can be selected for scans, mail dispatch, or automation settings (`$allowedDirectors` is verified server-side on `scan`, `worker`, `dispatch-mail`, and `save-settings`).
  - Operators cannot coerce the plugin into using another member's default or personal ESI tokens.
- **Minimal ESI scopes:**
  - `esi-structures.read_corporation.v1`: Lists corporation skyhooks (including paginated responses) and polls per-skyhook `effective_workforce` / vulnerability state.
  - `esi-mail.send_mail.v1`: Dispatches early-warning EVE Mails to configured pilots or mailing lists.
  - `esi-mail.read_mail.v1`: Used **only** for `GET /latest/characters/{character_id}/mail/lists/` to list subscribed mailing list IDs/names. Personal mail bodies and headers (`/mail/` or `/mail/{mail_id}/`) are **never** queried.
- **Operational recommendation:** Authorize a dedicated holding-corporation Director character whose mailing list subscriptions contain only alliance/intel lists intended to be visible to `AnarchyMods` operators.

---

## 3. Access Control & Authorization

- **Group-based gating:** In Neucore **Administration → Plugins**, access is restricted via **Required Groups** (e.g., `AnarchyMods`). Neucore's `PluginController` enforces group membership (including Neucore's *Groups Deactivation* rules) before invoking `Plugin::request()`.
- **Fail-closed default:** If an administrator activates the plugin without selecting any Required Groups, `Plugin::isAuthorized()` restricts access exclusively to Neucore admin roles (`plugin-admin`, `user-admin`, `settings`) rather than opening the tool to regular users.
- **Operator trust boundary:** Every user in the assigned Required Group can enqueue scans, dispatch EVE Mail via the Director token, edit planet baselines, and update automation recipients/settings. Assign only trusted alliance operators to the Required Group.

---

## 4. Web & Application Security Controls

- **Zero Shell Spawning / Zero `exec()`:** All `exec()`, `shell_exec()`, `proc_open()`, and `set_time_limit()` calls have been completely removed. On-demand UI scans and scheduled cron triggers enqueue jobs onto the `anartel_scans` queue (`enqueue/dbal`); the persistent CLI `worker` process executes all scans strictly serialized out-of-band with a 10-minute stale-job timeout.
- **Stale-Cache Mail Guard:** If live ESI returns no skyhooks and the monitor falls back to cached baselines (`from_cache = true`), scheduled cron scans suppress automated EVE Mails (`SKIPPED_STALE_CACHE`) to prevent false-positive mail storms during ESI outages.
- **ESI Error-Limit Hygiene:** Concurrent public universe cache lookups inspect `X-ESI-Error-Limit-Remain` and HTTP `420` responses on every batch, aborting immediately if remaining error budget drops below 20.
- **CSRF Protection:** Because Neucore routes `GET /plugin/{id}/{name}` with read-only PHP sessions, every state-changing endpoint (`scan`, `scan-status`, `save-settings`, `dispatch-mail`, `update-baseline`, `import-baselines`) validates a per-user daily HMAC-SHA256 token (`X-AnarTEL-CSRF`) generated from an installation-unique 256-bit random secret stored in the plugin database, layered on top of Neucore's `SameSite=Strict` session cookie.
- **SQL Injection Prevention:** All MariaDB/MySQL and SQLite queries use PDO prepared statements with bound parameters (`PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION`).
- **XSS & Content-Security-Policy (CSP) Compliance:**
  - Server-generated EVE Mail previews escape dynamic fields with `htmlspecialchars()` and enforce a 7,400-character body ceiling below CCP's 8,000-char limit.
  - Frontend DOM rendering escapes dynamic values via `escapeHtml()` / `textContent`.
  - Frontend uses zero inline `<script>`, zero inline `<style>`, zero `style=` attributes, and zero third-party CDNs, complying with Neucore's strict CSP (`script-src 'self'; style-src 'self'; frame-ancestors 'none'`).
- **Core Isolation:** AnarTEL runs with its own dedicated MariaDB database (or isolated SQLite file) and makes zero direct queries or schema changes to Neucore's MariaDB database.

---

## 5. Operational Notes for Deployment

- Keep `db_password` in `ANARTEL_DB_PASSWORD` (environment variable) or Plugin Configuration Data, and avoid committing secrets to git (`.env` and `*.sqlite*` are excluded in `.gitignore`).
- Always run the persistent `worker` process and `scan` cron trigger as `-u www-data` (`docker exec -u www-data ...`) so permissions remain consistent when using the SQLite fallback.
