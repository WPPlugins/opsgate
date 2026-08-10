/**
 * OpsGate admin UI behaviour.
 *
 * Static application code for the OpsGate admin screens. This was previously
 * emitted through three wp_add_inline_script() calls (~118 KB) built with output
 * buffering. It contains no PHP interpolation and no request-specific data, so it
 * is static by definition and belongs in a registered, cacheable .js file per the
 * WordPress.org enqueue guidance.
 *
 * Loaded only on OpsGate admin screens (see OpsGate_Admin::enqueue_admin_styles).
 * Every block is DOM-guarded and no-ops when its markup is absent.
 *
 * Sections:
 *   1. Workspace runtime, navigation and initialisation.
 *   2. Alerts: notification-destination create-form family toggler.
 *   3. Settings: tab section reveal and settings-page interactions.
 */

/* --- 1. Workspace runtime, navigation and initialisation. --- */
    (function () {
        function opsgateBoot() {
        var useStableRuntime = !!window.OpsGateStableUI;
        function currentAdminTab() {
            try {
                var url = new URL(window.location.href);
                return url.searchParams.get('tab') || 'overview';
            } catch (error) {
                return 'overview';
            }
        }

        function currentStateKey() {
            return 'opsgate:ui-state:' + currentAdminTab() + ':' + window.location.pathname;
        }

        function saveUiState(extra) {
            try {
                var payload = {
                    scrollY: window.scrollY || window.pageYOffset || 0,
                    details: Array.prototype.slice.call(document.querySelectorAll('details[id]')).filter(function (node) {
                        return node.open;
                    }).map(function (node) {
                        return node.id;
                    }),
                    triageDetail: ''
                };

                var activeTriageDetail = document.querySelector('.opsgate-triage-inline-detail[open][data-opsgate-triage-detail-key]');
                if (activeTriageDetail) {
                    payload.triageDetail = activeTriageDetail.getAttribute('data-opsgate-triage-detail-key') || '';
                }

                if (extra && typeof extra === 'object') {
                    Object.keys(extra).forEach(function (key) {
                        payload[key] = extra[key];
                    });
                }

                window.sessionStorage.setItem(currentStateKey(), JSON.stringify(payload));
            } catch (error) {
                // Preserve graceful behavior if sessionStorage is unavailable.
            }
        }

        function restoreUiState() {
            try {
                var raw = window.sessionStorage.getItem(currentStateKey());
                if (!raw) {
                    return;
                }
                var payload = JSON.parse(raw);
                if (!payload || typeof payload !== 'object') {
                    return;
                }

                if (Array.isArray(payload.details)) {
                    payload.details.forEach(function (id) {
                        var detail = document.getElementById(String(id));
                        if (detail && detail.tagName === 'DETAILS') {
                            detail.open = true;
                        }
                    });
                }

                if (payload.triageDetail) {
                    var triageDetail = document.querySelector('[data-opsgate-triage-detail-key="' + String(payload.triageDetail) + '"]');
                    if (triageDetail) {
                        triageDetail.open = true;
                    }
                }

                if (typeof payload.scrollY === 'number') {
                    window.requestAnimationFrame(function () {
                        window.scrollTo(0, payload.scrollY);
                    });
                }
            } catch (error) {
                // Ignore restore errors and keep the page usable.
            }
        }

        function initUiStatePreservation() {
            restoreUiState();

            document.addEventListener('click', function (event) {
                var link = event.target.closest('a[href]');
                if (!link || link.hasAttribute('data-opsgate-no-preserve')) {
                    return;
                }
                try {
                    var url = new URL(link.href, window.location.origin);
                    if (url.origin !== window.location.origin || url.pathname !== window.location.pathname) {
                        return;
                    }
                } catch (error) {
                    return;
                }
                saveUiState();
            });

            document.addEventListener('submit', function (event) {
                var form = event.target;
                if (!form || 'FORM' !== form.tagName) {
                    return;
                }
                saveUiState();
            });

            window.addEventListener('beforeunload', function () {
                saveUiState();
            });
        }

        initUiStatePreservation();

        function parseStates(panel) {
            if (!panel) {
                return [];
            }
            return String(panel.getAttribute('data-opsgate-live-states') || '')
                .split(',')
                .map(function (value) { return value.trim().toUpperCase(); })
                .filter(Boolean);
        }

        function shouldPoll(states) {
            if (!states.length) {
                return false;
            }
            return states.some(function (state) {
                return ['COMPLETED', 'FAILED'].indexOf(state) === -1;
            });
        }

        function normalizedDataValue(panel, name) {
            if (!panel) {
                return '';
            }
            var value = panel.getAttribute(name);
            return String(value || '').trim();
        }

        function shouldPollTriagePanel(panel) {
            var states = parseStates(panel);
            if (shouldPoll(states)) {
                return true;
            }

            var currentJobId = normalizedDataValue(panel, 'data-opsgate-current-job-id');
            var renderedRunId = normalizedDataValue(panel, 'data-opsgate-rendered-run-id');
            if (currentJobId && (!renderedRunId || currentJobId !== renderedRunId)) {
                return true;
            }

            var currentExportJobId = normalizedDataValue(panel, 'data-opsgate-current-export-job-id');
            var currentExportSourceJobId = normalizedDataValue(panel, 'data-opsgate-current-export-source-job-id');
            var renderedExportJobId = normalizedDataValue(panel, 'data-opsgate-rendered-export-job-id');
            if (
                currentExportJobId &&
                currentJobId &&
                currentExportSourceJobId === currentJobId &&
                (!renderedExportJobId || currentExportJobId !== renderedExportJobId)
            ) {
                return true;
            }

            return false;
        }

        function triagePanelNeedsRenderedRefresh(panel, payload) {
            if (!panel) {
                return false;
            }
            if (payload && payload.should_refresh) {
                return true;
            }
            var currentJobId = normalizedDataValue(panel, 'data-opsgate-current-job-id');
            var currentExportJobId = normalizedDataValue(panel, 'data-opsgate-current-export-job-id');
            var currentExportSourceJobId = normalizedDataValue(panel, 'data-opsgate-current-export-source-job-id');
            var renderedExportJobId = normalizedDataValue(panel, 'data-opsgate-rendered-export-job-id');
            return !!(
                currentJobId &&
                currentExportJobId &&
                currentExportSourceJobId &&
                currentExportSourceJobId === currentJobId &&
                currentExportJobId !== renderedExportJobId
            );
        }

        function shouldPollReportsPanel(panel) {
            if (!panel) {
                return false;
            }

            var rawStates = String(panel.getAttribute('data-opsgate-live-states') || '');
            var states = rawStates.split(',').map(function (value) {
                return value.trim().toUpperCase();
            }).filter(Boolean);
            if (shouldPoll(states)) {
                return true;
            }

            var currentSourceJobId = normalizedDataValue(panel, 'data-opsgate-current-source-job-id');
            var renderedSourceJobId = normalizedDataValue(panel, 'data-opsgate-rendered-source-job-id');
            if (currentSourceJobId && (!renderedSourceJobId || currentSourceJobId !== renderedSourceJobId)) {
                return true;
            }

            var currentExportJobId = normalizedDataValue(panel, 'data-opsgate-current-export-job-id');
            var renderedExportJobId = normalizedDataValue(panel, 'data-opsgate-rendered-export-job-id');
            if (currentExportJobId && (!renderedExportJobId || currentExportJobId !== renderedExportJobId)) {
                return true;
            }

            return false;
        }

        function reportsPanelNeedsRenderedRefresh(panel, payload) {
            var state = String(payload && payload.state ? payload.state : '').toUpperCase();
            return ['COMPLETED', 'FAILED'].indexOf(state) !== -1;
        }

        function setRunButtonsBusy(panel, isBusy, label) {
            Array.prototype.slice.call(panel.querySelectorAll('[data-opsgate-run-button]')).forEach(function (button) {
                var idleLabel = button.getAttribute('data-opsgate-run-idle-label') || 'Run Security Scan';
                var busyLabel = button.getAttribute('data-opsgate-run-busy-label') || 'Run in progress';
                button.disabled = !!isBusy;
                button.textContent = isBusy ? (label || busyLabel) : idleLabel;
            });
        }

        function setRuntimeNote(panel, message, tone) {
            if (!panel) {
                return;
            }
            var note = panel.querySelector('[data-opsgate-triage-runtime-note]');
            if (!note) {
                return;
            }
            note.textContent = String(message || '');
            note.hidden = !message;
            ['info', 'success', 'warn', 'error'].forEach(function (value) {
                note.classList.remove('is-' + value);
            });
            if (tone) {
                note.classList.add('is-' + tone);
            }
        }

        function updateTriagePanel(panel, payload) {
            var deck = panel.querySelector('[data-opsgate-triage-command-deck]');
            var runPill = panel.querySelector('[data-opsgate-triage-run-pill]');
            var commandStatusCopy = panel.querySelector('[data-opsgate-triage-command-status-copy]');
            var title = panel.querySelector('[data-opsgate-triage-progress-title]');
            var copy = panel.querySelector('[data-opsgate-triage-progress-copy]');
            var meter = panel.querySelector('[data-opsgate-triage-progress-meter]');
            var fill = panel.querySelector('[data-opsgate-triage-progress-fill]');
            var phase = panel.querySelector('[data-opsgate-triage-progress-phase]');
            var elapsed = panel.querySelector('[data-opsgate-triage-progress-elapsed]');
            var evidence = panel.querySelector('[data-opsgate-triage-progress-evidence]');
            var asideTitle = panel.querySelector('[data-opsgate-triage-aside-title]');
            var asideCopy = panel.querySelector('[data-opsgate-triage-aside-copy]');
            var states = Array.isArray(payload.live_states) ? payload.live_states : [];
            var terminal = !shouldPoll(states);

            panel.setAttribute('data-opsgate-live-states', states.join(','));
            if (payload.job_id) {
                panel.setAttribute('data-opsgate-current-job-id', String(payload.job_id));
            }
            if (Object.prototype.hasOwnProperty.call(payload, 'export_job_id')) {
                panel.setAttribute('data-opsgate-current-export-job-id', String(payload.export_job_id || ''));
            }
            if (Object.prototype.hasOwnProperty.call(payload, 'export_source_job_id')) {
                panel.setAttribute('data-opsgate-current-export-source-job-id', String(payload.export_source_job_id || ''));
            }

            if (deck) {
                ['good', 'info', 'warn', 'bad'].forEach(function (tone) {
                    deck.classList.remove('opsgate-triage-command-deck-' + tone);
                });
                deck.classList.add('opsgate-triage-command-deck-' + String(payload.progress_tone || 'info'));
            }

            if (runPill) {
                runPill.textContent = String(payload.run_visual_key || 'pending').replace(/_/g, ' ');
                runPill.textContent = runPill.textContent.charAt(0).toUpperCase() + runPill.textContent.slice(1);
                runPill.className = 'opsgate-triage-pill opsgate-triage-pill-' + String(payload.progress_tone || 'info');
            }
            if (title) {
                title.textContent = String(payload.progress_title || 'Latest run status');
            }
            if (commandStatusCopy) {
                commandStatusCopy.textContent = String(payload.progress_copy || '');
            }
            if (copy) {
                copy.textContent = String(payload.progress_copy || '');
            }
            if (meter) {
                meter.setAttribute('aria-valuenow', String(payload.progress_percent || 0));
                meter.setAttribute('aria-label', String(payload.progress_meter_label || 'Run progress'));
            }
            if (fill) {
                fill.style.width = String(payload.progress_percent || 0) + '%';
            }
            if (phase) {
                phase.textContent = String(payload.progress_phase_label || 'Waiting');
            }
            if (elapsed) {
                elapsed.textContent = String(payload.elapsed_label || '');
            }
            if (evidence) {
                evidence.textContent = String(payload.evidence_label || '');
            }
            if (asideTitle) {
                asideTitle.textContent = String(payload.progress_phase_label || 'Waiting');
            }
            if (asideCopy) {
                asideCopy.textContent = String(payload.progress_phase_copy || '');
            }

            if (terminal || payload.should_refresh) {
                clearTransientStatuses(document);
            }

            if (Array.isArray(payload.phase_items)) {
                payload.phase_items.forEach(function (item) {
                    var phaseCard = panel.querySelector('[data-opsgate-triage-phase-key="' + String(item.key || '') + '"]');
                    if (!phaseCard) {
                        return;
                    }
                    ['pending', 'current', 'complete', 'failed', 'blocked'].forEach(function (state) {
                        phaseCard.classList.remove('is-' + state);
                    });
                    phaseCard.classList.add('is-' + String(item.state || 'pending'));
                    var phaseStatus = phaseCard.querySelector('[data-opsgate-triage-phase-status]');
                    if (phaseStatus) {
                        phaseStatus.textContent = String(item.state_label || 'Waiting');
                    }
                });
            }

            setRunButtonsBusy(panel, shouldPollTriagePanel(panel), 'Run in progress');

            var refreshButton = panel.querySelector('[data-opsgate-triage-refresh-button]');
            if (refreshButton) {
                if (payload.should_refresh && !shouldPollTriagePanel(panel)) {
                    refreshButton.textContent = 'Load recorded evidence';
                    refreshButton.classList.add('is-ready');
                } else {
                    refreshButton.textContent = refreshButton.getAttribute('data-opsgate-refresh-label') || 'Refresh status';
                    refreshButton.classList.remove('is-ready');
                }
            }
        }

        function initTriageLivePanel(root) {
            root = root || document;
            var panel = root.querySelector('#opsgate-triage-live-panel');
            if (!panel) {
                return;
            }
            if (panel.getAttribute('data-opsgate-live-init') === '1') {
                return;
            }
            panel.setAttribute('data-opsgate-live-init', '1');

            var timer = null;
            var startingRun = false;
            var refreshingPanel = false;

            function stopPolling() {
                if (timer) {
                    window.clearTimeout(timer);
                    timer = null;
                }
            }

            function scheduleRefresh(delay) {
                stopPolling();
                if (!panel || !panel.isConnected || !shouldPollTriagePanel(panel)) {
                    return;
                }
                timer = window.setTimeout(function () {
                    poll();
                }, delay || 1800);
            }

            function poll() {
                if (refreshingPanel || !panel || !panel.isConnected) {
                    return;
                }
                refreshingPanel = true;
                stopPolling();
                refreshTriagePanel(panel)
                    .then(function (nextPanel) {
                        panel = nextPanel || document.getElementById('opsgate-triage-live-panel') || panel;
                    })
                    .catch(function () {
                        if (panel && panel.isConnected && shouldPollTriagePanel(panel)) {
                            scheduleRefresh(2200);
                        }
                    })
                    .finally(function () {
                        refreshingPanel = false;
                    });
            }

            panel._opsgateTriageControl = {
                ensurePolling: function () {
                    scheduleRefresh(1800);
                },
                poll: poll,
                stopPolling: stopPolling
            };

            function startRun(form) {
                if (startingRun) {
                    return;
                }
                var actionUrl = normalizeOpsGateUrl(panel.getAttribute('data-opsgate-run-url') || '');
                if (!actionUrl) {
                    return;
                }
                var nonce = '';
                var nonceField = form.querySelector('input[name="_wpnonce"]');
                if (nonceField) {
                    nonce = nonceField.value || '';
                }
                startingRun = true;
                setRuntimeNote(panel, 'Starting security scan…', 'info');
                setRunButtonsBusy(panel, true, 'Starting run…');

                var body = new URLSearchParams();
                body.set('action', 'opsgate_run_portfolio_triage_live');
                body.set('nonce', nonce);

                fetch(actionUrl, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'
                    },
                    body: body.toString()
                })
                .then(function (response) { return response.json(); })
                .then(function (payload) {
                    if (!payload || !payload.success || !payload.data) {
                        var message = payload && payload.data && payload.data.message ? payload.data.message : 'Could not start Security Scan.';
                        throw new Error(message);
                    }
                    updateTriagePanel(panel, payload.data);
                    setRuntimeNote(panel, payload.data.message || 'Security Scan started. Live run state is now updating in place.', 'success');
                    stopPolling();
                    refreshTriagePanel(panel)
                        .then(function (nextPanel) {
                            panel = nextPanel || document.getElementById('opsgate-triage-live-panel') || panel;
                        })
                        .catch(function () {
                            // Keep the live controller moving even if the first queued render refresh fails.
                        })
                        .finally(function () {
                            scheduleRefresh(350);
                        });
                })
                .catch(function (error) {
                    setRuntimeNote(panel, error && error.message ? error.message : 'Could not start Security Scan.', 'error');
                    setRunButtonsBusy(panel, false);
                })
                .finally(function () {
                    startingRun = false;
                });
            }

            Array.prototype.slice.call(panel.querySelectorAll('[data-opsgate-triage-run-form]')).forEach(function (form) {
                if (form.getAttribute('data-opsgate-triage-launch-form') === '1') {
                    return;
                }
                form.addEventListener('submit', function (event) {
                    event.preventDefault();
                    startRun(form);
                });
            });

            Array.prototype.slice.call(panel.querySelectorAll('[data-opsgate-triage-detail-link], a[href*="opsgate_detail="]')).forEach(function (link) {
                link.addEventListener('click', function (event) {
                    var detailKey = link.getAttribute('data-opsgate-triage-detail-link') || '';
                    if (!detailKey) {
                        try {
                            var href = new URL(link.href, window.location.origin);
                            detailKey = href.searchParams.get('opsgate_detail') || '';
                        } catch (error) {
                            detailKey = '';
                        }
                    }
                    if (!detailKey) {
                        return;
                    }
                    var detail = panel.querySelector('[data-opsgate-triage-detail-key="' + detailKey + '"]');
                    if (!detail) {
                        return;
                    }
                    event.preventDefault();
                    detail.open = true;
                    var body = detail.querySelector('.opsgate-triage-inline-detail-body');
                    if (body) {
                        body.hidden = false;
                    }
                    if (window.history && window.history.replaceState) {
                        var nextUrl = new URL(window.location.href);
                        nextUrl.searchParams.set('opsgate_detail', detailKey);
                        nextUrl.hash = 'opsgate-detail-' + detailKey;
                        window.history.replaceState({}, '', nextUrl.toString());
                    }
                    saveUiState({ triageDetail: detailKey });
                    detail.scrollIntoView({ block: 'nearest' });
                });
            });

            Array.prototype.slice.call(panel.querySelectorAll('[data-opsgate-triage-refresh-button]')).forEach(function (button) {
                button.addEventListener('click', function (event) {
                    event.preventDefault();
                    loadWorkspace(scrubWorkspaceUrl(window.location.href), { replace: true, preserveScroll: true });
                });
            });

            var detailModules = Array.prototype.slice.call(panel.querySelectorAll('.opsgate-triage-inline-detail'));
            detailModules.forEach(function (detail) {
                detail.addEventListener('toggle', function () {
                    if (!detail.open) {
                        return;
                    }
                    detailModules.forEach(function (other) {
                        if (other !== detail) {
                            other.open = false;
                        }
                    });
                });
            });

            if (shouldPollTriagePanel(panel)) {
                scheduleRefresh(700);
            }
        }

        function initTriageReferenceAccordion(root) {
            root = root || document;
            var modules = Array.prototype.slice.call(root.querySelectorAll('.opsgate-triage-reference-details'));
            if (!modules.length) {
                return;
            }

            modules.forEach(function (module) {
                if (module.getAttribute('data-opsgate-accordion-init') === '1') {
                    return;
                }
                module.setAttribute('data-opsgate-accordion-init', '1');
                module.addEventListener('toggle', function () {
                    if (!module.open) {
                        return;
                    }
                    modules.forEach(function (other) {
                        if (other !== module) {
                            other.removeAttribute('open');
                        }
                    });
                });
            });
        }

        var workspaceLoading = false;
        var workspaceLoadPromise = null;
        var pendingWorkspaceRequest = null;
        var inlineStatusTimers = {};
        var transientWorkspaceQueryKeys = [
            'opsgate_notice',
            'opsgate_notice_detail',
            'opsgate_validation_notice',
            'opsgate_validation_notice_detail',
            'opsgate_alerts_notice',
            'opsgate_alerts_error',
            'opsgate_alert_destinations_notice',
            'opsgate_alert_destinations_error',
            'opsgate_settings_saved',
            'opsgate_settings_error',
            'opsgate_export_error',
            'opsgate_export_started',
            'opsgate_link_notice',
            'opsgate_link_notice_detail',
            'opsgate_agency_notice',
            'opsgate_license_error'
        ];

        // The AJAX endpoint always originates in PHP (admin_url('admin-ajax.php'),
        // localized as opsgateAjax.ajaxUrl by enqueue_admin_styles()). JavaScript
        // never constructs or guesses it — wp-admin is not guaranteed to live at
        // /wp-admin/. A PHP-generated data attribute is preferred when present so a
        // panel can carry its own value; both origins are admin_url().
        function opsgateAjaxEndpoint(preferredUrl) {
            var candidate = preferredUrl || '';
            if (!candidate && typeof window.opsgateAjax === 'object' && window.opsgateAjax) {
                candidate = window.opsgateAjax.ajaxUrl || '';
            }
            return candidate ? normalizeOpsGateUrl(candidate) : '';
        }

        function normalizeOpsGateUrl(rawUrl) {
            try {
                var baseUrl = new URL(window.location.href);
                var url = new URL(rawUrl || window.location.href, baseUrl);
                var path = String(url.pathname || '');
                var isWorkspace = url.searchParams.get('page') === 'opsgate';
                var isWpAdminEndpoint = /\/wp-admin\/(?:admin|admin-ajax|admin-post)\.php$/i.test(path);
                if (!isWorkspace && !isWpAdminEndpoint) {
                    return url.toString();
                }
                if (url.origin === window.location.origin) {
                    return url.toString();
                }
                return new URL(path + url.search + url.hash, window.location.origin).toString();
            } catch (error) {
                return rawUrl || window.location.href;
            }
        }

        function isOpsGateInternalUrl(href) {
            try {
                var url = new URL(normalizeOpsGateUrl(href), window.location.origin);
                return url.origin === window.location.origin && url.searchParams.get('page') === 'opsgate';
            } catch (error) {
                return false;
            }
        }

        function refreshReportsPanel(panel) {
            if (!panel) {
                return Promise.resolve();
            }
            var refreshUrl = normalizeOpsGateUrl(panel.getAttribute('data-opsgate-refresh-url') || window.location.href);
            return fetch(refreshUrl, {
                credentials: 'same-origin',
                cache: 'no-store'
            })
            .then(function (response) { return response.text(); })
            .then(function (html) {
                var parser = new DOMParser();
                var doc = parser.parseFromString(html, 'text/html');
                var next = doc.getElementById('opsgate-reports-live-panel');
                var current = document.getElementById('opsgate-reports-live-panel');
                if (!next || !current) {
                    throw new Error('Could not refresh the report center.');
                }
                current.outerHTML = next.outerHTML;
                initializeWorkspace(document);
                return document.getElementById('opsgate-reports-live-panel');
            });
        }

        function refreshTriagePanel(panel) {
            if (!panel) {
                return Promise.resolve();
            }
            var refreshUrl = normalizeOpsGateUrl(panel.getAttribute('data-opsgate-refresh-url') || window.location.href);
            return fetch(refreshUrl, {
                credentials: 'same-origin',
                cache: 'no-store'
            })
            .then(function (response) { return response.text(); })
            .then(function (html) {
                var parser = new DOMParser();
                var doc = parser.parseFromString(html, 'text/html');
                var next = doc.getElementById('opsgate-triage-live-panel');
                var current = document.getElementById('opsgate-triage-live-panel');
                if (!next || !current) {
                    throw new Error('Could not refresh the triage panel.');
                }
                var helpEl = current.querySelector('.opsgate-p5-help-panel');
                var helpPanelOpen = !!(helpEl && helpEl.hasAttribute('open'));
                var openRefIds = Array.prototype.slice.call(current.querySelectorAll('.opsgate-triage-reference-details[open]')).map(function (d) { return d.getAttribute('data-opsgate-accordion-init') || ''; }).filter(Boolean);
                current.outerHTML = next.outerHTML;
                initializeWorkspace(document);
                var newPanel = document.getElementById('opsgate-triage-live-panel');
                if (newPanel) {
                    if (helpPanelOpen) {
                        var newHelp = newPanel.querySelector('.opsgate-p5-help-panel');
                        if (newHelp) { newHelp.setAttribute('open', ''); }
                    }
                    openRefIds.forEach(function (id) {
                        var el = newPanel.querySelector('.opsgate-triage-reference-details[data-opsgate-accordion-init="' + id + '"]');
                        if (el) { el.setAttribute('open', ''); }
                    });
                }
                return newPanel;
            });
        }

        function showInlineStatus(id, message, kind) {
            var box = document.getElementById(id);
            if (!box) {
                return;
            }
            if (inlineStatusTimers[id]) {
                window.clearTimeout(inlineStatusTimers[id]);
                delete inlineStatusTimers[id];
            }
            box.className = 'opsgate-alert-inline-status is-visible ' + (kind === 'error' ? 'is-error' : 'is-success');
            var text = box.querySelector('p');
            if (text) {
                text.textContent = message;
            }
            if (box.getAttribute('data-opsgate-autohide') !== '0') {
                inlineStatusTimers[id] = window.setTimeout(function () {
                    clearInlineStatus(id);
                }, 5200);
            }
        }

        function clearInlineStatus(id) {
            var box = document.getElementById(id);
            if (!box) {
                return;
            }
            if (inlineStatusTimers[id]) {
                window.clearTimeout(inlineStatusTimers[id]);
                delete inlineStatusTimers[id];
            }
            box.className = 'opsgate-alert-inline-status';
            var text = box.querySelector('p');
            if (text) {
                text.textContent = '';
            }
        }

        function ensureWorkspaceStatusBox() {
            var wrap = document.querySelector('.wrap.opsgate-admin');
            if (!wrap) {
                return null;
            }
            var existing = document.getElementById('opsgate-workspace-status');
            if (existing) {
                return existing;
            }
            var box = document.createElement('div');
            box.id = 'opsgate-workspace-status';
            box.className = 'opsgate-alert-inline-status';
            box.setAttribute('data-opsgate-transient-status', '1');
            box.setAttribute('role', 'status');
            box.setAttribute('aria-live', 'polite');
            var text = document.createElement('p');
            box.appendChild(text);
            var anchor = wrap.querySelector('.opsgate-card, .opsgate-triage-dashboard, .opsgate-alerts-dashboard, .opsgate-reports-dashboard, .opsgate-settings-dashboard, .opsgate-activity-dashboard');
            if (anchor && anchor.parentNode) {
                anchor.parentNode.insertBefore(box, anchor);
            } else {
                wrap.insertBefore(box, wrap.firstChild);
            }
            return box;
        }

        function showWorkspaceStatus(message, kind) {
            var box = ensureWorkspaceStatusBox();
            if (!box) {
                return;
            }
            box.className = 'opsgate-alert-inline-status is-visible ' + (kind === 'error' ? 'is-error' : 'is-success');
            var text = box.querySelector('p');
            if (text) {
                text.textContent = String(message || '');
            }
            window.setTimeout(function () {
                clearInlineStatus('opsgate-workspace-status');
            }, 5200);
        }

        function clearTransientStatuses(root) {
            root = root || document;
            Array.prototype.slice.call(root.querySelectorAll('[data-opsgate-transient-status="1"]')).forEach(function (box) {
                box.classList.remove('is-visible');
            });
        }

        function scrubWorkspaceUrl(rawUrl) {
            try {
                var nextUrl = new URL(normalizeOpsGateUrl(rawUrl || window.location.href), window.location.origin);
                transientWorkspaceQueryKeys.forEach(function (key) {
                    nextUrl.searchParams.delete(key);
                });
                return nextUrl.toString();
            } catch (error) {
                return rawUrl || window.location.href;
            }
        }

        function replaceWorkspaceMarkup(doc, requestUrl, options) {
            options = options || {};
            var next = doc.querySelector('.wrap.opsgate-admin');
            var current = document.querySelector('.wrap.opsgate-admin');
            if (!next || !current) {
                throw new Error('Could not load the latest OpsGate workspace.');
            }
            current.outerHTML = next.outerHTML;

            var historyUrl = options.keepTransientQuery ? (requestUrl || window.location.href) : scrubWorkspaceUrl(requestUrl || window.location.href);
            if (!options.skipHistory && window.history && window.history.replaceState) {
                if (options.replace) {
                    window.history.replaceState({}, '', historyUrl);
                } else if (window.history.pushState) {
                    window.history.pushState({}, '', historyUrl);
                }
            }

            initializeWorkspace(document);

            if (options.preserveScroll) {
                var scrollY = options.scrollY || 0;
                window.requestAnimationFrame(function () {
                    window.scrollTo(0, scrollY);
                });
            } else {
                restoreUiState();
            }
        }

        function initTransientStatuses(root) {
            root = root || document;

            if (window.history && window.history.replaceState) {
                var cleanedUrl = scrubWorkspaceUrl(window.location.href);
                if (cleanedUrl !== window.location.href) {
                    window.history.replaceState({}, '', cleanedUrl);
                }
            }

            Array.prototype.slice.call(root.querySelectorAll('[data-opsgate-transient-status="1"]')).forEach(function (box, index) {
                if (box.getAttribute('data-opsgate-transient-init') === '1') {
                    return;
                }
                box.setAttribute('data-opsgate-transient-init', '1');
                window.setTimeout(function () {
                    clearTransientStatuses(root);
                }, 5200 + (index * 120));
            });
        }

        function loadWorkspace(url, options) {
            options = options || {};
            var normalizedUrl = normalizeOpsGateUrl(url);
            if (workspaceLoading) {
                pendingWorkspaceRequest = {
                    url: normalizedUrl,
                    options: options
                };
                return workspaceLoadPromise || Promise.resolve();
            }

            workspaceLoading = true;
            var preserveScroll = !!options.preserveScroll;
            var scrollY = preserveScroll ? (window.scrollY || window.pageYOffset || 0) : 0;
            saveUiState();

            workspaceLoadPromise = fetch(normalizedUrl, {
                credentials: 'same-origin',
                cache: 'no-store'
            })
            .then(function (response) {
                if (!response.ok) {
                    throw new Error('Could not load the latest OpsGate workspace.');
                }
                return response.text();
            })
            .then(function (html) {
                var parser = new DOMParser();
                var doc = parser.parseFromString(html, 'text/html');
                replaceWorkspaceMarkup(doc, normalizedUrl, {
                    replace: !!options.replace,
                    skipHistory: !!options.skipHistory,
                    preserveScroll: preserveScroll,
                    scrollY: scrollY
                });
            })
            .catch(function (error) {
                showWorkspaceStatus(
                    error && error.message ? error.message : 'Could not update this OpsGate view in place. The current page stayed intact.',
                    'error'
                );
                throw error || new Error('workspace_load_failed');
            })
            .then(function (result) {
                workspaceLoading = false;
                if (pendingWorkspaceRequest) {
                    var nextRequest = pendingWorkspaceRequest;
                    pendingWorkspaceRequest = null;
                    return loadWorkspace(nextRequest.url, nextRequest.options).then(function () {
                        return result;
                    });
                }
                workspaceLoadPromise = null;
                return result;
            }, function (error) {
                workspaceLoading = false;
                workspaceLoadPromise = null;
                if (pendingWorkspaceRequest) {
                    pendingWorkspaceRequest = null;
                }
                throw error;
            });

            return workspaceLoadPromise;
        }

        function initWorkspaceForms(root) {
            root = root || document;
            Array.prototype.slice.call(root.querySelectorAll('.wrap.opsgate-admin form[action*="admin-post.php"]')).forEach(function (form) {
                if (form.getAttribute('data-opsgate-workspace-form-init') === '1') {
                    return;
                }
                var actionInput = form.querySelector('input[name="action"]');
                var actionName = actionInput ? String(actionInput.value || '') : '';
                if (!actionName) {
                    return;
                }
                if (
                    actionName === 'opsgate_run_portfolio_triage' ||
                    actionName === 'opsgate_export_triage_csv' ||
                    actionName === 'opsgate_export_report_html' ||
                    actionName === 'opsgate_export_report_pdf' ||
                    actionName === 'opsgate_export_report_xlsx' ||
                    actionName === 'opsgate_notification_rule_create' ||
                    actionName.indexOf('opsgate_notification_destination_') === 0 ||
                    actionName.indexOf('opsgate_download_') === 0
                ) {
                    return;
                }
                if (form.getAttribute('enctype') && String(form.getAttribute('enctype')).toLowerCase().indexOf('multipart/form-data') !== -1) {
                    return;
                }
                form.setAttribute('data-opsgate-workspace-form-init', '1');
                form.addEventListener('submit', function (event) {
                    event.preventDefault();
                    event.stopPropagation();

                    var submitter = event.submitter || form.querySelector('button[type="submit"], input[type="submit"]');
                    var originalLabel = submitter ? (submitter.textContent || submitter.value || '') : '';
                    if (submitter) {
                        submitter.disabled = true;
                        if (submitter.tagName === 'BUTTON') {
                            submitter.textContent = 'Saving…';
                        } else if ('value' in submitter) {
                            submitter.value = 'Saving…';
                        }
                    }

                    saveUiState();
                    var currentScroll = window.scrollY || window.pageYOffset || 0;
                    var body = new URLSearchParams(new FormData(form));

                    fetch(normalizeOpsGateUrl(form.action), {
                        method: 'POST',
                        credentials: 'same-origin',
                        body: body
                    })
                    .then(function (response) {
                        if (!response.ok) {
                            throw new Error('Could not save this OpsGate change in place.');
                        }
                        return response.text().then(function (html) { return { html: html, url: response.url || window.location.href }; });
                    })
                    .then(function (payload) {
                        var parser = new DOMParser();
                        var doc = parser.parseFromString(payload.html, 'text/html');
                        replaceWorkspaceMarkup(doc, payload.url || window.location.href, {
                            replace: true,
                            preserveScroll: true,
                            scrollY: currentScroll
                        });
                    })
                    .catch(function (error) {
                        showWorkspaceStatus(
                            error && error.message ? error.message : 'Could not save this OpsGate change in place. The current page stayed intact.',
                            'error'
                        );
                    })
                    .finally(function () {
                        if (submitter) {
                            submitter.disabled = false;
                            if (submitter.tagName === 'BUTTON') {
                                submitter.textContent = originalLabel || 'Save';
                            } else if ('value' in submitter) {
                                submitter.value = originalLabel || 'Save';
                            }
                        }
                    });
                });
            });
        }

        function initWorkspaceNavigation() {
            if (useStableRuntime) {
                return;
            }
            if (document.body.getAttribute('data-opsgate-workspace-nav-init') === '1') {
                return;
            }
            document.body.setAttribute('data-opsgate-workspace-nav-init', '1');

            document.addEventListener('click', function (event) {
                var link = event.target.closest('a[href]');
                if (!link || link.hasAttribute('data-opsgate-no-ajax')) {
                    return;
                }
                if (!isOpsGateInternalUrl(link.href)) {
                    return;
                }
                event.preventDefault();
                event.stopPropagation();
                loadWorkspace(normalizeOpsGateUrl(link.href), { preserveScroll: false });
            }, true);

            window.addEventListener('popstate', function () {
                if (!isOpsGateInternalUrl(window.location.href)) {
                    return;
                }
                loadWorkspace(window.location.href, { replace: true, skipHistory: true, preserveScroll: false });
            });
        }

        function initTriageLaunchForms(root) {
            root = root || document;
            Array.prototype.slice.call(root.querySelectorAll('[data-opsgate-triage-launch-form]')).forEach(function (form) {
                if (form.getAttribute('data-opsgate-triage-launch-init') === '1') {
                    return;
                }
                form.setAttribute('data-opsgate-triage-launch-init', '1');
                form.addEventListener('submit', function (event) {
                    event.preventDefault();
                    event.stopPropagation();

                    var ajaxUrl = normalizeOpsGateUrl(form.getAttribute('data-opsgate-triage-run-url') || '');
                    var destinationUrl = scrubWorkspaceUrl(normalizeOpsGateUrl(form.getAttribute('data-opsgate-triage-destination-url') || window.location.href));
                    var nonceField = form.querySelector('input[name="_wpnonce"]');
                    var statusId = form.getAttribute('data-opsgate-status-target') || '';
                    var nonce = nonceField ? (nonceField.value || '') : '';
                    var submitter = event.submitter || form.querySelector('button[type="submit"], input[type="submit"]');
                    var originalLabel = submitter ? (submitter.textContent || submitter.value || '') : '';
                    var livePanel = document.getElementById('opsgate-triage-live-panel');

                    function reportLaunchStatus(message, tone) {
                        if (statusId) {
                            showInlineStatus(statusId, message, tone === 'error' ? 'error' : 'success');
                            return;
                        }
                        if (livePanel) {
                            setRuntimeNote(livePanel, message, tone);
                        }
                    }

                    if (!ajaxUrl || !nonce) {
                        reportLaunchStatus('Could not start Security Scan from this surface right now.', 'error');
                        return;
                    }

                    if (submitter) {
                        submitter.disabled = true;
                        if (submitter.tagName === 'BUTTON') {
                            submitter.textContent = 'Starting run…';
                        } else if ('value' in submitter) {
                            submitter.value = 'Starting run…';
                        }
                    }
                    reportLaunchStatus('Starting Security Scan and opening the live run surface…', 'success');

                    var body = new URLSearchParams();
                    body.set('action', 'opsgate_run_portfolio_triage_live');
                    body.set('nonce', nonce);

                    fetch(ajaxUrl, {
                        method: 'POST',
                        credentials: 'same-origin',
                        headers: {
                            'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'
                        },
                        body: body.toString()
                    })
                    .then(function (response) { return response.json(); })
                    .then(function (payload) {
                        if (!payload || !payload.success || !payload.data) {
                            throw new Error(payload && payload.data && payload.data.message ? payload.data.message : 'Could not start Security Scan.');
                        }
                        var currentWorkspaceUrl = scrubWorkspaceUrl(window.location.href);
                        var sameWorkspace = destinationUrl === currentWorkspaceUrl;
                        var triagePanel = document.getElementById('opsgate-triage-live-panel');

                        if (sameWorkspace && triagePanel) {
                            updateTriagePanel(triagePanel, payload.data);
                            if (triagePanel._opsgateTriageControl) {
                                triagePanel._opsgateTriageControl.ensurePolling();
                                window.setTimeout(function () {
                                    if (triagePanel._opsgateTriageControl) {
                                        triagePanel._opsgateTriageControl.poll();
                                    }
                                }, 350);
                            }
                            setRuntimeNote(triagePanel, payload.data.message || 'Security Scan started. Live run state is updating in place.', 'success');
                            return;
                        }

                        return loadWorkspace(destinationUrl, { preserveScroll: false }).then(function () {
                            var nextTriagePanel = document.getElementById('opsgate-triage-live-panel');
                            if (nextTriagePanel) {
                                updateTriagePanel(nextTriagePanel, payload.data);
                                if (nextTriagePanel._opsgateTriageControl) {
                                    nextTriagePanel._opsgateTriageControl.ensurePolling();
                                    window.setTimeout(function () {
                                        if (nextTriagePanel._opsgateTriageControl) {
                                            nextTriagePanel._opsgateTriageControl.poll();
                                        }
                                    }, 350);
                                }
                                setRuntimeNote(nextTriagePanel, payload.data.message || 'Security Scan started. Live run state is updating in place.', 'success');
                            }
                        });
                    })
                    .catch(function (error) {
                        reportLaunchStatus(error && error.message ? error.message : 'Could not start Security Scan.', 'error');
                    })
                    .finally(function () {
                        if (!submitter) {
                            return;
                        }
                        submitter.disabled = false;
                        if (submitter.tagName === 'BUTTON') {
                            submitter.textContent = originalLabel || 'Run Security Scan';
                        } else if ('value' in submitter) {
                            submitter.value = originalLabel || 'Run Security Scan';
                        }
                    });
                });
            });
        }

        function initReportsPanel(root) {
            root = root || document;
            var panel = root.querySelector('#opsgate-reports-live-panel');
            if (!panel || panel.getAttribute('data-opsgate-reports-init') === '1') {
                return;
            }
            panel.setAttribute('data-opsgate-reports-init', '1');
            var timer = null;
            var refreshingPanel = false;

            function stopPolling() {
                if (timer) {
                    window.clearTimeout(timer);
                    timer = null;
                }
            }

            function scheduleRefresh(delay) {
                stopPolling();
                if (!panel || !panel.isConnected || !shouldPollReportsPanel(panel)) {
                    return;
                }
                timer = window.setTimeout(function () {
                    poll();
                }, delay || 1500);
            }

            function poll() {
                if (refreshingPanel || !panel || !panel.isConnected) {
                    return;
                }
                refreshingPanel = true;
                stopPolling();
                refreshReportsPanel(panel).then(function (nextPanel) {
                    panel = nextPanel || document.getElementById('opsgate-reports-live-panel') || panel;
                    if (!panel || !shouldPollReportsPanel(panel)) {
                        stopPolling();
                    }
                }).catch(function () {
                    if (panel && panel.isConnected && shouldPollReportsPanel(panel)) {
                        scheduleRefresh(2200);
                    }
                }).finally(function () {
                    refreshingPanel = false;
                });
            }

            if (shouldPollReportsPanel(panel)) {
                scheduleRefresh(700);
            }

            Array.prototype.slice.call(panel.querySelectorAll('[data-opsgate-export-form]')).forEach(function (form) {
                if (form.getAttribute('data-opsgate-export-init') === '1') {
                    return;
                }
                form.setAttribute('data-opsgate-export-init', '1');
                form.addEventListener('submit', function (event) {
                    event.preventDefault();
                    event.stopPropagation();

                    var actionInput = form.querySelector('input[name="action"]');
                    var sourceInput = form.querySelector('input[name="source_job_id"]');
                    var exportType = '';
                    if (actionInput) {
                        if (actionInput.value === 'opsgate_export_report_pdf') {
                            exportType = 'pdf';
                        } else if (actionInput.value === 'opsgate_export_report_html') {
                            exportType = 'html';
                        } else if (actionInput.value === 'opsgate_export_report_xlsx') {
                            exportType = 'xlsx';
                        } else if (actionInput.value === 'opsgate_export_triage_csv') {
                            exportType = 'csv';
                        }
                    }
                    if (!exportType || !sourceInput) {
                        return;
                    }

                    var ajaxUrl = opsgateAjaxEndpoint(panel.getAttribute('data-opsgate-ajax-url'));
                    var nonce = panel.getAttribute('data-opsgate-export-nonce') || '';
                    var submit = form.querySelector('button[type="submit"]');
                    var originalLabel = submit ? submit.textContent : '';
                    if (submit) {
                        submit.disabled = true;
                        submit.textContent = 'Generating…';
                    }

                    var params = new URLSearchParams();
                    params.set('action', 'opsgate_export_start');
                    params.set('nonce', nonce);
                    params.set('export_type', exportType);
                    params.set('source_job_id', sourceInput.value || '');

                    fetch(ajaxUrl, {
                        method: 'POST',
                        credentials: 'same-origin',
                        headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
                        body: params.toString()
                    })
                    .then(function (response) { return response.json(); })
                    .then(function (payload) {
                        if (!payload || !payload.success || !payload.data) {
                            throw new Error(payload && payload.data && payload.data.message ? payload.data.message : 'Could not start the packaged output.');
                        }
                        showInlineStatus('opsgate-reports-status-box', payload.data.message || 'Packaged output started.', 'success');
                        panel.setAttribute('data-opsgate-live-states', 'RUNNING');
                        if (payload.data.export_job_id) {
                            panel.setAttribute('data-opsgate-current-export-job-id', String(payload.data.export_job_id));
                            var exportStatusNonce = panel.getAttribute('data-opsgate-export-status-nonce') || '';
                            panel.setAttribute(
                                'data-opsgate-poll-url',
                                normalizeOpsGateUrl(
                                    panel.getAttribute('data-opsgate-ajax-url') || ''
                                ).replace(/admin-ajax\.php(?:\?.*)?$/i, 'admin-ajax.php?action=opsgate_export_record_status&export_job_id=' + encodeURIComponent(String(payload.data.export_job_id)) + (exportStatusNonce ? '&_ajax_nonce=' + encodeURIComponent(exportStatusNonce) : ''))
                            );
                        }
                        if (payload.data.source_job_id) {
                            panel.setAttribute('data-opsgate-current-source-job-id', String(payload.data.source_job_id));
                        }
                        stopPolling();
                        refreshReportsPanel(panel).then(function (nextPanel) {
                            panel = nextPanel || document.getElementById('opsgate-reports-live-panel') || panel;
                            if (panel && shouldPollReportsPanel(panel)) {
                                scheduleRefresh(700);
                            }
                        }).catch(function () {
                            // Leave the current report center active if the first processing refresh fails.
                            scheduleRefresh(1200);
                        });
                    })
                    .catch(function (error) {
                        showInlineStatus('opsgate-reports-status-box', error && error.message ? error.message : 'Could not start the packaged output.', 'error');
                    })
                    .finally(function () {
                        if (submit) {
                            submit.disabled = false;
                            submit.textContent = originalLabel || 'Generate';
                        }
                    });
                });
            });
        }

        function initReportsViewer() {
            if (document.body.getAttribute('data-opsgate-viewer-init') === '1') {
                return;
            }
            document.body.setAttribute('data-opsgate-viewer-init', '1');
            document.addEventListener('click', function (event) {
                var modal = document.getElementById('opsgate-reports-viewer-modal');
                var frame = document.getElementById('opsgate-reports-viewer-frame');
                var title = document.getElementById('opsgate-reports-viewer-title');
                if (!modal || !frame || !title) {
                    return;
                }
                var trigger = event.target.closest('.opsgate-reports-viewer-trigger');
                if (trigger) {
                    event.preventDefault();
                    title.textContent = (trigger.getAttribute('data-viewer-kind') || 'Client Report') + ' Viewer';
                    frame.setAttribute('src', trigger.getAttribute('data-viewer-url') || 'about:blank');
                    modal.removeAttribute('hidden');
                    return;
                }
                if (event.target.closest('[data-opsgate-viewer-close]')) {
                    event.preventDefault();
                    modal.setAttribute('hidden', 'hidden');
                    frame.setAttribute('src', 'about:blank');
                }
            }, true);

            document.addEventListener('keydown', function (event) {
                var modal = document.getElementById('opsgate-reports-viewer-modal');
                var frame = document.getElementById('opsgate-reports-viewer-frame');
                if (!modal || !frame) {
                    return;
                }
                if (event.key === 'Escape' && !modal.hasAttribute('hidden')) {
                    modal.setAttribute('hidden', 'hidden');
                    frame.setAttribute('src', 'about:blank');
                }
            });
        }

        function refreshAlertsPanelInPlace() {
            if (window.OpsGateStableUI && typeof window.OpsGateStableUI.refreshAlertsPanel === 'function') {
                return window.OpsGateStableUI.refreshAlertsPanel();
            }
            return loadWorkspace(scrubWorkspaceUrl(window.location.href), { replace: true, preserveScroll: true });
        }

        function isLegacyAlertsToggleForm(form) {
            return !!(form && form.closest && form.closest('.opsgate-alerts-legacy-block'));
        }

        function refreshAlertsRuleRowInPlace(ruleId, currentForm) {
            var panel = document.getElementById('opsgate-alerts-live-panel');
            var normalizedRuleId = String(ruleId || '').trim();
            if (!panel || !normalizedRuleId) {
                return refreshAlertsPanelInPlace();
            }
            var currentToggleForms = Array.prototype.slice.call(panel.querySelectorAll('.opsgate-alert-switch-form[data-rule-id]')).filter(function (candidate) {
                return !isLegacyAlertsToggleForm(candidate) && (candidate.getAttribute('data-rule-id') || '') === normalizedRuleId;
            });
            if (!currentToggleForms.length) {
                return refreshAlertsPanelInPlace();
            }
            var refreshUrl = normalizeOpsGateUrl(panel.getAttribute('data-opsgate-refresh-url') || window.location.href);
            return fetch(refreshUrl, {
                credentials: 'same-origin',
                cache: 'no-store'
            }).then(function (response) {
                if (!response.ok) {
                    throw new Error('Could not refresh this alert row.');
                }
                return response.text();
            }).then(function (html) {
                var parser = new DOMParser();
                var doc = parser.parseFromString(html, 'text/html');
                var nextPanel = doc.getElementById('opsgate-alerts-live-panel');
                if (!nextPanel) {
                    throw new Error('Could not refresh this alert row.');
                }
                var nextToggleForms = Array.prototype.slice.call(nextPanel.querySelectorAll('.opsgate-alert-switch-form[data-rule-id]')).filter(function (candidate) {
                    return !isLegacyAlertsToggleForm(candidate) && (candidate.getAttribute('data-rule-id') || '') === normalizedRuleId;
                });
                if (!nextToggleForms.length) {
                    throw new Error('Could not refresh this alert row.');
                }
                currentToggleForms.forEach(function (toggleForm, index) {
                    var currentRow = toggleForm.closest('tr');
                    var nextForm = nextToggleForms[index] || nextToggleForms[0] || null;
                    var nextRow = nextForm ? nextForm.closest('tr') : null;
                    if (!currentRow || !nextRow) {
                        return;
                    }
                    currentRow.outerHTML = nextRow.outerHTML;
                });
                var livePanel = document.getElementById('opsgate-alerts-live-panel');
                if (livePanel) {
                    livePanel.removeAttribute('data-opsgate-alerts-init');
                    initAlertsPanel(livePanel);
                }
                return true;
            });
        }

        function alertToggleFormsForRule(ruleId, root) {
            var normalizedRuleId = String(ruleId || '').trim();
            var scopeRoot = root || document;
            if (!normalizedRuleId || !scopeRoot || !scopeRoot.querySelectorAll) {
                return [];
            }
            return Array.prototype.slice.call(scopeRoot.querySelectorAll('.opsgate-alert-switch-form[data-rule-id]')).filter(function (candidate) {
                return !isLegacyAlertsToggleForm(candidate) && (candidate.getAttribute('data-rule-id') || '') === normalizedRuleId;
            });
        }

        function syncAlertsRuleRowState(form, isEnabled) {
            if (!form) {
                return;
            }
            var switchControl = form.querySelector('[data-opsgate-alert-toggle-button]');
            var label = form.querySelector('[data-opsgate-alert-toggle-label]');
            var row = form.closest('tr');
            var routingChip = form.parentNode ? form.parentNode.querySelector('[data-opsgate-alert-routing-chip]') : null;
            var routingCopy = form.parentNode ? form.parentNode.querySelector('[data-opsgate-alert-routing-copy]') : null;
            var configChip = row ? row.querySelector('[data-opsgate-alert-config-chip]') : null;
            var deliveryChip = row ? row.querySelector('[data-opsgate-alert-delivery-chip]') : null;
            var actionField = form.querySelector('input[name="action"]');
            var nonceField = form.querySelector('input[name="_wpnonce"]');
            var refererField = form.querySelector('input[name="_wp_http_referer"]');

            form.setAttribute('data-next-enabled', isEnabled ? '0' : '1');
            form.setAttribute('data-current-enabled', isEnabled ? '1' : '0');

            if (switchControl) {
                switchControl.setAttribute('aria-checked', isEnabled ? 'true' : 'false');
                switchControl.setAttribute('aria-label', isEnabled ? 'Disable alert' : 'Enable alert');
            }
            if (actionField) {
                actionField.value = isEnabled ? 'opsgate_notification_rule_disable' : 'opsgate_notification_rule_enable';
            }
            if (nonceField) {
                nonceField.value = isEnabled
                    ? (form.getAttribute('data-disable-admin-nonce') || nonceField.value)
                    : (form.getAttribute('data-enable-admin-nonce') || nonceField.value);
            }
            if (refererField && !refererField.value) {
                refererField.value = window.location.href;
            }
            if (label) {
                label.textContent = isEnabled ? 'ON' : 'OFF';
            }
            if (row) {
                row.classList.toggle('is-enabled', isEnabled);
            }
            if (configChip) {
                var configTone = isEnabled
                    ? (form.getAttribute('data-config-enabled-tone') || 'good')
                    : (form.getAttribute('data-config-disabled-tone') || 'info');
                var configLabel = isEnabled
                    ? (form.getAttribute('data-config-enabled-label') || 'Configured')
                    : (form.getAttribute('data-config-disabled-label') || 'Available');
                configChip.className = 'opsgate-alerts-status-chip opsgate-alerts-status-chip-' + configTone;
                configChip.textContent = configLabel;
            }
            if (deliveryChip) {
                var deliveryTone = isEnabled
                    ? (form.getAttribute('data-delivery-enabled-tone') || 'neutral')
                    : (form.getAttribute('data-delivery-disabled-tone') || 'info');
                var deliveryLabel = isEnabled
                    ? (form.getAttribute('data-delivery-enabled-label') || 'No delivery recorded yet')
                    : (form.getAttribute('data-delivery-disabled-label') || 'Rule is off');
                deliveryChip.className = 'opsgate-alerts-status-chip opsgate-alerts-status-chip-' + deliveryTone;
                deliveryChip.textContent = deliveryLabel;
            }
            if (routingChip) {
                var enabledRoutingLabel = form.getAttribute('data-routing-enabled-label') || 'On';
                var enabledRoutingTone = form.getAttribute('data-routing-enabled-tone') || 'good';
                routingChip.className = 'opsgate-alerts-status-chip opsgate-alerts-status-chip-' + (isEnabled ? enabledRoutingTone : 'info');
                routingChip.textContent = isEnabled ? enabledRoutingLabel : 'Off';
            }
            if (routingCopy) {
                var enabledRoutingCopy = form.getAttribute('data-routing-enabled-copy') || 'This alert is enabled.';
                routingCopy.textContent = isEnabled ? enabledRoutingCopy : 'Toggle on to route this alert.';
            }
        }

        function syncAlertsRuleState(ruleId, isEnabled, root) {
            var forms = alertToggleFormsForRule(ruleId, root);
            if (!forms.length) {
                return;
            }
            forms.forEach(function (candidateForm) {
                syncAlertsRuleRowState(candidateForm, isEnabled);
            });
        }

        function setAlertsRuleBusyState(ruleId, isBusy, root) {
            var forms = alertToggleFormsForRule(ruleId, root);
            forms.forEach(function (candidateForm) {
                var candidateSwitch = candidateForm.querySelector('[data-opsgate-alert-toggle-button]');
                if (isBusy) {
                    candidateForm.setAttribute('data-opsgate-toggle-busy', '1');
                    candidateForm.classList.add('is-busy');
                    if (candidateSwitch) {
                        candidateSwitch.classList.add('is-busy');
                        candidateSwitch.disabled = true;
                    }
                    return;
                }
                candidateForm.removeAttribute('data-opsgate-toggle-busy');
                candidateForm.classList.remove('is-busy');
                if (candidateSwitch) {
                    candidateSwitch.classList.remove('is-busy');
                    candidateSwitch.disabled = false;
                }
            });
        }

        function submitAlertsRuleToggle(form, requestedEnabled) {
            if (!form) {
                return Promise.resolve(false);
            }
            var switchControl = form.querySelector('[data-opsgate-alert-toggle-button]');
            if (!switchControl || switchControl.disabled || form.getAttribute('data-opsgate-toggle-busy') === '1') {
                return Promise.resolve(false);
            }
            var panel = document.getElementById('opsgate-alerts-live-panel');
            var ajaxUrl = opsgateAjaxEndpoint(
                (panel && panel.getAttribute('data-opsgate-ajax-url')) || form.getAttribute('data-ajax-url')
            );
            var nonce = form.getAttribute('data-ajax-nonce') || '';
            var ruleId = form.getAttribute('data-rule-id') || '';
            var previousEnabled = form.getAttribute('data-current-enabled') === '1';
            var params = new URLSearchParams();
            params.set('action', 'opsgate_notification_rule_toggle');
            params.set('nonce', nonce);
            params.set('rule_id', ruleId);
            params.set('enabled', requestedEnabled ? '1' : '0');

            syncAlertsRuleState(ruleId, requestedEnabled);
            setAlertsRuleBusyState(ruleId, true);

            return fetch(ajaxUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
                body: params.toString()
            })
            .then(function (response) { return response.json(); })
            .then(function (payload) {
                if (!payload || !payload.success || !payload.data) {
                    throw new Error(payload && payload.data && payload.data.message ? payload.data.message : 'Could not update the alert setting.');
                }
                var isEnabled = !!payload.data.is_enabled;
                syncAlertsRuleState(ruleId, isEnabled);
                showInlineStatus('opsgate-alerts-rules-status', payload.data.message || 'Alert setting updated.', 'success');
                return refreshAlertsRuleRowInPlace(ruleId, form);
            })
            .catch(function (error) {
                syncAlertsRuleState(ruleId, previousEnabled);
                showInlineStatus('opsgate-alerts-rules-status', error && error.message ? error.message : 'Could not update the alert setting.', 'error');
                return false;
            })
            .finally(function () {
                setAlertsRuleBusyState(ruleId, false);
            });
        }

        window.OpsGateAlertToggle = {
            handleClick: function (button) {
                if (!button || !button.closest) {
                    return false;
                }
                var form = button.closest('.opsgate-alert-switch-form[data-rule-id]');
                if (!form) {
                    return false;
                }
                var nextEnabled = form.getAttribute('data-current-enabled') !== '1';
                submitAlertsRuleToggle(form, nextEnabled);
                return false;
            }
        };

        function initAlertsPanel(root) {
            root = root || document;
            var panel = root && root.id === 'opsgate-alerts-live-panel'
                ? root
                : (root.querySelector ? root.querySelector('#opsgate-alerts-live-panel') : null);
            if (!panel || panel.getAttribute('data-opsgate-alerts-init') === '1') {
                return;
            }
            panel.setAttribute('data-opsgate-alerts-init', '1');
            var ajaxUrl = opsgateAjaxEndpoint(panel.getAttribute('data-opsgate-ajax-url'));

            var familySelect = panel.querySelector('#opsgate-destination-family');
            var familyValueLabel = panel.querySelector('#opsgate-alerts-destination-value-label');
            var familyValueInput = panel.querySelector('#opsgate-destination-value');
            var familyValueHelp = panel.querySelector('#opsgate-alerts-destination-value-help');
            var familyNote = panel.querySelector('#opsgate-alerts-destination-family-note');

            function syncDestinationFamilyHelp() {
                if (!familySelect) {
                    return;
                }
                var option = familySelect.options[familySelect.selectedIndex];
                if (!option) {
                    return;
                }
                if (familyValueLabel) {
                    familyValueLabel.textContent = option.getAttribute('data-value-label') || 'Destination value';
                }
                if (familyValueInput) {
                    familyValueInput.setAttribute('placeholder', option.getAttribute('data-placeholder') || '');
                }
                if (familyValueHelp) {
                    familyValueHelp.textContent = option.getAttribute('data-help') || '';
                }
                if (familyNote) {
                    var stateLabel = option.getAttribute('data-state-label') || '';
                    var note = option.getAttribute('data-note') || '';
                    familyNote.textContent = [stateLabel, note].filter(Boolean).join(' • ');
                }
            }
            if (familySelect) {
                syncDestinationFamilyHelp();
                familySelect.addEventListener('change', syncDestinationFamilyHelp);
            }

            function destinationStatusTargetId(form) {
                if (!form) {
                    return 'opsgate-alert-destinations-status';
                }
                return form.getAttribute('data-opsgate-status-target') || 'opsgate-alert-destinations-status';
            }

            function destinationFieldErrorMessage(family, key, type, value, isRequired, isUpdate, isSecret) {
                var trimmed = String(value || '').trim();
                    if (!trimmed) {
                        if (!isRequired || (isUpdate && isSecret)) {
                            return '';
                        }
                        if (family === 'email' && key === 'recipient') {
                            return 'Enter a recipient email address before saving this email destination.';
                        }
                        if ((family === 'webhook' || family === 'slack' || family === 'teams' || family === 'discord') && key === 'url') {
                            return 'Enter the webhook URL before saving this destination.';
                        }
                        if (family === 'telegram' && key === 'bot_token') {
                            return 'Enter the Telegram bot token before saving this destination.';
                        }
                        if (family === 'telegram' && key === 'chat_id') {
                            return 'Enter the Telegram chat ID before saving this destination.';
                        }
                        if (family === 'whatsapp' && key === 'recipient') {
                            return 'Enter the WhatsApp recipient before saving this destination.';
                        }
                        if (family === 'sns' && key === 'topic_arn') {
                            return 'Enter the SNS topic ARN before saving this destination.';
                        }
                    return 'Finish the required destination details before saving this route.';
                }

                if (family === 'email' && key === 'recipient') {
                    if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(trimmed)) {
                        return 'Enter a valid recipient email address for this destination.';
                    }
                }

                if (key === 'cc') {
                    var ccItems = trimmed.split(/[\r\n,;]+/).map(function (item) { return item.trim(); }).filter(Boolean);
                    for (var i = 0; i < ccItems.length; i += 1) {
                        if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(ccItems[i])) {
                            return 'One or more CC email addresses are invalid. Use valid comma-separated email addresses.';
                        }
                    }
                }

                if ((type === 'url') || ((family === 'webhook' || family === 'slack' || family === 'teams' || family === 'discord') && key === 'url')) {
                    try {
                        var parsedUrl = new URL(trimmed);
                        if (!/^https?:$/.test(parsedUrl.protocol)) {
                            return 'Enter a valid HTTPS webhook URL before saving this destination.';
                        }
                    } catch (error) {
                        return 'Enter a valid HTTPS webhook URL before saving this destination.';
                    }
                }

                return '';
            }

            function validateDestinationForm(form) {
                if (!form) {
                    return '';
                }
                var familyField = form.querySelector('.opsgate-destination-family-select') || form.querySelector('input[name="destination_family"]');
                var family = familyField ? String(familyField.value || '').trim().toLowerCase() : '';
                var actionField = form.querySelector('input[name="action"]');
                var actionName = actionField ? String(actionField.value || '') : '';
                var isUpdate = actionName === 'opsgate_notification_destination_update';
                var fields = form.querySelectorAll('[data-opsgate-destination-field-key]');
                for (var i = 0; i < fields.length; i += 1) {
                    var field = fields[i];
                    var fieldKey = field.getAttribute('data-opsgate-destination-field-key') || '';
                    var fieldType = field.getAttribute('data-opsgate-destination-field-type') || field.getAttribute('type') || 'text';
                    var fieldRequired = field.getAttribute('data-opsgate-destination-field-required') === '1';
                    var fieldSecret = field.getAttribute('data-opsgate-destination-field-secret') === '1';
                    var fieldFamily = field.getAttribute('data-opsgate-destination-family') || '';
                    var familyGroup = field.closest('[data-family-fields]');
                    if (familyGroup && familyGroup.getAttribute('data-family-fields') !== family) {
                        continue;
                    }
                    if (fieldFamily && fieldFamily !== family) {
                        continue;
                    }
                    var fieldError = destinationFieldErrorMessage(family, fieldKey, fieldType, field.value || '', fieldRequired, isUpdate, fieldSecret);
                    if (fieldError) {
                        return fieldError;
                    }
                }
                return '';
            }

            function wireDestinationFormState(form) {
                if (!form || form.getAttribute('data-opsgate-destination-state-init') === '1') {
                    return;
                }
                form.setAttribute('data-opsgate-destination-state-init', '1');
                var statusId = destinationStatusTargetId(form);
                Array.prototype.slice.call(form.querySelectorAll('input, select, textarea')).forEach(function (field) {
                    field.addEventListener('input', function () {
                        clearInlineStatus(statusId);
                    });
                    field.addEventListener('change', function () {
                        clearInlineStatus(statusId);
                    });
                });
            }

            Array.prototype.slice.call(panel.querySelectorAll('.opsgate-alert-switch-form[data-rule-id]')).forEach(function (form) {
                if (isLegacyAlertsToggleForm(form)) {
                    return;
                }
                if (form.getAttribute('data-opsgate-toggle-init') === '1') {
                    return;
                }
                form.setAttribute('data-opsgate-toggle-init', '1');
                form._opsgateSubmitToggleRequest = function (requestedEnabled) {
                    return submitAlertsRuleToggle(form, requestedEnabled);
                };
                var switchControl = form.querySelector('[data-opsgate-alert-toggle-button]');
                if (!switchControl) {
                    return;
                }
                var renderedEnabled = form.getAttribute('data-rendered-enabled');
                var initialEnabled = renderedEnabled === '1';
                syncAlertsRuleRowState(form, initialEnabled);
                if (switchControl) {
                    switchControl.setAttribute('role', 'switch');
                    switchControl.setAttribute('tabindex', '0');
                    switchControl.setAttribute('aria-checked', initialEnabled ? 'true' : 'false');
                    if (switchControl.getAttribute('data-opsgate-alert-control-init') !== '1') {
                        switchControl.setAttribute('data-opsgate-alert-control-init', '1');
                        switchControl.addEventListener('click', function (event) {
                            event.preventDefault();
                            event.stopPropagation();
                            var nextEnabled = form.getAttribute('data-current-enabled') !== '1';
                            form._opsgateSubmitToggleRequest(nextEnabled);
                        });
                        switchControl.addEventListener('keydown', function (event) {
                            if (event.key !== ' ' && event.key !== 'Enter') {
                                return;
                            }
                            event.preventDefault();
                            event.stopPropagation();
                            var nextEnabled = form.getAttribute('data-current-enabled') !== '1';
                            form._opsgateSubmitToggleRequest(nextEnabled);
                        });
                    }
                }
            });

            Array.prototype.slice.call(panel.querySelectorAll('form[action*="admin-post.php"]')).forEach(function (form) {
                if (form.getAttribute('data-opsgate-alert-form-init') === '1') {
                    return;
                }
                var actionInput = form.querySelector('input[name="action"]');
                if (!actionInput) {
                    return;
                }
                var actionName = actionInput.value || '';
                var ajaxKind = '';
                if (actionName === 'opsgate_notification_rule_create') {
                    ajaxKind = 'rule';
                } else if (actionName === 'opsgate_notification_rule_delete') {
                    ajaxKind = 'rule-delete';
                } else if (actionName.indexOf('opsgate_notification_destination_') === 0) {
                    ajaxKind = 'destination';
                }
                if (!ajaxKind) {
                    return;
                }
                form.setAttribute('data-opsgate-alert-form-init', '1');
                if (ajaxKind === 'destination') {
                    wireDestinationFormState(form);
                }
                form.addEventListener('submit', function (event) {
                    event.preventDefault();
                    event.stopPropagation();
                    var statusId = ajaxKind === 'destination' ? destinationStatusTargetId(form) : 'opsgate-alerts-rules-status';
                    if (ajaxKind === 'rule-delete' && !window.confirm('Remove this alert rule from the live routing table?')) {
                        return;
                    }
                    if (ajaxKind === 'destination' && (actionName === 'opsgate_notification_destination_create' || actionName === 'opsgate_notification_destination_update')) {
                        var validationMessage = validateDestinationForm(form);
                        if (validationMessage) {
                            showInlineStatus(statusId, validationMessage, 'error');
                            return;
                        }
                    }
                    var params = new URLSearchParams(new FormData(form));
                    var nonceField = form.querySelector('input[name="_wpnonce"]');
                    var nonceValue = nonceField ? (nonceField.value || '') : '';
                    var ajaxAction = 'opsgate_notification_destination_mutation';
                    if (ajaxKind === 'rule') {
                        ajaxAction = 'opsgate_notification_rule_create';
                    } else if (ajaxKind === 'rule-delete') {
                        ajaxAction = 'opsgate_notification_rule_delete';
                    }
                    var submitter = event.submitter || form.querySelector('button[type="submit"], input[type="submit"]');
                    var originalSubmitText = submitter ? (submitter.textContent || submitter.value || '') : '';
                    if (submitter) {
                        submitter.disabled = true;
                        if (submitter.tagName === 'BUTTON') {
                            submitter.textContent = actionName === 'opsgate_notification_destination_test' ? 'Queueing…' : (ajaxKind === 'rule-delete' ? 'Removing…' : 'Saving…');
                        } else if ('value' in submitter) {
                            submitter.value = actionName === 'opsgate_notification_destination_test' ? 'Queueing…' : (ajaxKind === 'rule-delete' ? 'Removing…' : 'Saving…');
                        }
                    }
                    params.set('action', ajaxAction);
                    params.set('nonce', nonceValue);
                    if (ajaxKind === 'destination') {
                        params.set('mutation_action', actionName);
                    }
                    fetch(ajaxUrl, {
                        method: 'POST',
                        credentials: 'same-origin',
                        headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
                        body: params.toString()
                    })
                    .then(function (response) { return response.json(); })
                    .then(function (payload) {
                        if (!payload || !payload.success || !payload.data) {
                            throw new Error(payload && payload.data && payload.data.message ? payload.data.message : 'Could not update the alert center.');
                        }
                        return refreshAlertsPanelInPlace().then(function () {
                            showInlineStatus(
                                statusId,
                                payload.data.message || 'Alert center updated.',
                                'success'
                            );
                        });
                    })
                    .catch(function (error) {
                        showInlineStatus(
                            statusId,
                            error && error.message ? error.message : 'Could not update the alert center.',
                            'error'
                        );
                    })
                    .finally(function () {
                        if (!submitter) {
                            return;
                        }
                        submitter.disabled = false;
                        if (submitter.tagName === 'BUTTON') {
                            submitter.textContent = originalSubmitText || 'Save';
                        } else if ('value' in submitter) {
                            submitter.value = originalSubmitText || 'Save';
                        }
                    });
                });
            });
        }

        function safeWorkspaceStep(label, callback) {
            try {
                callback();
            } catch (error) {
                if (window.console && typeof window.console.error === 'function') {
                    window.console.error('OpsGate workspace step failed:', label, error);
                }
            }
        }

        function initializeWorkspace(root) {
            safeWorkspaceStep('transient-statuses', function () {
                initTransientStatuses(root);
            });
            if (!useStableRuntime) {
                safeWorkspaceStep('triage-launch-forms', function () {
                    initTriageLaunchForms(root);
                });
                safeWorkspaceStep('triage-live-panel', function () {
                    initTriageLivePanel(root);
                });
            }
            safeWorkspaceStep('triage-reference-accordion', function () {
                initTriageReferenceAccordion(root);
            });
            if (!useStableRuntime) {
                safeWorkspaceStep('reports-panel', function () {
                    initReportsPanel(root);
                });
                safeWorkspaceStep('reports-viewer', function () {
                    initReportsViewer();
                });
            }
            safeWorkspaceStep('alerts-panel', function () {
                initAlertsPanel(root);
            });
            if (!useStableRuntime) {
                safeWorkspaceStep('workspace-forms', function () {
                    initWorkspaceForms(root);
                });
            }
        }

        window.OpsGateWorkspace = {
            loadWorkspace: loadWorkspace,
            initializeWorkspace: initializeWorkspace,
            normalizeUrl: normalizeOpsGateUrl,
            scrubUrl: scrubWorkspaceUrl
        };

        document.documentElement.setAttribute('data-opsgate-js', '1');
        safeWorkspaceStep('workspace-navigation', function () {
            initWorkspaceNavigation();
        });
        initializeWorkspace(document);
        }

        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', opsgateBoot, { once: true });
        } else {
            opsgateBoot();
        }
    }());

/* --- 2. Alerts: notification-destination create-form family toggler. --- */
                                        (function() {
                                            var forms = document.querySelectorAll('[data-opsgate-destination-form="create"]');
                                            forms.forEach(function(form) {
                                                var select = form.querySelector('.opsgate-destination-family-select');
                                                var note = form.querySelector('.opsgate-alerts-destination-family-note');
                                                var help = form.querySelector('.opsgate-alerts-form-field-wide .opsgate-alerts-detail-meta');
                                                var guidance = form.querySelector('.opsgate-alerts-destination-family-guidance');
                                                var groups = form.querySelectorAll('[data-family-fields]');
                                                if (!select) {
                                                    return;
                                                }
                                                var sync = function() {
                                                    var selected = select.value || '';
                                                    groups.forEach(function(group) {
                                                        var isActiveFamily = group.getAttribute('data-family-fields') === selected;
                                                        group.hidden = !isActiveFamily;
                                                        Array.prototype.slice.call(group.querySelectorAll('input, select, textarea')).forEach(function(field) {
                                                            field.disabled = !isActiveFamily;
                                                        });
                                                    });
                                                    if (note) {
                                                        var option = select.options[select.selectedIndex];
                                                        var state = option ? (option.getAttribute('data-state-label') || '') : '';
                                                        var detail = option ? (option.getAttribute('data-note') || '') : '';
                                                        note.textContent = [state, detail].filter(Boolean).join(' • ');
                                                    }
                                                    if (help) {
                                                        var selectedHelp = select.options[select.selectedIndex] ? (select.options[select.selectedIndex].getAttribute('data-help') || '') : '';
                                                        help.textContent = selectedHelp;
                                                    }
                                                    if (guidance) {
                                                        var selectedGuidance = select.options[select.selectedIndex] ? (select.options[select.selectedIndex].getAttribute('data-guidance') || '') : '';
                                                        guidance.textContent = selectedGuidance;
                                                    }
                                                };
                                                select.addEventListener('change', sync);
                                                sync();
                                            });
                                        })();

/* --- 3. Settings: tab section reveal and settings-page interactions. --- */
                (function () {
                    var settingsRoot = document.querySelector('.opsgate-admin-tab-settings');
                    if (!settingsRoot) {
                        return;
                    }

                    var requestedSection = '';
                    try {
                        requestedSection = new URLSearchParams(window.location.search).get('section') || '';
                    } catch (error) {
                        requestedSection = '';
                    }
                    if (requestedSection === 'site-configuration') {
                        var siteConfigSection = document.getElementById('opsgate-site-configuration-section');
                        if (siteConfigSection && typeof siteConfigSection.scrollIntoView === 'function') {
                            siteConfigSection.scrollIntoView({ behavior: 'smooth', block: 'start' });
                        }
                    }
                    if (requestedSection === 'site-configuration') {
                        var requestedPanel = '';
                        try {
                            requestedPanel = new URLSearchParams(window.location.search).get('panel') || '';
                        } catch (error) {
                            requestedPanel = '';
                        }
                        if (requestedPanel === 'pairing-material' || requestedPanel === 'pairing_material') {
                            var supportDetail = document.getElementById('opsgate-settings-support-detail');
                            if (supportDetail) {
                                supportDetail.open = true;
                            }
                            var pairingPanel = document.getElementById('opsgate-pairing-material-panel');
                            if (pairingPanel && typeof pairingPanel.scrollIntoView === 'function') {
                                pairingPanel.scrollIntoView({ behavior: 'smooth', block: 'start' });
                            }
                        }
                    }

                    function captureFormState(form) {
                        var state = {};
                        if (!form) {
                            return JSON.stringify(state);
                        }
                        var fields = form.querySelectorAll('input[name], select[name], textarea[name]');
                        fields.forEach(function (field) {
                            if (field.type === 'submit') {
                                return;
                            }
                            if (field.type === 'checkbox') {
                                state[field.name] = field.checked ? '1' : '0';
                                return;
                            }
                            state[field.name] = field.value;
                        });
                        return JSON.stringify(state);
                    }

                    function resetFormToRenderedState(form) {
                        if (!form) {
                            return;
                        }
                        form.querySelectorAll('input[name], select[name], textarea[name]').forEach(function (field) {
                            if (field.type === 'submit') {
                                return;
                            }
                            if (field.tagName === 'SELECT') {
                                Array.prototype.slice.call(field.options || []).forEach(function (option) {
                                    option.selected = !!option.defaultSelected;
                                });
                                return;
                            }
                            if (field.type === 'checkbox' || field.type === 'radio') {
                                field.checked = !!field.defaultChecked;
                                return;
                            }
                            field.value = field.defaultValue;
                        });
                    }

                    function syncScheduleModeFields(form) {
                        var modeField = form.querySelector('[name="opsgate_schedules[portfolio_triage][mode]"]');
                        var dowField = form.querySelector('[name="opsgate_schedules[portfolio_triage][dow]"]');
                        var domField = form.querySelector('[name="opsgate_schedules[portfolio_triage][dom]"]');
                        var toggleField = form.querySelector('[name="opsgate_scheduling_enabled"]');
                        if (!modeField) {
                            return;
                        }
                        var mode = modeField.value || 'off';
                        if (toggleField && mode === 'off') {
                            toggleField.checked = false;
                        }
                        if (dowField) {
                            dowField.disabled = mode !== 'weekly' || form.dataset.editable !== '1';
                            if (mode !== 'weekly') {
                                dowField.value = '';
                            }
                        }
                        if (domField) {
                            domField.disabled = mode !== 'monthly' || form.dataset.editable !== '1';
                            if (mode !== 'monthly') {
                                domField.value = '';
                            }
                        }
                    }

                    function scheduleFormIsValid(form) {
                        var modeField = form.querySelector('[name="opsgate_schedules[portfolio_triage][mode]"]');
                        var timeField = form.querySelector('[name="opsgate_schedules[portfolio_triage][time]"]');
                        var dowField = form.querySelector('[name="opsgate_schedules[portfolio_triage][dow]"]');
                        var domField = form.querySelector('[name="opsgate_schedules[portfolio_triage][dom]"]');
                        var mode = modeField ? (modeField.value || 'off') : 'off';
                        var time = timeField ? (timeField.value || '') : '';

                        if (mode !== 'off' && !/^\d{2}:\d{2}$/.test(time)) {
                            return false;
                        }
                        if (mode === 'weekly' && dowField && !dowField.value) {
                            return false;
                        }
                        if (mode === 'monthly' && domField) {
                            var dom = parseInt(domField.value || '', 10);
                            if (!dom || dom < 1 || dom > 31) {
                                return false;
                            }
                        }
                        return true;
                    }

                    function firstEnabledScheduleMode(modeField) {
                        if (!modeField || !modeField.options) {
                            return 'daily';
                        }
                        for (var i = 0; i < modeField.options.length; i += 1) {
                            var candidate = modeField.options[i];
                            if (candidate && candidate.value && candidate.value !== 'off' && !candidate.disabled) {
                                return candidate.value;
                            }
                        }
                        return 'daily';
                    }

                    function scheduleModeLabel(mode) {
                        if (mode === 'daily') {
                            return 'Daily';
                        }
                        if (mode === 'weekly') {
                            return 'Weekly';
                        }
                        if (mode === 'monthly') {
                            return 'Monthly';
                        }
                        return 'Automation off';
                    }

                    function scheduleCurrentLabel(form, enabled) {
                        var modeField = form.querySelector('[name="opsgate_schedules[portfolio_triage][mode]"]');
                        var timeField = form.querySelector('[name="opsgate_schedules[portfolio_triage][time]"]');
                        var dowField = form.querySelector('[name="opsgate_schedules[portfolio_triage][dow]"]');
                        var domField = form.querySelector('[name="opsgate_schedules[portfolio_triage][dom]"]');
                        var mode = modeField ? (modeField.value || 'off') : 'off';
                        var time = timeField ? (timeField.value || '') : '';
                        if (!enabled || mode === 'off') {
                            return 'Automation off';
                        }
                        if (mode === 'weekly' && dowField && dowField.options[dowField.selectedIndex]) {
                            return 'Weekly on ' + dowField.options[dowField.selectedIndex].text + (time ? ' at ' + time : '');
                        }
                        if (mode === 'monthly') {
                            return 'Monthly on day ' + ((domField && domField.value) ? domField.value : '—') + (time ? ' at ' + time : '');
                        }
                        return scheduleModeLabel(mode) + (time ? ' at ' + time : '');
                    }

                    function wireDirtyForm(form, submitButton, options) {
                        if (!form || !submitButton) {
                            return;
                        }
                        if (options && typeof options.beforeState === 'function') {
                            options.beforeState(form);
                        }
                        var initialState = captureFormState(form);
                        function update() {
                            if (options && typeof options.beforeState === 'function') {
                                options.beforeState(form);
                            }
                            var dirty = captureFormState(form) !== initialState;
                            var valid = !options || typeof options.validate !== 'function' ? true : options.validate(form);
                            var editable = form.dataset.editable !== '0';
                            submitButton.disabled = !editable || !dirty || !valid;
                            submitButton.classList.toggle('is-dirty', editable && dirty && valid);
                            form.classList.toggle('is-dirty', editable && dirty);
                            if (options && typeof options.syncUi === 'function') {
                                options.syncUi(form, dirty, valid, editable);
                            }
                        }
                        form.querySelectorAll('input, select, textarea').forEach(function (field) {
                            field.addEventListener('input', update);
                            field.addEventListener('change', update);
                        });
                        update();
                    }

                    var scheduleForm = document.getElementById('opsgate-schedule-form');
                    var scheduleButton = document.getElementById('opsgate-save-schedule');
                    resetFormToRenderedState(scheduleForm);
                    if (scheduleForm) {
                        var scheduleModeField = scheduleForm.querySelector('[name="opsgate_schedules[portfolio_triage][mode]"]');
                        var scheduleToggleField = document.getElementById('opsgate-scheduling-enabled');
                        if (scheduleModeField && scheduleToggleField) {
                            scheduleModeField.addEventListener('change', function () {
                                if ((scheduleModeField.value || 'off') === 'off') {
                                    scheduleToggleField.checked = false;
                                } else {
                                    scheduleModeField.dataset.lastLiveMode = scheduleModeField.value;
                                }
                            });
                            scheduleToggleField.addEventListener('change', function () {
                                if (scheduleToggleField.checked && (scheduleModeField.value || 'off') === 'off') {
                                    scheduleModeField.value = scheduleModeField.dataset.lastLiveMode || firstEnabledScheduleMode(scheduleModeField);
                                }
                            });
                        }
                    }
                    wireDirtyForm(scheduleForm, scheduleButton, {
                        beforeState: syncScheduleModeFields,
                        validate: scheduleFormIsValid,
                        syncUi: function (form, dirty, valid, editable) {
                            var currentScheduleLabel = document.getElementById('opsgate-current-schedule-label');
                            var scheduleState = document.getElementById('opsgate-schedule-automation-state');
                            var schedulePill = document.getElementById('opsgate-schedule-automation-pill');
                            var scheduleHeroCopy = document.getElementById('opsgate-schedule-hero-copy');
                            var scheduleMode = form.querySelector('[name="opsgate_schedules[portfolio_triage][mode]"]');
                            var scheduleToggle = document.getElementById('opsgate-scheduling-enabled');
                            var scheduleNote = document.getElementById('opsgate-schedule-save-note');
                            var enabled = !!(scheduleToggle && scheduleToggle.checked && scheduleMode && scheduleMode.value !== 'off');
                            var modeLabel = scheduleMode && scheduleMode.value ? scheduleMode.value : 'off';
                            if (scheduleState) {
                                scheduleState.textContent = enabled ? 'Enabled' : 'Disabled';
                            }
                            if (currentScheduleLabel) {
                                currentScheduleLabel.textContent = scheduleCurrentLabel(form, enabled);
                            }
                            if (schedulePill) {
                                schedulePill.textContent = enabled ? 'Enabled' : 'Disabled';
                                schedulePill.classList.toggle('opsgate-overview-pill-soft-good', enabled);
                                schedulePill.classList.toggle('opsgate-overview-pill-soft-warn', !enabled);
                            }
                            if (scheduleHeroCopy) {
                                if (!editable) {
                                    scheduleHeroCopy.textContent = 'Schedule changes are locked for the current package or site state.';
                                } else if (dirty && valid) {
                                    scheduleHeroCopy.textContent = enabled
                                        ? 'Pending change: automated checks will run on the selected cadence after you save.'
                                        : 'Pending change: automated checks will stay off after you save.';
                                } else if (dirty && !valid) {
                                    scheduleHeroCopy.textContent = 'Finish the required schedule details before saving this change.';
                                } else {
                                    scheduleHeroCopy.textContent = enabled
                                        ? 'Managed schedule is currently enabled for this site.'
                                        : 'Managed schedule is currently disabled for this site.';
                                }
                            }
                            if (scheduleNote) {
                                if (!editable) {
                                    scheduleNote.textContent = 'Schedule controls are read-only on the current package or site state.';
                                } else if (dirty && !valid) {
                                    scheduleNote.textContent = modeLabel === 'weekly'
                                        ? 'Choose a day of week before saving the updated schedule.'
                                        : (modeLabel === 'monthly'
                                            ? 'Choose a day of month between 1 and 31 before saving the updated schedule.'
                                            : 'Enter a valid run time before saving the updated schedule.');
                                } else if (dirty) {
                                    scheduleNote.textContent = enabled
                                        ? 'Unsaved change: save to update your OpsGate schedule and next due calculation.'
                                        : 'Unsaved change: save to turn automation off in your OpsGate account.';
                                } else {
                                    scheduleNote.textContent = enabled
                                        ? 'Changes are saved to your OpsGate account.'
                                        : 'Automation is off. Save to store the updated schedule in your OpsGate account.';
                                }
                            }
                        }
                    });

                    var siteConfigForm = document.getElementById('opsgate-site-config-form');
                    var siteConfigButton = document.getElementById('opsgate-save-site-config');
                    resetFormToRenderedState(siteConfigForm);
                    wireDirtyForm(siteConfigForm, siteConfigButton, {
                        validate: function (form) {
                            return typeof form.checkValidity === 'function' ? form.checkValidity() : true;
                        },
                        syncUi: function (form, dirty, valid, editable) {
                            var activityCheckbox = document.getElementById('opsgate-telemetry-enabled');
                            var activityState = document.getElementById('opsgate-activity-dashboard-state');
                            var activityChip = document.getElementById('opsgate-activity-dashboard-chip');
                            var activityCopy = document.getElementById('opsgate-activity-dashboard-copy');
                            var siteConfigNote = document.getElementById('opsgate-site-config-save-note');
                            var enabled = !!(activityCheckbox && activityCheckbox.checked);
                            if (activityState) {
                                activityState.textContent = enabled ? 'Enabled' : 'Disabled';
                            }
                            if (activityChip) {
                                activityChip.textContent = enabled ? 'Enabled' : 'Disabled';
                                activityChip.classList.toggle('opsgate-alerts-status-chip-good', enabled);
                                activityChip.classList.toggle('opsgate-alerts-status-chip-neutral', !enabled);
                            }
                            if (activityCopy) {
                                activityCopy.textContent = enabled
                                    ? 'Local activity log records what ran, what reports were generated, and what alerts were delivered.'
                                    : 'Local activity logging is turned off for this installation.';
                            }
                            if (siteConfigNote) {
                                if (!editable) {
                                    siteConfigNote.textContent = 'This settings surface is currently read-only.';
                                } else if (dirty && !valid) {
                                    siteConfigNote.textContent = 'Complete the required site identity fields before saving.';
                                } else if (dirty) {
                                    siteConfigNote.textContent = enabled
                                        ? 'Unsaved change: save to store the updated local activity preference and site configuration.'
                                        : 'Unsaved change: save to turn local activity off and store the updated site configuration.';
                                } else {
                                    siteConfigNote.textContent = 'Changes are saved to your OpsGate account and this site\'s local settings.';
                                }
                            }
                        }
                    });

                    var supportExportButton = document.getElementById('opsgate-support-export-button');
                    var supportExportStatus = document.getElementById('opsgate-support-export-status');
                    if (supportExportButton && supportExportStatus) {
                        supportExportButton.addEventListener('click', function () {
                            supportExportStatus.textContent = 'Preparing support export… your ZIP download will start if the export is available.';
                        });
                    }

                    // Settings sub-tab switching
                    (function () {
                        var navBtns = document.querySelectorAll('.opsgate-settings-subnav-btn');
                        var panels  = document.querySelectorAll('[data-og-settings-panel]');
                        if (!navBtns.length || !panels.length) { return; }

                        function activateTab(tabKey) {
                            navBtns.forEach(function (btn) {
                                var active = btn.getAttribute('data-og-settings-tab') === tabKey;
                                btn.classList.toggle('is-active', active);
                                btn.setAttribute('aria-selected', active ? 'true' : 'false');
                            });
                            panels.forEach(function (panel) {
                                panel.style.display = panel.getAttribute('data-og-settings-panel') === tabKey ? '' : 'none';
                            });
                        }

                        // Default: show schedule, hide others
                        var defaultTab = 'schedule';
                        // If URL has section=site-configuration, open the site tab
                        try {
                            var urlSection = new URLSearchParams(window.location.search).get('section') || '';
                            if (urlSection === 'site-configuration') { defaultTab = 'site'; }
                        } catch (e) {}

                        activateTab(defaultTab);

                        navBtns.forEach(function (btn) {
                            btn.addEventListener('click', function () {
                                activateTab(btn.getAttribute('data-og-settings-tab'));
                            });
                        });
                    }());
                }());

/* --- 4. Declarative interaction handlers (replaces inline onclick/onsubmit). --- */
/*
 * WordPress.org requires behaviour to live in enqueued JavaScript, not in inline
 * HTML event attributes. These delegated listeners implement the three patterns
 * that previously used onclick/onsubmit, driven entirely by data attributes that
 * PHP renders:
 *
 *   data-og-confirm="message"        confirm before following a link / submitting a form
 *   data-og-copy-target="element-id" copy that element's value to the clipboard
 *   data-og-click-proxy="selector"   forward the click to another control
 *
 * Delegation is used so markup rendered after load is covered without rebinding.
 */
(function () {
    if (typeof document === 'undefined' || document.documentElement.getAttribute('data-opsgate-interactions') === '1') {
        return;
    }
    document.documentElement.setAttribute('data-opsgate-interactions', '1');

    // Confirm before submitting a form that carries data-og-confirm.
    document.addEventListener('submit', function (event) {
        var form = event.target && event.target.closest ? event.target.closest('[data-og-confirm]') : null;
        if (!form || form.tagName !== 'FORM') { return; }
        if (!window.confirm(form.getAttribute('data-og-confirm') || '')) {
            event.preventDefault();
        }
    });

    document.addEventListener('click', function (event) {
        var node = event.target && event.target.closest ? event.target : null;
        if (!node) { return; }

        // Confirm before following a link that carries data-og-confirm.
        var confirmEl = node.closest('a[data-og-confirm], button[data-og-confirm]');
        if (confirmEl) {
            if (!window.confirm(confirmEl.getAttribute('data-og-confirm') || '')) {
                event.preventDefault();
                return;
            }
        }

        // Copy a field's value to the clipboard.
        var copyBtn = node.closest('[data-og-copy-target]');
        if (copyBtn) {
            var target = document.getElementById(copyBtn.getAttribute('data-og-copy-target') || '');
            if (target) {
                event.preventDefault();
                var copied = false;
                try {
                    if (typeof target.select === 'function') { target.select(); }
                    copied = document.execCommand ? document.execCommand('copy') : false;
                } catch (copyError) {
                    copied = false;
                }
                if (!copied && navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
                    navigator.clipboard.writeText(target.value || target.textContent || '');
                    copied = true;
                }
                if (copied) { copyBtn.textContent = 'Copied'; }
            }
            return;
        }

        // Forward the click to another control.
        var proxyBtn = node.closest('[data-og-click-proxy]');
        if (proxyBtn) {
            var proxyTarget = document.querySelector(proxyBtn.getAttribute('data-og-click-proxy') || '');
            if (proxyTarget) {
                event.preventDefault();
                proxyTarget.click();
            }
        }
    });
}());
