/**
 * Vimeo.Player-compatible facade for Livid videos in LearnDash progression.
 *
 * LearnDash owns completion, resume cookies, focus pausing, and auto-complete.
 * This adapter only translates its Vimeo SDK calls to the Player.js receiver
 * already exposed by the Livid embed.
 */
(function () {
	'use strict';

	var cfg = window.lividLearnDash || {};
	var hosts = Array.isArray(cfg.hosts) ? cfg.hosts.map(function (host) {
		return String(host).toLowerCase();
	}) : ['livid.com', 'staging.livid.com'];
	var Vimeo = window.Vimeo;
	var NativePlayer = Vimeo && Vimeo.Player;

	if (typeof NativePlayer !== 'function' || NativePlayer.__lividLearnDashWrapped) return;

	var END_EPSILON_SECONDS = 0.05;
	var MAX_SEEK_RETRIES = 2;
	var SEEK_CONFIRM_EPSILON_SECONDS = 1;
	var nextListenerId = 0;

	function listenerId() {
		nextListenerId += 1;
		return 'livid-ld-' + Date.now().toString(36) + '-' + nextListenerId.toString(36);
	}

	function trueQueryFlag(value) {
		return value === '1' || value === 'true';
	}

	function resolveIframe(target) {
		var element = target;
		if (element && typeof element === 'object' && !element.tagName && element[0]) {
			element = element[0];
		}
		if (typeof target === 'string') element = document.getElementById(target);
		if (!element) return null;
		if (String(element.tagName || '').toLowerCase() === 'iframe') return element;
		return typeof element.querySelector === 'function' ? element.querySelector('iframe') : null;
	}

	function iframeUrl(iframe) {
		if (!iframe || !iframe.src) return null;
		try {
			var url = new URL(iframe.src, window.location.href);
			if (url.protocol !== 'https:' && url.protocol !== 'http:') return null;
			if (hosts.indexOf(url.hostname.toLowerCase()) === -1) return null;
			if (!/^\/(?:watch|video|embed)\/[A-Za-z0-9_-]+\/?$/.test(url.pathname)) return null;
			return url;
		} catch (e) {
			return null;
		}
	}

	function LividPlayer(iframe, url) {
		this.element = iframe;
		this.origin = url.origin;
		this.videoId = url.pathname.split('/').filter(Boolean).pop();
		this.handlers = {};
		this.subscriptions = {};
		this.pending = {};
		this.currentTime = 0;
		this.duration = 0;
		this.paused = true;
		this.ended = false;
		var loopParam = url.searchParams.get('loop');
		this.loop = trueQueryFlag(loopParam) || (
			loopParam === null && trueQueryFlag(url.searchParams.get('background'))
		);
		this.pendingSeek = null;
		this.destroyed = false;
		this.readyValue = undefined;
		this.readyResolved = false;
		this.receiverReady = false;
		this.deferredCommands = [];

		var self = this;
		this.readyPromise = new Promise(function (resolve) {
			self.resolveReady = resolve;
		});
		this.onMessage = function (event) {
			self.receive(event);
		};
		window.addEventListener('message', this.onMessage);

		this.readyListener = listenerId();
		this.subscribe('ready', this.readyListener);
		// LearnDash polls Vimeo getters instead of registering for timeupdate.
		// Keep this internal subscription so resume confirmation/retries and exact-
		// endpoint completion work even when no consumer requests the event.
		this.subscriptions.timeupdate = listenerId();
		this.subscribe('timeupdate', this.subscriptions.timeupdate);
		this.pollReady = function () {
			if (self.receiverReady || self.destroyed) {
				window.clearInterval(self.readyPoll);
				return;
			}
			self.subscribe('ready', self.readyListener);
		};
		this.readyPoll = window.setInterval(this.pollReady, 250);
		this.readyTimeout = window.setTimeout(function () {
			// LearnDash never attaches a rejection handler. Resolve safely and let
			// subsequent getter fallbacks keep the lesson locked if the embed failed.
			// Keep a slower handshake alive so a late iframe can still receive the
			// event subscriptions and one-shot resume seek.
			self.resolveReadyFallback();
			window.clearInterval(self.readyPoll);
			self.readyPoll = window.setInterval(self.pollReady, 2000);
		}, 20000);
	}

	LividPlayer.prototype = {
		constructor: LividPlayer,

		post: function (method, value, listener) {
			if (this.destroyed || !this.element || !this.element.contentWindow) return;
			var message = { context: 'player.js', version: '2.0', method: method };
			if (value !== undefined) message.value = value;
			if (listener) message.listener = listener;
			this.element.contentWindow.postMessage(JSON.stringify(message), this.origin);
		},

		subscribe: function (event, listener) {
			this.post('addEventListener', event, listener);
		},

		receive: function (event) {
			if (this.destroyed || event.source !== this.element.contentWindow || event.origin !== this.origin) return;
			var data = event.data;
			if (typeof data === 'string') {
				try { data = JSON.parse(data); } catch (e) { return; }
			}
			if (!data || data.context !== 'player.js' || typeof data.event !== 'string') return;

			if (data.listener && this.pending[data.listener]) {
				var pending = this.pending[data.listener];
				delete this.pending[data.listener];
				window.clearTimeout(pending.timeout);
				pending.resolve(data.value);
				return;
			}

			if (data.event === 'ready') {
				this.markReady(data.value);
				return;
			}
			var subscription = this.subscriptions[data.event];
			if (data.listener && subscription && data.listener !== subscription) return;
			if (data.event === 'timeupdate' && data.value) {
				if (isFinite(data.value.seconds)) this.currentTime = Number(data.value.seconds);
				if (isFinite(data.value.duration)) this.duration = Number(data.value.duration);
				this.reconcilePendingSeek();
				if (!this.isAtEnd()) this.ended = false;
			}
			if (data.event === 'play') {
				this.paused = false;
				if (!this.isAtEnd()) this.ended = false;
			}
			if (data.event === 'pause') this.paused = true;
			if (data.event === 'ended') {
				this.paused = true;
				if (this.ended || this.loop) return;
				this.ended = true;
			}

			var value = data.value;
			if (data.event === 'play' || data.event === 'pause' || data.event === 'timeupdate' || data.event === 'ended') {
				value = this.playbackData(data.event, value);
			}
			this.dispatch(data.event, value, data.listener);

			if (data.event === 'timeupdate') this.completeAtEnd();
		},

		isAtEnd: function () {
			return !this.loop && this.duration > 0 && this.currentTime >= this.duration - END_EPSILON_SECONDS;
		},

		reconcilePendingSeek: function () {
			var seek = this.pendingSeek;
			if (!seek) return;
			if (Math.abs(this.currentTime - seek.seconds) <= SEEK_CONFIRM_EPSILON_SECONDS) {
				this.pendingSeek = null;
				return;
			}
			if (this.receiverReady && seek.retries < MAX_SEEK_RETRIES) {
				// Chromium can replace Livid's media node during hydration. Retry a
				// requested resume position until a playback update confirms it.
				seek.retries += 1;
				this.post('setCurrentTime', seek.seconds);
			}
		},

		observeGetter: function (method, value) {
			if (!isFinite(value)) return;
			if (method === 'getDuration') {
				this.duration = Math.max(0, Number(value));
			} else if (method === 'getCurrentTime') {
				this.currentTime = Math.max(0, Number(value));
				this.reconcilePendingSeek();
			} else {
				return;
			}
			if (!this.isAtEnd()) this.ended = false;
			this.completeAtEnd();
		},

		completeAtEnd: function () {
			if (this.pendingSeek || !this.isAtEnd() || this.ended) return;
			// A seek to the exact duration does not reliably produce a native
			// ended event. The getter path is also needed because LearnDash polls
			// current time every 2.5 seconds even when no timeupdate event arrives.
			this.paused = true;
			this.ended = true;
			this.dispatch('ended', this.playbackData('ended'), this.subscriptions.ended);
		},

		playbackData: function (event, value) {
			var data = value && typeof value === 'object' ? Object.assign({}, value) : {};
			var duration = isFinite(data.duration) ? Number(data.duration) : this.duration;
			var seconds = isFinite(data.seconds) ? Number(data.seconds) : this.currentTime;
			if (event === 'ended' && duration > 0) seconds = duration;
			var percent = isFinite(data.percent)
				? Number(data.percent)
				: (duration > 0 ? seconds / duration : 0);
			data.seconds = Math.max(0, seconds || 0);
			data.duration = Math.max(0, duration || 0);
			data.percent = Math.max(0, Math.min(1, percent || 0));
			return data;
		},

		markReady: function (value) {
			if (this.receiverReady) return;
			this.receiverReady = true;
			this.readyValue = value;
			window.clearInterval(this.readyPoll);
			window.clearTimeout(this.readyTimeout);
			if (!this.readyResolved) {
				this.readyResolved = true;
				this.resolveReady(value);
			}
			this.dispatch('ready', value);

			var self = this;
			Object.keys(this.subscriptions).forEach(function (event) {
				if (event !== 'ready') self.subscribe(event, self.subscriptions[event]);
			});
			var commands = this.deferredCommands;
			this.deferredCommands = [];
			commands.forEach(function (command) {
				self.post(command.method, command.value);
			});
		},

		resolveReadyFallback: function () {
			if (this.readyResolved) return;
			this.readyResolved = true;
			this.resolveReady();
		},

		deferCommand: function (method, value) {
			var playback = method === 'play' || method === 'pause';
			this.deferredCommands = this.deferredCommands.filter(function (command) {
				return playback
					? command.method !== 'play' && command.method !== 'pause'
					: command.method !== method;
			});
			this.deferredCommands.push({ method: method, value: value });
		},

		dispatch: function (event, value, listener) {
			var subscription = this.subscriptions[event];
			if (listener && subscription && listener !== subscription) return;
			var callbacks = (this.handlers[event] || []).slice();
			callbacks.forEach(function (callback) {
				callback(value);
			});
		},

		ready: function () {
			return this.readyPromise;
		},

		on: function (event, callback) {
			if (typeof callback !== 'function') return;
			this.handlers[event] = this.handlers[event] || [];
			if (this.handlers[event].indexOf(callback) === -1) this.handlers[event].push(callback);
			if (event === 'ready' && this.receiverReady) {
				var readyValue = this.readyValue;
				Promise.resolve().then(function () { callback(readyValue); });
				return;
			}
			if (!this.subscriptions[event]) {
				this.subscriptions[event] = listenerId();
				this.subscribe(event, this.subscriptions[event]);
			}
		},

		off: function (event, callback) {
			var callbacks = this.handlers[event] || [];
			if (typeof callback === 'function') {
				this.handlers[event] = callbacks.filter(function (item) { return item !== callback; });
			} else {
				this.handlers[event] = [];
			}
			if (event !== 'timeupdate' && this.handlers[event].length === 0 && this.subscriptions[event]) {
				this.post('removeEventListener', event, this.subscriptions[event]);
				delete this.subscriptions[event];
			}
		},

		get: function (method, fallback) {
			var self = this;
			return this.ready().then(function () {
				return new Promise(function (resolve) {
					var id = listenerId();
					var done = function (value) {
						var valid = value !== undefined && value !== null && !(typeof value === 'number' && !isFinite(value));
						if (valid) self.observeGetter(method, value);
						resolve(valid ? value : fallback);
					};
					self.pending[id] = {
						resolve: done,
						timeout: window.setTimeout(function () {
							delete self.pending[id];
							done(undefined);
						}, 1800),
					};
					self.post(method, undefined, id);
				});
			});
		},

		set: function (method, value) {
			var self = this;
			return this.ready().then(function () {
				if (!self.receiverReady) self.deferCommand(method, value);
				self.post(method, value);
			});
		},

		play: function () { return this.set('play'); },
		pause: function () { return this.set('pause'); },
		getPaused: function () { return this.get('getPaused', this.paused); },
		getDuration: function () { return this.get('getDuration', this.duration); },
		getCurrentTime: function () { return this.get('getCurrentTime', this.currentTime); },
		getVideoId: function () { return Promise.resolve(this.videoId); },
		getVolume: function () { return this.get('getVolume', 100); },
		getLoop: function () { return this.get('getLoop', this.loop); },

		setCurrentTime: function (seconds) {
			seconds = Number(seconds);
			if (!isFinite(seconds)) seconds = 0;
			seconds = Math.max(0, seconds);
			if (this.duration > 0) seconds = Math.min(seconds, this.duration);
			this.currentTime = seconds;
			this.pendingSeek = { retries: 0, seconds: seconds };
			if (!this.isAtEnd()) this.ended = false;
			return this.set('setCurrentTime', seconds).then(function () { return seconds; });
		},
		setVolume: function (volume) { return this.set('setVolume', Number(volume)); },
		setLoop: function (loop) {
			this.loop = Boolean(loop);
			return this.set('setLoop', this.loop);
		},

		destroy: function () {
			if (this.destroyed) return Promise.resolve();
			this.destroyed = true;
			window.clearInterval(this.readyPoll);
			window.clearTimeout(this.readyTimeout);
			if (!this.readyResolved) {
				this.readyResolved = true;
				this.resolveReady();
			}
			window.removeEventListener('message', this.onMessage);
			Object.keys(this.pending).forEach(function (id) {
				window.clearTimeout(this.pending[id].timeout);
				this.pending[id].resolve(undefined);
			}, this);
			this.pending = {};
			this.pendingSeek = null;
			this.deferredCommands = [];
			this.handlers = {};
			return Promise.resolve();
		},

		unload: function () {
			return this.pause();
		},
	};

	function lividPlayerFor(args) {
		var iframe = resolveIframe(args[0]);
		var url = iframeUrl(iframe);
		return url ? new LividPlayer(iframe, url) : null;
	}

	var WrappedPlayer;
	if (typeof Proxy === 'function' && typeof Reflect === 'object' && typeof Reflect.construct === 'function') {
		WrappedPlayer = new Proxy(NativePlayer, {
			construct: function (target, args, newTarget) {
				return lividPlayerFor(args) || Reflect.construct(target, args, newTarget);
			},
		});
	} else {
		WrappedPlayer = function () {
			var args = Array.prototype.slice.call(arguments);
			return lividPlayerFor(args) || new (Function.prototype.bind.apply(NativePlayer, [null].concat(args)))();
		};
		WrappedPlayer.prototype = NativePlayer.prototype;
		try { Object.setPrototypeOf(WrappedPlayer, NativePlayer); } catch (e) { /* best effort */ }
	}

	WrappedPlayer.__lividLearnDashWrapped = true;
	Vimeo.Player = WrappedPlayer;
})();
