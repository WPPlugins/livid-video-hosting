=== Livid - Video Hosting ===
Tags: video, embed, vimeo, livid, migration
Requires at least: 6.5
Tested up to: 6.9
Requires PHP: 7.4
Stable tag: 1.6.4
License: MIT
License URI: https://opensource.org/licenses/MIT

Embed Livid videos and migrate from Vimeo to Livid seamlessly.

== Description ==

Livid is a video hosting platform. This plugin serves two purposes:

1. **Enable Livid embeds** — Register Livid as an oEmbed provider so pasting Livid URLs into WordPress automatically creates video embeds, just like YouTube or Vimeo.

2. **Migrate from Vimeo** — Scan your WordPress post content for Vimeo videos and replace them with equivalent Livid videos via the Livid platform.

= Key Features =

* **Automatic embeds** — Paste any livid.com URL and it auto-embeds
* **Page builder ready** — Native Livid Video elements for Elementor, WPBakery, and Bricks, a Livid video type in Slider Revolution, plus a `[livid_video]` shortcode
* **Complete scanning** — Finds Vimeo iframes, Gutenberg embed blocks, bare URLs, `[embed]` and `[vimeo]` shortcodes, Elementor widgets, WPBakery elements, and Bricks elements
* **Background processing** — Scan and migration run as Action Scheduler jobs so they won't time out on large sites
* **Safe replacement** — Only replaces the specific videos you select through the Livid migration popup
* **Revision tracking** — Each migrated post gets a revision tagged with the migration run ID
* **Permanent install** — Keep the plugin active for continued Livid embed support

= How It Works =

The plugin registers Livid as an oEmbed provider, which is active immediately upon installation. For migration:

1. Go to Settings > Livid and click "Start Scan"
2. The plugin scans post content across all public post types for Vimeo embeds
3. A popup opens where you select which videos to migrate and map them to Livid video IDs
4. The plugin rewrites the selected embeds in the background

= Scope =

Migration scans and rewrites `post_content` plus the page builder data for Elementor (`_elementor_data`) and Bricks (`_bricks_page_content_2`). Options, widget content, theme settings, and other post meta are not modified.

== Installation ==

1. Upload the plugin files to `/wp-content/plugins/livid-video-hosting/`
2. Activate the plugin through the 'Plugins' screen in WordPress
3. Go to Settings > Livid to run a migration (optional)

Livid embeds work immediately after activation. Migration requires a Livid account.

== Frequently Asked Questions ==

= Do I need a Livid account to use this plugin? =

No. The plugin enables Livid embeds for everyone. You only need a Livid account if you want to migrate existing Vimeo embeds.

= Will this break my existing Vimeo embeds? =

No. The migration only replaces the specific Vimeo embeds you select. Anything you don't select remains untouched.

= Can I undo the migration? =

Each migrated post creates a WordPress revision tagged with the migration run ID, so you can revert individual posts. Back up your database before running a large migration.

= What embed formats are supported? =

Gutenberg embed blocks, raw iframes, bare Vimeo URLs (auto-embeds), `[embed]` and `[vimeo]` shortcodes, Elementor widgets, WPBakery elements (both `[vc_video]` links and Vimeo iframes inside raw-HTML blocks), and Bricks elements (Video elements and Vimeo iframes inside rich-text elements).

== External Services ==
This plugin interacts with Livid in two ways:
1. Video migration
When you initiate a migration, the plugin sends a listing of Vimeo videos found on your site along with basic information about the pages they appear on. This is necessary so that Livid can match the Vimeo videos on your site to the ones you have uploaded to your Livid account. No data is sent unless you actively start a migration.
2. oEmbed provider
This plugin registers Livid as an oEmbed provider in WordPress. When a Livid video URL is embedded in a post or page, WordPress will make a request to Livid's oEmbed endpoint to retrieve embed information (such as the video title and player HTML). This happens whenever a post containing a Livid embed is edited or its embed cache is refreshed.
Both interactions are in line with Livid's [terms of service](https://support.livid.com/article/18-livid-terms-of-service) and [privacy policy](https://support.livid.com/article/17-livid-privacy-policy).

== Changelog ==

= 1.6.4 =
* feat: the Gutenberg video block now sizes itself to the video's real aspect ratio. The block had no ratio control and always fell back to 16:9, so a portrait or square Livid video was letterboxed. It now reads the true dimensions from Livid's oEmbed endpoint at render time and sets `--livid-aspect-ratio` accordingly, cached per video (a month on success, briefly on failure) so it doesn't refetch on every render. When the endpoint is unreachable it falls back to 16:9 as before. The Elementor/WPBakery/Bricks widgets keep their manual ratio picker.

= 1.6.3 =
* fix: harden Livid embeds against 0×0 collapse in more flex layouts. The absolutely-positioned iframe gave the embed zero intrinsic width, so any flex ancestor that centres (rather than stretches) its children, or that sizes to its content — e.g. a centred Stackable column, or a column whose only block is the video — still collapsed the embed to nothing (1.6.2 only covered the stretch case). Put the iframe in-flow with `aspect-ratio` on the iframe itself: a replaced element keeps a non-zero intrinsic width, so it can't be collapsed to 0, and it fills to full width wherever the container allows. The block/preview wrapper also gets `align-self: stretch` so it fills centred flex columns instead of shrinking to content.

= 1.6.2 =
* fix: Livid video embeds no longer collapse to 0×0 inside flex containers such as Stackable columns. - Render the embed with `aspect-ratio` instead of the `padding-top` percentage hack, which needs a resolved width the wrapper doesn't have in a flex context. The Elementor/WPBakery/Bricks ratio injectors now emit an `--livid-aspect-ratio` custom property (a ratio like `16 / 9`) in place of the old `--livid-aspect` percentage; the rename also keeps stale full-page-cached HTML from being misread as an invalid `aspect-ratio` value during cache purge. - Fix the block editor preview collapsing to zero width inside a flex column (Gutenberg's `display:block` wrapper doesn't stretch where its siblings do), so the block is visible while editing. - Stamp `block.json`'s version on release so the block's CSS/JS cache-busts and returning visitors actually receive the updated assets.

= 1.6.1 =
* Fix Livid video blocks silently rendering nothing when added without a URL. The block editor now commits the URL to the block attribute directly (on every keystroke and on blur) instead of only on the "Embed" button, so a pasted URL can no longer be lost by publishing without confirming. Empty-URL blocks now show an editor-only notice on the front end instead of rendering nothing, and the diagnostics report gains a `livid_blocks` section that counts placed Livid blocks split by whether each has a URL set — flagging blocks that were added but never given a video.

= 1.6.0 =
* WPBakery background video: Livid URLs pasted into a row, section, or column's native "Video background" control now play as chromeless, cover-fit background videos. WPBakery gates its background markup on YouTube URLs server-side (and its own script removes any background container it doesn't recognise), so the plugin emits its own Livid-owned container into the rendered wrapper and a frontend handler fills it with a cover-fit embed — WPBakery's script never touches it. The control is relabelled "YouTube/Livid link" with matching help text.

= 1.5.0 =
* Slider Revolution support: add Livid as a video type in Slider Revolution 7. A "Livid" tab in the video-layer settings and a "Livid" entry in the Add-layer menu let you place Livid videos in layers and slide backgrounds, rendered as chromeless embeds. Layers are driven over the embed's Player.js API, so Slider Revolution's playback options work — autoplay, loop, start/end trim, volume, mute, next-slide-when-ends, pause-module-timer, stop-other-media, and cover-fit slide backgrounds.

= 1.4.1 =
* Fix the scan job's candidate-post query to include Bricks pages: it only looked at post_content and Elementor meta, so Bricks pages with empty post_content were never scanned. Meta keys are now derived from the registered strategies.

= 1.4.0 =
* Bricks Builder support: a first-class Livid Video element (registered from the plugin — no child theme needed), Livid URLs work in the background Video URL control (chromeless background videos) and in the link control's lightbox video option, and the migration scanner finds and converts Vimeo embeds inside Bricks pages (Video elements and iframes in rich-text elements).

= 1.3.0 =
* Livid URLs pasted into Elementor's background Video Link field now play as chromeless background videos on sections, columns, and containers. Note: previously pasted (non-functional) Livid background URLs will start playing after this update.

= 1.2.0 =
* Add WPBakery Page Builder support. A new "Livid Video" element and a general-purpose `[livid_video]` shortcode let you place Livid videos in WPBakery, and the migration now converts WPBakery Vimeo embeds — both `[vc_video]` links and Vimeo iframes inside `[vc_raw_html]`/`[vc_raw_js]` blocks. Livid oEmbed output is also hardened so embeds render correctly inside host wrappers such as WPBakery's responsive video box.

= 1.1.1 =
* Detect Elementor Video widgets whose Vimeo embed was pasted as a full `<iframe>` into the URL field (the `vimeo_url` or `youtube_url` setting), and widgets where `video_type` isn't set to "vimeo". Previously these were skipped because we required a clean Vimeo URL — now we extract the ID from the embed like Elementor itself does. Elementor's stock placeholder video is ignored so YouTube/Dailymotion widgets aren't migrated by mistake. Also tightens the diagnostics report: Elementor's derived stats/cache meta are excluded from the results, and excerpts of structured fields are longer so the full widget is captured.

= 1.1.0 =
* Add a one-click diagnostics report (Settings → Livid) that scans the whole site for Vimeo references and downloads a JSON report you can send to support. It pinpoints where each video lives — including page builders, widgets, custom fields, and other plugins' data the migration doesn't reach — so we can track down videos the migration misses. The report is read-only, takes excerpts from live content only (never revisions, trash, or drafts), and excludes passwords and customer data.

= 1.0.13 =
* chore: tidy the wp.org listing metadata — drop the `Contributors` line from readme.txt (it linked to an unrelated `livid` account) and correct the manual-install path to `/wp-content/plugins/livid-video-hosting/` to match the shipped slug.

= 1.0.12 =
* Published to the WordPress.org plugin directory. The self-hosted download now installs to `wp-content/plugins/livid-video-hosting/` to match the wp.org slug, so a site can switch to the listing and keep updating in place.

= 1.0.11 =
* Fix: WordPress admin now displays the correct plugin version.

= 1.0.10 =
* Fix: migrated Gutenberg embeds no longer inherit stale aspect-ratio classes that made them render at roughly double height.

= 1.0.6 =
* Fix: the Livid Video block toolbar and outline now appear when hovering anywhere over the player, not just its outer edge.

= 1.0.5 =
* New: Elementor support — a first-class Livid Video widget, plus Vimeo migration for Elementor pages (Vimeo Video widgets convert in place; HTML and Text Editor widgets keep their type with iframe sources swapped).

= 1.0.4 =
* New: Livid Video Gutenberg block.

= 1.0.3 =
* Fix: corrected Livid API URLs.

= 1.0.0 =
* Initial release.
* Livid oEmbed provider registration.
* Vimeo embed scanning (raw iframes, Gutenberg embed blocks, bare URLs, `[embed]` shortcodes, and `[vimeo]` shortcodes).
* Background migration via Action Scheduler.
* Livid API integration with signed manifests.

== Upgrade Notice ==

= 1.0.11 =
First WordPress.org release of the Livid plugin, bundling the Gutenberg block, Elementor support, and Vimeo migration tools.
