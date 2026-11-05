jQuery(document).ready(function ($) {
    var $scanBtn         = $('#livid-scan-btn');
    var $rescanBtn       = $('#livid-rescan-btn');
    var $migrateBtn      = $('#livid-migrate-btn');
    var $resumeBtn       = $('#livid-resume-btn');
    var $cancelBtn       = $('#livid-cancel-btn');
    var $loading         = $('#livid-loading');
    var $loadingText     = $('#livid-loading-text');
    var $scanResults     = $('#livid-scan-results');
    var $progressSection = $('.livid-progress-section');
    var $migrationComplete  = $('#livid-migration-complete');
    var $resultsRescanBtn   = $('#livid-results-rescan-btn');
    var $scanResultsToolbar = $('#livid-scan-results-toolbar');
    var $continueActions    = $('#livid-continue-actions');
    var $continueText       = $('#livid-continue-text');
    var $continueBtn        = $('#livid-continue-btn');
    var $skipPageBtn        = $('#livid-skip-page-btn');
    var $v1FallbackBtn      = $('#livid-v1-fallback-btn');

    var readRunIdFromPage = function () {
        var id = ( $progressSection.attr('data-run-id') || '' ).trim();
        return id ? id : null;
    };
    var currentRunId   = readRunIdFromPage();
    var pollTimer      = null;
    var pollingMigration = false;

    // Large scans are handed to Livid one manifest page ("batch") at a time.
    // The popup window is reused between pages so the browser's popup blocker
    // isn't consulted again; if it is blocked anyway, the Continue button
    // gives the user a click to open it from.
    var popupWin       = null;
    var flowActive     = false;
    var pageState      = { page_count: 0, pages_done: 0, next_page: null };

    if (currentRunId && $progressSection.length) {
        var resumeStatus = $progressSection.data('run-status');
        if (resumeStatus === 'scanning') {
            pollScanProgress(currentRunId);
        } else if (resumeStatus === 'migrating') {
            pollMigrationProgress(currentRunId);
        } else if (resumeStatus === 'awaiting_selection') {
            fetchScanResults(currentRunId);
        }
    }

    // ── Buttons ───────────────────────────────────────────────────────

    $scanBtn.on('click', function () {
        showLoading('Looking for Vimeo…');
        clearPoll();
        $scanResults.hide();
        $scanResultsToolbar.hide();
        $migrationComplete.hide();
        hideError();

        $.post(livid_admin.ajax_url, {
            action: 'livid_start_scan',
            nonce: livid_admin.nonce,
            acf_fields: $('#livid-acf-fields').is(':checked') ? '1' : '0',
            bare_ids: $('#livid-acf-bare-ids').is(':checked') ? '1' : '0'
        })
        .done(function (response) {
            if (response.success) {
                currentRunId = response.data.run_id;
                $progressSection.attr( 'data-run-id', currentRunId );
                $progressSection.attr( 'data-run-status', 'scanning' );
                hideLoading();
                pollScanProgress(currentRunId);
            } else {
                hideLoading();
                showError('Search didn\'t work: ' + (response.data.message || 'Please try again.'));
            }
        })
        .fail(function () {
            hideLoading();
            showError('We couldn\'t reach the site. Check your connection and try again.');
        });
    });

    $('#livid-acf-fields').on('change', function () {
        $('#livid-acf-warning').toggle(this.checked);
        if (!this.checked) {
            $('#livid-acf-bare-ids').prop('checked', false);
        }
    });

    $rescanBtn.on('click', function () {
        $migrationComplete.hide();
        $scanResults.hide();
        $scanResultsToolbar.hide();
        $scanBtn.trigger('click');
    });

    $cancelBtn.on('click', function () {
        if (!currentRunId) return;
        if (!confirm('Stop this? You can start a new search later.')) return;

        $.post(livid_admin.ajax_url, {
            action: 'livid_cancel_migration',
            nonce: livid_admin.nonce,
            run_id: currentRunId
        })
        .done(function () {
            clearPoll();
            resetPaging();
            currentRunId = null;
            $progressSection.removeAttr( 'data-run-id' );
            $progressSection.attr( 'data-run-status', '' );
            hideProgressBar();
            $scanResults.hide();
            $migrationComplete.hide();
            $('.livid-pre-migration').show();
        });
    });

    $migrateBtn.on('click', function () {
        if (!currentRunId) {
            showError('Run a search first, then use this button.');
            return;
        }
        $v1FallbackBtn.hide();
        startV2Flow();
    });

    // Explicit restart on the original popup when the Livid deployment does
    // not serve the V2 route yet. Never used to downgrade mid-transfer.
    $v1FallbackBtn.on('click', function () {
        if (!currentRunId) return;
        $v1FallbackBtn.hide();
        teardownV2();
        startMigrationFlow(false);
    });

    $continueBtn.on('click', function () {
        if (!currentRunId) return;
        hideContinueActions();
        startMigrationFlow(false);
    });

    $skipPageBtn.on('click', function () {
        if (!currentRunId || pageState.next_page === null || pageState.next_page === undefined) return;
        if (!window.confirm('Skip this batch? Its video placements stay unchanged. You can find them again with a new search later.')) return;
        hideContinueActions();
        showLoading('Skipping…');
        $.post(livid_admin.ajax_url, {
            action: 'livid_skip_page',
            nonce: livid_admin.nonce,
            run_id: currentRunId,
            page: pageState.next_page
        })
        .done(function (response) {
            hideLoading();
            if (!response.success) {
                showError((response.data && response.data.message) || 'We couldn\'t skip that batch. Try again.');
                showContinueActions();
                return;
            }
            updatePageState(response.data);
            if (hasNextPage()) {
                startMigrationFlow(false);
            } else if (!pollingMigration) {
                pollMigrationProgress(currentRunId);
            }
        })
        .fail(function () {
            hideLoading();
            showError('We couldn\'t reach the site. Try again.');
            showContinueActions();
        });
    });

    $resumeBtn.on('click', function () {
        startMigrationFlow(true);
    });

    $resultsRescanBtn.on('click', function () {
        if (!window.confirm('This starts a new search. The list you see will be replaced.')) {
            return;
        }
        hideError();
        var rid = currentRunId || readRunIdFromPage();
        if (!rid) {
            $scanResults.hide();
            $scanResultsToolbar.hide();
            $scanBtn.trigger('click');
            return;
        }
        showLoading('Getting ready…');
        $.post(livid_admin.ajax_url, {
            action: 'livid_cancel_migration',
            nonce: livid_admin.nonce,
            run_id: rid
        })
            .done(function (response) {
                if (!response || !response.success) {
                    hideLoading();
                    showError(
                        (response && response.data && response.data.message) || 'We couldn\'t reset. Try again or refresh the page.'
                    );
                    return;
                }
                clearPoll();
                resetPaging();
                currentRunId = null;
                $progressSection.removeAttr('data-run-id');
                $progressSection.attr('data-run-status', '');
                hideProgressBar();
                $migrationComplete.hide();
                hideLoading();
                $scanResults.hide();
                $scanResultsToolbar.hide();
                $scanBtn.trigger('click');
            })
            .fail(function () {
                hideLoading();
                showError('We couldn\'t reach the site. Try again.');
            });
    });

    // ── Scan polling ──────────────────────────────────────────────────

    function pollScanProgress(runId) {
        showProgressBar('Searching your posts and pages…', 0);

        pollTimer = setInterval(function () {
            $.get(livid_admin.ajax_url, {
                action: 'livid_scan_progress',
                nonce: livid_admin.nonce,
                run_id: runId
            })
            .done(function (response) {
                if (!response.success) return;
                var d = response.data;

                if (d.total > 0) {
                    var pct = Math.round((d.complete / d.total) * 100);
                    updateProgressBar('Searching… ' + d.complete + '/' + d.total + ' steps', pct);
                }

                if (d.status === 'awaiting_selection') {
                    clearPoll();
                    fetchScanResults(runId);
                } else if (d.status === 'cancelled') {
                    clearPoll();
                    hideProgressBar();
                    $scanResults.hide();
                    $migrationComplete.hide();
                    $progressSection.removeAttr( 'data-run-id' );
                    $progressSection.attr( 'data-run-status', '' );
                    currentRunId = null;
                    $('.livid-pre-migration').show();
                }
            });
        }, 2000);
    }

    function fetchScanResults(runId) {
        clearPoll();
        hideProgressBar();
        $migrationComplete.hide();
        showLoading('Loading results…');

        $.get(livid_admin.ajax_url, {
            action: 'livid_scan_results',
            nonce: livid_admin.nonce,
            run_id: runId
        })
        .done(function (response) {
            hideLoading();
            if (response.success) {
                displayScanResults(response.data, runId);
            } else {
                showError('We couldn\'t load the results. Try refreshing the page.');
            }
        })
        .fail(function () {
            hideLoading();
            showError('We couldn\'t load the results. Try refreshing the page.');
        });
    }

    // ── Migration polling ─────────────────────────────────────────────

    function pollMigrationProgress(runId) {
        clearPoll();
        pollingMigration = true;
        showProgressBar('Swapping in Livid…', 0);

        pollTimer = setInterval(function () {
            $.get(livid_admin.ajax_url, {
                action: 'livid_migration_progress',
                nonce: livid_admin.nonce,
                run_id: runId
            })
            .done(function (response) {
                if (!response.success) return;
                var d = response.data;
                updatePageState(d);

                if (hasNextPage() && !flowActive) {
                    showContinueActions();
                } else if (!hasNextPage()) {
                    hideContinueActions();
                }

                if (d.total > 0) {
                    var processed = d.complete + d.failed;
                    var pct = Math.round((processed / d.total) * 100);
                    updateProgressBar(
                        'Updating video placements… ' + processed + '/' + d.total +
                        (d.failed > 0 ? ' (' + d.failed + ' need attention)' : ''),
                        pct
                    );
                }

                if (d.status === 'complete') {
                    clearPoll();
                    hideContinueActions();
                    hideProgressBar();
                    showMigrationComplete(d);
                } else if (d.status === 'cancelled') {
                    clearPoll();
                    resetPaging();
                    hideProgressBar();
                    $scanResults.hide();
                    $migrationComplete.hide();
                    $progressSection.removeAttr( 'data-run-id' );
                    $progressSection.attr( 'data-run-status', '' );
                    currentRunId = null;
                    $('.livid-pre-migration').show();
                }
            });
        }, 2000);
    }

    // ── Paging helpers ────────────────────────────────────────────────

    function updatePageState(d) {
        if (!d) return;
        if (typeof d.page_count === 'number') pageState.page_count = d.page_count;
        if (typeof d.pages_done === 'number') pageState.pages_done = d.pages_done;
        if (d.next_page === null || typeof d.next_page === 'number') pageState.next_page = d.next_page;
    }

    function hasNextPage() {
        return pageState.next_page !== null && pageState.next_page !== undefined;
    }

    function batchLabel(page) {
        if (pageState.page_count <= 1) return '';
        return ' (batch ' + (page + 1) + ' of ' + pageState.page_count + ')';
    }

    function showContinueActions() {
        if (!hasNextPage()) return;
        var remaining = pageState.page_count - pageState.pages_done;
        $continueText.text(
            remaining + (remaining === 1 ? ' batch' : ' batches') +
            ' of video placements still ' + (remaining === 1 ? 'needs' : 'need') +
            ' to be chosen in Livid' + batchLabel(pageState.next_page) + '.'
        );
        $continueActions.show();
    }

    function hideContinueActions() {
        $continueActions.hide();
    }

    function resetPaging() {
        pageState = { page_count: 0, pages_done: 0, next_page: null };
        flowActive = false;
        pollingMigration = false;
        hideContinueActions();
        teardownV2();
        closePopup();
    }

    function closePopup() {
        if (popupWin && !popupWin.closed) {
            try { popupWin.close(); } catch (e) { /* cross-origin close is still allowed for openers */ }
        }
        popupWin = null;
    }

    // ── V2 Coordinator: popup-owned review, plugin-owned staging ──────
    //
    // The V2 popup (/x-site-migration-v2) keeps the whole scan in memory.
    // This side feeds it manifest pages on request, then receives the
    // confirmed selection back in pages. Each selection page is POSTed to
    // WordPress and acknowledged to the popup only after the server says it
    // is stored. Closing either window before the final page loses the
    // popup's state; the user reopens and confirms again. State never mixes
    // between transfers: the server discards an unfinished one when a new
    // transfer id arrives.

    var v2 = null;

    function startV2Flow() {
        hideError();
        hideContinueActions();
        $scanResults.hide();
        showLoading('Opening Livid…');

        $.post(livid_admin.ajax_url, {
            action: 'livid_v2_scan_info',
            nonce: livid_admin.nonce,
            run_id: currentRunId
        })
        .done(function (response) {
            if (!response.success) {
                hideLoading();
                $scanResults.show();
                showError((response.data && response.data.message) || 'Couldn\'t get ready. Please try again.');
                return;
            }
            openV2Popup(response.data);
        })
        .fail(function (xhr, textStatus) {
            hideLoading();
            $scanResults.show();
            showError(requestError(xhr, textStatus));
        });
    }

    function openV2Popup(info) {
        var messageNonce = crypto.randomUUID();
        var popupUrl = info.popup_v2_url +
            '?openerOrigin=' + encodeURIComponent(window.location.origin) +
            '&messageNonce=' + encodeURIComponent(messageNonce);

        var popup = window.open(popupUrl, 'livid_migrate', 'width=800,height=700');
        if (!popup) {
            hideLoading();
            $scanResults.show();
            showError('Popup was blocked. Please allow popups for this site and try again.');
            return;
        }

        popupWin   = popup;
        flowActive = true;

        v2 = {
            info: info,
            popup: popup,
            origin: new URL(info.popup_v2_url).origin,
            nonce: messageNonce,
            scanId: info.scan_id,
            started: false,
            transferId: null,
            finalAcked: false,
            closeWatcher: null,
            readyTimer: null,
            busy: false
        };

        window.addEventListener('message', onV2Message);

        v2.closeWatcher = setInterval(function () {
            if (v2 && v2.popup.closed) {
                onV2PopupClosed();
            }
        }, 500);

        // No ready message may mean the user is still signing in, or that
        // this Livid deployment has no V2 route. Neither is a reason to
        // silently downgrade: after a while, offer the classic flow.
        v2.readyTimer = setTimeout(function () {
            if (v2 && !v2.started) {
                showV2Fallback('Livid hasn\'t answered yet. If you\'re signing in, finish that in the Livid window. If it shows an error, use the classic flow instead.');
            }
        }, 45000);

        showLoading('Waiting for Livid… sign in there if asked.');
    }

    function onV2Message(event) {
        if (!v2) return;
        if (event.source !== v2.popup) return;
        if (event.origin !== v2.origin) return;
        var d = event.data;
        if (!d || typeof d !== 'object' || d.nonce !== v2.nonce) return;

        if (d.type === 'livid_popup_ready') {
            if (v2.started) return;
            if (!Array.isArray(d.protocolVersions) || d.protocolVersions.indexOf(2) === -1) {
                showV2Fallback('This Livid version doesn\'t support the new migration flow yet. Use the classic flow instead.');
                return;
            }
            v2.started = true;
            clearTimeout(v2.readyTimer);
            postToV2({
                type: 'livid_manifest_start',
                protocolVersion: 2,
                scanId: v2.scanId,
                sourcePlatform: 'wordpress',
                siteIdentifier: v2.info.site_identifier,
                totalItems: v2.info.total_items,
                sourceContext: { displayName: v2.info.display_name },
                pluginVersion: v2.info.plugin_version
            });
            showLoading('Sending your scan to Livid…');
            return;
        }

        if (d.protocolVersion !== 2 || d.scanId !== v2.scanId) return;

        if (d.type === 'livid_manifest_page_request') {
            serveV2ManifestPage(d, 0);
            return;
        }

        if (d.type === 'livid_selection_page') {
            receiveV2SelectionPage(d);
        }
    }

    function serveV2ManifestPage(request, attempt) {
        if (!v2 || typeof request.page !== 'number') return;
        showLoading('Sending your scan to Livid… (page ' + (request.page + 1) + ')');

        $.get(livid_admin.ajax_url, {
            action: 'livid_v2_manifest_page',
            nonce: livid_admin.nonce,
            run_id: currentRunId,
            page: request.page,
            max_items: request.maxItems,
            max_bytes: request.maxBytes
        })
        .done(function (response) {
            if (!v2) return;
            if (!response.success) {
                showError('We couldn\'t prepare page ' + (request.page + 1) + ' for Livid: ' + ((response.data && response.data.message) || 'unknown error'));
                return;
            }
            postToV2({
                type: 'livid_manifest_page',
                protocolVersion: 2,
                scanId: v2.scanId,
                page: request.page,
                items: response.data.items
            });
        })
        .fail(function (xhr, textStatus) {
            if (!v2) return;
            if (attempt < 3) {
                setTimeout(function () { serveV2ManifestPage(request, attempt + 1); }, 2000 * (attempt + 1));
                return;
            }
            showError('Could not prepare page ' + (request.page + 1) + ': ' + requestError(xhr, textStatus));
        });
    }

    function receiveV2SelectionPage(d) {
        if (!v2) return;
        if (typeof d.transferId !== 'string' || typeof d.page !== 'number') return;
        if (v2.transferId && d.transferId !== v2.transferId) {
            // A stale page from an earlier confirmation in the same popup
            // lifecycle; the server would refuse it anyway.
            return;
        }
        if (v2.busy) return;
        v2.busy = true;
        v2.transferId = d.transferId;

        showLoading('Saving your selection… (page ' + (d.page + 1) + ')');

        $.post(livid_admin.ajax_url, {
            action: 'livid_v2_stage_page',
            nonce: livid_admin.nonce,
            run_id: currentRunId,
            transfer_id: d.transferId,
            page: d.page,
            total_selected: d.totalSelected,
            final_page: d.finalPage ? '1' : '0',
            selection: JSON.stringify(d.selection || [])
        })
        .done(function (response) {
            if (!v2) return;
            v2.busy = false;
            if (!response.success) {
                var err = response.data || {};
                if (!err.retryable) {
                    showError((err.message || 'This selection could not be saved.') + ' Nothing was changed.');
                }
                // Not acknowledged: the popup retries the same page.
                return;
            }
            postToV2({
                type: 'livid_selection_page_received',
                protocolVersion: 2,
                scanId: v2.scanId,
                transferId: d.transferId,
                page: d.page
            });
            if (d.finalPage) {
                onV2Complete();
            }
        })
        .fail(function (xhr) {
            if (!v2) return;
            v2.busy = false;
            var err = xhr && xhr.responseJSON && xhr.responseJSON.data;
            if (err && !err.retryable) {
                showError((err.message || 'This selection could not be saved.') + ' Nothing was changed.');
            }
            // Otherwise stay quiet: the popup retries the same page.
        });
    }

    function postToV2(message) {
        if (!v2 || v2.popup.closed) return;
        message.nonce = v2.nonce;
        v2.popup.postMessage(message, v2.origin);
    }

    function onV2Complete() {
        if (!v2) return;
        v2.finalAcked = true;
        teardownV2();
        hideLoading();
        flowActive = false;

        $progressSection.attr('data-run-id', currentRunId);
        $progressSection.attr('data-run-status', 'migrating');
        $scanResults.hide();
        pollMigrationProgress(currentRunId);
    }

    function onV2PopupClosed() {
        if (!v2 || v2.finalAcked) return;
        teardownV2();
        hideLoading();
        flowActive = false;
        $scanResults.show();
        showError('The Livid window closed before your selection reached this site. Nothing was changed. Choose videos in Livid again to continue.');
    }

    function showV2Fallback(message) {
        showError(message);
        $v1FallbackBtn.show();
        $scanResults.show();
        hideLoading();
    }

    function teardownV2() {
        if (!v2) return;
        window.removeEventListener('message', onV2Message);
        clearInterval(v2.closeWatcher);
        clearTimeout(v2.readyTimer);
        v2 = null;
    }

    // ── Migration Coordinator (postMessage handshake) ─────────────────

    /**
     * Hand the next manifest page to Livid. `page` is optional: without it the
     * server picks the first page not yet handed over, which is what the
     * Continue button and a page reload both want.
     */
    function startMigrationFlow(isResume, page) {
        hideError();
        hideContinueActions();
        if ( !isResume ) {
            $scanResults.hide();
        }
        showLoading(isResume ? 'Getting things ready…' : 'Opening Livid…');

        if (isResume) {
            openPopupAndCoordinate(null, true, null);
            return;
        }

        flowActive = true;

        $.post(livid_admin.ajax_url, {
            action: 'livid_get_manifest',
            nonce: livid_admin.nonce,
            run_id: currentRunId,
            page: (page === undefined || page === null) ? '' : page
        })
        .done(function (response) {
            if (!response.success) {
                flowActive = false;
                hideLoading();
                closePopup();
                if (pollingMigration) {
                    showContinueActions();
                } else {
                    $scanResults.show();
                }
                showError('Couldn\'t get ready: ' + (response.data.message || 'Please try again.'));
                return;
            }
            updatePageState(response.data);
            var pageInfo = { page: response.data.page, page_items: response.data.page_items };
            showLoading('Opening Livid…' + batchLabel(pageInfo.page));
            openPopupAndCoordinate(response.data.manifest, false, pageInfo);
        })
        .fail(function (xhr, textStatus) {
            flowActive = false;
            hideLoading();
            closePopup();
            if (pollingMigration) {
                showContinueActions();
            } else {
                $scanResults.show();
            }
            showError(requestError(xhr, textStatus));
        });
    }

    function openPopupAndCoordinate(manifest, isResume, pageInfo) {
        var messageNonce = crypto.randomUUID();
        var openerOrigin = window.location.origin;

        var popupUrl = livid_admin.popup_url +
            '?openerOrigin=' + encodeURIComponent(openerOrigin) +
            '&messageNonce=' + encodeURIComponent(messageNonce) +
            (isResume ? '&resume=true' : '');

        // Reusing the window name re-points an already-open popup instead of
        // asking the popup blocker for a new one.
        var popup = window.open(popupUrl, 'livid_migrate', 'width=800,height=700');

        if (!popup) {
            flowActive = false;
            popupWin = null;
            hideLoading();
            if (pollingMigration && hasNextPage()) {
                showContinueActions();
                showError('Popup was blocked. Use the button above to open Livid for the next batch.');
                return;
            }
            if ( ! isResume ) {
                $scanResults.show();
            }
            showError('Popup was blocked. Please allow popups for this site and try again.');
            return;
        }
        popupWin = popup;

        var expectedOrigin = new URL(livid_admin.popup_url).origin;

        waitForReady(popup, messageNonce, expectedOrigin)
            .then(function () {
                if (!isResume && manifest) {
                    popup.postMessage({
                        type: 'livid_manifest',
                        nonce: messageNonce,
                        manifest: manifest
                    }, expectedOrigin);
                }

                return waitForPickupToken(popup, messageNonce, expectedOrigin);
            })
            .then(function (data) {
                hideLoading();
                return pickupAndEnqueue(data.sessionId, data.pickupToken, pageInfo);
            })
            .catch(function (err) {
                flowActive = false;
                hideLoading();
                closePopup();

                if (err.code === 'popup_closed') {
                    if (pollingMigration) {
                        showContinueActions();
                    } else if ( ! isResume ) {
                        $scanResults.show();
                    }
                    return;
                }

                if (pollingMigration) {
                    showContinueActions();
                } else if ( ! isResume ) {
                    $scanResults.show();
                }
                showError(requestError(err));
            });
    }

    function waitForReady(popup, nonce, expectedOrigin) {
        return new Promise(function (resolve, reject) {
            var closeWatcher = watchForClose(popup, reject);

            function handler(event) {
                if (event.source !== popup) return;
                if (event.origin !== expectedOrigin) return;
                if (!event.data || event.data.type !== 'livid_popup_ready') return;
                if (event.data.nonce !== nonce) return;

                window.removeEventListener('message', handler);
                clearInterval(closeWatcher);
                resolve();
            }
            window.addEventListener('message', handler);
        });
    }

    function waitForPickupToken(popup, nonce, expectedOrigin) {
        return new Promise(function (resolve, reject) {
            var closeWatcher = watchForClose(popup, reject);

            function handler(event) {
                if (event.source !== popup) return;
                if (event.origin !== expectedOrigin) return;
                if (!event.data || event.data.type !== 'livid_migration_ready') return;
                if (event.data.nonce !== nonce) return;

                window.removeEventListener('message', handler);
                clearInterval(closeWatcher);
                resolve({
                    sessionId: event.data.sessionId,
                    pickupToken: event.data.pickupToken
                });
            }
            window.addEventListener('message', handler);
        });
    }

    function watchForClose(popup, reject) {
        return setInterval(function () {
            if (!popup || popup.closed) {
                reject({ code: 'popup_closed', message: 'The Livid window was closed before finishing.' });
            }
        }, 500);
    }

    function pickupAndEnqueue(sessionId, pickupToken, pageInfo) {
        showLoading('Finishing on your site…' + (pageInfo ? batchLabel(pageInfo.page) : ''));

        var payload = {
            action: 'livid_pickup_selection',
            nonce: livid_admin.nonce,
            session_id: sessionId,
            pickup_token: pickupToken
        };
        if (currentRunId) {
            payload.run_id = currentRunId;
            payload.page   = pageInfo ? pageInfo.page : '';
        }

        return $.post(livid_admin.ajax_url, payload)
        .then(function (response) {
            hideLoading();

            if (!response.success) {
                flowActive = false;
                closePopup();
                var msg = response.data.message || 'That step didn\'t work. Try again.';
                if (response.data.code === 'token_expired') {
                    msg += ' You can use the "Continue where I left off" button to try again.';
                }
                if (pollingMigration) {
                    showContinueActions();
                } else {
                    $scanResults.show();
                }
                showError(msg);
                return;
            }

            var d = response.data;
            currentRunId = d.run_id;
            $progressSection.attr( 'data-run-id', currentRunId );
            $progressSection.attr( 'data-run-status', 'migrating' );
            updatePageState(d);

            if (d.dropped && d.dropped.length > 0) {
                console.warn('Dropped embeds:', d.dropped);
            }

            $scanResults.hide();
            if (!pollingMigration) {
                pollMigrationProgress(currentRunId);
            }

            if (hasNextPage()) {
                // Straight on to the next batch while the first one migrates.
                startMigrationFlow(false, pageState.next_page);
            } else {
                flowActive = false;
                closePopup();
            }
        })
        .fail(function (xhr) {
            flowActive = false;
            hideLoading();
            closePopup();
            if (pollingMigration) {
                showContinueActions();
            } else {
                $scanResults.show();
            }
            showError(requestError(xhr));
        });
    }

    // ── Display helpers ───────────────────────────────────────────────

    function displayScanResults(data, runId) {
        clearPoll();
        hideProgressBar();
        if (runId) {
            currentRunId = runId;
            $progressSection.attr('data-run-id', runId);
        }
        $progressSection.attr( 'data-run-status', 'awaiting_selection' );

        var warnings = data.warnings;
        var total = typeof data.total === 'number' ? data.total : (data.matches ? data.matches.length : 0);
        var unique = typeof data.unique_videos === 'number' ? data.unique_videos : null;
        updatePageState(data);

        var summaryHtml = '<h3>What we found</h3>';
        if (unique !== null) {
            summaryHtml += '<p>We found <strong>' + unique + '</strong> unique Vimeo video' + (unique !== 1 ? 's' : '') +
                ' in <strong>' + total + '</strong> placement' + (total !== 1 ? 's' : '') + ' across supported content and integrations.</p>';
        } else {
            summaryHtml += '<p>We found <strong>' + total + '</strong> Vimeo video placement' + (total !== 1 ? 's' : '') + ' across supported content and integrations.</p>';
        }

        if (total > 0) {
            summaryHtml += '<p class="description">A placement is one stored use of a video. The same video can have several placements; a shared layout or grid placement can appear on several pages. Migration progress counts placements.</p>';
            summaryHtml += '<p><span class="livid-status-badge livid-status-ready">' + total + ' placement' + (total !== 1 ? 's' : '') + ' — choose in Livid below</span></p>';
        }
        if (pageState.page_count > 1) {
            summaryHtml += '<p class="description">The classic selection flow groups these placements into ' + pageState.page_count + ' batches. Each confirmed batch starts updating your site.</p>';
        }

        $('#livid-scan-summary').html(summaryHtml);

        if (warnings && Object.keys(warnings).length > 0) {
            var warnHtml = '<div class="notice notice-warning inline"><p><strong>Heads up:</strong></p><ul>';
            for (var key in warnings) {
                warnHtml += '<li>' + escapeHtml(warnings[key]) + '</li>';
            }
            warnHtml += '</ul><p><a href="#livid-diagnostics">Download diagnostics</a> to review source identities and coverage limits before retiring Vimeo.</p></div>';
            $('#livid-scan-warnings').html(warnHtml);
        } else {
            $('#livid-scan-warnings').html('');
        }

        var advisoryHtml = '<div class="notice notice-info inline">' +
            '<p>These counts cover matched sources: post content, supported Elementor/WPBakery/Divi/Avada/Bricks data, Essential Grid custom Vimeo items, LearnDash video progression, and supported ACF fields when opted in. Videos in sidebars, options, unsupported builders, or other custom fields may need to be updated by hand.</p>' +
            '</div>';
        $('#livid-advisory').html(advisoryHtml);

        if (total > 0) {
            $('#livid-migrate-actions').show();
        } else {
            $('#livid-migrate-actions').hide();
        }

        $('.livid-pre-migration').hide();
        $scanResultsToolbar.show();
        $scanResults.show();
    }

    function showMigrationComplete(data) {
        $scanResults.hide();
        hideProgressBar();
        var statsText = data.complete + ' video placement' + (data.complete !== 1 ? 's now use' : ' now uses') + ' Livid.';
        if (data.failed > 0) {
            statsText += ' ' + data.failed + ' placement' + (data.failed !== 1 ? 's need' : ' needs') + ' attention.';
        }
        $('#livid-migration-stats').text(statsText);

        var conflicts = data.conflict_items || [];
        if (conflicts.length > 0) {
            var conflictHtml = '<div class="notice notice-warning inline"><p><strong>' +
                (data.conflicts || conflicts.length) + ' video placement' + ((data.conflicts || conflicts.length) !== 1 ? 's were' : ' was') +
                ' left unchanged because we couldn\'t tell which embed you picked.</strong> ' +
                'Review each post or grid source to update it by hand, or run a new search after checking it.</p><ul>';
            conflicts.forEach(function (item) {
                var label = escapeHtml(item.title) + (item.vimeo_id ? ' (Vimeo ' + escapeHtml(item.vimeo_id) + ')' : '');
                conflictHtml += '<li>' +
                    (item.edit_link ? '<a href="' + escapeHtml(item.edit_link) + '" target="_blank" rel="noopener">' + label + '</a>' : label) +
                    (item.reason ? ' \u2014 ' + escapeHtml(item.reason) : '') +
                    '</li>';
            });
            if ((data.conflicts || 0) > conflicts.length) {
                conflictHtml += '<li>\u2026 and ' + (data.conflicts - conflicts.length) + ' more.</li>';
            }
            conflictHtml += '</ul></div>';
            $('#livid-migration-conflicts').html(conflictHtml);
        } else {
            $('#livid-migration-conflicts').html('');
        }
        if (data.dropped > 0) {
            $('#livid-migration-notice').text(
                data.dropped + ' selected video placement' + (data.dropped !== 1 ? 's were' : ' was') +
                ' rejected before editing because the returned migration data was invalid or stale.'
            );
        } else {
            $('#livid-migration-notice').text('');
        }
        $('#livid-migration-complete').show();
        resetPaging();
        currentRunId = null;
    }

    // ── Progress bar ──────────────────────────────────────────────────

    function showProgressBar(text, pct) {
        $scanResults.hide();
        $migrationComplete.hide();
        hideError();
        $progressSection.show();
        $('.livid-pre-migration').hide();
        updateProgressBar(text, pct);
    }

    function updateProgressBar(text, pct) {
        $('.livid-progress-bar').css('width', pct + '%');
        $('.livid-progress-text').text(text);
    }

    function hideProgressBar() {
        $progressSection.hide();
    }

    // ── Utilities ─────────────────────────────────────────────────────

    function showLoading(text) {
        $loadingText.text(text);
        $loading.show();
    }

    function hideLoading() {
        $loading.hide();
    }

    // Never display raw response HTML: it may contain PHP warnings or secrets.
    function requestError(error, textStatus) {
        error = error || {};
        var data = error.responseJSON && error.responseJSON.data;
        var message = data && data.message;
        var code = data && data.code;
        var status = typeof error.status === 'number' ? error.status : null;
        if (!message && status === 403) {
            message = 'Access was denied. Refresh this page to renew your session and confirm your account has administrator access.';
        }
        if (!message && (textStatus === 'parsererror' || (status !== null && status >= 200 && status < 300))) {
            message = 'The site returned an invalid JSON response. Check the WordPress PHP error log for plugin warnings.';
        }
        if (!message && status === 0) {
            message = 'The request could not reach the site or timed out. Check your connection and try again.';
        }
        message = message || error.message || 'The migration request failed. Check the server error log and try again.';
        return message + (status !== null ? ' (HTTP ' + status + (code ? ', ' + code : '') + ')' : (code ? ' (' + code + ')' : ''));
    }

    function showError(text) {
        $('#livid-error-text').text(text);
        $('#livid-error').show();
    }

    function hideError() {
        $('#livid-error').hide();
    }

    function clearPoll() {
        if (pollTimer) {
            clearInterval(pollTimer);
            pollTimer = null;
        }
        pollingMigration = false;
    }

    function escapeHtml(text) {
        var div = document.createElement('div');
        div.textContent = text;
        return div.innerHTML;
    }
});
