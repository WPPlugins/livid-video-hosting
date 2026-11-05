/** Essential Grid 3 / esgBox: native galleries and lazy inline Livid players. */
(function ($) {
    'use strict';
    if (!$ || window.__lividEssentialGrid) return;
    window.__lividEssentialGrid = true;
    var settings = window.lividEssentialGrid || {};
    var origins = settings.origins || ['https://livid.com'];
    var mediaSelector = '.esg-media-video[data-vimeo], .esg-media-video[data-livid-essential-grid]';
    var inline = new Map();
    var galleryLayers = new WeakMap();
    var transparentPoster = 'data:image/gif;base64,R0lGODlhAQABAAD/ACwAAAAAAQABAAACADs=';

    function videoUrl(value) {
        if (typeof value !== 'string' || /[\x00-\x20]/.test(value)) return null;
        // EG's Vimeo field accepts full URLs but its lightbox renderer prefixes
        // them with vimeo.com. Unwrap only this exact, observed provider prefix.
        value = value.replace(/^https?:\/\/(?:www\.)?vimeo\.com\/(?=https?:\/\/)/i, '');
        var url;
        try { url = new URL(value); } catch (error) { return null; }
        if (url.username || url.password || origins.indexOf(url.origin) === -1 ||
            !/^\/(?:watch|video|embed)\/[A-Za-z0-9_-]+\/?$/.test(url.pathname)) return null;
        url.pathname = url.pathname.replace(/^\/(?:watch|video)\//, '/embed/');
        return url;
    }

    function runtime(method, root) {
        var api = window.LividDivi;
        if (api && typeof api[method] === 'function') return api[method](root);
        return null;
    }

    function looping(frame) {
        var url = videoUrl(frame.src);
        return !!url && /^(1|true|on)$/i.test(url.searchParams.get('loop') || '');
    }

    function gridSettings(item) {
        var grid = item && item.closest('.esg-grid');
        if (!grid || typeof $.fn.esreadsettings !== 'function') return {};
        // The method exists as soon as the script loads, but EG's private
        // settings table is assigned only when the first grid initializes.
        try { return $(grid).esreadsettings() || {}; } catch (error) { return {}; }
    }

    function normalizeLinks(root) {
        root.querySelectorAll('a.esgbox').forEach(function (link) {
            var value = $(link).data('src') || link.getAttribute('href');
            var url = videoUrl(value);
            if (!url) return;
            // Preserve every gallery, caption, thumbnail and ratio attribute.
            if (link.getAttribute('href') !== url.href) link.setAttribute('href', url.href);
            if ($(link).data('src')) $(link).data('src', url.href);
            if (link.hasAttribute('data-src') && link.getAttribute('data-src') !== url.href) link.setAttribute('data-src', url.href);
        });
    }

    function stopInline(item) {
        var state = inline.get(item);
        if (!state) return;
        inline.delete(item);
        runtime('pause', state.frame);
        runtime('destroy', state.frame);
        state.frame.src = 'about:blank';
        state.frame.remove();
        item.classList.remove('esg-video-active');
        state.hidden.forEach(function (entry) { entry.node.style.visibility = entry.visibility; });
    }

    function stopAllInline(except) {
        inline.forEach(function (state, item) { if (item !== except) stopInline(item); });
    }

    function stopNativeGridPlayers() {
        // Use EG's per-element player instances, never replace a provider's
        // constructor. This mirrors its own stopAllVideos when Livid starts.
        document.querySelectorAll('.tp-esg-item .isplaying').forEach(function (node) {
            try {
                var vimeo = $(node).data('newvimeoplayer');
                var player = $(node).data('player');
                if (vimeo && typeof vimeo.pause === 'function') vimeo.pause();
                else if (player && typeof player.pauseVideo === 'function') player.pauseVideo();
                else if (typeof node.pause === 'function') node.pause();
            } catch (error) { /* A native instance may already be unloading. */ }
        });
    }

    function mountInline(item) {
        var media = item && item.querySelector('[data-livid-essential-grid]');
        var url = media && videoUrl(media.getAttribute('data-livid-essential-grid'));
        var destination = item && item.querySelector('.esg-entry-media');
        var config = gridSettings(item);
        if (!url || !destination || config.videoPlaybackInGrid === 'off') return false;
        stopAllInline(item);
        stopNativeGridPlayers();
        if (inline.has(item)) {
            var existing = runtime('attach', inline.get(item).frame);
            if (existing) existing.play();
            return true;
        }
        url.searchParams.set('autoplay', '1');
        url.searchParams.set('playsinline', '1');
        url.searchParams.set('muted', config.videoInlineMute === 'off' ? '0' : '1');
        url.searchParams.set('loop', config.videoLoopInGrid === 'on' ? '1' : '0');
        url.searchParams.set('controls', config.videoInlineControls === 'off' ? '0' : '1');
        var frame = document.createElement('iframe');
        frame.className = 'esg-iframe livid-essential-grid-frame';
        frame.title = settings.title || 'Livid video';
        frame.setAttribute('allow', 'autoplay; fullscreen; picture-in-picture; encrypted-media');
        frame.setAttribute('allowfullscreen', '');
        frame.setAttribute('referrerpolicy', 'strict-origin-when-cross-origin');
        frame.setAttribute('sandbox', 'allow-scripts allow-same-origin allow-popups allow-presentation');
        // EG's .esg-iframe stylesheet defaults to display:none; its native
        // provider normally reveals the iframe in videoClickEvent.
        frame.style.cssText = 'display:block;visibility:visible;position:absolute;inset:0;width:100%;height:100%;border:0;z-index:2;';
        frame.src = url.href;
        var hidden = [];
        item.querySelectorAll('.esg-media-poster, .esg-entry-cover').forEach(function (node) {
            if (node.classList.contains('esg-entry-cover') && config.keepLayersInline === 'on') return;
            hidden.push({ node: node, visibility: node.style.visibility });
            node.style.visibility = 'hidden';
        });
        inline.set(item, { frame: frame, hidden: hidden });
        item.classList.add('esg-video-active');
        destination.appendChild(frame);
        var player = runtime('attach', frame);
        if (player) player.on('ended', function () {
            if (!looping(frame) && inline.get(item) && inline.get(item).frame === frame) stopInline(item);
        });
        return true;
    }

    function stopHiddenInline() {
        inline.forEach(function (state, item) {
            var hidden = !item.isConnected || (item.classList.contains('tp-esg-item') && !item.classList.contains('isvisiblenow'));
            for (var node = item; node && !hidden; node = node.parentElement) {
                var style = window.getComputedStyle ? window.getComputedStyle(node) : node.style;
                hidden = node.hidden || !!(style && (style.display === 'none' || style.visibility === 'hidden'));
            }
            if (hidden) stopInline(item);
        });
    }

    function scan() {
        if ($.esgbox && $.esgbox.defaults) {
            $.esgbox.defaults.media = $.esgbox.defaults.media || {};
        }
        if ($.esgbox && $.esgbox.defaults && !$.esgbox.defaults.media.livid) {
            // Also register in the native provider map, so this works when a
            // delayed/optimized esgBox script binds objectNeedsType after us.
            var escaped = origins.map(function (origin) { return origin.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'); });
            $.esgbox.defaults.media.livid = {
                matcher: new RegExp('^(?:' + escaped.join('|') + ')/(?:watch|video|embed)/[A-Za-z0-9_-]+/?(?:[?#].*)?$'),
                type: 'iframe',
                url: function (match, params, slide) { prepareSlide(slide); return slide.src; }
            };
        }
        normalizeLinks(document);
        document.querySelectorAll(mediaSelector).forEach(function (media) {
            var url = videoUrl(media.getAttribute('data-livid-essential-grid') || media.getAttribute('data-vimeo'));
            if (!url) return;
            if (media.getAttribute('data-livid-essential-grid') !== url.href) media.setAttribute('data-livid-essential-grid', url.href);
            // Removing the DOM attribute AND jQuery's cached value prevents
            // native preparation from constructing a malformed Vimeo player.
            if (media.hasAttribute('data-vimeo')) media.removeAttribute('data-vimeo');
            $(media).removeData('vimeo');
            if (!media.getAttribute('data-poster')) {
                media.setAttribute('data-poster', transparentPoster);
                $(media).data('poster', transparentPoster);
            }
            var item = media.closest('li');
            if (!item) return;
            var config = gridSettings(item);
            var nativeItem = config.items && config.items[item.id];
            // Hover playback is handled below for this item only. No changes
            // to the grid-wide setting or Vimeo's global constructor.
            if (nativeItem) nativeItem.hasVideo = false;
            item.querySelectorAll('.esg-vimeo-frame').forEach(function (frame) {
                if (String(frame.getAttribute('data-src') || frame.src).indexOf(url.origin) !== -1) {
                    frame.src = 'about:blank';
                    frame.remove();
                }
            });
        });
        stopHiddenInline();
    }

    function prepareSlide(slide) {
        var url = slide && videoUrl(slide.origSrc || slide.src);
        if (!url) return false;
        var autoplay = slide.opts.videoAutoPlay !== false && slide.opts.videoAutoPlay !== 'false';
        url.searchParams.set('autoplay', autoplay ? '1' : '0');
        url.searchParams.set('playsinline', '1');
        slide.origSrc = slide.origSrc || slide.src;
        slide.src = url.href;
        slide.type = 'iframe';
        slide.contentType = 'video';
        slide.contentSource = 'livid';
        var iframe = $.extend(true, {}, slide.opts.iframe);
        var attributes = iframe.attr || {};
        var present = Object.create(null);
        Object.keys(attributes).forEach(function (name) { present[name.toLowerCase()] = true; });
        var defaults = {
            title: settings.title || 'Livid video', scrolling: 'no', allowfullscreen: '',
            allow: 'autoplay; fullscreen; picture-in-picture; encrypted-media',
            referrerpolicy: 'strict-origin-when-cross-origin',
            sandbox: 'allow-scripts allow-same-origin allow-popups allow-presentation'
        };
        Object.keys(defaults).forEach(function (name) {
            // Empty/false/null values can intentionally suppress an attribute.
            // The legacy boolean must not widen any authored allow policy.
            if (present[name] || (name === 'allowfullscreen' && present.allow)) return;
            attributes[name] = defaults[name];
        });
        iframe.attr = attributes;
        // esgBox must assign src immediately for the player handshake.
        iframe.preload = false;
        slide.opts.iframe = iframe;
        return true;
    }

    function restoreGalleryLayer(instance) {
        var container = instance.$refs && instance.$refs.container && instance.$refs.container[0];
        var saved = container && galleryLayers.get(container);
        if (!saved) return;
        // Leave a newer theme/plugin override intact instead of restoring an
        // old value over a change made while the gallery was open.
        if (container.style.getPropertyValue('z-index') === saved.applied &&
            container.style.getPropertyPriority('z-index') === saved.priority) {
            if (saved.value) container.style.setProperty('z-index', saved.value, saved.priority);
            else container.style.removeProperty('z-index');
        }
        galleryLayers.delete(container);
    }

    function syncGalleryLayer(instance, slide) {
        var container = instance.$refs && instance.$refs.container && instance.$refs.container[0];
        if (!container || !window.getComputedStyle) return;
        if (!slide || slide.contentSource !== 'livid' || !videoUrl(slide.origSrc || slide.src)) {
            restoreGalleryLayer(instance);
            return;
        }
        // Native esgBox uses 99992; Divi's fixed header uses 99999 and can
        // intercept its close button. Raise only this Livid gallery above
        // the actual positioned Divi header, preserving higher custom layers.
        var required = 0;
        document.querySelectorAll('#main-header, #top-header').forEach(function (header) {
            var style = window.getComputedStyle(header);
            var level = Number(style.zIndex);
            if (style.position !== 'static' && style.display !== 'none' && style.visibility !== 'hidden' &&
                Number.isFinite(level)) required = Math.max(required, level + 1);
        });
        var current = Number(window.getComputedStyle(container).zIndex);
        if (!required || (Number.isFinite(current) && current >= required)) return;
        var saved = galleryLayers.get(container);
        if (!saved) {
            saved = { value: container.style.getPropertyValue('z-index'),
                priority: container.style.getPropertyPriority('z-index') };
            galleryLayers.set(container, saved);
        }
        saved.applied = String(required);
        container.style.setProperty('z-index', saved.applied, saved.priority);
    }

    // esgBox's own dispatcher, slide construction and iframe lifecycle remain
    // responsible for groups, keyboard controls, focus, hash, captions and size.
    $(document).on('objectNeedsType.egbx.lividEssentialGrid beforeLoad.egbx.lividEssentialGrid', function (event, instance, slide) {
        if (prepareSlide(slide) && event.type === 'objectNeedsType' && event.stopImmediatePropagation) {
            // If an optimizer loads the native media plugin after this file,
            // its default-type fallback must not overwrite our provider.
            event.stopImmediatePropagation();
        }
    }).on('beforeShow.egbx.lividEssentialGrid', function (event, instance, current) {
        stopAllInline();
        syncGalleryLayer(instance, current);
        Object.keys(instance.slides || {}).forEach(function (key) {
            var slide = instance.slides[key];
            if (slide === current || slide.contentSource !== 'livid' || !slide.$slide) return;
            runtime('pause', slide.$slide[0]);
            runtime('destroy', slide.$slide[0]);
            slide.$slide.trigger('onReset');
        });
    }).on('afterLoad.egbx.lividEssentialGrid afterShowESGBX.egbx.lividEssentialGrid', function (event, instance, slide) {
        if (instance.current === slide) syncGalleryLayer(instance, slide);
        if (slide.contentSource !== 'livid' || !slide.$iframe) return;
        runtime('attach', slide.$iframe[0]);
        // esgBox's afterLoad callback precedes assigning iframe.src.
        if (event.type === 'afterLoad') window.setTimeout(function () {
            if (slide.$iframe && slide.$iframe[0].isConnected && !instance.isClosing) runtime('attach', slide.$iframe[0]);
        }, 0);
    }).on('beforeClose.egbx.lividEssentialGrid', function (event, instance) {
        if (!instance.$refs || !instance.$refs.container) return;
        instance.$refs.container[0].querySelectorAll('iframe').forEach(function (frame) {
            if (!videoUrl(frame.src)) return;
            runtime('attach', frame);
            runtime('pause', frame);
            runtime('destroy', frame);
            // Cancel a not-yet-ready autoplay load before the closing animation.
            frame.src = 'about:blank';
        });
    }).on('onDeactivate.egbx.lividEssentialGrid', function (event, instance) {
        restoreGalleryLayer(instance);
        if (instance.$refs && instance.$refs.container) runtime('pause', instance.$refs.container[0]);
    }).on('onActivate.egbx.lividEssentialGrid', function (event, instance) {
        syncGalleryLayer(instance, instance.current);
    }).on('afterClose.egbx.lividEssentialGrid', function (event, instance) {
        restoreGalleryLayer(instance);
    }).on('essentialready.lividEssentialGrid essential_grid_ready_to_use.lividEssentialGrid itemsinposition.lividEssentialGrid', scan)
        .on('searchstarting.lividEssentialGrid', function () { stopAllInline(); });

    document.addEventListener('click', function (event) {
        var target = event.target && event.target.closest ? event.target : null;
        if (!target) return;
        if (target.closest('.esg-filterbutton, .esg-pagination-button, .esg-navigationbutton, .esgbox, .esgbox-clone')) stopAllInline();
        if (target.closest('a.esgbox, .esgbox-clone')) { scan(); return; }
        if (!target.closest('.esg-click-to-play-video') || target.closest('.eg-ajaxclicklistener')) return;
        if (mountInline(target.closest('.tp-esg-item'))) {
            event.preventDefault();
            event.stopImmediatePropagation();
        } else stopAllInline();
    }, true);
    document.addEventListener('mouseover', function (event) {
        var item = event.target.closest && event.target.closest('.tp-esg-item');
        if (!item || (event.relatedTarget && item.contains(event.relatedTarget))) return;
        if (gridSettings(item).videoPlaybackOnHover === 'on') {
            if (!mountInline(item)) stopAllInline();
        }
    }, true);
    document.addEventListener('mouseout', function (event) {
        var item = event.target.closest && event.target.closest('.tp-esg-item');
        if (item && !(event.relatedTarget && item.contains(event.relatedTarget)) && gridSettings(item).videoPlaybackOnHover === 'on') stopInline(item);
    }, true);
    document.addEventListener('livid:ended', function (event) {
        var instance = $.esgbox && $.esgbox.getInstance();
        if (instance && !instance.isClosing && instance.current && instance.current.contentSource === 'livid' &&
            instance.current.$iframe && instance.current.$iframe[0] === event.target && !looping(event.target) && instance.group.length > 1) instance.next();
    });
    document.addEventListener('visibilitychange', function () { if (document.hidden) stopAllInline(); });
    // The shared player suspends galleries on pagehide and preserves BFCache
    // resume state. Only our disposable inline mounts need removal here.
    window.addEventListener('pagehide', function () { stopAllInline(); });
    scan();
    $(scan);
    if (window.MutationObserver && document.body) {
        new window.MutationObserver(function (records) {
            // Native animation updates style on every frame. Only inspect the
            // small set of mounted players for those mutations.
            if (records && records.every(function (record) { return record.type === 'attributes' && /^(style|hidden)$/.test(record.attributeName); })) stopHiddenInline();
            else scan();
        }).observe(document.body, { childList: true, subtree: true,
            attributes: true, attributeFilter: ['data-vimeo', 'href', 'data-src', 'class', 'style', 'hidden'] });
    }
}(window.jQuery));
