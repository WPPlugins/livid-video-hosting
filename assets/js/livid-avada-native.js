/** Livid URLs in Avada's existing lightbox and container video controls. */
(function (window, document, $) {
    'use strict';
    var config = window.lividAvadaNative || {};
    var states = new Map();
    var backgroundStates = new Map();
    var lightboxUrls = new Map();
    var originalLinks = new WeakMap();
    var changingLightbox = false;
    var lightboxOpener = null;
    var lightboxWasOpen = false;
    var linkSelector = 'a[data-rel^="iLightbox"],a[rel^="iLightbox"],a[data-rel^="prettyPhoto"],a[rel^="prettyPhoto"],a.lightbox-link,a.fusion-lightbox-link,a#lightbox-link,a[data-livid-avada-lightbox]';
    var on = function (value) { return /^(1|true|yes|on)$/i.test(String(value)); };

    function rememberOpener(element) {
        lightboxOpener = element && element !== document.body && element !== document.documentElement && typeof element.focus === 'function' ? element : null;
        lightboxWasOpen = false;
    }

    function returnFocus() {
        var target = lightboxOpener;
        lightboxOpener = null;
        lightboxWasOpen = false;
        if (target && target.isConnected !== false) { target.focus({ preventScroll: true }); }
    }

    function rememberNativeOpener(instance) {
        if (lightboxOpener || !instance.items || !instance.items.some(function (item) { return lightboxUrls.has(item.URL || item.url); })) { return; }
        var item = instance.itemsObject && instance.vars && instance.itemsObject[instance.vars.current];
        if (item) { rememberOpener(item[0] || item); }
    }

    function videoUrl(value) {
        var url, match;
        try { url = new URL(String(value)); } catch (error) { return null; }
        match = url.pathname.match(/^\/(?:watch|video|embed)\/([A-Za-z0-9_-]+)\/?$/);
        if (!match || !/^https?:$/.test(url.protocol) || url.username || url.password || (config.hosts || []).indexOf(url.hostname.toLowerCase().replace(/^www\./, '')) < 0) { return null; }
        url.pathname = '/embed/' + match[1];
        return url;
    }

    function iframe(source, lightbox) {
        var frame = document.createElement('iframe');
        frame.setAttribute('data-livid-avada-player', '1');
        frame.setAttribute('allow', 'autoplay; clipboard-write; encrypted-media; fullscreen; picture-in-picture; web-share');
        frame.setAttribute('allowfullscreen', '');
        frame.setAttribute('referrerpolicy', 'strict-origin-when-cross-origin');
        frame.setAttribute('sandbox', 'allow-scripts allow-same-origin allow-popups allow-presentation');
        frame.setAttribute('title', config.title || 'Livid video');
        frame.style.border = '0';
        if (lightbox) {
            frame.className = 'livid-avada-lightbox-player';
            frame.setAttribute('data-livid-lightbox-src', source);
            frame.setAttribute('width', String(Number((window.fusionLightboxVideoVars || {}).lightbox_video_width) || 1280));
            frame.setAttribute('height', String(Number((window.fusionLightboxVideoVars || {}).lightbox_video_height) || 720));
            frame.style.width = '100%';
            frame.style.height = '100%';
        }
        return frame;
    }

    function stop(frame) {
        var player = states.get(frame);
        if (player) { player.pause(); player.destroy(); states.delete(frame); }
        frame.removeAttribute('src');
    }

    function start(frame, options) {
        if (states.has(frame) || !window.LividAvadaPlayer) { return; }
        var source = frame.getAttribute('data-livid-lightbox-src') || frame.getAttribute('data-livid-background-src');
        var url = videoUrl(source);
        if (!url) { return; }
        frame.setAttribute('src', url.toString());
        states.set(frame, window.LividAvadaPlayer.attach(frame, options));
    }

    function syncLightbox(ui, close) {
        var current = !close && ui && ui.currentElement && (ui.currentElement[0] || ui.currentElement);
        var frames = new Set(document.querySelectorAll('iframe.livid-avada-lightbox-player'));
        states.forEach(function (player, frame) { if (frame.classList.contains('livid-avada-lightbox-player')) { frames.add(frame); } });
        frames.forEach(function (frame) {
            if (current && current.contains(frame)) {
                var url = videoUrl(frame.getAttribute('data-livid-lightbox-src'));
                start(frame, { autoplay: !!url && on(url.searchParams.get('autoplay')), muted: !!url && on(url.searchParams.get('muted')), loop: !!url && on(url.searchParams.get('loop')) });
            } else { stop(frame); }
        });
    }

    function callbacks(options) {
        var result = $.extend({}, options || {});
        result.callback = $.extend({}, result.callback || {});
        ['onRender', 'onOpen', 'onShow', 'onAfterChange', 'onBeforeChange', 'onHide'].forEach(function (name) {
            var previous = result.callback[name];
            result.callback[name] = function () {
                if (name !== 'onHide') { rememberNativeOpener(this); }
                // HTML items keep the original URL in native social/share controls.
                if (typeof this.normalizeSocial === 'function' && !this.normalizeSocial.lividAvada) {
                    var nativeSocial = this.normalizeSocial;
                    var social = function (buttons, url) { return nativeSocial.call(this, buttons, lightboxUrls.get(url) || url); };
                    social.lividAvada = true;
                    this.normalizeSocial = social;
                }
                // Keep Avada's native captions, focus trap, controls and callbacks.
                if (typeof previous === 'function') { previous.apply(this, arguments); }
                if (name !== 'onRender' && name !== 'onOpen') {
                    changingLightbox = name === 'onBeforeChange';
                    syncLightbox(arguments[0] || this.ui, name === 'onHide' || changingLightbox);
                    if (name === 'onHide') { returnFocus(); }
                    else if (lightboxOpener) { lightboxWasOpen = true; }
                }
            };
        });
        return result;
    }

    // Avada 3.16.2's iframe renderer mistakes every /embed/ URL for YouTube.
    // Its native HTML item type bypasses that recognizer and still uses the
    // same gallery, dimensions, keyboard controls and caption infrastructure.
    // Placeholders have no src: preloaded neighbors never start playback.
    function withHtmlItems(collection, run, smartRecognition) {
        var saved = [];
        collection.each(function () {
            var link = this, url = videoUrl(link.getAttribute('href'));
            if (!url && !smartRecognition) { return; }
            var options = $(link).data('options');
            saved.push({ link: link, href: link.getAttribute('href'), type: $(link).data('type'), options: options, video: !!url });
            if (url) {
                var frame = iframe(url.toString(), true);
                frame.setAttribute('title', link.getAttribute('data-title') || link.getAttribute('title') || config.title || 'Livid video');
                lightboxUrls.set(frame.outerHTML, originalLinks.get(link) || link.getAttribute('href'));
                link.setAttribute('href', frame.outerHTML);
                $(link).data('type', 'html');
            }
            // Native attachItems parses a JavaScript property list and does
            // not copy a recognized flag. Its global recognition flag also
            // overrides a per-item false, so move that global choice onto
            // foreign items while excluding our known HTML placeholders.
            // Keep the authored property list intact, including trailing
            // commas/comments and function values accepted by native parsing.
            $(link).data('options', '...({' + String(options || '') + '\n}),smartRecognition:' + (!url && smartRecognition ? 'true' : 'false'));
        });
        try { return run(); }
        finally {
            saved.forEach(function (item) {
                if (item.video) {
                    item.link.setAttribute('href', item.href);
                    if (item.type === undefined) { $(item.link).removeData('type'); }
                    else { $(item.link).data('type', item.type); }
                }
                if (item.options === undefined) { $(item.link).removeData('options'); }
                else { $(item.link).data('options', item.options); }
            });
        }
    }

    // Native instant calls accept a URL or an array of URL/item objects.
    // Clone the data because iLightBox normalizes item objects in place.
    function instantItems(items) {
        var changed = false;
        var result = items.map(function (item) {
            var copy = typeof item === 'string' ? { url: item } : $.extend({}, item);
            if (copy.options) { copy.options = $.extend({}, copy.options); }
            var source = copy.url || copy.URL, url = videoUrl(source);
            if (!url) { return copy; }
            var frame = iframe(url.toString(), true);
            frame.setAttribute('title', copy.title || config.title || 'Livid video');
            lightboxUrls.set(frame.outerHTML, source);
            delete copy.url;
            copy.URL = frame.outerHTML;
            copy.type = 'html';
            // Skip native remote Open Graph recognition for this known player.
            copy.recognized = true;
            changed = true;
            return copy;
        });
        return changed ? result : null;
    }

    function wrapRefresh(instance, collection, smartRecognition) {
        if (!instance || typeof instance.refresh !== 'function' || instance.refresh.lividAvada) { return; }
        var nativeRefresh = instance.refresh;
        instance.refresh = function () { return withHtmlItems(collection, function () { return nativeRefresh.call(instance); }, smartRecognition); };
        instance.refresh.lividAvada = true;
        // setOption also rebuilds native items. Retain subsequent caller
        // changes to global recognition without enabling it for Livid HTML.
        if (typeof instance.setOption === 'function') {
            var nativeSetOption = instance.setOption;
            instance.setOption = function (options) {
                var updated = $.extend({}, options || {});
                if (updated.smartRecognition !== undefined) { smartRecognition = !!updated.smartRecognition; }
                if (smartRecognition) { updated.smartRecognition = false; }
                return withHtmlItems(collection, function () { return nativeSetOption.call(instance, updated); }, smartRecognition);
            };
        }
    }

    function recoverExisting() {
        var instances = window.$ilInstances || {};
        var restoredGroups = new Set();
        document.querySelectorAll('a[data-livid-avada-lightbox]').forEach(function (link) {
            var relation = link.getAttribute('data-livid-avada-rel');
            if (!videoUrl(link.getAttribute('href')) || !relation) { return; }
            if (!link.getAttribute('data-rel') && !link.getAttribute('rel')) {
                link.setAttribute('data-rel', relation);
                link.classList.remove('fusion-no-lightbox');
                restoredGroups.add(relation);
            }
        });
        var allNodes = Array.from(document.querySelectorAll(linkSelector));
        if (!allNodes.some(function (link) { return !!videoUrl(link.getAttribute('href')); })) { return; }
        var allLinks = $(allNodes);
        // Existing instances retain their callbacks and options. Their public
        // refresh API rereads links with our temporary HTML-item attributes.
        // Native exposes no option getter: an earlier custom global
        // smartRecognition:true must be reapplied through wrapped setOption,
        // or initialized after this adapter, to preserve foreign-item behavior.
        Object.keys(instances).forEach(function (key) {
            var instance = instances[key];
            if (!instance || typeof instance.refresh !== 'function' || instance.refresh.lividAvada) { return; }
            wrapRefresh(instance, allLinks);
            instance.refresh();
        });
        // The whitelist may have excluded a Livid member entirely. Rebuild
        // only that affected native group, now using its preserved relation.
        restoredGroups.forEach(function (relation) {
            if (!window.avadaLightBox.prepare_options) { return; }
            var links = Array.from(document.querySelectorAll(linkSelector)).filter(function (link) { return link.getAttribute('data-rel') === relation || link.getAttribute('rel') === relation; });
            if (instances[relation] && typeof instances[relation].destroy === 'function') { instances[relation].destroy(); }
            instances[relation] = $(links).iLightBox(window.avadaLightBox.prepare_options(relation, links.length === 1 ? false : undefined));
        });
        window.$ilInstances = instances;
    }

    function installLightbox() {
        if (!$ || !$.fn.iLightBox) { return; }
        if (!$.fn.iLightBox.lividAvada) {
            var nativePlugin = $.fn.iLightBox;
            var adapted = function () {
                var collection = this, args = Array.prototype.slice.call(arguments);
                if (Array.isArray(args[0]) || typeof args[0] === 'string' || Array.isArray(args[1])) {
                    var dataIndex = Array.isArray(args[0]) || typeof args[0] === 'string' ? 0 : 1;
                    var items = instantItems(typeof args[dataIndex] === 'string' ? [args[dataIndex]] : args[dataIndex]);
                    if (items) {
                        args[dataIndex] = items;
                        args[1 - dataIndex] = callbacks(args[1 - dataIndex]);
                        rememberOpener(document.activeElement);
                    }
                    return nativePlugin.apply(collection, args);
                }
                var managed = false;
                collection.each(function () { if (videoUrl(this.getAttribute('href'))) { managed = true; } });
                if (!managed) { return nativePlugin.apply(collection, args); }
                args[0] = callbacks(args[0]);
                var smartRecognition = !!args[0].smartRecognition;
                if (smartRecognition) { args[0].smartRecognition = false; }
                var instance = withHtmlItems(collection, function () { return nativePlugin.apply(collection, args); }, smartRecognition);
                if (instance && typeof instance.refresh === 'function') {
                    wrapRefresh(instance, collection, smartRecognition);
                }
                return instance;
            };
            adapted.lividAvada = true;
            $.fn.iLightBox = adapted;
        }
        var avada = window.avadaLightBox;
        if (!avada || typeof avada.activate_lightbox !== 'function') { return; }
        if (!avada.activate_lightbox.lividAvada) {
            var nativeActivate = avada.activate_lightbox;
            var activate = function () {
                var saved = [];
                document.querySelectorAll(linkSelector).forEach(function (link) {
                    var url = videoUrl(link.getAttribute('href'));
                    if (!url) { return; }
                    saved.push({ link: link, href: link.getAttribute('href'), rel: link.getAttribute('rel'), dataRel: link.getAttribute('data-rel'), excluded: link.classList.contains('fusion-no-lightbox') });
                    // Pass Avada's existing video whitelist during initialization.
                    originalLinks.set(link, link.getAttribute('href'));
                    link.setAttribute('href', url.toString());
                });
                try { return nativeActivate.apply(this, arguments); }
                finally {
                    saved.forEach(function (item) {
                        item.link.setAttribute('href', item.href);
                        originalLinks.delete(item.link);
                        ['rel', 'data-rel'].forEach(function (name) {
                            var value = name === 'rel' ? item.rel : item.dataRel;
                            if (value !== null && !item.link.hasAttribute(name)) { item.link.setAttribute(name, value); }
                        });
                        if (!item.excluded) { item.link.classList.remove('fusion-no-lightbox'); }
                    });
                }
            };
            activate.lividAvada = true;
            avada.activate_lightbox = activate;
            recoverExisting();
        }
    }

    function mountBackground(container) {
        if (backgroundStates.has(container)) { return; }
        var url = videoUrl(container.getAttribute('data-livid-avada-background'));
        if (!url) { return; }
        var loop = container.getAttribute('data-loop') !== 'no';
        var muted = container.getAttribute('data-mute') !== 'no';
        url.searchParams.set('background', '1');
        url.searchParams.set('autoplay', '0');
        url.searchParams.set('muted', muted ? '1' : '0');
        url.searchParams.set('loop', loop ? '1' : '0');
        url.searchParams.set('playsinline', '1');
        url.searchParams.set('keyboard', '0');
        var frame = iframe(url.toString(), false);
        frame.setAttribute('data-livid-background-src', url.toString());
        frame.setAttribute('data-livid-background', '1');
        frame.setAttribute('data-livid-autoplay', '1');
        frame.setAttribute('data-livid-muted', muted ? '1' : '0');
        frame.setAttribute('data-livid-loop', loop ? '1' : '0');
        frame.setAttribute('aria-hidden', 'true');
        frame.setAttribute('tabindex', '-1');
        frame.style.cssText = 'position:absolute;top:50%;left:50%;transform:translate(-50%,-50%);border:0;max-width:none;pointer-events:none;';
        container.appendChild(frame);
        var ratio = String(container.getAttribute('data-video-aspect-ratio') || '16:9').split(':').map(Number);
        var aspect = ratio.length === 2 && ratio[0] > 0 && ratio[1] > 0 && ratio[0] / ratio[1] > 0 && isFinite(ratio[0] / ratio[1]) ? ratio[0] / ratio[1] : 16 / 9;
        var resize = function () {
            var width = container.clientWidth, height = container.clientHeight;
            if (!width || !height) { return; }
            frame.style.width = Math.max(width, height * aspect) + 'px';
            frame.style.height = Math.max(height, width / aspect) + 'px';
        };
        resize();
        var observer = window.ResizeObserver ? new window.ResizeObserver(resize) : null;
        if (observer) { observer.observe(container); }
        else { window.addEventListener('resize', resize); }
        backgroundStates.set(container, { frame: frame, observer: observer, resize: resize });
        start(frame, { autoplay: true, muted: muted, loop: loop, background: true });
    }

    function scan() {
        installLightbox();
        // Also cover native instances initialized before this adapter, whose
        // existing callbacks are intentionally retained by public refresh.
        var current = document.querySelector('.ilightbox-holder:not(.ilightbox-next):not(.ilightbox-prev)');
        syncLightbox({ currentElement: current }, !current || changingLightbox);
        if (current && lightboxOpener) { lightboxWasOpen = true; }
        else if (!current && lightboxWasOpen) { returnFocus(); }
        document.querySelectorAll('[data-livid-avada-background]').forEach(mountBackground);
        backgroundStates.forEach(function (state, container) {
            if (container.isConnected) { return; }
            stop(state.frame);
            if (state.observer) { state.observer.disconnect(); }
            else { window.removeEventListener('resize', state.resize); }
            backgroundStates.delete(container);
        });
        states.forEach(function (player, frame) { if (!frame.isConnected) { stop(frame); } });
    }

    // Expose the small integration seam for dynamic builder renders and tests.
    window.LividAvadaNative = { scan: scan, videoUrl: videoUrl, syncLightbox: syncLightbox };
    // Capture the trigger before native focus trapping, including galleries
    // bound before this adapter loaded. Enter activation dispatches click too.
    document.addEventListener('click', function (event) {
        var link = event.target && event.target.closest && event.target.closest(linkSelector);
        if (!link) { return; }
        var relation = link.getAttribute('data-rel') || link.getAttribute('rel');
        var managed = videoUrl(link.getAttribute('href')) || (relation && Array.from(document.querySelectorAll(linkSelector)).some(function (item) {
            return (item.getAttribute('data-rel') || item.getAttribute('rel')) === relation && videoUrl(item.getAttribute('href'));
        }));
        if (managed) { rememberOpener(link); }
    }, true);
    scan();
    document.addEventListener('DOMContentLoaded', scan);
    window.addEventListener('load', scan);
    if ($) { $(document).ready(scan); }
    if (window.MutationObserver) {
        new window.MutationObserver(scan).observe(document.documentElement, { childList: true, subtree: true, attributes: true, attributeFilter: ['class'] });
    }
}(window, document, window.jQuery));
