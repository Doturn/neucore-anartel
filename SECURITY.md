# Security & Privacy Architecture (`neucore-anartel`)

This document summarizes the threat model, data handling, and security controls of `neucore-anartel` for alliance IT review.

---

## 1. Personal Information (PII) & Data Minimization

`neucore-anartel` stores **no personal identifiable information (PII)**:
- **Not collected or stored:** email addresses, IP addresses, HTTP user agents, Discord/Mumble IDs, real names, character locations, wallet/contract/asset data, or personal EVE Mail inbox contents.
- **Stored in SQLite (`anartel.sqlite`):**
  - Public EVE universe planet/system metadata (`planet_id`, `type_id`, `solar_system`, `security`).
  - Corporation skyhook structure IDs and workforce baselines (`expected_workforce`, `last_actual_workforce`).
  - Operational audit logs (`triggered_by_player_id` [Neucore numeric ID], `triggered_by_name` [EVE main character name], `sender_character_id/name`, configured alert recipient strings, and scan statistics).

---

## 2. OAuth Token & Privilege Isolation

- **No token access in plugin code:** AnarTEL never reads, decrypts, or caches CCP OAuth refresh tokens or access tokens. All authenticated requests pass through Neucore's `Neucore\Plugin\Core\EsiClientInterface::request()`, which handles token storage, refresh, and Memcached rate/error-limit enforcement inside Neucore core.
- **Dedicated login profile (`anartel.director`):**
  - Only tokens authorized explicitly under the `anartel.director` EVE Login can be selected for scans or mail dispatch (`$allowedDirectors` is verified server-side on `scan`, `dispatch-mail`, and `save-settings`).
  - Operators cannot coerce the plugin into using another member's default or personal ESI tokens.
- **Minimal ESI scopes:**
  - `esi-structures.read_corporation.v1`: Lists corporation skyhooks and polls per-skyhook `effective_workforce` / vulnerability state.
  - `esi-mail.send_mail.v1`: Dispatches early-warning EVE Mails to configured pilots or mailing lists.
  - `esi-mail.read_mail.v1`: Used **only** for `GET /latest/characters/{character_id}/mail/lists/` to list subscribed mailing list IDs/names. Personal mail bodies and headers (`/mail/` or `/mail/{mail_id}/`) are **never** queried.
- **Operational recommendation:** Authorize a dedicated holding-corporation Director character whose mailing list subscriptions contain only alliance/intel lists intended to be visible to `AnarchyMods` operators.

---

## 3. Access Control & Authorization

- **Group-based gating:** In Neucore **Administration → Plugins**, access is restricted via **Required Groups** (e.g., `AnarchyMods`). Neucore's `PluginController` enforces group membership (including Neucore's *Groups Deactivation* rules) before invoking `Plugin::request()`.
- **Fail-closed default:** If an administrator activates the plugin without selecting any Required Groups, `Plugin::isAuthorized()` restricts access exclusively to Neucore admin roles (`plugin-admin`, `user-admin`, `settings`) rather than opening the tool to regular users.
- **Operator trust boundary:** Any member of the assigned Required Group can run scans, dispatch EVE Mail via the Director token, edit planet baselines, and update automation recipients/settings. Assign only trusted alliance operators to the Required Group.

---

## 4. Web & Application Security Controls

- **CSRF Protection:** Because Neucore routes `GET /plugin/{id}/{name}` with read-only PHP sessions, every state-changing endpoint (`scan`, `scan-status`, `save-settings`, `dispatch-mail`, `update-baseline`, `import-baselines`) validates a per-user daily HMAC-SHA256 token (`X-AnarTEL-CSRF`) generated from an installation-unique 256-bit random secret stored in SQLite, layered on top of Neucore's `SameSite=Strict` session cookie.
- **SQL Injection Prevention:** All SQLite queries use PDO prepared statements with bound parameters (`PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION`).
- **XSS & Content-Security-Policy (CSP) Compliance:**
  - Server-generated EVE Mail previews escape dynamic fields with `htmlspecialchars()`.
  - Frontend DOM rendering escapes dynamic values via `escapeHtml()` / `textContent`.
  - Frontend uses zero inline `<script>`, zero inline `<style>`, zero `style=` attributes, and zero third-party CDNs, complying with Neucore's strict CSP (`script-src 'self'; style-src 'self'; frame-ancestors 'none'`).
- **Command Execution Safety:** Background scan spawning (`scan-once`) executes `/usr/local/bin/php /var/www/backend/bin/console` using strictly integer-cast arguments (`(int) $senderId`, `(int) $playerId`, `(int) $expectedOverride`) with no user-supplied strings interpolated into the shell command.
- **Core Isolation:** AnarTEL runs with its own SQLite file and makes zero direct queries or schema changes to Neucore's MariaDB database.

---

## 5. Operational Notes for Deployment

- Always run the cron job as `-u www-data` (`docker exec -u www-data ...`) so SQLite WAL/SHM files remain writable by Apache (`www-data`, UID 33).
- Review and rotate the `NEUCORE_EVE_SECRET_KEY` in Neucore's `.env` if credentials were ever handled during initial testing.
