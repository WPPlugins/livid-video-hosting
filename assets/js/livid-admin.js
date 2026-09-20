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

    var readRunIdFromPage = function () {
        var id = ( $progressSection.attr('data-run-id') || '' ).trim();
        return id ? id : null;
    };
    var currentRunId   = readRunIdFromPage();
    var pollTimer      = null;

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
        startMigrationFlow(false);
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

                if (d.total > 0) {
                    var processed = d.complete + d.failed;
                    var pct = Math.round((processed / d.total) * 100);
                    updateProgressBar(
                        'Updating… ' + processed + '/' + d.total +
                        (d.failed > 0 ? ' (' + d.failed + ' need attention)' : ''),
                        pct
                    );
                }

                if (d.status === 'complete') {
                    clearPoll();
                    hideProgressBar();
                    showMigrationComplete(d);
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

    // ── Migration Coordinator (postMessage handshake) ─────────────────

    function startMigrationFlow(isResume) {
        hideError();
        if ( !isResume ) {
            $scanResults.hide();
        }
        showLoading(isResume ? 'Getting things ready…' : 'Opening Livid…');

        if (isResume) {
            openPopupAndCoordinate(null, true);
            return;
        }

        $.post(livid_admin.ajax_url, {
            action: 'livid_get_manifest',
            nonce: livid_admin.nonce,
            run_id: currentRunId
        })
        .done(function (response) {
            if (!response.success) {
                hideLoading();
                $scanResults.show();
                showError('Couldn\'t get ready: ' + (response.data.message || 'Please try again.'));
                return;
            }
            openPopupAndCoordinate(response.data.manifest, false);
        })
        .fail(function () {
            hideLoading();
            $scanResults.show();
            showError('We couldn\'t open the next step. Check your connection and try again.');
        });
    }

    function openPopupAndCoordinate(manifest, isResume) {
        var messageNonce = crypto.randomUUID();
        var openerOrigin = window.location.origin;

        var popupUrl = livid_admin.popup_url +
            '?openerOrigin=' + encodeURIComponent(openerOrigin) +
            '&messageNonce=' + encodeURIComponent(messageNonce) +
            (isResume ? '&resume=true' : '');

        var popup = window.open(popupUrl, 'livid_migrate', 'width=800,height=700');

        if (!popup) {
            hideLoading();
            if ( ! isResume ) {
                $scanResults.show();
            }
            showError('Popup was blocked. Please allow popups for this site and try again.');
            return;
        }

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
                if (popup && !popup.closed) popup.close();
                return pickupAndEnqueue(data.sessionId, data.pickupToken);
            })
            .catch(function (err) {
                hideLoading();
                if (popup && !popup.closed) popup.close();

                if (err.code === 'popup_closed') {
                    if ( ! isResume ) {
                        $scanResults.show();
                    }
                    return;
                }

                if ( ! isResume ) {
                    $scanResults.show();
                }
                showError(err.message || 'Something went wrong. Try again.');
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

    function pickupAndEnqueue(sessionId, pickupToken) {
        showLoading('Finishing on your site…');

        return $.post(livid_admin.ajax_url, {
            action: 'livid_pickup_selection',
            nonce: livid_admin.nonce,
            session_id: sessionId,
            pickup_token: pickupToken
        })
        .then(function (response) {
            hideLoading();

            if (!response.success) {
                var msg = response.data.message || 'That step didn\'t work. Try again.';
                if (response.data.code === 'token_expired') {
                    msg += ' You can use the "Continue where I left off" button to try again.';
                }
                $scanResults.show();
                showError(msg);
                return;
            }

            var d = response.data;
            currentRunId = d.run_id;
            $progressSection.attr( 'data-run-id', currentRunId );
            $progressSection.attr( 'data-run-status', 'migrating' );

            if (d.dropped && d.dropped.length > 0) {
                console.warn('Dropped embeds:', d.dropped);
            }

            $scanResults.hide();
            pollMigrationProgress(currentRunId);
        })
        .fail(function (xhr) {
            hideLoading();
            $scanResults.show();
            var response = xhr && xhr.responseJSON;
            var message = response && response.data && response.data.message;
            showError(message || 'We couldn\'t finish. Check your connection and try again.');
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

        var matches = data.matches;
        var warnings = data.warnings;
        var total = matches.length;

        var summaryHtml = '<h3>What we found</h3>';
        summaryHtml += '<p>We found <strong>' + total + '</strong> Vimeo video' + (total !== 1 ? 's' : '') + ' across supported content and integrations.</p>';

        if (total > 0) {
            summaryHtml += '<p><span class="livid-status-badge livid-status-ready">' + total + ' video' + (total !== 1 ? 's' : '') + ' — choose in Livid below</span></p>';
        }

        $('#livid-scan-summary').html(summaryHtml);

        if (warnings && Object.keys(warnings).length > 0) {
            var warnHtml = '<div class="notice notice-warning inline"><p><strong>Heads up:</strong></p><ul>';
            for (var key in warnings) {
                warnHtml += '<li>' + escapeHtml(warnings[key]) + '</li>';
            }
            warnHtml += '</ul></div>';
            $('#livid-scan-warnings').html(warnHtml);
        } else {
            $('#livid-scan-warnings').html('');
        }

        var advisoryHtml = '<div class="notice notice-info inline">' +
            '<p>We check post content, supported Elementor/WPBakery/Bricks data, and LearnDash video progression. Videos in sidebars, options, unsupported builders, or other custom fields may need to be updated by hand.</p>' +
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
        var statsText = data.complete + ' video' + (data.complete !== 1 ? 's' : '') + ' now use Livid.';
        if (data.failed > 0) {
            statsText += ' ' + data.failed + ' need attention.';
        }
        $('#livid-migration-stats').text(statsText);
        if (data.dropped > 0) {
            $('#livid-migration-notice').text(
                data.dropped + ' selected video' + (data.dropped !== 1 ? 's were' : ' was') +
                ' rejected before editing because the returned migration data was invalid or stale.'
            );
        } else {
            $('#livid-migration-notice').text('');
        }
        $('#livid-migration-complete').show();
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
    }

    function escapeHtml(text) {
        var div = document.createElement('div');
        div.textContent = text;
        return div.innerHTML;
    }
});
