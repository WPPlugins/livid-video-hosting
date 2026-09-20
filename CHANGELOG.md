# @livid/vimeo-migrator-wordpress

## 1.8.0

### Minor Changes

- 0aca68d: Migrate Vimeo videos stored in Advanced Custom Fields. Tick "also check ACF custom fields" when moving from Vimeo to include links found in text, textarea, URL, oEmbed, and number fields, with an optional mode for matching plain video IDs. Every change is backed up so it can be rolled back.

### Patch Changes

- 8b0503c: Livid video embeds now preview as the video in the block editor on WordPress.com-hosted sites, matching how they already display on the published page.

## 1.7.0

### Minor Changes

- f182d5b: Add LearnDash video progression support for Livid embeds, including bulk
  replacement of lesson and topic Vimeo progression URLs through the existing
  Livid migration flow. Preserve Vimeo-compatible resume, focus-pause, replay,
  and completion behavior for LearnDash and Video Resume for LearnDash, including
  bounded resume-seek recovery and reliable completion at the playback endpoint.

## 1.6.5

### Patch Changes

- 3196849: The Elementor, WPBakery, and Bricks video widgets now default to matching each video's real aspect ratio automatically. The fixed ratio options (16:9, 4:3, 9:16, and the rest) are still available when you want to set one explicitly.

## 1.6.4

### Patch Changes

- 1526098: Video blocks now display at each video's true aspect ratio automatically, so portrait, square, and widescreen videos are all sized correctly.

## 1.6.3

### Patch Changes

- 6f54dc3: Improved video display in centered and auto-width columns, so embeds are always sized correctly.

## 1.6.2

### Patch Changes

- 09804c1: Improved compatibility with page builders and block themes (including Stackable), so videos display reliably inside columns and flexible layouts, in the editor and on the front end.

## 1.6.1

### Patch Changes

- 299ac2f: More reliable video blocks: the video URL is saved as you type, and a block added without a URL now shows a helpful notice in the editor.

## 1.6.0

### Minor Changes

- 6de7e97: WPBakery background video: Livid URLs pasted into a row, section, or column's native "Video background" control now play as chromeless, cover-fit background videos. WPBakery gates its background markup on YouTube URLs server-side (and its own script removes any background container it doesn't recognise), so the plugin emits its own Livid-owned container into the rendered wrapper and a frontend handler fills it with a cover-fit embed — WPBakery's script never touches it. The control is relabelled "YouTube/Livid link" with matching help text.

## 1.5.0

### Minor Changes

- 2c2bffe: Slider Revolution support: add Livid as a video type in Slider Revolution 7. A "Livid" tab in the video-layer settings and a "Livid" entry in the Add-layer menu let you place Livid videos in layers and slide backgrounds, rendered as chromeless embeds. Layers are driven over the embed's Player.js API, so Slider Revolution's playback options work — autoplay, loop, start/end trim, volume, mute, next-slide-when-ends, pause-module-timer, stop-other-media, and cover-fit slide backgrounds.

## 1.4.1

### Patch Changes

- 979cb3f: Fix the scan job's candidate-post query to include Bricks pages: it only looked at post_content and Elementor meta, so Bricks pages with empty post_content were never scanned. Meta keys are now derived from the registered strategies.

## 1.4.0

### Minor Changes

- f21a4dd: Bricks Builder support: a first-class Livid Video element (registered from the plugin — no child theme needed), Livid URLs work in the background Video URL control (chromeless background videos) and in the link control's lightbox video option, and the migration scanner finds and converts Vimeo embeds inside Bricks pages (Video elements and iframes in rich-text elements).

## 1.3.0

### Minor Changes

- d68b833: Livid URLs pasted into Elementor's background Video Link field now play as chromeless background videos on sections, columns, and containers. Note: previously pasted (non-functional) Livid background URLs will start playing after this update.

## 1.2.0

### Minor Changes

- 58d4169: Add WPBakery Page Builder support. A new "Livid Video" element and a general-purpose `[livid_video]` shortcode let you place Livid videos in WPBakery, and the migration now converts WPBakery Vimeo embeds — both `[vc_video]` links and Vimeo iframes inside `[vc_raw_html]`/`[vc_raw_js]` blocks. Livid oEmbed output is also hardened so embeds render correctly inside host wrappers such as WPBakery's responsive video box.

## 1.1.1

### Patch Changes

- d6f86e5: Detect Elementor Video widgets whose Vimeo embed was pasted as a full `<iframe>` into the URL field (the `vimeo_url` or `youtube_url` setting), and widgets where `video_type` isn't set to "vimeo". Previously these were skipped because we required a clean Vimeo URL — now we extract the ID from the embed like Elementor itself does. Elementor's stock placeholder video is ignored so YouTube/Dailymotion widgets aren't migrated by mistake. Also tightens the diagnostics report: Elementor's derived stats/cache meta are excluded from the results, and excerpts of structured fields are longer so the full widget is captured.

## 1.1.0

### Minor Changes

- f4c1fd3: Add a one-click diagnostics report (Settings → Livid) that scans the whole site for Vimeo references and downloads a JSON report you can send to support. It pinpoints where each video lives — including page builders, widgets, custom fields, and other plugins' data the migration doesn't reach — so we can track down videos the migration misses. The report is read-only, takes excerpts from live content only (never revisions, trash, or drafts), and excludes passwords and customer data.

## 1.0.13

### Patch Changes

- e654958: chore: tidy the wp.org listing metadata — drop the `Contributors` line from readme.txt (it linked to an unrelated `livid` account) and correct the manual-install path to `/wp-content/plugins/livid-video-hosting/` to match the shipped slug.

## 1.0.12

### Patch Changes

- 35ae783: chore: publish to the WordPress.org plugin directory. Tagged releases now deploy to wp.org via the 10up deploy action (slug `livid-video-hosting`), with the plugin icon shipped as a listing asset. The self-hosted download now installs to `wp-content/plugins/livid-video-hosting/` — the same slug as wp.org — so a site can move to the wp.org listing and keep updating in place. The readme.txt `Stable tag` is now stamped at release time so wp.org serves the right version.

## 1.0.11

### Patch Changes

- dc2e0a2: fix: WordPress admin now shows the correct plugin version. The `pnpm release` script stamps the version into the `Version:` header and `LIVID_VERSION` constant in `livid.php` before committing, instead of leaving them at the source default of `1.0.0`.

## 1.0.10

### Patch Changes

- 76fc39c: fix: Gutenberg embed migration now strips stale `wp-embed-aspect-*` / `wp-has-aspect-ratio` classes from the rewritten block so they don't stack with Livid's own aspect-ratio wrapper (which previously caused embeds to render at roughly 2× the intended height). Also adds local-dev oEmbed reachability so the WP Docker container can talk to the host's Livid app — no effect on production / staging.

## 1.0.9

### Patch Changes

- f22a3a0: chore: gh-pages site now has a landing page with a "Download latest" CTA and a listing of all available versions. No plugin behaviour change.

## 1.0.8

### Patch Changes

- 000d811: chore: release zips are now published to a public gh-pages branch — stable download URLs at `https://lividvideo.github.io/vimeo-migrator-plugins/livid-latest.zip` and `livid-<version>.zip`. No plugin behaviour change.

## 1.0.7

### Patch Changes

- e39724c: chore: release artifacts are now versioned (e.g. `livid-1.0.7.zip`) and GitHub release notes are pulled from the CHANGELOG entry for the version. No plugin behaviour change.

## 1.0.6

### Patch Changes

- fix: Livid Video Gutenberg block toolbar and outline now appear when hovering anywhere over the player, not just the outermost edge.

## 1.0.5

### Patch Changes

- 8881660: feat: Elementor support — first-class Livid Video widget plus Vimeo migration for Elementor pages. Vimeo Video widgets convert in-place to the new widget with settings carried over; HTML and Text Editor widgets keep their type and have iframe srcs swapped.

## 1.0.4

### Patch Changes

- feat: add livid gutenberg block

## 1.0.3

### Patch Changes

- fix: correct urls for livid api

## 1.0.2

### Patch Changes

- external api clarification added to readme

## 1.0.1

### Patch Changes

- intial release of vimeo migrator
