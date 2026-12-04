# Neucore AnarTEL

**AnarTEL (Anarchy Telemetry & Sovereignty Early Warning Dispatcher)** is a General Plugin for [Neucore](https://github.com/tkhamez/neucore) built for EVE Online sovereignty-holding alliances.

It monitors **Temperate-planet Orbital Skyhooks** (`type_id = 11`) via CCP's Equinox ESI endpoints, detects **Mercenary Den siphoning / Anarchy workforce deficits** against locked per-planet maximum baselines, and dispatches **Anarchy-only EVE Mail alerts** to configured pilots or in-game mailing lists—both on demand from authorized operators and automatically via scheduled cron scans.

---

## How It Works (End-to-End Architecture)

1. **Delegated Director Authorization (via Neucore Core):**
   - An alliance administrator defines a dedicated Neucore EVE Login (default: `anartel.director`) with only three ESI scopes:
     - `esi-structures.read_corporation.v1`
     - `esi-mail.send_mail.v1`
     - `esi-mail.read_mail.v1` *(used solely to fetch the Director's subscribed mailing list IDs/names via `/mail/lists/`—personal inbox mail is never read)*
   - A holding-corporation Director authorizes this login once in Neucore.
   - **Token isolation:** OAuth refresh tokens and access tokens remain strictly inside Neucore's core database. Authorized squad members never receive or view raw OAuth tokens; they trigger scans and mail dispatches through Neucore's `EsiClientInterface` (`FactoryInterface::getEsiClient()`).

2. **Temperate Skyhook Discovery & Planet Filtering:**
   - The monitor queries `GET /corporations/{corporation_id}/structures/skyhooks` (`X-Compatibility-Date: 2026-11-19`) with full `X-Pages` and cursor pagination to obtain all corporation skyhooks and their `planet_id`.
   - For any `planet_id` not yet cached in `anartel_planet_cache`, the plugin concurrently fetches public metadata from:
     - `GET /latest/universe/planets/{planet_id}/`
     - `GET /latest/universe/systems/{system_id}/`
     *(Respects `X-ESI-Error-Limit-Remain` and HTTP `420` by halting remaining batches immediately if error budget drops below 20.)*
   - Only **Temperate planets (`type_id === 11`)** are retained (Barren, Oceanic, Gas, Storm, Lava, Ice, and Plasma planets are excluded). Planet metadata is cached permanently in the plugin database so subsequent scans do not repeat universe lookups.

3. **Live Workforce Polling & Baseline Comparison:**
   - Because CCP ESI's skyhook detail endpoint returns *current* `effective_workforce` rather than un-siphoned *maximum* workforce, AnarTEL maintains a persistent `expected_workforce` baseline per Temperate planet in `anartel_temperate_baselines`.
   - For each Temperate skyhook, the monitor polls:
     - `GET /corporations/{corporation_id}/structures/skyhooks/{skyhook_id}` (`X-Compatibility-Date: 2026-11-19`)
     - `GET /latest/skyhooks/raidable/` (best-effort public raidable cross-check)
   - If `effective_workforce < expected_workforce`, the skyhook is flagged as **`ANARCHY / DEFICIT`**, calculating the exact workforce loss and siphon percentage (`(expected - actual) / expected`).
   - Once a planet's `expected_workforce` is locked (either via live discovery, manual UI edit, or `import-baselines`), live scans **never overwrite `expected_workforce` downward**—only upward if a higher capacity is observed, or manually by an authorized operator.

4. **Persistent `php-enqueue` Worker & Job Serialization (`enqueue/dbal`):**
   - **On-Demand UI Scans (Zero Shell Spawning):** Clicking **Run ESI Temperate Scan** records a `queued` job in `anartel_scan_jobs`, publishes a JSON job onto the `anartel_scans` DBAL queue (`enqueue` table, auto-created on first use), and returns HTTP `200` (`async: true`) immediately. A persistent background worker (`bin/console plugin <id> worker`) receives and executes jobs while the UI polls `scan-status` every 2 seconds until completion—eliminating `exec()`, PHP web timeouts, and reverse-proxy / Cloudflare `HTTP 524` timeouts.
   - **Automated 3x Daily Cron Scans:** Running `bin/console plugin <id> scan` on a `0 2,10,18 * * *` (UTC/EVE Time) schedule enqueues a `scheduled` job onto `anartel_scans` (unless `--sync` is passed for synchronous debugging), so manual and scheduled scans are strictly serialized by the persistent worker and never collide:
     - If live ESI returned no skyhooks and fell back to cached baselines (`from_cache`), automated mail is **skipped** (`SKIPPED_STALE_CACHE`) to prevent false-alarm mail spam.
     - If `anarchy_count > 0` and automated mail is enabled, it formats an **Anarchy-only** EVE Mail (omitting healthy skyhooks) and dispatches it via `POST /latest/characters/{character_id}/mail/`.
     - If `anarchy_count === 0`, the scan records an `ESI_TEMPERATE_AUTO` audit snapshot and finishes silently.

5. **Recipient Resolution (Pilots & Mailing Lists):**
   - Operators or cron automation can target comma/newline-separated recipients:
     - **Subscribed Mailing Lists:** Matched by name against `GET /latest/characters/{character_id}/mail/lists/` or specified explicitly as `ml:<id>` / `list:<id>`.
     - **Individual Pilots:** Resolved via `POST /latest/universe/ids/`.

---

## Data Storage (Isolated MariaDB/MySQL or SQLite Database)

Per [Neucore Plugin Guidelines](https://github.com/tkhamez/neucore/blob/main/doc/Plugins.md), AnarTEL **never accesses or modifies Neucore's core database tables**. All plugin state lives in an isolated database via `PdoStorage`:

- **Production (Recommended): Dedicated MariaDB / MySQL Database** configured via `db_dsn` / `db_user` / `db_password` in Plugin **Configuration Data** (or environment variables `ANARTEL_DB_DSN`, `ANARTEL_DB_USER`, `ANARTEL_DB_PASSWORD`). Uses `InnoDB`, `utf8mb4`, and 64-bit `BIGINT` columns for EVE IDs.
- **Local Testing Fallback: SQLite** (`/var/www/anartel-data/anartel.sqlite` with WAL mode) automatically used whenever `db_dsn` is empty.

| Table | Purpose |
|---|---|
| `anartel_settings` | Automation settings (`scan_character_id`, `scan_recipients`, toggles) and local HMAC `csrf_secret`. |
| `anartel_scan_jobs` | Scan job status & audit history (`ui` / `cron`, `queued` / `running` / `completed` / `failed`, 10-min stale timeout). |
| `enqueue` | Auto-created `enqueue/dbal` message queue table storing the `anartel_scans` queue. |
| `anartel_planet_cache` | Permanent cache of public EVE planet/system metadata (`planet_id`, `type_id`, `is_temperate`, `solar_system`, `security`). |
| `anartel_temperate_baselines` | Locked per-planet `expected_workforce` maximums and latest live telemetry (`last_actual_workforce`, `is_anarchy`, `is_vulnerable`). |
| `anartel_reports` | Scan & mail dispatch audit log (`triggered_by_player_id`, `triggered_by_name`, `report_type`, `sender_character_id/name`, counts, `mail_status`). |
| `anartel_skyhooks` | Per-skyhook snapshot rows tied to each `anartel_reports.id`. |

---

## Security & Privacy Summary (For Alliance IT Review)

See [SECURITY.md](SECURITY.md) for the complete IT review checklist. Key properties:
- **Zero PII Stored:** Does not collect or store emails, IP addresses, Discord IDs, real names, wallet history, assets, or personal mail contents. Only EVE structure telemetry, character IDs/names, and operational audit logs are persisted.
- **Zero Token Exposure:** OAuth refresh/access tokens stay strictly inside Neucore core; the plugin cannot extract or export tokens.
- **Zero Shell Execution:** Uses no `exec()`, `shell_exec()`, `proc_open()`, or `set_time_limit()` in web handlers.
- **Strict Access Control:** Access is gated by Neucore **Required Groups** (enforced by Neucore's `PluginController` and `NavigationItem` before plugin code runs), with an additional admin-role fallback if `Required Groups` is left unconfigured.
- **Input & Web Hardening:** Parameterized PDO prepared statements throughout, output HTML-escaping on both server and client, `SameSite=Strict` session cookies + per-user HMAC CSRF tokens (`X-AnarTEL-CSRF`), and full compliance with Neucore's strict Content-Security-Policy (zero inline `<script>`/`<style>` or external CDNs).

---

## Installation (Neucore Docker)

1. **Clone the Plugin, Install Dependencies & Mount in Neucore Docker:**
   Clone the repository into your Neucore plugins directory (assuming `/opt/neucore`):
   ```bash
   git clone https://github.com/Doturn/neucore-anartel.git /opt/neucore/plugins/anartel
   ```
   Install `enqueue/dbal` and `doctrine/dbal` into the plugin directory:
   ```bash
   docker run --rm -v /opt/neucore/plugins/anartel:/app -w /app composer:2 install --no-dev --optimize-autoloader
   ```
   *(If upgrading an existing install: `git pull`, remove any old `composer.lock` if dependencies changed, and run `composer:2 update --no-dev --optimize-autoloader`.)*

   Mount the plugin (and optional SQLite fallback directory) inside `neucore_app` in your `/opt/neucore/compose.yaml`:
   ```yaml
   volumes:
     - ./logs:/var/www/backend/var/logs
     - ./plugins:/var/www/plugins
     - ./plugins/anartel/frontend:/var/www/web/plugin/anartel
     # Only needed if using SQLite fallback instead of MariaDB/MySQL:
     - ./anartel-data:/var/www/anartel-data
   ```
   *(If using SQLite fallback, ensure `./anartel-data` is owned by UID `33` `www-data`: `mkdir -p anartel-data && chown 33:33 anartel-data`.)*

2. **Database Configuration (MariaDB/MySQL Recommended):**
   Create a dedicated `anartel` database and user on your MariaDB server:
   ```sql
   CREATE DATABASE anartel CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
   CREATE USER 'anartel'@'%' IDENTIFIED BY 'STRONG_PASSWORD';
   GRANT ALL PRIVILEGES ON anartel.* TO 'anartel'@'%';
   FLUSH PRIVILEGES;
   ```
   Then set `db_dsn`, `db_user`, and `db_password` in **Administration → Plugins → AnarTEL → Configuration Data** (or via container env vars `ANARTEL_DB_DSN`, `ANARTEL_DB_USER`, `ANARTEL_DB_PASSWORD`). Leave `db_dsn` empty to fall back to SQLite.

3. **EVE Developer Portal & Neucore EVE Login:**
   - Ensure your Neucore EVE application on `developers.eveonline.com` includes:
     `esi-structures.read_corporation.v1`, `esi-mail.send_mail.v1`, `esi-mail.read_mail.v1`
   - In Neucore **Administration → EVE Logins**, create **`anartel.director`** with those three scopes (space-separated) and have your holding-corp Director authorize it via **Home → Add additional ESI tokens**.

4. **Access Group & Plugin Activation:**
   - Create a Neucore Group (e.g. `AnarchyMods`) and assign authorized operators.
   - In **Administration → Plugins**, create a plugin entry, select **`[general] AnarTEL (anartel)`**, check **Active**, add **`AnarchyMods`** to **Required Groups**, and save.
   - Note the Plugin ID from the URL (`#PluginAdmin/<ID>`).

5. **Persistent Background Worker (`worker`) + 3x Daily Scan Trigger (`scan`):**
   Run **1 worker replica** as `www-data` (`33:33`) via either a dedicated Docker Compose sidecar service (recommended) or host Supervisor:

   **Option A — Docker Compose Sidecar Service (`/opt/neucore/compose.yaml`, Recommended):**
   *(Match `neucore_db`, `neucore_memcached`, and `neucore_net` to your Compose service/network names.)*
   ```yaml
   services:
     anartel_worker:
       image: tkhamez/neucore:latest
       container_name: anartel_worker
       user: "33:33" # www-data
       restart: unless-stopped
       stop_signal: SIGTERM
       working_dir: /var/www/backend
       command: php /var/www/backend/bin/console plugin <PLUGIN_ID> worker
       depends_on:
         neucore_db:
           condition: service_healthy
         neucore_memcached:
           condition: service_started
       env_file: .env
       volumes:
         - ./logs:/var/www/backend/var/logs
         - ./plugins:/var/www/plugins
         - ./anartel-data:/var/www/anartel-data
       networks:
         - neucore_net
       logging:
         driver: json-file
         options:
           max-size: "10m"
           max-file: "3"
   ```
   Start the Compose stack (including the new worker):
   ```bash
   cd /opt/neucore
   docker compose up -d
   ```

   **Option B — Host Supervisor (`/etc/supervisor/conf.d/anartel-worker.conf`):**
   ```ini
   [program:anartel-worker]
   command=docker exec -u www-data neucore_app /var/www/backend/bin/console plugin <PLUGIN_ID> worker
   autostart=true
   autorestart=true
   stopwaitsecs=30
   stopsignal=TERM
   stderr_logfile=/var/log/anartel-worker.err.log
   stdout_logfile=/var/log/anartel-worker.out.log
   ```

   Add the **3x daily cron** as a lightweight enqueue trigger onto `anartel_scans` (remove any older `process-queue` cron entry if upgrading):
   ```cron
   # 3x daily automated Temperate Skyhook scan trigger (02:00, 10:00, 18:00 EVE)
   0 2,10,18 * * * /usr/bin/flock -n /tmp/anartel-scan.lock docker exec -u www-data neucore_app /var/www/backend/bin/console plugin <PLUGIN_ID> scan >/dev/null 2>&1
   ```

6. **Verify Installation:**
   ```bash
   docker compose -f /opt/neucore/compose.yaml ps
   docker compose -f /opt/neucore/compose.yaml logs --tail=20 anartel_worker
   ```
   Confirm `anartel_worker` is **Up** and logs `AnarTEL worker listening on queue "anartel_scans"...`, then open **AnarTEL** in Neucore and click **Run ESI Temperate Scan** to verify end-to-end execution.

---

## CLI Reference

```bash
# Run the persistent php-enqueue background worker (Ctrl+C / SIGTERM to stop cleanly)
docker exec -u www-data neucore_app /var/www/backend/bin/console plugin <PLUGIN_ID> worker

# Enqueue a scheduled scan + conditional Anarchy-only EVE Mail onto anartel_scans
docker exec -u www-data neucore_app /var/www/backend/bin/console plugin <PLUGIN_ID> scan

# Run a scheduled scan synchronously inline for debugging
docker exec -u www-data neucore_app /var/www/backend/bin/console plugin <PLUGIN_ID> scan --sync

# Bulk-import Temperate baselines from a JSON array
docker exec -u www-data neucore_app /var/www/backend/bin/console plugin <PLUGIN_ID> import-baselines /var/www/anartel-data/baselines.json
```

---

## Plugin Configuration (`Configuration Data`)

Editable in **Administration → Plugins → AnarTEL → Configuration Data** (falls back to `ANARTEL_DB_DSN`, `ANARTEL_DB_USER`, `ANARTEL_DB_PASSWORD`, `ANARTEL_DB_PATH` environment variables when left empty):

```yaml
# Replace neucore_db if your isolated anartel database runs on a separate host/container
db_dsn: "mysql:host=neucore_db;port=3306;dbname=anartel;charset=utf8mb4"
db_user: "anartel"
db_password: "STRONG_PASSWORD"
db_path: /var/www/anartel-data/anartel.sqlite
eve_login_name: anartel.director
compatibility_date: "2026-11-19"
default_recipients: ""
```
