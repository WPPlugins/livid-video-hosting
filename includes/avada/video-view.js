/* global FusionPageBuilder, jQuery */
var FusionPageBuilder = FusionPageBuilder || {};

(function () {
    'use strict';

    // Kept independent of the editor view so its URL and layout handling can
    // be verified without loading Avada. The template supplies trusted config.
    FusionPageBuilder.lividVideoData = function (values, config) {
        var url, params, source, id, width, height, style, classes, visible, start, facade, autoplay, alignment;
        var scalar = function (value) { return typeof value === 'string' || typeof value === 'number' || typeof value === 'boolean'; };
        var on = function (value) { return scalar(value) && ['yes', '1', 'true', 'on'].indexOf(String(value).toLowerCase()) !== -1; };
        var off = function (value) { return scalar(value) && ['no', '0', 'false', 'off'].indexOf(String(value).toLowerCase()) !== -1; };
        var number = function (value) { return /^\s*[+]?(?:\d+\.?\d*|\.\d+)(?:e[+-]?\d+)?\s*$/i.test(String(value)) && isFinite(Number(value)) && Number(value) > 0 ? Number(value) : 0; };
        // Saved textfields encode query separators; decode them exactly once.
        var queryText = function (value) { return String(value || '').replace(/&amp;|&#0*38;|&#[xX]0*26;/g, '&'); };
        var length = function (value) {
            value = String(value || '').trim();
            if (/^-?(?:\d+(?:\.\d+)?|\.\d+)$/.test(value)) { return value + 'px'; }
            return /^(?:auto|-?(?:\d+(?:\.\d+)?|\.\d+)(?:px|em|rem|%|vw|vh|vmin|vmax|ch|ex|cm|mm|in|pt|pc))$/i.test(value) ? value : '';
        };
        try { url = new URL(queryText(values.url).trim()); } catch (error) { return null; }
        id = url.pathname.match(/^\/(?:watch|video|embed)\/([A-Za-z0-9_-]+)\/?$/);
        if (!id || ['http:', 'https:'].indexOf(url.protocol) === -1 || url.username || url.password || config.hosts.indexOf(url.hostname.toLowerCase().replace(/^www\./, '')) === -1) { return null; }
        source = new URLSearchParams(url.search);
        new URLSearchParams(queryText(values.api_params).replace(/^[?&]+/, '')).forEach(function (value, key) { source.set(key, value); });
        params = new URLSearchParams();
        ['autoplay', 'muted', 'loop', 'transparent', 'playsinline', 'dnt'].forEach(function (flag) {
            var attr = flag === 'muted' ? 'mute' : flag;
            var value = values[attr] !== undefined && values[attr] !== '' ? values[attr] : source.get(flag);
            if (on(value)) { params.set(flag, '1'); }
            else if (['transparent', 'playsinline'].indexOf(flag) !== -1 && off(value)) { params.set(flag, '0'); }
        });
        start = number(values.start !== undefined && values.start !== '' ? values.start : (values.start_time || source.get('start')));
        if (!start && /^#t=\d+(?:\.\d+)?s?$/.test(url.hash)) { start = number(url.hash.slice(3).replace(/s$/, '')); }
        width = number(values.width);
        height = number(values.height);
        if (!width && !height) { width = 600; height = 360; }
        width = width || height * 16 / 9;
        height = height || width * 9 / 16;
        style = 'width:100%;max-width:' + width + 'px;';
        alignment = values.alignment || (values.center === 'yes' ? 'center' : '');
        if (alignment === 'center') { style += 'margin-left:auto;margin-right:auto;'; }
        if (alignment === 'right') { style += 'margin-left:auto;margin-right:0;'; }
        if (alignment === 'left') { style += 'margin-left:0;margin-right:auto;'; }
        ['top', 'right', 'bottom', 'left'].forEach(function (side) {
            var margin = length(values['margin_' + side]);
            if (margin) { style += 'margin-' + side + ':' + margin + ';'; }
        });
        classes = 'fusion-livid-video' + (values.center === 'yes' ? ' center-video' : '') + (values.class ? ' ' + values.class : '');
        visible = values.hide_on_mobile === undefined ? 'small-visibility,medium-visibility,large-visibility' : values.hide_on_mobile;
        if (visible === 'yes') { classes += ' fusion-no-small-visibility'; }
        else if (visible !== 'no') {
            visible = Array.isArray(visible) ? visible : String(visible).split(',');
            ['small-visibility', 'medium-visibility', 'large-visibility'].forEach(function (size) {
                if (visible.indexOf(size) === -1) { classes += ' fusion-no-' + size; }
            });
        }
        facade = values.video_facade ? values.video_facade === 'on' : !!config.facade;
        autoplay = params.get('autoplay') === '1';
        if (facade) { params.set('autoplay', '1'); } else { params.delete('autoplay'); }
        return {
            src: url.origin + '/embed/' + encodeURIComponent(id[1]) + (params.toString() ? '?' + params.toString() : '') + (start ? '#t=' + start : ''),
            title: values.title_attribute || values.title || values.iframe_title || config.title,
            className: classes,
            id: values.css_id || '',
            facade: facade,
            thumbnailEndpoint: config.thumbnailEndpoint || '',
            thumbnailNonce: config.nonce || '',
            autoplay: autoplay ? '1' : '0',
            muted: params.get('muted') === '1' ? '1' : '0',
            loop: params.get('loop') === '1' ? '1' : '0',
            style: style,
            facadeStyle: 'display:block;position:relative;width:100%;aspect-ratio:' + width + ' / ' + height + ';border:0;padding:0;cursor:pointer;background:#161616;color:#fff;overflow:hidden',
            iframeStyle: 'display:block;width:100%;height:auto;border:0;aspect-ratio:' + width + ' / ' + height + ';'
        };
    };

    jQuery(document).ready(function () {
        FusionPageBuilder.fusion_livid_video = FusionPageBuilder.ElementView.extend({
            filterTemplateAtts: function (atts) { return { values: atts.values }; }
        });
    });
}());
