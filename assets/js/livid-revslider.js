/**
 * Livid player shim for Slider Revolution 7.
 *
 * SR7's engine builds every video layer through the `SR7.videoPlayer`
 * factory, whose constructor switches on `bg.video.type` and throws on
 * unknown types. This wraps the factory so `type: "livid"` resolves to a
 * player that renders the Livid embed and drives it over the embed's
 * Player.js (v2.0) receiver; every other type is delegated to SR's original
 * factory untouched.
 *
 * Because the embed exposes the full Player.js control surface
 * (play/pause/mute/setVolume/setCurrentTime/setLoop + play/pause/ended/
 * timeupdate events), the player object implements the same interface SR's
 * native HTML5 player does, so SR's orchestration — autoplay, start/end
 * trim, volume, loop, "next slide when ends", "pause module timer", "stop
 * other media", "rewind on slide start", poster-on-pause — all work.
 *
 * Loaded on the frontend whenever a slider renders, and inside the SR7
 * editor (the editor stage runs the same engine).
 */
(function () {
	'use strict';

	var cfg = window.lividRevSlider || {};
	var EMBED_BASE = cfg.embedBase || 'https://livid.com';

	function parseVideoId(url) {
		if (typeof url !== 'string' || url === '') return null;
		var m = /\/(?:watch|video|embed)\/([A-Za-z0-9_-]+)/.exec(url);
		if (m) return m[1];
		if (/^[A-Za-z0-9_-]+$/.test(url)) return url;
		return null;
	}

	function toSeconds(v) {
		if (v == null || v === '') return 0;
		if (isFinite(v)) return parseFloat(v);
		var parts = String(v).split(':');
		if (parts.length === 3) return parts[0] * 3600 + parts[1] * 60 + parseFloat(parts[2] || 0);
		if (parts.length === 2) return parts[0] * 60 + parseFloat(parts[1] || 0);
		return 0;
	}

	function truthy(v) {
		return v === true || v === 'true' || v === 1 || v === '1';
	}

	// Player.js v2.0 sender: post methods to the embed, route its events back.
	// One bridge per iframe; messages are matched by contentWindow so multiple
	// Livid layers on a page don't cross-talk.
	function PlayerjsBridge(iframe, origin) {
		this.iframe = iframe;
		this.origin = origin;
		this.handlers = {};
		var self = this;
		this._onMessage = function (e) {
			if (e.source !== iframe.contentWindow) return;
			var data = e.data;
			if (typeof data === 'string') {
				try { data = JSON.parse(data); } catch (x) { return; }
			}
			if (!data || data.context !== 'player.js' || !data.event) return;
			var h = self.handlers[data.event];
			if (h) h(data.value, data.listener);
		};
		window.addEventListener('message', this._onMessage);
	}

	PlayerjsBridge.prototype = {
		send: function (method, value, listener) {
			if (!this.iframe || !this.iframe.contentWindow) return;
			var msg = { context: 'player.js', version: '2.0', method: method };
			if (value !== undefined) msg.value = value;
			if (listener !== undefined) msg.listener = listener;
			try {
				this.iframe.contentWindow.postMessage(JSON.stringify(msg), this.origin || '*');
			} catch (e) { /* iframe may be gone mid-teardown */ }
		},
		on: function (event, handler) {
			this.handlers[event] = handler;
			this.send('addEventListener', event);
		},
		destroy: function () {
			window.removeEventListener('message', this._onMessage);
			this.handlers = {};
			this.iframe = null;
		},
	};

	// Mirrors SR7's base media-player state enum so lastPlayerState comparisons
	// and the values passed to SR's higher-level wiring line up.
	var STATES = { unstarted: -1, ended: 0, playing: 1, paused: 2 };

	// What the embed reports about playback, each to registered listeners only.
	var PLAYBACK_EVENTS = ['play', 'pause', 'ended', 'timeupdate'];
	var pauseSequence = 0;

	function LividPlayer(container, el, options) {
		this.container = container;
		this.containerId = container && container.id;
		this.el = el;
		this.options = options || {};
		this.type = 'livid';
		this.player = null;
		this.bridge = null;
		this.playerReady = false;
		this.hidden = false;
		this.muted = null;
		this.listeners = {};
		this.lastPlayerState = null;
		this.requestedAction = null;
		this.pauseCheck = null;
		this.pauseBy = null;
		this.currentTime = 0;

		// SR keeps a per-module registry of playing videos for "Stop Other
		// Media"; it keys players by (module id, container id).
		try {
			var info = window.SR7 && SR7.F && SR7.F.getLayer(el && el.id);
			this.id = info && info.id;
			this.skey = info && info.skey;
		} catch (e) { /* id stays undefined; stopPlayingMedias no-ops */ }

		this.start = toSeconds(this.options.start);
		this.end = toSeconds(this.options.end);
		this.isSlideBg = this.options.subtype === 'slidebg';
		// SR's "Show Poster if Paused" is a per-video toggle; canHide gates the
		// fade-to-poster in showHide (mobile respects Hide/Keep on Mobile).
		var poster = this.options.poster || {};
		this.canHide = truthy(poster.showOnPause);
	}

	LividPlayer.prototype = {
		constructor: LividPlayer,

		buildSrc: function () {
			var id = parseVideoId(this.options.src);
			if (!id) return null;

			var params = [];
			if (this.isSlideBg) {
				// Slide backgrounds autoplay muted+looping with no chrome; SR
				// itself forces autoPlay off for non-html5 slidebg and expects
				// the embed to drive itself.
				params.push('background=1', 'autoplay=1', 'muted=1', 'playsinline=1', 'keyboard=0');
				params.push('loop=' + (truthy(this.options.loop) ? '1' : '0'));
			} else {
				// Content videos: autoplay is driven by the embed's own muted
				// autoplay (URL param), because a browser won't honour a
				// script-initiated play() without a user gesture. Player.js
				// still layers real control (pause/volume/start-end/…) on top.
				// SR autoPlay is false | true | '1sttime' | 'no1sttime'; any
				// non-false value autoplays.
				var autoplay = this.options.autoPlay != null && this.options.autoPlay !== false && this.options.autoPlay !== 'false';
				if (autoplay) params.push('autoplay=1', 'muted=1');
				else if (truthy(this.options.mute)) params.push('muted=1');
				if (truthy(this.options.inline)) params.push('playsinline=1');
			}

			var src = EMBED_BASE + '/embed/' + encodeURIComponent(id);
			if (params.length) src += '?' + params.join('&');
			return src;
		},

		parseRatio: function () {
			var parts = String(this.options.ratio || '16:9').split(':');
			var x = parseFloat(parts[0]) || 16;
			var y = parseFloat(parts[1]) || 9;
			return x / y;
		},

		// background=1 fits the whole video inside the iframe, so "cover" is
		// simulated by oversizing the centred iframe to the video's ratio
		// (same approach as the Bricks integration).
		coverSize: function () {
			if (!this.player || !this.container) return;
			var ratio = this.parseRatio();
			var width = this.container.clientWidth;
			var height = width / ratio;
			if (height < this.container.clientHeight) {
				height = this.container.clientHeight;
				width = height * ratio;
			}
			this.player.style.width = Math.ceil(width) + 'px';
			this.player.style.height = Math.ceil(height) + 'px';
		},

		wantsCover: function () {
			var cover = this.options.cover;
			return this.isSlideBg && (cover == null || truthy(cover));
		},

		add: function () {
			if (this.player || !this.container) return;
			var src = this.buildSrc();
			if (!src) return;

			var iframe = document.createElement('iframe');
			iframe.className = 'sr7-livid-video';
			iframe.src = src;
			iframe.setAttribute('allow', 'autoplay; clipboard-write; encrypted-media; fullscreen; picture-in-picture; web-share');
			iframe.setAttribute('allowfullscreen', '');
			iframe.setAttribute('referrerpolicy', 'strict-origin-when-cross-origin');
			iframe.setAttribute('sandbox', 'allow-scripts allow-same-origin allow-popups allow-presentation');
			iframe.setAttribute('title', 'Livid video');
			iframe.setAttribute('loading', 'lazy');
			// SR's sr7.media.css starts media iframes at opacity:0 and fades
			// them in from the SDK "playing" callback; showHide manages the
			// container's opacity instead, so the iframe itself stays shown.
			iframe.style.cssText = 'width:100%;height:100%;border:0;display:block;opacity:1;';
			if (truthy(this.options.noInteract)) iframe.style.pointerEvents = 'none';

			this.container.style.width = '100%';
			this.container.style.height = '100%';
			this.container.appendChild(iframe);
			this.player = iframe;

			if (this.wantsCover()) {
				this.container.style.overflow = 'hidden';
				iframe.style.position = 'absolute';
				iframe.style.left = '50%';
				iframe.style.top = '50%';
				iframe.style.transform = 'translate(-50%, -50%)';
				if (typeof ResizeObserver === 'function') {
					this.resizeObserver = new ResizeObserver(this.coverSize.bind(this));
					this.resizeObserver.observe(this.container);
				}
				this.coverSize();
			}

			var origin;
			try { origin = new URL(src, location.href).origin; } catch (e) { origin = '*'; }
			this.bridge = new PlayerjsBridge(iframe, origin);
			// The iframe has not loaded yet, so the registrations these calls
			// post never reach the embed's Player.js receiver. They set the
			// handlers; onReady registers again once the receiver announces
			// itself, which it does unasked. Playback starts via play() (or
			// background=1 autoplay for slide backgrounds).
			this.bridge.on('ready', this.onReady.bind(this));
			this.bridge.on('play', this.onPlay.bind(this));
			this.bridge.on('pause', this.onPause.bind(this));
			this.bridge.on('ended', this.onEnded.bind(this));
			this.bridge.on('timeupdate', this.onTimeUpdate.bind(this));
			this.bridge.handlers.getPaused = function (paused, listener) {
				if (paused !== true || !listener || !this.pausePending() || listener !== this.pauseCheck.listener) return;
				// An already-paused embed need not send a pause event.
				this.pauseCheck = null;
				if (this.isPlaying()) this.onPause();
			}.bind(this);
		},

		onReady: function () {
			// The receiver sends play/pause/ended/timeupdate only to listeners
			// it has been told about, and it is listening now. Register on
			// every ready: an embed that reloaded has a new receiver.
			var bridge = this.bridge;
			if (bridge) {
				PLAYBACK_EVENTS.forEach(function (name) { bridge.send('addEventListener', name); });
			}

			if (this.playerReady) return;
			this.playerReady = true;

			// Apply the layer's settings now the receiver is live. Slide
			// backgrounds are driven entirely by background=1 (muted, looping,
			// autoplay) — touching volume here would unmute a silent bg.
			if (!this.isSlideBg) {
				if (this.muted === true || truthy(this.options.mute)) {
					this.bridge.send('mute');
					this.muted = true;
				} else if (this.options.volume != null && this.options.volume !== '') {
					this.bridge.send('setVolume', parseInt(this.options.volume, 10));
				}
				this.bridge.send('setLoop', truthy(this.options.loop));
				if (this.options.speed && parseFloat(this.options.speed) !== 1) {
					this.bridge.send('setPlaybackRate', parseFloat(this.options.speed));
				}
				if (this.start > 0) this.bridge.send('setCurrentTime', this.start);
			}

			this.dispatch('ready');
			if (this.el && this.el.dispatchEvent) {
				this.el.dispatchEvent(new CustomEvent('ready', { detail: { player: this } }));
			}

			// If SR asked for a pause before the receiver woke, honour it now
			// (play is handled by the pump in play()).
			if (this.requestedAction === 'pause') this.sendPause();
		},

		onPlay: function () {
			if (this.pausePending()) {
				// A play from before the last canvas click has just arrived.
				this.sendPause();
				return;
			}
			this.requestedAction = 'play';
			window.clearInterval(this._playPoll);
			this._playPoll = null;
			this.lastPlayerState = STATES.playing;
			this.pauseBy = null;
			this.stopPlayingMedias();
			this.playingList('add');
			this.dispatch('playing');
			this.showHide();
		},

		onPause: function () {
			this.pauseCheck = null;
			if (this.lastPlayerState === STATES.paused) return;
			this.lastPlayerState = STATES.paused;
			this.playingList('remove');
			this.dispatch('paused');
			this.showHide();
		},

		onEnded: function () {
			this.pauseCheck = null;
			this.lastPlayerState = STATES.ended;
			this.playingList('remove');
			this.dispatch('finished');
			this.showHide();
		},

		onTimeUpdate: function (value) {
			this.currentTime = value && value.seconds != null ? value.seconds : this.currentTime;
			// Enforce the "Till" trim ourselves (the embed doesn't know about
			// SR's start/end window). Slide backgrounds loop via the embed.
			if (!this.isSlideBg && this.end > 0 && this.currentTime >= this.end) {
				if (truthy(this.options.loop)) {
					this.bridge.send('setCurrentTime', this.start);
					this.bridge.send('play');
				} else {
					if (truthy(this.options.rewind)) this.bridge.send('setCurrentTime', this.start);
					this.bridge.send('pause');
					this.dispatch('finished');
				}
			}
			this.dispatch('timeupdate', value);
		},

		// --- SR player interface (called via the SR7.videoPlayer wrapper) ---

		play: function () {
			this.requestedAction = 'play';
			if (this._playPoll || (this.isPlaying() && !this.pausePending())) return;
			this.pauseCheck = null;
			if (this.bridge) this.bridge.send('play');
			// A play sent before the receiver can start playback can be lost.
			// Each attempt owns its interval and deadline until acknowledged.
			var self = this;
			var deadline = Date.now() + 20000;
			var poll = window.setInterval(function () {
				if (self._playPoll !== poll) return;
				if (!self.bridge || Date.now() >= deadline) {
					window.clearInterval(poll);
					self._playPoll = null;
					return;
				}
				self.bridge.send('play');
			}, 400);
			this._playPoll = poll;
		},

		pause: function (by) {
			this.pauseBy = by;
			this.requestedAction = 'pause';
			if (this._playPoll || this.isPlaying()) {
				this.pauseCheck = { deadline: 0 };
			}
			window.clearInterval(this._playPoll);
			this._playPoll = null;
			this.sendPause();
		},

		pausePending: function () {
			if (this.pauseCheck && this.pauseCheck.deadline && Date.now() >= this.pauseCheck.deadline) {
				this.pauseCheck = null;
			}
			return !!this.pauseCheck;
		},

		sendPause: function () {
			if (!this.bridge) return;
			this.bridge.send('pause');
			if (this.playerReady && this.pausePending()) {
				// Once confirmed, play events from the embed's own controls are
				// authoritative again. An unanswered check must also expire.
				if (!this.pauseCheck.deadline) this.pauseCheck.deadline = Date.now() + 2000;
				this.pauseCheck.listener = 'sr7-livid-pause-' + (++pauseSequence);
				this.bridge.send('getPaused', undefined, this.pauseCheck.listener);
			}
		},

		rewind: function (e) {
			if (this.bridge) this.bridge.send('setCurrentTime', this.start);
			if (e === 'pause' || this.requestedAction === 'pause') this.pause('rewind');
		},

		goto: function (t) {
			if (this.bridge) this.bridge.send('setCurrentTime', t);
		},

		toggle: function () {
			if (this._playPoll || (this.isPlaying() && !this.pausePending())) this.pause();
			else this.play();
		},

		mute: function () {
			this.muted = true;
			if (this.bridge) this.bridge.send('mute');
		},

		unmute: function () {
			this.muted = false;
			if (!this.bridge) return;
			this.bridge.send('unmute');
			if (this.options.volume != null && this.options.volume !== '') {
				this.bridge.send('setVolume', parseInt(this.options.volume, 10));
			}
		},

		updateSize: function () {
			if (this.wantsCover()) this.coverSize();
		},

		// SR registry of playing videos per module, for "Stop Other Media".
		playingList: function (op) {
			if (this.id == null || !window.SR7 || !SR7.M || !SR7.M[this.id]) return;
			var m = SR7.M[this.id];
			m.videosPlaying = m.videosPlaying || {};
			if (op === 'add') m.videosPlaying[this.containerId] = this;
			else if (op === 'remove') delete m.videosPlaying[this.containerId];
		},

		stopPlayingMedias: function () {
			if (String(this.options.stopAllMedia) === 'false') return;
			var m = window.SR7 && SR7.M && SR7.M[this.id];
			if (!m || !m.videosPlaying) return;
			for (var k in m.videosPlaying) {
				if (m.videosPlaying.hasOwnProperty(k) && k !== this.containerId) {
					try { m.videosPlaying[k].pause('auto'); } catch (e) { /* ignore */ }
				}
			}
		},

		hasPoster: function () {
			var poster = this.options.poster || {};
			if (typeof poster.src === 'string' && poster.src.trim()) return true;

			// A feed can supply its cover after the player was constructed.
			var rendered = this.el && this.el.querySelector && this.el.querySelector('sr7-poster');
			if (!rendered) return false;
			if (/url\(\s*["']?[^)"'\s]/i.test(rendered.style.backgroundImage)) return true;
			var image = rendered.querySelector('img[src]');
			return !!(image && image.getAttribute('src').trim());
		},

		// Keep a content video's controls reachable when there is no cover
		// to replace it. Slide backgrounds retain SR's hide-on-pause setting.
		showHide: function () {
			if (!this.container) return;
			if (this.lastPlayerState === STATES.playing) {
				this.container.style.opacity = '1';
				this.hidden = false;
			} else if (this.canHide && this.pauseBy !== 'scroll' &&
				(this.lastPlayerState === STATES.paused || this.lastPlayerState === STATES.ended)) {
				this.hidden = this.isSlideBg || this.hasPoster();
				this.container.style.opacity = this.hidden ? '0' : '1';
			}
		},

		isPlaying: function () { return this.lastPlayerState === STATES.playing; },
		isHidden: function () { return this.hidden; },
		isReady: function () { return this.playerReady; },

		hasEvent: function (name) { return this.listeners[name]; },
		addEvent: function (name, callback, params) {
			if (name !== undefined) this.listeners[name] = { callback: callback, params: params };
		},
		removeEvent: function (name) { delete this.listeners[name]; },
		dispatch: function (name, detail) {
			var l = this.listeners[name];
			if (l) l.callback(detail, l.params);
		},

		// html5-only canvas frame capture; not applicable to an iframe embed.
		largeControls: function () {},
		startCanvas: function () {},
		stopCanvas: function () {},
		drawCanvas: function () { return false; },

		remove: function () {
			window.clearInterval(this._playPoll);
			this._playPoll = null;
			this.pauseCheck = null;
			if (this.resizeObserver) {
				this.resizeObserver.disconnect();
				this.resizeObserver = null;
			}
			this.playingList('remove');
			if (this.bridge) {
				this.bridge.destroy();
				this.bridge = null;
			}
			if (!this.player) return;
			this.player.src = 'about:blank';
			if (this.player.parentNode) this.player.parentNode.removeChild(this.player);
			this.player = null;
			this.playerReady = false;
		},
	};

	function wrapFactory(Original) {
		if (typeof Original !== 'function' || Original.__lividWrapped) return Original;

		function VideoPlayer(container, el, options) {
			if (options && options.type === 'livid') {
				this.player = new LividPlayer(container, el, options);
				return;
			}
			return new Original(container, el, options);
		}

		// The factory's own methods (add/remove/play/...) all delegate to
		// this.player, so inheriting its prototype makes livid instances
		// behave identically to native ones.
		VideoPlayer.prototype = Object.create(Original.prototype);
		VideoPlayer.prototype.constructor = VideoPlayer;
		try {
			Object.setPrototypeOf(VideoPlayer, Original);
		} catch (e) { /* static inheritance is best-effort */ }
		VideoPlayer.__lividWrapped = true;
		return VideoPlayer;
	}

	// sr7.js may run before or after this script (it can be delivered async
	// by SR's resource manager). Wrap immediately when possible, otherwise
	// trap the factory assignment.
	window.SR7 = window.SR7 || {};

	if (window.SR7.videoPlayer) {
		window.SR7.videoPlayer = wrapFactory(window.SR7.videoPlayer);
		return;
	}

	try {
		var stored;
		Object.defineProperty(window.SR7, 'videoPlayer', {
			configurable: true,
			enumerable: true,
			get: function () { return stored; },
			set: function (value) { stored = wrapFactory(value); },
		});
	} catch (e) {
		var poll = window.setInterval(function () {
			if (window.SR7 && window.SR7.videoPlayer) {
				window.SR7.videoPlayer = wrapFactory(window.SR7.videoPlayer);
				window.clearInterval(poll);
			}
		}, 50);
		window.setTimeout(function () { window.clearInterval(poll); }, 20000);
	}
})();
