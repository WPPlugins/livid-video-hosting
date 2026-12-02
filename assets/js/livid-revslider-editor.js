/**
 * Livid helpers for the Slider Revolution 7 editor.
 *
 * The Livid tab injected into the video panel references
 * `validatecall="isValidLividUrl"` — SR's forms layer resolves that by
 * string lookup on the global `_tpt` tools object, so defining it here is
 * a supported extension, not a patch.
 *
 * The one genuine guard: for non-YouTube/Vimeo types the editor builds the
 * poster thumbnail via `_tpt.captureVideoFrameFromURL(src)`, which rejects
 * for anything that isn't a direct media file — and `updateSrc` awaits it
 * without a catch, wedging the "please wait" spinner. Livid embed URLs
 * aren't media files, so they must short-circuit that call.
 */
(function () {
	'use strict';

	var cfg = window.lividRevSlider || {};
	var hosts = cfg.hosts || [];

	function parseVideoId(url) {
		if (typeof url !== 'string' || url === '') return null;
		var m = /\/(?:watch|video|embed)\/([A-Za-z0-9_-]+)/.exec(url);
		if (m) return m[1];
		if (/^[A-Za-z0-9_-]+$/.test(url)) return url;
		return null;
	}

	function isLividHost(src) {
		for (var i = 0; i < hosts.length; i++) {
			if (src.indexOf('//' + hosts[i]) !== -1) return true;
		}
		return false;
	}

	function layerVideo(key) {
		try {
			var SR7 = window.SR7;
			var layer = SR7 && SR7.layer && SR7.editing && SR7.layer.get(key == null ? SR7.editing.layer : key);
			return layer && layer.bg && layer.bg.video;
		} catch (e) {
			return null;
		}
	}

	window._tpt = window._tpt || {};

	window._tpt.isValidLividUrl = function (value) {
		return parseVideoId(String(value == null ? '' : value).trim()) !== null;
	};

	var originalCapture = window._tpt.captureVideoFrameFromURL;
	if (typeof originalCapture === 'function' && !originalCapture.__lividWrapped) {
		var wrapped = function (src) {
			var video = layerVideo();
			if (typeof src === 'string' && (isLividHost(src) || (video && video.type === 'livid'))) {
				return Promise.resolve('');
			}
			return originalCapture.apply(this, arguments);
		};
		wrapped.__lividWrapped = true;
		window._tpt.captureVideoFrameFromURL = wrapped;
	}

	/**
	 * "Add Layer → Video → Livid" menu entry.
	 *
	 * The add menu is data-driven: submenu DOM is rebuilt from
	 * `SR7.editor.add.panel`'s model on every open, items act purely through
	 * their data attributes, and `addElement`'s shape case (the same base
	 * type as native video layers) merges layer-config overrides from an
	 * item's `addonextender` action path. So the whole flow needs no DOM
	 * surgery: register the icon, the extender, and the model entry.
	 */
	var SR7 = window.SR7;
	if (!SR7 || !SR7.editor || !SR7.editor.add) return;

	SR7.livid = SR7.livid || {};
	// Resolved via _tpt.action('livid.extendVideoLayer') against the SR7 root
	// and awaited inside addElement; the return value is merged over the
	// shape case's base config. Mirrors the layer the native YouTube/Vimeo
	// entries create — including starting from a demo video, because
	// SR7.layer.add silently drops bg.video when src is empty (the native
	// entries also add with a demo id: LRNTFu-MFgw / Big Buck Bunny). The
	// user swaps the URL in the settings panel, same as YouTube/Vimeo.
	SR7.livid.extendVideoLayer = function () {
		return {
			alias: 'Livid Video',
			subtype: 'video',
			size: { w: ['#a', 640, '#a', '#a', '#a'], h: ['#a', 360, '#a', '#a', '#a'] },
			bg: {
				color: 'transparent',
				video: {
					src: cfg.demoVideo || 'https://livid.com/watch/demo',
					preload: 'auto',
					pauseTimer: false,
					loop: false,
					noInteract: false,
					nextSlide: false,
					type: 'livid',
					poster: { src: '', showOnPause: true },
				},
			},
		};
	};

	function ensureMenuEntry() {
		// _tpt.QIcons is rebuilt during editor boot, so a set at script-parse
		// time gets wiped; (re)register at render time instead.
		if (cfg.iconUrl && window._tpt.QIcons && !window._tpt.QIcons.lividicon) {
			window._tpt.QIcons.lividicon = '<img src="' + cfg.iconUrl + '" style="width:24px;height:24px" alt="Livid">';
		}
		var panel = SR7.editor.add.panel;
		if (!panel || !panel.list) return;
		for (var i = 0; i < panel.list.length; i++) {
			var item = panel.list[i];
			if (!item.submenu) continue;
			var isVideo = false, present = false;
			for (var j = 0; j < item.submenu.length; j++) {
				var sub = item.submenu[j];
				if (sub.aparam === 'youtube' && sub.subtype === 'video') isVideo = true;
				if (sub.addonextender === 'livid.extendVideoLayer') present = true;
			}
			if (isVideo && !present) {
				item.submenu.push({
					id: 'sLivid',
					depth: (item.depth || 0) + 1,
					title: 'Livid',
					icon: 'lividicon',
					action: 'editor.add.addElement',
					aparam: 'shape',
					subtype: 'video',
					addonextender: 'livid.extendVideoLayer',
				});
			}
		}
	}

	// The panel model is populated lazily on first sidebar open, so ensure
	// the entry right before each submenu render.
	var originalShowSubmenu = SR7.editor.add.showSubmenu;
	if (typeof originalShowSubmenu === 'function' && !originalShowSubmenu.__lividWrapped) {
		var wrappedShow = function () {
			try {
				ensureMenuEntry();
			} catch (e) { /* menu stays stock */ }
			return originalShowSubmenu.apply(this, arguments);
		};
		wrappedShow.__lividWrapped = true;
		SR7.editor.add.showSubmenu = wrappedShow;
	}

	var videoNs = SR7.editor.elements && SR7.editor.elements.video;
	if (videoNs && typeof videoNs.resetsrc === 'function' && !videoNs.resetsrc.__lividWrapped) {
		var originalReset = videoNs.resetsrc;
		var cacheKeys = { html5: '_cacheHTML5', youtube: '_cacheYT', vimeo: '_cacheVimeo', tiktok: '_cacheTikTok', livid: '_cacheLivid' };
		var pendingSwitch;

		// SR writes the new type before calling resetsrc. Capture the old type
		// while it is unambiguous: a bare ID can be valid for several providers.
		document.addEventListener('click', function (event) {
			var tab = event.target.closest && event.target.closest('sr-tabs-wrap[r="bg.video.type"] > sr-tab');
			if (!tab) return;
			pendingSwitch = null;
			var video = layerVideo();
			var to = tab.getAttribute('data-v');
			if (video && to !== video.type && (to === 'livid' || video.type === 'livid')) {
				pendingSwitch = { video: video, from: video.type, to: to };
			}
		}, true);

		var wrappedReset = function (layerKey) {
			var change = SR7.undoRedo && SR7.undoRedo.isUndoRedoOperation && SR7.undoRedo.currentChange;
			if (!change && !pendingSwitch) return originalReset.apply(this, arguments);
			if (change && change.selected) layerKey = change.selected.layer;
			if (layerKey == null || typeof layerKey === 'object') layerKey = SR7.editing.layer;
			var video = layerVideo(layerKey);
			var from;
			if (change && video) {
				if (video.type === change.oldValue) from = change.value;
				else if (video.type === change.value) from = change.oldValue;
			} else if (video && pendingSwitch && pendingSwitch.video === video && pendingSwitch.to === video.type) {
				from = pendingSwitch.from;
			}
			pendingSwitch = null;
			if (video && from !== video.type && Object.prototype.hasOwnProperty.call(cacheKeys, from) && (from === 'livid' || video.type === 'livid')) {
				video[cacheKeys[from]] = video.src;
				// An empty source tells SR to restore the native provider's cache and
				// defaults. For Livid we supply the source before SR updates the player.
				video.src = video.type === 'livid' ? video._cacheLivid || '' : '';
				if (video.type === 'livid' && layerKey === SR7.editing.layer) SR7.forms.populate();
			}
			return originalReset.apply(this, arguments);
		};
		wrappedReset.__lividWrapped = true;
		videoNs.resetsrc = wrappedReset;
	}
})();
