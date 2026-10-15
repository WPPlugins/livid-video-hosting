/**
 * Sensei 4.26+ course video progression via its public WordPress JS hooks.
 * Livid speaks the Player.js protocol, not the Vimeo SDK. Never spoof Vimeo
 * URLs or complete a lesson on a timer/timeupdate: require an ended event.
 */
(function () {
    'use strict';
    var hooks = window.wp && window.wp.hooks;
    var settings = window.sensei && window.sensei.courseVideoSettings;
    if (!hooks || !settings || window.__lividSensei) return;
    window.__lividSensei = true;
    var hosts = (window.lividSensei || {}).hosts || ['livid.com', 'staging.livid.com'];
    var required = new Map();
    var players = [];
    var completionTimer;
    var checkingPrevention = false;

    function allComplete() {
        return Array.from(required.values()).every(function (done) { return done; });
    }
    function buttons() {
        return document.querySelectorAll('[data-id="complete-lesson-button"]');
    }
    function preventClick(event) { event.preventDefault(); }
    function updateButtons() {
        var complete = hooks.applyFilters('sensei.videoProgression.allCompleted', allComplete());
        if (!complete) {
            checkingPrevention = true;
            var prevent;
            try { prevent = hooks.applyFilters('sensei.videoProgression.preventLessonCompletion', true); }
            finally { checkingPrevention = false; }
            if (!prevent) return;
            buttons().forEach(function (button) {
                button.disabled = true;
                button.addEventListener('click', preventClick);
            });
        } else if (hooks.applyFilters('sensei.videoProgression.allowLessonCompletion', true)) {
            buttons().forEach(function (button) {
                button.removeEventListener('click', preventClick);
                button.disabled = false;
            });
        }
    }
    // Include native Vimeo/YouTube/VideoPress videos in our completion decision.
    hooks.addAction('sensei.videoProgression.registerVideo', 'livid/sensei', function (video) {
        required.set(video.url, false);
        if (players.length) updateButtons();
    });
    hooks.addAction('sensei.videoProgression.videoEnded', 'livid/sensei', function (video) {
        required.set(video.url, true);
        if (players.length) updateButtons();
    });
    // Sensei's private click blocker can only be removed by its own player
    // callbacks. With mixed providers, neither manager can remove the other's
    // handler. Own the blocker for this lesson, while preserving third-party
    // prevention filters and letting Sensei manage its native players normally.
    hooks.addFilter('sensei.videoProgression.preventLessonCompletion', 'livid/sensei', function (prevent) {
        return players.length && !checkingPrevention ? false : prevent;
    });
    ['allCompleted', 'allowLessonCompletion'].forEach(function (name) {
        hooks.addFilter('sensei.videoProgression.' + name, 'livid/sensei', function (allowed) {
            return allowed && allComplete();
        });
    });

    function init() {
        document.querySelectorAll('iframe').forEach(function (iframe) {
            if (!iframe.closest('.entry-content, .wp-block-post-content, .sensei-course-theme-lesson-content')) return;
            var url;
            try { url = new URL(iframe.src); } catch (e) { return; }
            if (['https:', 'http:'].indexOf(url.protocol) === -1 || hosts.indexOf(url.hostname) === -1 ||
                !/^\/embed\/[A-Za-z0-9_-]+\/?$/.test(url.pathname)) return;
            var block = iframe.closest('[data-sensei-is-required], [data-sensei-is-not-required]') || iframe.closest('figure') || iframe;
            var isRequired = block.hasAttribute('data-sensei-is-required') ||
                (settings.courseVideoRequired && !block.hasAttribute('data-sensei-is-not-required'));
            // Required blocks are independent even when they embed the same video.
            var key = url.origin + url.pathname + '#livid-sensei-' + players.length;
            var done = false;
            var ready = false;
            var pendingPause = false;
            var listener = 'livid-sensei-' + players.length;
            var loop = /^(1|true)$/.test(url.searchParams.get('loop') || '') ||
                (!url.searchParams.has('loop') && /^(1|true)$/.test(url.searchParams.get('background') || ''));
            function post(method, value) {
                iframe.contentWindow.postMessage(JSON.stringify({ context: 'player.js', version: '2.0', method: method, value: value, listener: listener }), url.origin);
            }
            function subscribe() {
                post('addEventListener', 'ready');
                post('addEventListener', 'ended');
            }
            function pause() {
                if (ready) post('pause');
                else pendingPause = true;
            }
            players.push({ pause: pause });
            if (isRequired) hooks.doAction('sensei.videoProgression.registerVideo', { url: key, blockElement: block });
            window.addEventListener('message', function (event) {
                if (event.source !== iframe.contentWindow || event.origin !== url.origin) return;
                var data = event.data;
                if (typeof data === 'string') { try { data = JSON.parse(data); } catch (e) { return; } }
                if (!data || data.context !== 'player.js' || (data.listener && data.listener !== listener)) return;
                if (data.event === 'ready') {
                    ready = true;
                    window.clearInterval(poll);
                    post('addEventListener', 'ended');
                    if (pendingPause) { pendingPause = false; post('pause'); }
                }
                if (data.event !== 'ended' || done || loop) return;
                done = true;
                if (isRequired) hooks.doAction('sensei.videoProgression.videoEnded', { url: key });
                updateButtons();
                if (settings.courseVideoAutoComplete && hooks.applyFilters('sensei.videoProgression.allCompleted', allComplete())) {
                    window.clearTimeout(completionTimer);
                    completionTimer = window.setTimeout(function () {
                        // Recheck other required blocks and filters at submission time.
                        if (!hooks.applyFilters('sensei.videoProgression.allCompleted', allComplete()) ||
                            !hooks.applyFilters('sensei.videoProgression.allowLessonCompletion', true)) return;
                        var button = document.querySelector('[data-id="complete-lesson-button"]');
                        if (button && !button.disabled) button.click();
                    }, 3000);
                }
            });
            // A migrated raw iframe can retain a Vimeo figure class. Prevent
            // Sensei's native Vimeo adapter from trying to control this iframe.
            var figure = iframe.closest('.wp-block-embed-vimeo');
            if (figure && figure.querySelectorAll('iframe').length === 1) figure.classList.remove('wp-block-embed-vimeo');
            var poll = window.setInterval(subscribe, 1000);
            iframe.addEventListener('load', subscribe);
            subscribe();
        });
        if (players.length) updateButtons();
        if (settings.courseVideoAutoPause) document.addEventListener('visibilitychange', function () {
            if (document.hidden) players.forEach(function (player) { player.pause(); });
        });
    }
    // Run before Sensei's window.load extensions so native completion sees our
    // required videos even if their iframes have not finished loading.
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init, { once: true });
    else init();
}());
