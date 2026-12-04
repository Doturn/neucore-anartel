(() => {
    const pluginId = new URLSearchParams(window.location.search).get('id');

    const state = {
        csrfToken: '',
        directors: [],
        mailingLists: [],
        baselines: [],
        settings: {},
        report: null,
        stats: null,
        skyhooks: [],
        history: [],
        filters: { total: true, anarchy: true, vulnerable: true, optimal: true },
        sort: { col: 'anarchy_default', dir: 'asc' },
    };

    const el = (id) => document.getElementById(id);

    function showAlert(msg, type = 'success') {
        const banner = el('alert-banner');
        banner.className = 'alert alert-' + type;
        el('alert-text').textContent = msg;
        banner.classList.remove('hidden');
    }

    function hideAlert() {
        el('alert-banner').classList.add('hidden');
    }

    function escapeHtml(value) {
        return String(value ?? '').replace(/[&<>"']/g, (ch) => ({
            '&': '&amp;',
            '<': '&lt;',
            '>': '&gt;',
            '"': '&quot;',
            "'": '&#039;',
        }[ch]));
    }

    async function apiGet(action, params = {}, withCsrf = false) {
        if (!pluginId) {
            throw new Error('Missing plugin id query parameter (?id=...)');
        }
        const url = new URL(`/plugin/${encodeURIComponent(pluginId)}/${action}`, window.location.origin);
        Object.entries(params).forEach(([k, v]) => {
            if (v !== undefined && v !== null && v !== '') {
                url.searchParams.set(k, String(v));
            }
        });
        const headers = {};
        if (withCsrf && state.csrfToken) {
            headers['X-AnarTEL-CSRF'] = state.csrfToken;
        }
        const resp = await fetch(url.toString(), { headers, credentials: 'same-origin' });
        const data = await resp.json().catch(() => ({}));
        if (!resp.ok || data.success === false) {
            throw new Error(data.error || `Request failed (HTTP ${resp.status})`);
        }
        return data;
    }

    function switchView(view) {
        const isMonitor = view === 'monitor';
        el('view-monitor').classList.toggle('hidden', !isMonitor);
        el('view-history').classList.toggle('hidden', isMonitor);
        el('tab-btn-monitor').classList.toggle('active', isMonitor);
        el('tab-btn-history').classList.toggle('active', !isMonitor);
    }

    function renderDirectors() {
        const selects = [el('auto_sender_id'), el('sender_id')];
        selects.forEach((select) => {
            select.innerHTML = '';
            if (state.directors.length === 0) {
                const opt = document.createElement('option');
                opt.value = '';
                opt.textContent = 'No Director tokens found — authorize via Neucore Home';
                select.appendChild(opt);
                return;
            }
            state.directors.forEach((d) => {
                const opt = document.createElement('option');
                opt.value = String(d.id);
                const status = d.valid ? 'Token OK' : 'Token Invalid';
                opt.textContent = `${d.name} (ID: ${d.id}) [${status}]`;
                select.appendChild(opt);
            });
        });

        const preferredId = state.settings.character_id || (state.directors[0]?.id ?? '');
        if (preferredId) {
            el('auto_sender_id').value = String(preferredId);
            el('sender_id').value = String(preferredId);
        }
    }

    function renderMailingListPills(containerId, targetInputId) {
        const container = el(containerId);
        container.innerHTML = '';
        if (!state.mailingLists || state.mailingLists.length === 0) {
            return;
        }
        const label = document.createElement('span');
        label.className = 'muted small';
        label.textContent = 'Subscribed Lists (click to add):';
        container.appendChild(label);

        state.mailingLists.forEach((ml) => {
            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'ml-pill';
            btn.textContent = `+ ${ml.name} (${ml.mailing_list_id})`;
            btn.addEventListener('click', () => {
                const target = el(targetInputId);
                const name = String(ml.name || '').trim();
                const current = target.value.trim();
                if (!name) return;
                target.value = current ? `${current}, ${name}` : name;
            });
            container.appendChild(btn);
        });
    }

    function renderBaselinesSummary() {
        const count = state.baselines.length;
        el('nav-baseline-count').textContent = String(count);
        const badge = el('baseline-badge');
        const card = el('baseline-summary-card');

        if (count > 0) {
            badge.className = 'badge badge-success';
            badge.textContent = `${count} Verified Temperate Planets (Type 11)`;
            card.className = 'card card-outline-success';
        } else {
            badge.className = 'badge badge-warning';
            badge.textContent = '0 Planets Cached';
            card.className = 'card card-outline-warning';
        }
    }

    function renderDiagnostics(diag) {
        const card = el('diagnostics-card');
        if (!diag || Object.keys(diag).length === 0) {
            card.classList.add('hidden');
            return;
        }
        card.classList.remove('hidden');

        el('diag-char').textContent = `${diag.character_name || '-'} (${diag.character_id || 0})`;
        el('diag-corp').textContent = diag.corporation_id ? `Corp #${diag.corporation_id}` : 'Unresolved';
        el('diag-scope').textContent = diag.has_skyhook_scope ? 'Active' : 'Missing';
        el('diag-total').textContent = `${diag.structures_count ?? 0} Found`;
        el('diag-polled').textContent = `${diag.skyhooks_successful ?? 0}/${diag.skyhooks_polled ?? 0} OK`;
        el('diag-anarchy').textContent = `${diag.anarchy_detected ?? 0} Siphoned`;

        const badge = el('diag-status-badge');
        if (diag.structures_status === 200) {
            badge.className = 'badge badge-success';
            badge.textContent = 'ESI Online (HTTP 200)';
        } else if (diag.structures_status) {
            badge.className = 'badge badge-danger';
            badge.textContent = `ESI HTTP ${diag.structures_status}`;
        } else {
            badge.className = 'badge badge-secondary';
            badge.textContent = 'Cached Telemetry';
        }

        const errBox = el('diag-errors');
        if (Array.isArray(diag.errors) && diag.errors.length > 0) {
            errBox.textContent = diag.errors.join(' | ');
            errBox.classList.remove('hidden');
        } else {
            errBox.classList.add('hidden');
        }
    }

    function renderSnapshot(report, stats, mailPreview) {
        state.report = report;
        state.stats = stats;
        state.skyhooks = report?.skyhooks || [];

        if (!report) {
            el('snapshot-section').classList.add('hidden');
            el('empty-state').classList.remove('hidden');
            return;
        }

        el('empty-state').classList.add('hidden');
        el('snapshot-section').classList.remove('hidden');

        el('snapshot-id-label').textContent = `#${report.id}`;
        el('snapshot-type-label').textContent = report.report_type;
        el('snapshot-time-label').textContent = report.created_at;
        el('snapshot-sender-label').textContent = report.sender_character_name || 'Director';

        const mailBadge = el('snapshot-mail-status');
        mailBadge.textContent = report.mail_status || 'NOT_DISPATCHED';
        mailBadge.className = report.mail_dispatched ? 'badge badge-success' : 'badge badge-secondary';

        el('stat-total').textContent = String(stats.total ?? 0);
        el('stat-anarchy').textContent = String(stats.anarchy ?? 0);
        el('stat-vulnerable').textContent = String(stats.vulnerable ?? 0);
        el('stat-optimal').textContent = String(stats.optimal ?? 0);

        el('pill-anarchy').textContent = (stats.anarchy ?? 0) > 0 ? 'ALERT DETECTED' : 'CLEAN';
        el('pill-vulnerable').textContent = `${stats.vulnerable ?? 0} DETECTED`;

        if (!el('recipient_inputs').value.trim() && state.settings.recipients) {
            el('recipient_inputs').value = state.settings.recipients;
        }

        renderDiagnostics(report.diagnostics || {});
        updateTableAndPreview(mailPreview);
    }

    function getFilteredSortedSkyhooks() {
        const query = (el('skyhook-search').value || '').toLowerCase().trim();
        const f = state.filters;

        let rows = state.skyhooks.filter((sh) => {
            const isAnarchy = Boolean(sh.is_anarchy);
            const isVuln = Boolean(sh.is_vulnerable);
            const isOpt = !isAnarchy && !isVuln;

            let matchFilter = f.total || (f.anarchy && isAnarchy) || (f.vulnerable && isVuln) || (f.optimal && isOpt);
            if (!matchFilter) return false;

            if (query) {
                const haystack = `${sh.solar_system} ${sh.name} ${sh.state} ${sh.harvest} ${sh.theft}`.toLowerCase();
                if (!haystack.includes(query)) return false;
            }
            return true;
        });

        if (state.sort.col && state.sort.col !== 'anarchy_default') {
            const col = state.sort.col;
            const mult = state.sort.dir === 'asc' ? 1 : -1;
            rows = [...rows].sort((a, b) => {
                const va = a[col];
                const vb = b[col];
                if (typeof va === 'number' && typeof vb === 'number') {
                    return (va - vb) * mult;
                }
                return String(va ?? '').localeCompare(String(vb ?? '')) * mult;
            });
        }

        return rows;
    }

    function updateTableAndPreview(serverMailPreview = null) {
        ['total', 'anarchy', 'vulnerable', 'optimal'].forEach((k) => {
            const card = el('card-' + k);
            card.classList.toggle('active-card', state.filters[k]);
            card.classList.toggle('inactive-card', !state.filters[k]);
        });

        const rows = getFilteredSortedSkyhooks();
        const tbody = el('skyhooks-tbody');
        tbody.innerHTML = '';

        rows.forEach((sh, idx) => {
            const tr = document.createElement('tr');
            const secBadge = sh.security <= 0 ? 'badge-danger' : 'badge-warning';
            let stateBadge = '<span class="badge badge-success">ONLINE</span>';
            if (sh.is_anarchy) stateBadge = '<span class="badge badge-danger">ANARCHY / DEFICIT</span>';
            else if (sh.is_vulnerable) stateBadge = '<span class="badge badge-warning">VULNERABLE</span>';

            const wfClass = sh.is_anarchy ? 'text-danger' : 'text-success';
            const diagBadge = sh.is_anarchy
                ? `<span class="badge badge-danger">${escapeHtml(sh.theft)}</span>`
                : `<span class="badge badge-success">Optimal</span>`;

            const dotlanUrl = `https://evemaps.dotlan.net/system/${encodeURIComponent(sh.solar_system || '')}`;

            tr.innerHTML = `
                <td>${idx + 1}</td>
                <td><span class="badge ${secBadge}">${Number(sh.security || 0).toFixed(1)}</span></td>
                <td><strong>${escapeHtml(sh.solar_system)}</strong></td>
                <td>${escapeHtml(sh.name)}</td>
                <td>${stateBadge}</td>
                <td class="${wfClass}"><strong>${escapeHtml(sh.harvest)}</strong></td>
                <td>${diagBadge}</td>
                <td><a href="${dotlanUrl}" target="_blank" rel="noopener noreferrer" class="btn btn-outline-info btn-sm">Dotlan</a></td>
            `;
            tbody.appendChild(tr);
        });

        if (rows.length === 0) {
            const tr = document.createElement('tr');
            tr.innerHTML = '<td colspan="8" class="text-center muted">No Temperate skyhooks match the current filters.</td>';
            tbody.appendChild(tr);
        }

        el('table-count-badge').textContent = `${rows.length} of ${state.skyhooks.length} Showing`;
        const anarchyOnly = el('check_anarchy_only').checked;
        const mailCount = anarchyOnly
            ? state.skyhooks.filter((s) => s.is_anarchy).length
            : state.skyhooks.filter((s) => s.is_anarchy || s.is_vulnerable).length;

        el('dispatch-count').textContent = String(mailCount);
        el('preview-count-badge').textContent = `${mailCount} Flagged Skyhooks`;

        if (serverMailPreview && anarchyOnly) {
            el('eve-mail-preview-box').innerHTML = serverMailPreview;
        } else {
            renderClientMailPreview(anarchyOnly);
        }
    }

    function renderClientMailPreview(anarchyOnly) {
        const box = el('eve-mail-preview-box');
        const stats = state.stats || { total: 0, anarchy: 0, vulnerable: 0 };
        const sender = escapeHtml(state.report?.sender_character_name || 'Director');
        const flagged = state.skyhooks.filter((s) => (anarchyOnly ? s.is_anarchy : (s.is_anarchy || s.is_vulnerable)));

        let html = '<b>[AnarTEL Early Warning] Temperate Skyhook Anarchy &amp; Workforce Alert</b><br>';
        html += `<b>Timestamp:</b> ${escapeHtml(state.report?.created_at || '')} EVE<br>`;
        html += `<b>Monitor Scan Initiated By:</b> ${sender}<br>`;
        html += `<b>Temperate Skyhook Census:</b> Total: ${stats.total} | <b>Anarchy: ${stats.anarchy}</b> | <b>Vulnerable: ${stats.vulnerable}</b><br>`;
        html += '------------------------------------------------------------<br><br>';

        if (flagged.length === 0) {
            html += '<b>[OK] ALL TEMPERATE SKYHOOKS OPTIMAL</b><br>';
            html += 'No active Mercenary Den workforce deficits or anarchy detected.';
        } else {
            html += '<b>[!] ALERT: Temperate Skyhooks require attention:</b><br><br>';
            flagged.forEach((sh) => {
                const tag = sh.is_anarchy ? '[ANARCHY]' : '[VULNERABLE]';
                html += `<b>${tag} ${escapeHtml(sh.solar_system)}</b> &mdash; ${escapeHtml(sh.name)}<br>`;
                html += `&nbsp;&bull; <b>Output:</b> ${escapeHtml(sh.harvest)}<br>`;
                if (sh.theft && sh.theft !== 'Optimal') {
                    html += `&nbsp;&bull; <b>Diagnosis:</b> <i>${escapeHtml(sh.theft)}</i><br>`;
                }
                html += '<br>';
            });
        }
        box.innerHTML = html;
    }

    function renderHistory() {
        const tbody = el('history-tbody');
        tbody.innerHTML = '';

        if (!state.history || state.history.length === 0) {
            tbody.innerHTML = '<tr><td colspan="10" class="text-center muted">No scans recorded yet.</td></tr>';
            return;
        }

        state.history.forEach((row) => {
            const tr = document.createElement('tr');
            const mailBadge = row.mail_dispatched ? 'badge-success' : 'badge-secondary';
            const anarchyBadge = row.anarchy_count > 0 ? 'badge-danger' : 'badge-success';

            tr.innerHTML = `
                <td>#${row.id}</td>
                <td>${escapeHtml(row.created_at)}</td>
                <td><span class="badge badge-info">${escapeHtml(row.report_type)}</span></td>
                <td>${escapeHtml(row.triggered_by_name || '-')}</td>
                <td>${escapeHtml(row.sender_character_name || '-')}</td>
                <td>${row.total_skyhooks}</td>
                <td><span class="badge ${anarchyBadge}">${row.anarchy_count}</span></td>
                <td>${row.vulnerable_count}</td>
                <td><span class="badge ${mailBadge}">${escapeHtml(row.mail_status)}</span></td>
                <td></td>
            `;

            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'btn btn-outline-info btn-sm';
            btn.textContent = 'View Snapshot';
            btn.addEventListener('click', async () => {
                try {
                    const data = await apiGet('report', { report_id: row.id });
                    renderSnapshot(data.report, data.stats, data.mailPreview);
                    switchView('monitor');
                } catch (err) {
                    showAlert(err.message, 'danger');
                }
            });
            tr.lastElementChild.appendChild(btn);
            tbody.appendChild(tr);
        });
    }

    function renderBaselinesModalTable() {
        const tbody = el('baselines-tbody');
        tbody.innerHTML = '';
        if (state.baselines.length === 0) {
            tbody.innerHTML = '<tr><td colspan="6" class="text-center muted">No baselines cached yet. Run a live ESI scan or import SeAT JSON above.</td></tr>';
            return;
        }

        state.baselines.forEach((b) => {
            const tr = document.createElement('tr');
            tr.innerHTML = `
                <td><strong>${escapeHtml(b.solar_system)}</strong></td>
                <td>${escapeHtml(b.name)}</td>
                <td>${b.planet_id}</td>
                <td>${b.last_actual_workforce ?? '-'}</td>
                <td></td>
                <td></td>
            `;

            const input = document.createElement('input');
            input.type = 'number';
            input.min = '1';
            input.className = 'form-control form-control-sm baseline-input';
            input.value = String(b.expected_workforce);

            const saveBtn = document.createElement('button');
            saveBtn.type = 'button';
            saveBtn.className = 'btn btn-success btn-sm';
            saveBtn.textContent = 'Save';
            saveBtn.addEventListener('click', async () => {
                saveBtn.disabled = true;
                try {
                    const data = await apiGet('update-baseline', {
                        planet_id: b.planet_id,
                        expected_workforce: input.value,
                    }, true);
                    state.baselines = data.baselines || [];
                    renderBaselinesSummary();
                    showAlert(`Updated ${b.planet_name || b.name} baseline to ${input.value} workforce.`, 'success');
                } catch (err) {
                    showAlert(err.message, 'danger');
                } finally {
                    saveBtn.disabled = false;
                }
            });

            tr.children[4].appendChild(input);
            tr.children[5].appendChild(saveBtn);
            tbody.appendChild(tr);
        });
    }

    function encodeUtf8Base64(str) {
        const bytes = new TextEncoder().encode(str);
        let bin = '';
        bytes.forEach((b) => { bin += String.fromCharCode(b); });
        return btoa(bin);
    }

    async function loadInitialState() {
        try {
            const data = await apiGet('state');
            state.csrfToken = data.csrfToken || '';
            state.directors = data.directors || [];
            state.mailingLists = data.mailingLists || [];
            state.baselines = data.baselines || [];
            state.settings = data.settings || {};
            state.history = data.history || [];

            el('user-pill').textContent = `${data.user?.mainName || 'User'}`;
            el('eve-login-badge').textContent = `EVE Login: ${data.eveLoginName || 'anartel.director'}`;
            el('eve-login-hint').textContent = data.eveLoginName || 'anartel.director';
            el('cron-badge').textContent = `Scheduled: 02:00, 10:00, 18:00 EVE (${state.settings.cron || '0 2,10,18 * * *'})`;

            el('auto_recipients').value = state.settings.recipients || '';
            el('auto_mail_enabled').checked = Boolean(state.settings.auto_mail_enabled);
            el('mail_anarchy_only').checked = Boolean(state.settings.mail_anarchy_only);

            renderDirectors();
            renderMailingListPills('auto-ml-pills', 'auto_recipients');
            renderMailingListPills('dispatch-ml-pills', 'recipient_inputs');
            renderBaselinesSummary();
            renderHistory();

            el('view-monitor').classList.remove('hidden');
            renderSnapshot(data.latestReport, data.latestStats, data.mailPreview);
        } catch (err) {
            el('user-pill').textContent = 'Unauthorized';
            el('unauthorized-msg').textContent = err.message;
            el('unauthorized-panel').classList.remove('hidden');
        }
    }

    function bindEvents() {
        el('btn-close-alert').addEventListener('click', hideAlert);
        el('tab-btn-monitor').addEventListener('click', () => switchView('monitor'));
        el('tab-btn-history').addEventListener('click', () => switchView('history'));

        const openBaselines = () => {
            renderBaselinesModalTable();
            el('baselines-modal').classList.remove('hidden');
        };
        el('btn-open-baselines').addEventListener('click', openBaselines);
        el('btn-manage-baselines').addEventListener('click', openBaselines);
        el('btn-close-baselines').addEventListener('click', () => el('baselines-modal').classList.add('hidden'));

        el('baseline-file-input').addEventListener('change', (evt) => {
            const file = evt.target.files?.[0];
            if (!file) return;
            const reader = new FileReader();
            reader.onload = () => {
                el('baseline-json-input').value = String(reader.result || '');
            };
            reader.readAsText(file);
        });

        el('btn-import-baselines').addEventListener('click', async () => {
            const raw = el('baseline-json-input').value.trim();
            if (!raw) {
                showAlert('Paste or upload a JSON array of baselines first.', 'danger');
                return;
            }
            let parsed;
            try {
                parsed = JSON.parse(raw);
                if (!Array.isArray(parsed)) throw new Error('JSON must be an array of baseline objects.');
            } catch (err) {
                showAlert('Invalid JSON: ' + err.message, 'danger');
                return;
            }

            const btn = el('btn-import-baselines');
            btn.disabled = true;
            try {
                // Chunk in batches of 10 so GET URL length never exceeds web server limits
                let totalImported = 0;
                for (let i = 0; i < parsed.length; i += 10) {
                    const chunk = parsed.slice(i, i + 10).map((r) => ({
                        corporation_id: r.corporation_id ?? null,
                        planet_id: r.planet_id,
                        skyhook_id: r.real_structure_id ?? r.skyhook_id ?? null,
                        solar_system: r.solar_system ?? 'Unknown',
                        solar_system_id: r.solar_system_id ?? null,
                        planet_name: r.planet_name ?? r.name ?? '',
                        planet_roman: r.planet_roman ?? '',
                        name: r.name ?? '',
                        expected_workforce: r.expected_workforce,
                        security: r.security ?? 0,
                    }));
                    const res = await apiGet('import-baselines', { b64: encodeUtf8Base64(JSON.stringify(chunk)) }, true);
                    totalImported += Number(res.imported || 0);
                    state.baselines = res.baselines || state.baselines;
                }
                renderBaselinesSummary();
                renderBaselinesModalTable();
                showAlert(`Imported/updated ${totalImported} Temperate planet baselines.`, 'success');
            } catch (err) {
                showAlert(err.message, 'danger');
            } finally {
                btn.disabled = false;
            }
        });

        el('automation-form').addEventListener('submit', async (evt) => {
            evt.preventDefault();
            const btn = el('btn-save-settings');
            btn.disabled = true;
            try {
                const data = await apiGet('save-settings', {
                    scan_character_id: el('auto_sender_id').value,
                    scan_recipients: el('auto_recipients').value,
                    auto_mail_enabled: el('auto_mail_enabled').checked ? '1' : '0',
                    mail_anarchy_only: el('mail_anarchy_only').checked ? '1' : '0',
                }, true);
                state.settings = data.settings;
                showAlert('Automation settings saved.', 'success');
            } catch (err) {
                showAlert(err.message, 'danger');
            } finally {
                btn.disabled = false;
            }
        });

        el('sender_id').addEventListener('change', async () => {
            const charId = el('sender_id').value;
            if (!charId) return;
            try {
                const data = await apiGet('state', { character_id: charId });
                state.mailingLists = data.mailingLists || [];
                renderMailingListPills('dispatch-ml-pills', 'recipient_inputs');
                renderMailingListPills('auto-ml-pills', 'auto_recipients');
            } catch (err) {
                showAlert(err.message, 'danger');
            }
        });

        el('scan-form').addEventListener('submit', async (evt) => {
            evt.preventDefault();
            const btn = el('btn-run-scan');
            btn.disabled = true;
            el('scan-spinner').classList.remove('hidden');
            el('scan-btn-label').textContent = 'Queueing scan...';
            try {
                const data = await apiGet('scan', {
                    sender_id: el('sender_id').value,
                    expected_workforce: el('expected_workforce').value,
                }, true);

                if (data.async) {
                    const initialStatus = data.status?.status;
                    el('scan-btn-label').textContent = initialStatus === 'running'
                        ? 'Scanning Skyhooks...'
                        : 'Scan queued (waiting for worker)...';

                    let finishedStatus = null;
                    for (let attempt = 0; attempt < 120; attempt++) {
                        await new Promise((r) => setTimeout(r, 2000));
                        const st = await apiGet('scan-status', {}, true);
                        const job = st.status || {};
                        if (job.status === 'queued') {
                            el('scan-btn-label').textContent = 'Scan queued (waiting for worker)...';
                        } else if (job.status === 'running') {
                            el('scan-btn-label').textContent = 'Scanning Skyhooks...';
                        } else if (job.status === 'completed' || job.status === 'failed' || !job.running) {
                            finishedStatus = job;
                            break;
                        }
                    }
                    if (!finishedStatus) {
                        throw new Error('Scan timed out after 4 minutes. Ensure the process-queue cron worker is running.');
                    }
                    if (finishedStatus.status === 'failed' || finishedStatus.error) {
                        throw new Error(finishedStatus.error || 'Scan failed.');
                    }
                    const refreshed = await apiGet('state', { character_id: el('sender_id').value });
                    state.mailingLists = refreshed.mailingLists || state.mailingLists;
                    state.baselines = refreshed.baselines || state.baselines;
                    state.history = refreshed.history || state.history;
                    renderMailingListPills('dispatch-ml-pills', 'recipient_inputs');
                    renderBaselinesSummary();
                    renderHistory();
                    renderSnapshot(refreshed.latestReport, refreshed.latestStats, refreshed.mailPreview);
                    showAlert(
                        `Scan #${refreshed.latestReport?.id || ''} complete: ${refreshed.latestStats?.total || 0} Temperate skyhooks scanned (${refreshed.latestStats?.anarchy || 0} Anarchy).`,
                        'success',
                    );
                    return;
                }

                state.mailingLists = data.mailingLists || state.mailingLists;
                state.baselines = data.baselines || state.baselines;
                state.history = data.history || state.history;

                renderMailingListPills('dispatch-ml-pills', 'recipient_inputs');
                renderBaselinesSummary();
                renderHistory();
                renderSnapshot(data.report, data.stats, data.mailPreview);
                showAlert(`Scan #${data.report.id} complete: ${data.stats.total} Temperate skyhooks scanned (${data.stats.anarchy} Anarchy).`, 'success');
            } catch (err) {
                showAlert(err.message, 'danger');
            } finally {
                btn.disabled = false;
                el('scan-spinner').classList.add('hidden');
                el('scan-btn-label').textContent = 'Run ESI Temperate Scan';
            }
        });

        el('dispatch-form').addEventListener('submit', async (evt) => {
            evt.preventDefault();
            if (!state.report?.id) {
                showAlert('Run or select a scan snapshot first.', 'danger');
                return;
            }
            const btn = el('btn-dispatch');
            btn.disabled = true;
            try {
                const data = await apiGet('dispatch-mail', {
                    report_id: state.report.id,
                    sender_id: el('sender_id').value,
                    recipients: el('recipient_inputs').value,
                    anarchy_only: el('check_anarchy_only').checked ? '1' : '0',
                }, true);
                state.history = data.history || state.history;
                renderHistory();
                if (data.report) {
                    el('snapshot-mail-status').textContent = data.report.mail_status;
                    el('snapshot-mail-status').className = 'badge badge-success';
                }
                const unresolvedNote = data.unresolved?.length ? ` (Unresolved: ${data.unresolved.join(', ')})` : '';
                showAlert(`EVE Mail dispatched! Mail ID: ${data.mailId || 'sent'}${unresolvedNote}`, 'success');
            } catch (err) {
                showAlert(err.message, 'danger');
            } finally {
                btn.disabled = false;
            }
        });

        ['total', 'anarchy', 'vulnerable', 'optimal'].forEach((key) => {
            el('card-' + key).addEventListener('click', () => {
                if (key === 'total') {
                    const next = !state.filters.total;
                    state.filters = { total: next, anarchy: next, vulnerable: next, optimal: next };
                } else {
                    state.filters[key] = !state.filters[key];
                    state.filters.total = state.filters.anarchy && state.filters.vulnerable && state.filters.optimal;
                }
                updateTableAndPreview();
            });
        });

        el('preset-anarchy-only').addEventListener('click', () => {
            state.filters = { total: false, anarchy: true, vulnerable: false, optimal: false };
            updateTableAndPreview();
        });
        el('preset-vulnerable-only').addEventListener('click', () => {
            state.filters = { total: false, anarchy: false, vulnerable: true, optimal: false };
            updateTableAndPreview();
        });
        el('preset-all-alerts').addEventListener('click', () => {
            state.filters = { total: false, anarchy: true, vulnerable: true, optimal: false };
            updateTableAndPreview();
        });
        el('preset-select-all').addEventListener('click', () => {
            state.filters = { total: true, anarchy: true, vulnerable: true, optimal: true };
            updateTableAndPreview();
        });

        el('skyhook-search').addEventListener('input', () => updateTableAndPreview());
        el('btn-clear-search').addEventListener('click', () => {
            el('skyhook-search').value = '';
            updateTableAndPreview();
        });
        el('check_anarchy_only').addEventListener('change', () => updateTableAndPreview());

        document.querySelectorAll('#skyhooks-table th.sortable').forEach((th) => {
            th.addEventListener('click', () => {
                const col = th.getAttribute('data-col');
                if (!col || col === 'index') {
                    state.sort = { col: 'anarchy_default', dir: 'asc' };
                } else if (state.sort.col === col) {
                    state.sort.dir = state.sort.dir === 'asc' ? 'desc' : 'asc';
                } else {
                    state.sort = { col, dir: 'asc' };
                }
                updateTableAndPreview();
            });
        });
    }

    window.addEventListener('DOMContentLoaded', () => {
        bindEvents();
        loadInitialState();
    });
})();
