/** Divi video lifecycle over Livid's Player.js protocol. */
(function () {
    'use strict';
    if (window.LividDivi) return;
    var settings = window.lividDivi || {};
    var origins = settings.origins || ['https://livid.com'];
    var players = new Map();
    var ignored = new WeakMap();
    var sliders = new Map();
    var sliderResets = new WeakMap();
    var legacyPopupBound = new WeakSet();
    var legacyPopupClosing = new WeakSet();
    var sequence = 0;
    var scheduled = false;
    var pageHidden = false;
    var events = ['ready', 'play', 'pause', 'ended', 'timeupdate', 'error'];
    var selector = '.et_pb_video_box iframe, .et_pb_slide_video iframe, .et_pb_text iframe, .et_pb_de_mach_acf_item iframe, .vp-modal iframe[data-livid-divi], .YouTubePopUp-Wrap iframe[data-livid-divi]';
    var on = function (value) { return /^(1|true|on)$/i.test(String(value)); };

    function videoUrl(value) {
        var url;
        try { url = new URL(value); } catch (error) { return null; }
        if (url.username || url.password || origins.indexOf(url.origin) === -1 ||
            !/^\/(?:watch|video|embed)\/[A-Za-z0-9_-]+\/?$/.test(url.pathname)) return null;
        return url;
    }
    function contains(root, node) { return root === node || !!(root && root.contains && root.contains(node)); }
    function visible(frame) {
        if (pageHidden || document.hidden || frame.isConnected === false) return false;
        var slide = frame.closest('.et_pb_slide');
        var slider = slide && slide.closest('.et_pb_slider');
        if (slider && slider.querySelector('.et-pb-active-slide') && !slide.classList.contains('et-pb-active-slide')) return false;
        var popup = frame.closest('.vp-modal');
        if (popup && !popup.classList.contains('vp-show')) return false;
        for (var node = frame; node && node.nodeType === 1; node = node.parentElement) {
            if (node.hidden || node.getAttribute('aria-hidden') === 'true') return false;
            var style = window.getComputedStyle(node);
            if (style.display === 'none' || style.visibility === 'hidden' || style.visibility === 'collapse') return false;
        }
        return !frame.getClientRects || frame.getClientRects().length > 0;
    }
    function emit(player, name, value) {
        var callbacks = (player.handlers[name] || []).slice();
        // A callback may remove an inline player. Let page listeners receive
        // its bubbling event while the iframe is still in the document.
        player.frame.dispatchEvent(new CustomEvent('livid:' + name, { bubbles: true, detail: { player: player, value: value } }));
        callbacks.forEach(function (callback) {
            try { callback(value); } catch (error) { if (window.console) window.console.error('Livid playback callback failed', error); }
        });
    }

    function Player(frame, url) {
        var self = this;
        this.frame = frame;
        this.handlers = {};
        this.url = url;
        this.autoplay = on(url.searchParams.get('autoplay'));
        this.loop = on(url.searchParams.get('loop'));
        this.playing = false;
        this.started = false;
        this.completed = false;
        this.userPaused = false;
        this.suspended = false;
        this.resumeVisible = false;
        this.pending = null;
        this.readyState = false;
        this.destroyed = false;
        this.load = function () { self.refresh(true); schedule(); };
        frame.addEventListener('load', this.load);
        this.reset();
    }
    Player.prototype.post = function (method, value, listener) {
        var current = videoUrl(this.frame.src);
        if (this.destroyed || !current || current.href !== this.url.href || !this.frame.contentWindow) return;
        var message = { context: 'player.js', version: '2.0', method: method, listener: listener || this.listener };
        if (value !== undefined) message.value = value;
        this.frame.contentWindow.postMessage(JSON.stringify(message), this.url.origin);
    };
    Player.prototype.stopHandshake = function () { window.clearInterval(this.poll); this.poll = null; };
    Player.prototype.cancelResumeCheck = function () {
        if (this.resumeCheck) window.clearTimeout(this.resumeCheck.timeout);
        this.resumeCheck = null;
    };
    Player.prototype.cancelPlayCheck = function () {
        if (this.playCheck) window.clearTimeout(this.playCheck.timeout);
        this.playCheck = null;
    };
    Player.prototype.cancelPauseCheck = function () {
        if (this.pauseCheck) window.clearTimeout(this.pauseCheck.timeout);
        this.pauseCheck = null;
    };
    Player.prototype.checkPause = function () {
        var self = this;
        this.cancelPauseCheck();
        var check = { listener: this.listener + '-pause-' + (++sequence) };
        this.pauseCheck = check;
        // Pausing an already paused receiver may emit no pause event. Give
        // real events a chance first, then acknowledge its authenticated state.
        check.timeout = window.setTimeout(function () {
            if (self.pauseCheck !== check || self.pending !== 'pause') return;
            self.post('getPaused', undefined, check.listener);
            check.timeout = window.setTimeout(function () {
                if (self.pauseCheck !== check) return;
                self.cancelPauseCheck();
                // Keep userPaused intent, but don't let a lost acknowledgement
                // swallow every future manual Play. Hidden frames are guarded
                // independently by receive() and never start from this timeout.
                if (self.pending === 'pause') self.pending = null;
                schedule();
            }, 1500);
        }, 250);
    };
    Player.prototype.checkPlay = function () {
        var self = this;
        this.cancelPlayCheck();
        this.cancelPauseCheck();
        var check = { listener: this.listener + '-play-' + (++sequence) };
        this.playCheck = check;
        check.timeout = window.setTimeout(function () {
            if (self.playCheck !== check || self.pending !== 'play') return;
            self.post('getPaused', undefined, check.listener);
            check.timeout = window.setTimeout(function () {
                if (self.playCheck !== check) return;
                self.cancelPlayCheck();
                if (self.pending === 'play') self.pending = null;
                schedule();
            }, 1500);
        }, 2500);
    };
    Player.prototype.reset = function () {
        var self = this;
        this.stopHandshake();
        this.cancelResumeCheck();
        this.cancelPlayCheck();
        this.cancelPauseCheck();
        this.listener = 'livid-divi-' + (++sequence);
        if (this.readyState || !this.readyPromise) this.readyPromise = new Promise(function (resolve) { self.resolveReady = resolve; });
        this.readyState = false;
        this.playing = false;
        var attempts = 0;
        function handshake() {
            self.post('addEventListener', 'ready');
            // A receiver may have emitted ready before this adapter loaded.
            // Its authenticated getter response also proves it is available.
            self.post('getPaused', undefined, self.listener + '-state');
        }
        handshake();
        this.poll = window.setInterval(function () {
            if (self.frame.isConnected === false || ++attempts >= 40) {
                self.stopHandshake();
                if (!self.readyState && self.pending === 'play') { self.pending = null; schedule(); }
                return;
            }
            handshake();
        }, 500);
    };
    Player.prototype.refresh = function (loaded) {
        var current = videoUrl(this.frame.src);
        if (!current) { this.destroy(); return; }
        if (!loaded && current.href === this.url.href) return;
        // Remove subscriptions if a same-document load/refresh produced a new
        // generation. Stale replies cannot control its successor.
        var self = this;
        events.forEach(function (name) { self.post('removeEventListener', name); });
        var sameVideo = current.origin + current.pathname === this.url.origin + this.url.pathname;
        var changed = current.href !== this.url.href;
        var internalChange = current.href === this.internalSource;
        this.url = current;
        if (changed) {
            this.loop = on(current.searchParams.get('loop'));
            if (!internalChange) this.autoplay = on(current.searchParams.get('autoplay'));
            this.internalSource = null;
        }
        if (!sameVideo) {
            this.autoplay = on(current.searchParams.get('autoplay'));
            this.loop = on(current.searchParams.get('loop'));
            this.userPaused = false;
            this.started = false;
            this.completed = false;
            this.pending = null;
            this.pendingSeek = null;
            this.resumeVisible = false;
        }
        this.reset();
    };
    Player.prototype.ready = function () { return this.readyPromise; };
    Player.prototype.on = function (name, callback) {
        if (events.indexOf(name) !== -1 && typeof callback === 'function') (this.handlers[name] ||= []).push(callback);
        return this;
    };
    Player.prototype.off = function (name, callback) {
        this.handlers[name] = (this.handlers[name] || []).filter(function (handler) { return callback && handler !== callback; });
        return this;
    };
    Player.prototype.play = function () {
        this.cancelResumeCheck();
        this.cancelPauseCheck();
        this.userPaused = false;
        this.started = true;
        this.completed = false;
        this.resumeVisible = false;
        this.pending = 'play';
        this.internalPause = false;
        if (this.readyState && visible(this.frame)) { this.post('play'); this.checkPlay(); }
        schedule();
        return this;
    };
    Player.prototype.pause = function (internal) {
        this.pending = 'pause';
        this.cancelPlayCheck();
        this.internalPause = !!internal;
        this.playing = false;
        if (!internal) { this.userPaused = true; this.resumeVisible = false; this.cancelResumeCheck(); }
        this.post('pause');
        if (this.readyState) this.checkPause();
        schedule();
        return this;
    };
    Player.prototype.seek = function (seconds) {
        if (typeof seconds !== 'number' || !Number.isFinite(seconds) || seconds < 0) return this;
        this.pendingSeek = seconds;
        if (this.readyState) { this.post('setCurrentTime', seconds); this.pendingSeek = null; }
        return this;
    };
    Player.prototype.markReady = function (paused) {
        if (this.readyState) return;
        this.readyState = true;
        this.stopHandshake();
        var self = this;
        events.slice(1).forEach(function (name) { self.post('addEventListener', name); });
        if (typeof this.pendingSeek === 'number') { this.post('setCurrentTime', this.pendingSeek); this.pendingSeek = null; }
        this.resolveReady(this);
        emit(this, 'ready');
        if (this.pending === 'pause' || !visible(this.frame)) this.pause(true);
        else if (this.pending === 'play') { this.post('play'); this.checkPlay(); }
        else if (paused === false) { this.playing = true; this.started = true; }
        schedule();
    };
    Player.prototype.receive = function (event, data) {
        var current = videoUrl(this.frame.src);
        if (this.destroyed || event.source !== this.frame.contentWindow || event.origin !== this.url.origin || !current || current.href !== this.url.href) return;
        if (this.pauseCheck && data.event === 'getPaused' && data.listener === this.pauseCheck.listener && data.value === true) {
            this.cancelPauseCheck();
            if (this.pending === 'pause') this.pending = null;
            // This is an acknowledgement, not a synthesized pause callback.
            schedule();
            return;
        }
        if (this.playCheck && data.event === 'getPaused' && data.listener === this.playCheck.listener && typeof data.value === 'boolean') {
            this.cancelPlayCheck();
            if (this.pending === 'play') {
                this.pending = null;
                if (data.value === false && visible(this.frame)) { this.playing = true; this.started = true; }
            }
            schedule();
            return;
        }
        if (this.resumeCheck && data.event === 'getPaused' && data.listener === this.resumeCheck.listener && typeof data.value === 'boolean') {
            this.resumeVisible = !data.value && !this.userPaused && !this.completed;
            this.cancelResumeCheck();
            schedule();
            return;
        }
        if (data.event === 'getPaused' && data.listener === this.listener + '-state' && typeof data.value === 'boolean') {
            this.markReady(data.value);
            // The initial ready broadcast may have won the race with this
            // getter after playback already began, before event subscriptions.
            if (data.value === false && this.pending !== 'pause' && !this.internalPause && !this.userPaused && visible(this.frame)) {
                this.playing = true;
                this.started = true;
                this.pending = null;
                this.cancelPlayCheck();
                schedule();
            }
            return;
        }
        if (data.listener && data.listener !== this.listener) return;
        if (data.event === 'ready') {
            var readySource = data.value && typeof data.value.src === 'string' && videoUrl(data.value.src);
            // A same-origin iframe navigation keeps its WindowProxy. An old
            // broadcast ready must not mark the replacement document ready.
            if (readySource && readySource.href !== this.url.href) return;
            if (data.listener !== this.listener && (!readySource || readySource.href !== this.url.href)) return;
            this.markReady();
            return;
        }
        if (data.listener !== this.listener) return;
        if (!this.readyState || events.indexOf(data.event) < 1) return;
        if (data.event === 'play') {
            if (!visible(this.frame) || this.pending === 'pause') { this.post('pause'); return; }
            this.playing = true;
            this.started = true;
            this.completed = false;
            this.userPaused = false;
            this.pending = null;
            this.cancelPlayCheck();
            this.cancelPauseCheck();
            this.internalPause = false;
        } else if (data.event === 'pause') {
            this.playing = false;
            this.cancelPauseCheck();
            if (!this.internalPause && this.pending !== 'play') {
                this.userPaused = true;
                this.resumeVisible = false;
            }
            if (this.pending !== 'play') this.pending = null;
        } else if (data.event === 'ended') {
            if (this.pending === 'pause' && !this.internalPause) return;
            this.playing = this.loop;
            this.completed = !this.loop;
            this.resumeVisible = false;
            this.pending = null;
            this.cancelPlayCheck();
            this.cancelPauseCheck();
        } else if (data.event === 'timeupdate') {
            if (!data.value || !Number.isFinite(data.value.seconds) || !Number.isFinite(data.value.duration)) return;
            this.currentTime = data.value.seconds;
            this.duration = data.value.duration;
        } else if (data.event === 'error') {
            this.cancelPlayCheck();
            if (this.pending === 'play') this.pending = null;
        }
        emit(this, data.event, data.value);
        schedule();
    };
    Player.prototype.suspend = function () {
        var self = this;
        if (this.suspended) return;
        this.suspended = true;
        // An initially hidden lazy slide must not start audio while its first
        // ready message is still in flight. Preserve the configured autoplay
        // intent separately so its first visible appearance can start it.
        if (!this.readyState && !this.started && on(this.url.searchParams.get('autoplay'))) {
            var url = new URL(this.url.href);
            url.searchParams.delete('autoplay');
            this.internalSource = url.href;
            this.frame.src = url.href;
            this.refresh(false);
        }
        this.resumeVisible = this.autoplay && this.playing && !this.userPaused && !this.completed;
        if (this.resumeVisible && this.readyState) {
            var check = { listener: this.listener + '-resume-' + (++sequence) };
            this.resumeCheck = check;
            // Ask before pausing: an already queued manual pause must not be
            // mistaken for our visibility pause and restarted later.
            check.timeout = window.setTimeout(function () {
                if (self.resumeCheck !== check) return;
                self.resumeVisible = false;
                self.cancelResumeCheck();
                schedule();
            }, 2000);
            this.post('getPaused', undefined, check.listener);
        }
        this.pause(true);
    };
    Player.prototype.sync = function () {
        if (!visible(this.frame)) { this.suspend(); return; }
        if (this.suspended) {
            this.suspended = false;
            if (this.internalPause) { this.pending = null; this.cancelPauseCheck(); }
        }
        if (this.readyState && !this.resumeCheck && !this.userPaused && !this.completed &&
            (this.resumeVisible || (this.autoplay && !this.started))) {
            this.started = true;
            this.play();
        }
    };
    Player.prototype.destroy = function () {
        if (this.destroyed) return;
        this.post('pause');
        var self = this;
        events.forEach(function (name) { self.post('removeEventListener', name); });
        this.destroyed = true;
        if (this.frame.isConnected !== false) ignored.set(this.frame, this.frame.src);
        this.stopHandshake();
        this.cancelResumeCheck();
        this.cancelPlayCheck();
        this.cancelPauseCheck();
        this.frame.removeEventListener('load', this.load);
        players.delete(this.frame);
        this.handlers = {};
        schedule();
    };
    function attach(frame) {
        var url = frame && videoUrl(frame.src);
        var player = players.get(frame);
        if (!url) { if (player) player.destroy(); return null; }
        ignored.delete(frame);
        if (player) player.refresh(false);
        else { player = new Player(frame, url); players.set(frame, player); }
        return player;
    }

    // Divi's pause-slider class is consulted only when scheduling the next
    // timeout; it does not cancel an existing timeout. Its own hover handler
    // does both. Use that handler without replacing arrow/swipe navigation.
    function nativeHover(state, entering) {
        var ignore = state.node.classList.contains('et_slider_auto_ignore_hover');
        if (ignore) state.node.classList.remove('et_slider_auto_ignore_hover');
        state.instance.triggerHandler((entering ? 'mouseenter' : 'mouseleave') + '.et_pb_simple_slider');
        if (ignore) state.node.classList.add('et_slider_auto_ignore_hover');
    }
    function syncSliders() {
        var active = new Map();
        players.forEach(function (player) {
            var node = player.frame.closest('.et_pb_slider');
            if (node && visible(player.frame) && (player.playing || player.pending === 'play')) active.set(node, true);
        });
        if (window.jQuery) active.forEach(function (_, node) {
            var instance = window.jQuery(node).data('et_pb_simple_slider');
            if (!instance || typeof instance.triggerHandler !== 'function') return;
            var state = sliders.get(node);
            if (state && state.instance !== instance) { state.instance.off('.lividDiviHold'); sliders.delete(node); state = null; }
            if (!state) {
                state = { node: node, instance: instance, held: false };
                sliders.set(node, state);
                instance.on('mouseleave.lividDiviHold', function () { if (state.held) nativeHover(state, true); });
            }
            if (!state.held) { state.held = true; nativeHover(state, true); }
        });
        sliders.forEach(function (state, node) {
            if (active.has(node)) return;
            if (state.held) {
                state.held = false;
                // Respect a visitor hovering the slider and the native manual
                // pause class; the native scheduler enforces both settings.
                if (node.classList.contains('et_slider_auto_ignore_hover') || !node.matches(':hover')) nativeHover(state, false);
            }
            if (node.isConnected === false) { state.instance.off('.lividDiviHold'); sliders.delete(node); }
        });
    }
    function scan() {
        scheduled = false;
        repairLegacyVideoPopup();
        document.querySelectorAll(selector).forEach(function (frame) { if (ignored.get(frame) !== frame.src) attach(frame); });
        players.forEach(function (player, frame) {
            if (frame.isConnected === false || !videoUrl(frame.src)) { player.destroy(); return; }
            player.refresh(false);
            if (!player.destroyed) player.sync();
        });
        syncSliders();
    }
    function schedule() {
        if (scheduled) return;
        scheduled = true;
        window.setTimeout(scan, 0);
    }
    window.addEventListener('message', function (event) {
        var data = event.data;
        if (typeof data === 'string') { try { data = JSON.parse(data); } catch (error) { return; } }
        if (!data || data.context !== 'player.js') return;
        players.forEach(function (player) { player.receive(event, data); });
    });
    window.LividDivi = {
        attach: attach,
        get: function (frame) { return players.get(frame); },
        scan: scan,
        pause: function (root) { players.forEach(function (player, frame) { if (contains(root || document, frame)) player.pause(); }); },
        destroy: function (root) { players.forEach(function (player, frame) { if (contains(root || document, frame)) player.destroy(); }); }
    };

    function repairToolboxAutoplay(target) {
        var trigger = target.closest('[class*="dtb-show-"]');
        var match = trigger && /(?:^|\s)dtb-show-(\d+)(?:\s|$)/.exec(trigger.getAttribute('class') || '');
        if (!match) return;
        document.querySelectorAll('.dtb-overlay-' + match[1]).forEach(function (overlay) {
            var wrapper = overlay.closest('.dtb-overlay-wrapper');
            if (!wrapper) return;
            overlay.querySelectorAll('.et_pb_video_overlay').forEach(function (poster) {
                var frame = poster.parentElement && poster.parentElement.querySelector('.et_pb_video_box iframe');
                var url = frame && videoUrl(frame.src);
                if (!url || !url.hash) return;
                // Toolbox appends autoplay after the complete src, including
                // its start-time fragment. Repair only that observed native
                // mutation after its click handler has opened this overlay.
                var nativeSource = frame.src.replace('autoplay=0', 'autoplay=1') + '&autoplay=1';
                url.searchParams.set('autoplay', '1');
                window.setTimeout(function () {
                    if (frame.isConnected === false || !wrapper.classList.contains('is-visible') || frame.src !== nativeSource) return;
                    frame.src = url.href;
                    // Leave playback to the normal URL/lifecycle handling:
                    // a close before ready must not retain a queued play.
                    schedule();
                }, 0);
            });
        });
    }

    // Divi returns early for ANY autoplay parameter and otherwise inserts
    // literal "&amp;" into the DOM URL. Use Player.js once ready; the URL is
    // only an initial autoplay fallback for an iframe which is still loading.
    document.addEventListener('click', function (event) {
        var target = event.target && event.target.closest ? event.target : null;
        if (!target) return;
        var machineButton = target.closest('.livid-machine-play');
        var machine = machineButton && machineButton.closest('.et_pb_de_mach_acf_item [data-livid-machine-src]');
        var machineUrl = machine && videoUrl(machine.getAttribute('data-livid-machine-src'));
        if (machineUrl) {
            event.preventDefault();
            event.stopImmediatePropagation();
            var machineFrame = machine.querySelector('iframe');
            if (!machineFrame) {
                machineFrame = popupIframe(machineUrl, true);
                machineFrame.title = machine.getAttribute('data-livid-machine-title') || settings.title || 'Livid video';
                machineFrame.setAttribute('style', 'position:absolute;inset:0;width:100%;height:100%;border:0;');
                machine.appendChild(machineFrame);
            }
            var machinePlayer = attach(machineFrame);
            if (machinePlayer) machinePlayer.play();
            machineButton.hidden = true;
            schedule();
            return;
        }
        repairToolboxAutoplay(target);
        if (target.closest('a.vp-a, a.vp-s')) extendVideoPopup();
        var overlay = target.closest('.et_pb_video_overlay');
        var module = overlay && overlay.closest('.et_pb_video, .et_pb_video_wrap, .et_main_video_container');
        var frame = module && module.querySelector('iframe');
        var player = frame && attach(frame);
        if (!player) return;
        event.preventDefault();
        event.stopImmediatePropagation();
        if (!player.readyState) {
            var url = videoUrl(frame.src);
            url.searchParams.set('autoplay', '1');
            if (url.href !== frame.src) { player.internalSource = url.href; frame.src = url.href; player.refresh(false); }
        }
        player.play();
        overlay.style.opacity = '0';
        overlay.style.display = 'none';
    }, true);

    function popupIframe(url, autoplay, data) {
        url.pathname = url.pathname.replace(/^\/(?:watch|video)\//, '/embed/');
        url.searchParams.set('autoplay', autoplay ? '1' : '0');
        if (data && (data.mute === 1 || data.mute === '1' || data.mute === true)) url.searchParams.set('muted', '1');
        if (data && data.noCookie) url.searchParams.set('dnt', '1');
        var iframe = document.createElement('iframe');
        iframe.src = url.href;
        iframe.title = settings.title || 'Livid video';
        iframe.setAttribute('data-livid-divi', '1');
        iframe.setAttribute('allow', 'autoplay; fullscreen; picture-in-picture; encrypted-media');
        iframe.setAttribute('allowfullscreen', '');
        iframe.setAttribute('referrerpolicy', 'strict-origin-when-cross-origin');
        iframe.setAttribute('sandbox', 'allow-scripts allow-same-origin allow-popups allow-presentation');
        iframe.setAttribute('frameborder', '0');
        return iframe;
    }
    function stopLegacyVideoPopups() {
        // Native 1.x closes all of its wrappers together, including through
        // jQuery's synthetic close click on Escape. Cancel our players before
        // the 300ms fade, even if their receivers have not become ready yet.
        document.querySelectorAll('.YouTubePopUp-Wrap').forEach(function (popup) {
            legacyPopupClosing.add(popup);
            popup.querySelectorAll('iframe[data-livid-divi]').forEach(function (frame) {
                if (!videoUrl(frame.src)) return;
                var player = attach(frame);
                if (player) player.destroy();
                frame.src = 'about:blank';
            });
        });
    }
    function repairLegacyVideoPopup() {
        var jq = window.jQuery;
        if (!jq || !jq.fn || typeof jq.fn.YouTubePopUp !== 'function') return;
        // The legacy provider treats every non-Vimeo/YouTube URL as an MP4.
        // Keep its native layout, border options and close handlers; replace
        // only a generated local-video element carrying a trusted Livid URL.
        document.querySelectorAll('.YouTubePopUp-Wrap .vp-flex.vp-vt-locally > video').forEach(function (video) {
            var popup = video.closest('.YouTubePopUp-Wrap');
            var source = video.querySelector('source[src]');
            var url = videoUrl(video.getAttribute('src') || (source && source.getAttribute('src')));
            if (!popup || legacyPopupClosing.has(popup) || !url) return;
            var flex = video.parentElement;
            var iframe = popupIframe(url, video.hasAttribute('autoplay'));
            video.pause();
            flex.replaceChild(iframe, video);
            flex.classList.remove('vp-vt-locally');
            // Reuse the native iframe styling, including borderless Vimeo.
            flex.classList.add('vp-vt-vimeo');
            var closeNodes = [popup];
            popup.querySelectorAll('.YouTubePopUp-Close').forEach(function (node) { closeNodes.push(node); });
            closeNodes.forEach(function (node) {
                if (legacyPopupBound.has(node)) return;
                legacyPopupBound.add(node);
                jq(node).on('click.lividDivi', stopLegacyVideoPopups);
            });
        });
    }
    function extendVideoPopup() {
        var Popup = typeof VideoPopup !== 'undefined' ? VideoPopup : window.VideoPopup;
        if (!Popup || !Popup.prototype || Popup.prototype.__lividProvider ||
            typeof Popup.prototype.generateEmbed !== 'function' || typeof Popup.prototype.detectVideoType !== 'function') return;
        var generate = Popup.prototype.generateEmbed;
        var detect = Popup.prototype.detectVideoType;
        Popup.prototype.generateEmbed = function (data, autoplay) {
            var url = data && videoUrl(data.url);
            if (!url) return generate.apply(this, arguments);
            return popupIframe(url, autoplay, data).outerHTML;
        };
        Popup.prototype.detectVideoType = function (url) { return videoUrl(url) ? 'vp-video-type-livid' : detect.apply(this, arguments); };
        // Upstream leaves the iframe alive throughout its 500ms closing fade.
        // Pause at the start for close button, backdrop, Escape and replacement.
        ['closePopup', 'deleteCurrentPopup'].forEach(function (name) {
            var original = Popup.prototype[name];
            if (typeof original !== 'function') return;
            Popup.prototype[name] = function () {
                var popup = document.querySelector('.vp-show');
                if (popup) popup.querySelectorAll('iframe').forEach(function (frame) {
                    if (!videoUrl(frame.src)) return;
                    var player = attach(frame);
                    if (player) player.destroy();
                    // Cancellation must also work before the player receiver
                    // becomes ready, while the native closing fade runs.
                    frame.src = 'about:blank';
                });
                return original.apply(this, arguments);
            };
        });
        Popup.prototype.__lividProvider = true;
    }
    function init() {
        extendVideoPopup();
        scan();
        if (window.jQuery) {
            window.jQuery(document).on('simple_slider_before_move_to.lividDivi', '.et_pb_slider', function (event, data) {
                var next = data && data.next_slide && data.next_slide[0];
                var slider = this;
                var outgoing = this.querySelector('.et-pb-active-slide');
                this.querySelectorAll('.et_pb_video_box iframe, .et_pb_slide_video iframe').forEach(function (frame) {
                    if (next && contains(next, frame)) return;
                    var player = attach(frame);
                    if (!player) return;
                    // Divi captures this before its before-move event, then
                    // reapplies it after the fade. Preserve those exact bytes:
                    // URLSearchParams can otherwise re-encode unrelated flags.
                    var nativeSource = videoUrl(frame.src.replace(/\?autoplay=1$/, '').replace(/\?autoplay=1&(amp;)?/, '?').replace(/&(amp;)?autoplay=1/, ''));
                    // Navigation resets the outgoing iframe in Divi itself;
                    // never resume that video just because a tab becomes visible.
                    player.resumeVisible = false;
                    player.suspended = true;
                    var url = videoUrl(frame.src);
                    if (on(url.searchParams.get('autoplay'))) { url.searchParams.delete('autoplay'); player.internalSource = url.href; frame.src = url.href; player.refresh(false); }
                    if (outgoing && contains(outgoing, frame) && frame.closest('.et_pb_slider') === slider) {
                        sliderResets.set(frame, { slider: slider, source: url.href, nativeSource: nativeSource && nativeSource.href });
                    }
                    player.pause(true);
                });
                schedule();
            });
            window.jQuery(document).on('simple_slider_after_move_to.lividDivi', '.et_pb_slider', function (event, data) {
                var slider = this;
                var next = data && data.next_slide && data.next_slide[0];
                if (!next) return;
                this.querySelectorAll('.et_pb_video_box iframe, .et_pb_slide_video iframe').forEach(function (frame) {
                    if (!contains(next, frame)) return;
                    var reset = sliderResets.get(frame);
                    if (!reset || reset.slider !== slider) return;
                    sliderResets.delete(frame);
                    var url = videoUrl(frame.src);
                    if (!url || (url.href !== reset.source && url.href !== reset.nativeSource) || !visible(frame)) return;
                    // Divi clears/restores the outgoing src after hiding it.
                    // Chrome can retain that empty lazy document on return.
                    // A loaded cross-origin player is unreadable and must
                    // never be reloaded: recover only a proven blank document.
                    try {
                        if (!frame.contentWindow || frame.contentWindow.location.href !== 'about:blank') return;
                    } catch (error) { return; }
                    var player = attach(frame);
                    if (!player) return;
                    // Native Divi removes only the literal autoplay=1. Other
                    // true spellings must not restart the returned receiver.
                    if (on(url.searchParams.get('autoplay'))) { url.searchParams.delete('autoplay'); player.internalSource = url.href; }
                    frame.loading = 'eager';
                    frame.src = url.href;
                    player.refresh(true);
                });
                schedule();
            });
        }
        if (window.MutationObserver && document.body) new window.MutationObserver(schedule).observe(document.body, {
            childList: true, subtree: true, attributes: true, attributeFilter: ['src', 'class', 'style', 'hidden', 'aria-hidden']
        });
    }
    extendVideoPopup();
    window.addEventListener('load', function () { extendVideoPopup(); schedule(); });
    window.addEventListener('resize', schedule);
    window.addEventListener('pagehide', function () { pageHidden = true; scan(); });
    window.addEventListener('pageshow', function () { pageHidden = false; schedule(); });
    document.addEventListener('visibilitychange', scan);
    document.addEventListener('transitionend', schedule, true);
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init, { once: true });
    else init();
}());
