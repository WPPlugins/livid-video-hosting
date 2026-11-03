/** Avada playback lifecycle over the Livid embed's Player.js protocol. */
(function () {
    'use strict';
    if (window.LividAvadaPlayer) return;
    var config = window.lividAvada || {};
    var hosts = config.hosts || ['livid.com', 'staging.livid.com'];
    var players = new Map();
    var posters = new Map();
    var closedOffCanvas = new WeakSet();
    var transitioningSliders = new WeakSet();
    var nextId = 0;
    var pendingScan = false;
    var on = function (value) { return /^(1|true|yes|on)$/i.test(String(value)); };

    function source(value) {
        try {
            var url = new URL(value, window.location.href);
            if (['http:', 'https:'].indexOf(url.protocol) < 0 || url.username || url.password ||
                hosts.indexOf(url.hostname.toLowerCase().replace(/^www\./, '')) < 0 ||
                !/^\/embed\/[A-Za-z0-9_-]+\/?$/.test(url.pathname)) return null;
            return url;
        } catch (error) { return null; }
    }
    function elementSource(element) {
        if (!element) return null;
        var direct = source(element.src);
        if (direct) return direct;
        // Avada lazySizes navigates contentWindow rather than changing src.
        // Accept only its exact transparent SVG, with its own loading marker;
        // arbitrary data URLs or foreign iframe URLs cannot opt into this path.
        var placeholder;
        try { placeholder = decodeURIComponent(element.getAttribute('src') || ''); } catch (error) { return null; }
        if (!/^data:image\/svg\+xml,<svg xmlns='http:\/\/www\.w3\.org\/2000\/svg' width='(\d+)' height='(\d+)' viewBox='0 0 \1 \2'><rect width='\1' height='\2' fill-opacity="0"\/><\/svg>$/.test(placeholder) ||
            !/(^|\s)lazy(?:load|loading|loaded)(\s|$)/.test(element.getAttribute('class') || '')) return null;
        return source(element.getAttribute('data-orig-src'));
    }
    function contained(root, element) { return root === element || (root && root.contains && root.contains(element)); }
    function visible(element, background) {
        if (document.hidden || element.isConnected === false) return false;
        for (var node = element; node && node.nodeType === 1; node = node.parentElement) {
            // Native Off Canvas keeps visible styles during its exit animation.
            if (node.classList && node.classList.contains('awb-off-canvas-wrap') &&
                (closedOffCanvas.has(node) || !node.classList.contains('awb-show'))) return false;
            if (node.classList && node.classList.contains('awb-off-canvas') && node.classList.contains('is-closing')) return false;
            // Decorative backgrounds are hidden from assistive technology,
            // while remaining visually present and eligible to play.
            var decorative = background && (node === element || node.hasAttribute('data-livid-avada-background'));
            if (node.hidden || (!decorative && node.getAttribute('aria-hidden') === 'true')) return false;
            var style = window.getComputedStyle(node);
            if (style.display === 'none' || style.visibility === 'hidden' || style.visibility === 'collapse') return false;
        }
        return !element.getClientRects || element.getClientRects().length > 0;
    }
    function sliderFor(element) {
        var node = element.closest('.flexslider');
        var jq = window.jQuery;
        return node && jq && jq(node).data('flexslider');
    }
    function slideCurrent(player, slider) {
        if (!slider || !slider.slides || typeof slider.slides.eq !== 'function') return true;
        return contained(slider.slides.eq(slider.currentSlide)[0], player.element);
    }
    function slideActive(player) {
        var slider = sliderFor(player.element);
        return !transitioningSliders.has(slider) && slideCurrent(player, slider);
    }
    function emit(player, event, value) {
        (player.handlers[event] || []).slice().forEach(function (callback) { callback(value); });
        player.element.dispatchEvent(new CustomEvent('livid:' + event, { bubbles: true, detail: { player: player, value: value } }));
    }
    function Player(element, url, options) {
        var self = this;
        this.element = element;
        this.url = url;
        this.origin = url.origin;
        this.listener = 'livid-avada-' + (++nextId);
        this.handlers = {};
        this.readyState = false;
        this.destroyed = false;
        this.playing = false;
        this.started = false;
        this.completed = false;
        this.pendingPlayback = null;
        this.volume = null;
        this.internalPause = false;
        this.resumeVisible = false;
        this.resumeCheck = null;
        this.resumeCheckSequence = 0;
        this.autoplay = options.autoplay !== undefined ? on(options.autoplay) : on(element.getAttribute('data-livid-autoplay') || url.searchParams.get('autoplay'));
        this.background = options.background !== undefined ? on(options.background) : on(element.getAttribute('data-livid-background'));
        this.muted = options.muted !== undefined ? on(options.muted) : on(element.getAttribute('data-livid-muted') || url.searchParams.get('muted'));
        this.loop = options.loop !== undefined ? on(options.loop) : on(element.getAttribute('data-livid-loop') || url.searchParams.get('loop'));
        this.readyPromise = new Promise(function (resolve) { self.resolveReady = resolve; });
        this.message = function (event) { self.receive(event); };
        this.load = function () {
            self.cancelResumeCheck();
            if (self.readyState) {
                self.readyPromise = new Promise(function (resolve) { self.resolveReady = resolve; });
            }
            if (self.playing && self.pendingPlayback !== 'pause') self.pendingPlayback = 'play';
            self.playing = false;
            self.readyState = false;
            self.handshake();
        };
        window.addEventListener('message', this.message);
        element.addEventListener('load', this.load);
        this.handshake();
    }
    Player.prototype.post = function (method, value, listener) {
        var current = elementSource(this.element);
        if (this.destroyed || !this.element.contentWindow || !current || current.href !== this.url.href) return;
        var message = { context: 'player.js', version: '2.0', method: method, listener: listener || this.listener };
        if (value !== undefined) message.value = value;
        this.element.contentWindow.postMessage(JSON.stringify(message), this.origin);
    };
    Player.prototype.cancelResumeCheck = function () {
        if (this.resumeCheck) window.clearTimeout(this.resumeCheck.timeout);
        this.resumeCheck = null;
    };
    Player.prototype.checkResume = function () {
        var self = this;
        var check = { listener: this.listener + '-paused-' + (++this.resumeCheckSequence) };
        this.resumeCheck = check;
        // Keep the previous resume behavior if a receiver cannot answer its
        // standard getter. Late replies cannot affect a newer suspension.
        check.timeout = window.setTimeout(function () {
            if (self.resumeCheck !== check) return;
            self.cancelResumeCheck();
            sync();
        }, 1800);
        this.post('getPaused', undefined, check.listener);
    };
    Player.prototype.handshake = function () {
        var self = this;
        window.clearInterval(this.poll);
        window.clearTimeout(this.timeout);
        this.post('addEventListener', 'ready');
        this.poll = window.setInterval(function () { self.post('addEventListener', 'ready'); }, 500);
        // Stop polling a failed embed. A later genuine ready event or iframe load
        // can still recover it; do not invent a ready result on timeout.
        this.timeout = window.setTimeout(function () { window.clearInterval(self.poll); }, 20000);
    };
    Player.prototype.receive = function (event) {
        if (this.destroyed || event.source !== this.element.contentWindow || event.origin !== this.origin) return;
        var current = elementSource(this.element);
        if (!current || current.href !== this.url.href) return;
        var data = event.data;
        if (typeof data === 'string') { try { data = JSON.parse(data); } catch (error) { return; } }
        if (!data || data.context !== 'player.js') return;
        if (this.resumeCheck && data.event === 'getPaused' && data.listener === this.resumeCheck.listener && typeof data.value === 'boolean') {
            this.cancelResumeCheck();
            if (data.value && !this.completed) { this.playing = false; this.pause(); }
            sync();
            return;
        }
        if (data.listener && data.listener !== this.listener) return;
        if (data.event === 'ready') {
            if (this.readyState) return;
            this.readyState = true;
            window.clearInterval(this.poll);
            window.clearTimeout(this.timeout);
            var self = this;
            ['play', 'pause', 'ended', 'timeupdate'].forEach(function (name) { self.post('addEventListener', name); });
            if (this.muted) this.post('mute');
            if (this.volume !== null) { this.post(this.volume === 0 ? 'mute' : 'unmute'); this.post('setVolume', this.volume * 100); }
            if (this.loop) this.post('setLoop', true);
            this.resolveReady(this);
            emit(this, 'ready', data.value);
            if (this.pendingPlayback === 'pause') this.post('pause');
            else if (this.pendingPlayback === 'play' && visible(this.element, this.background) && slideActive(this)) this.play();
            sync();
            return;
        }
        if (!this.readyState || ['play', 'pause', 'ended', 'timeupdate'].indexOf(data.event) < 0) return;
        // Remote events can already be queued when a visitor requests pause.
        // Keep that request until its acknowledgement; an older play/ended
        // event must not turn it into visibility resume or slide replay.
        if ((data.event === 'play' || data.event === 'ended') && this.pendingPlayback === 'pause' && !this.internalPause) {
            this.playing = data.event === 'play';
            if (this.playing) this.post('pause');
            return;
        }
        var slider = sliderFor(this.element);
        if (data.event === 'play') {
            this.playing = true;
            this.pendingPlayback = null;
            this.internalPause = false;
            if (!visible(this.element, this.background) || !slideActive(this)) { this.pause(true); return; }
            // An iframe can autoplay independently while its container is
            // hidden. Only visible playback consumes the first autoplay.
            this.cancelResumeCheck();
            this.resumeVisible = false;
            this.started = true;
            this.completed = false;
            if (slider && typeof slider.pause === 'function') slider.pause();
        }
        if (data.event === 'pause') {
            this.playing = false;
            this.pendingPlayback = null;
            if (!this.internalPause) {
                this.resumeVisible = false;
                this.started = true;
                this.completed = false;
                // Resume configured cycling after pause, without enabling a
                // slideshow the author explicitly disabled.
                if (slider && (!slider.vars || slider.vars.slideshow !== false) && !this.loop && slideActive(this) && typeof slider.play === 'function') slider.play();
            }
            this.internalPause = false;
        }
        if (data.event === 'ended') {
            this.playing = false;
            this.completed = true;
            this.pendingPlayback = null;
            if (!this.loop && slider && slideActive(this) && typeof slider.flexAnimate === 'function' && typeof slider.getTarget === 'function') slider.flexAnimate(slider.getTarget('next'));
        }
        emit(this, data.event, data.value);
    };
    Player.prototype.ready = function () { return this.readyPromise; };
    Player.prototype.play = function () {
        this.cancelResumeCheck();
        this.resumeVisible = false;
        this.pendingPlayback = 'play';
        this.internalPause = false;
        if (this.readyState && visible(this.element, this.background) && slideActive(this)) this.post('play');
    };
    Player.prototype.pause = function (internal) {
        this.internalPause = !!internal;
        this.pendingPlayback = 'pause';
        if (!internal) { this.cancelResumeCheck(); this.resumeVisible = false; this.started = true; this.completed = false; }
        if (this.readyState) this.post('pause');
    };
    // Public volume uses Vimeo's 0..1 convention; Player.js expects 0..100.
    Player.prototype.setVolume = function (volume) {
        if (!Number.isFinite(Number(volume))) return;
        this.volume = Math.max(0, Math.min(1, Number(volume)));
        if (this.readyState) { this.post(this.volume === 0 ? 'mute' : 'unmute'); this.post('setVolume', this.volume * 100); }
    };
    Player.prototype.on = function (event, callback) { if (typeof callback === 'function') (this.handlers[event] || (this.handlers[event] = [])).push(callback); return this; };
    Player.prototype.off = function (event, callback) { this.handlers[event] = callback ? (this.handlers[event] || []).filter(function (handler) { return handler !== callback; }) : []; return this; };
    Player.prototype.destroy = function () {
        if (this.destroyed) return;
        this.post('pause');
        var self = this;
        ['ready', 'play', 'pause', 'ended', 'timeupdate'].forEach(function (name) { self.post('removeEventListener', name); });
        this.destroyed = true;
        this.cancelResumeCheck();
        window.clearInterval(this.poll);
        window.clearTimeout(this.timeout);
        window.removeEventListener('message', this.message);
        this.element.removeEventListener('load', this.load);
        this.handlers = {};
        players.delete(this.element);
    };
    function attach(element, options) {
        var url = elementSource(element);
        if (!url) return null;
        var old = players.get(element);
        if (old && old.url.href === url.href) return old;
        if (old) old.destroy();
        var player = new Player(element, url, options || {});
        players.set(element, player);
        return player;
    }
    function suspend(player, resume) {
        // A visitor's pause takes precedence even before its asynchronous
        // acknowledgement updates playing. Do not convert it to a resume.
        if (player.pendingPlayback === 'pause' && !player.internalPause) return;
        if (resume && (player.playing || player.pendingPlayback === 'play')) {
            // The visitor may have paused inside the iframe before its pause
            // event reaches us. Snapshot its state before our own pause; a
            // later hidden scan would otherwise only observe our command.
            if (!player.resumeVisible && player.playing && player.readyState && !player.internalPause && player.pendingPlayback !== 'play') player.checkResume();
            player.resumeVisible = true;
        }
        player.pause(true);
    }
    function sync() {
        players.forEach(function (player, element) {
            var current = elementSource(element);
            if (element.isConnected === false || !current || player.url.href !== current.href) { player.destroy(); return; }
            var slider = sliderFor(element);
            var currentSlide = slideCurrent(player, slider);
            // Completed autoplay slides replay on a later visit, just as
            // Avada's Vimeo path does. Wait until the slide has actually left
            // so intermediate animation scans cannot restart the ending video.
            if (slider && !currentSlide && player.autoplay && player.completed) {
                player.started = false;
            }
            var active = visible(element, player.background) && currentSlide && !transitioningSliders.has(slider);
            if (!active) {
                if (player.playing || player.pendingPlayback === 'play' || (player.autoplay && !player.started)) {
                    suspend(player, player.background || sliderFor(element));
                }
            } else if (!player.resumeCheck && ((player.autoplay && !player.started && player.pendingPlayback !== 'play') || player.resumeVisible)) {
                player.resumeVisible = false;
                player.play();
            }
            if (slider && slider.vars && !slider.__lividAvadaCallbacks) {
                slider.__lividAvadaCallbacks = true;
                var before = slider.vars.before;
                var after = slider.vars.after;
                slider.vars.before = function () {
                    var current = this;
                    // Native currentSlide/animating can change before the CSS
                    // animation ends. Keep both slides paused until after,
                    // including while an asynchronous getter settles.
                    transitioningSliders.add(slider);
                    players.forEach(function (item) { if (sliderFor(item.element) === slider) suspend(item, item.autoplay && item.playing); });
                    if (typeof before === 'function') before.apply(current, arguments);
                };
                slider.vars.after = function () { transitioningSliders.delete(slider); if (typeof after === 'function') after.apply(this, arguments); sync(); };
            }
        });
    }
    function each(root, query, callback) {
        if (root.matches && root.matches(query)) callback(root);
        if (root.querySelectorAll) root.querySelectorAll(query).forEach(callback);
    }
    function loadFacade(button) {
        if (button.__lividLoaded) return;
        var url = source(button.getAttribute('data-livid-src'));
        if (!url) return;
        button.__lividLoaded = true;
        var iframe = document.createElement('iframe');
        iframe.src = url.href;
        iframe.setAttribute('data-livid-avada-player', '1');
        ['data-livid-muted', 'data-livid-loop'].forEach(function (attr) { if (button.hasAttribute(attr)) iframe.setAttribute(attr, button.getAttribute(attr)); });
        iframe.title = button.getAttribute('data-livid-title') || 'Livid video';
        iframe.setAttribute('allow', 'autoplay; clipboard-write; encrypted-media; fullscreen; picture-in-picture; web-share');
        iframe.setAttribute('allowfullscreen', '');
        iframe.setAttribute('sandbox', 'allow-scripts allow-same-origin allow-popups allow-presentation');
        iframe.setAttribute('referrerpolicy', 'strict-origin-when-cross-origin');
        iframe.style.cssText = button.getAttribute('data-livid-iframe-style') || 'display:block;width:100%;height:100%;border:0';
        button.replaceWith(iframe);
        var player = attach(iframe);
        if (player) player.play();
        iframe.focus();
    }
    function facade(button) {
        if (button.__lividFacade) return;
        button.__lividFacade = true;
        button.addEventListener('click', function () { loadFacade(button); });
        var url = source(button.getAttribute('data-livid-src'));
        if (!url || button.querySelector('img')) return;
        var show = function (value) {
            var poster;
            try { poster = new URL(value); } catch (error) { return; }
            if (['http:', 'https:'].indexOf(poster.protocol) < 0 || poster.username || poster.password || button.isConnected === false || button.__lividLoaded || button.querySelector('img')) return;
            var image = document.createElement('img');
            image.src = poster.href;
            image.alt = '';
            image.loading = 'lazy';
            image.referrerPolicy = 'strict-origin-when-cross-origin';
            image.style.cssText = 'position:absolute;inset:0;width:100%;height:100%;object-fit:cover;pointer-events:none';
            image.addEventListener('error', function () { image.remove(); });
            button.insertBefore(image, button.firstChild);
        };
        var poster = button.getAttribute('data-livid-poster');
        if (poster) { show(poster); return; }
        // Live Builder can change the URL without a PHP render. Fetch public
        // oEmbed metadata through our authenticated same-site cache endpoint.
        var endpoint = button.getAttribute('data-livid-thumbnail-endpoint') || config.thumbnailEndpoint;
        var nonce = button.getAttribute('data-livid-thumbnail-nonce') || config.nonce;
        if (!endpoint || !nonce || !window.fetch) return;
        var canonical = url.origin + url.pathname;
        if (!posters.has(canonical)) {
            var request;
            try { request = new URL(endpoint, window.location.href); } catch (error) { return; }
            if (request.origin !== new URL(window.location.href).origin) return;
            request.searchParams.set('url', canonical);
            posters.set(canonical, window.fetch(request.href, { credentials: 'same-origin', headers: { 'X-WP-Nonce': nonce } })
                .then(function (response) { return response.ok ? response.json() : null; })
                .then(function (data) { return data && data.thumbnail_url; })
                .catch(function () { return null; }));
        }
        posters.get(canonical).then(show);
    }
    function scan(root) {
        root = root || document;
        each(root, 'iframe', function (element) {
            // Featured portfolio embeds retain Avada's native full-video /
            // flexslider wrappers when the migration changes only their URL.
            if (element.hasAttribute('data-livid-avada-player') || element.closest('.full-video, .fusion-flexslider')) attach(element);
        });
        each(root, 'button[data-livid-facade]', facade);
        sync();
    }
    function schedule() {
        if (pendingScan) return;
        pendingScan = true;
        window.setTimeout(function () { pendingScan = false; scan(document); }, 0);
    }
    window.LividAvadaPlayer = {
        attach: attach, scan: scan, sync: sync,
        pause: function (root) { players.forEach(function (player, element) { if (contained(root || document, element)) player.pause(); }); },
        destroy: function (root) { players.forEach(function (player, element) { if (contained(root || document, element)) player.destroy(); }); }
    };
    function init() {
        scan(document);
        if (window.MutationObserver) new window.MutationObserver(schedule).observe(document.documentElement, { childList: true, subtree: true, attributes: true, attributeFilter: ['class', 'style', 'hidden', 'aria-hidden', 'src', 'data-orig-src'] });
        if (window.jQuery) {
            window.jQuery(window).on('fusion-dynamic-content-render fusion-element-render-fusion_livid_video fusion-element-render-fusion_builder_container fusion-element-render-fusion_postslider fusion-element-render-fusion_recent_posts awb-privacy-placeholders-removed', schedule);
            window.jQuery(document).on('hidden.bs.modal', '.fusion-modal', function () {
                var modal = this;
                players.forEach(function (player, element) {
                    if (!contained(modal, element)) return;
                    // Modal closure is a visibility pause for backgrounds. Keep
                    // an earlier visibility sync's resume intent intact, while
                    // ordinary videos wait for the visitor to play them again.
                    if (player.background) suspend(player, true);
                    else player.pause();
                });
            });
            window.jQuery(document).on('awb-oc-closed', '.awb-off-canvas-wrap', function () {
                var canvas = this;
                closedOffCanvas.add(canvas);
                players.forEach(function (player, element) {
                    if (!contained(canvas, element)) return;
                    if (player.background) suspend(player, true);
                    else player.pause();
                });
            });
            window.jQuery(document).on('awb-oc-opened', '.awb-off-canvas-wrap', function () {
                closedOffCanvas.delete(this);
                scan(this);
            });
        }
    }
    window.addEventListener('resize', schedule);
    window.addEventListener('load', schedule);
    document.addEventListener('visibilitychange', function () { sync(); });
    document.addEventListener('transitionend', schedule, true);
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init, { once: true });
    else init();
}());
