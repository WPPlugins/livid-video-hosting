# @livid/vimeo-migrator-wordpress

## 2.2.3

### Patch Changes

- 4e4a0c8: Enable the Livid player controls by default on new Slider Revolution video layers. Clicking the selected video on the editing canvas a second time pauses it, even if playback is still starting. Keep the player visible when a video pauses or ends without a poster, so viewers can resume or replay it.
- 4e4a0c8: Fix Slider Revolution layers never hearing that a Livid video started playing, paused or ended. The script registered for those events before the embed had loaded, so the registrations were lost. It now registers when the embed announces that it is ready, and again if the embed reloads. Advancing to the next slide when a video ends, the end-time trim, the poster on pause and stopping other media all depend on these events.

## 2.2.2

### Patch Changes

- 61cddb4: Restore video source settings in Slider Revolution 7.2.15 and preserve the Livid video tab in earlier Slider Revolution 7 editors.

## 2.2.1

### Patch Changes

- 2d6c47d: Fix missing fullscreen controls on Livid URLs pasted into Avada text elements. Preserve the real iframe source through Avada's lazy loader for oEmbed and rendered Livid embeds, using browser-native lazy loading while retaining existing permissions, sizing, and playback behavior.

## 2.2.0

### Minor Changes

- a6884ad: Add Divi 4 shortcode Video, Video Slider and Slide migration, including enabled responsive sources and registered Library, Theme Builder and Overlay layouts. Preserve selected occurrences, native modules, playback flags, draft dates, existing slugs and GUIDs. Add Essential Grid custom Vimeo item migration with source-qualified selections, immutable backups, concurrent-edit protection and targeted cache invalidation. Retain large grouped jobs by verified payload reference.

  Add Player.js playback support for native Divi Video/Text/sliders, compatible Video Popup dialogs, Essential Grid 3 gallery/inline players and supported Divi Machine ACF Item contexts. Preserve layout, manual pause, source flags and explicit iframe permissions; cancel outgoing, hidden and removed players. Deliver bubbling playback events before teardown callbacks so page-level listeners receive inline-player completion. Include top-level ACF WYSIWYG fields under the existing opt-in, preserving rich text and adjacent `[embed]` wrappers. Clear only the changed post's derived Divi caches after successful content or ACF writes.

  Clarify unique-video and placement counts, ACF scope and source-review warnings. Document tested integration versions and retain unsupported dynamic contexts, Divi 5 blocks and alternate grid sources for review. Gate packaging and publishing on repeatable PHP, JavaScript and production-package checks; keep optional native fixture coverage explicit.

  Document two known playback limits: very narrow hosted players can clip secondary controls after expanding More controls or resizing; Divi slider iframe replacement stops playback but can precede the player's pause reply. Core playback remains functional; custom integrations must account for iframe removal without a pause event.

## 2.1.0

### Minor Changes

- ad2bdc5: Add an editable Livid Video element for Avada Builder with native layout controls, title/start settings, inherited click-to-load facades and Live Builder previews. Add Player.js playback handling for hidden/dynamic content and supported post/portfolio FlexSlider embeds, plus adapters for existing on-page iLightbox galleries and container backgrounds.

  Migrate static Avada Vimeo elements, native lightbox/button/column/background URLs and numeric background IDs, encoded Code Block sources, and the modern `_fusion` post/portfolio and active Slider video fields. Support verified legacy `pyre_*` video fields only while Avada still reads them. Carry supported URL playback flags and start offsets. Include registered Avada library elements, saved templates, layout sections and Off Canvas records in scans. Preserve selected-occurrence locators, safe retries and immutable metadata backups. Keep the shared Vimeo SDK script while the rewritten source still contains unselected Vimeo iframes.

  Render native dynamically bound Vimeo elements and container backgrounds when Avada resolves their source to a trusted Livid URL, preserving bindings and dynamic layout/title settings. Add unsampled, redacted audits of every Vimeo-bearing option record, Avada dynamic source binding and legacy video field excluded because a content layout may suppress it. Global options and arbitrary dynamic source fields remain audit-only; do not infer a template source owner from a rendered fallback. This adds the documented Avada surfaces, not complete Vimeo-provider parity.

  Preserve saved URL playback options, skip inactive dynamically replaced fallback content, and protect encoded Code Block selections against content changes and reordering. Handle delayed player events and slider transitions without overriding a visitor's pause, replay completed videos on return, and respect disabled slideshow rotation. Custom bound lightboxes using global smart recognition must initialize after the adapter or reapply their recognition setting through its wrapped API.

## 2.0.3

### Patch Changes

- 79ab32d: Fix disappearing dynamic Elementor videos when migrated ACF values contain iframe embed code. Render through a runtime skin before Elementor's empty-output check, preserving shared template bindings and nested section rendering. Preserve escaped ACF field values during writeback so successful migrations are not incorrectly reported as failed.

  Resolve ACF fields using each post's reference, verify complete URL tokens, migrate multiple video occurrences independently, and use player URLs for iframe sources. Reject changed field definitions and exclude numeric controls from alphanumeric ID replacement. Keep the latest completed migration summary and conflict reasons visible after reloading the admin page.

  Dynamic Elementor videos render inline; Vimeo-specific image overlays and lightboxes are not preserved. Real Elementor and ACF integration tests cover nested sections and per-course sources; Elementor Pro's ACF tag and WPML translation settings still require site-specific staging verification. To migrate bare IDs from an ACF Number field, first change that field to Text while keeping its name and key; the plugin does not change field definitions automatically.

## 2.0.2

### Patch Changes

- b203aeb: Support migrated Livid URLs in Elementor Video widgets whose Vimeo URL comes from a dynamic field such as ACF. Preserve each course or lesson's dynamic binding and skip static fallback URLs during scanning. Handle escaped iframe values without damaging attribute quotes, and clear Elementor and oEmbed caches after ACF migration. Dynamic players render inline with autoplay, mute, loop, start time and aspect ratio; Elementor's Vimeo overlay and lightbox are not used. Enable ACF field scanning to migrate the source values.

## 2.0.1

### Patch Changes

- 3699483: Fix legacy Vimeo detection for protocol-relative URLs, plain links, and Elementor video widgets with missing or incorrect video types. Migrate Elementor backgrounds and HTML-widget lightbox links, converting unsupported video lightboxes to Livid watch-page links. Preserve HTTP status and server error codes in migration notices. Add diagnostics v3 with local pickup and queue health, plus warnings about Vimeography, collections, and disabled cron.

## 2.0.0

### Major Changes

- e042de6: Fix Sensei mixed-provider lessons whose completion buttons remained blocked by stale click handlers. Track repeated Livid embeds independently so each required block must finish. Add a reproducible local WordPress/Sensei integration test setup and document completion settings, draft testing, migration recovery, and scan limitations.

## 1.9.1

### Patch Changes

- fe00c5a: Bricks' native Video element with a Livid link as its File URL or dynamic-data source now matches Bricks' YouTube/Vimeo behaviour more closely: the video previews in the builder canvas instead of showing a broken player; the iframe carries the element's "Iframe title" or, failing that, the video's own title from Livid, for screen readers; and when the element has a poster image, the poster is shown and the Livid player is only loaded when clicked, as Bricks does with its provider preview images.
- d83e6da: Support Livid embeds in Sensei LMS lesson video progression, including required videos, automatic completion, and tab-away pausing. Preserve other required videos and completion filters; accept playback messages only from the matching Livid iframe.

## 1.9.0

### Minor Changes

- 2634f5b: Migrations now use Livid's V2 popup: the whole scan is reviewed in one window and confirmed once, however many videos it holds. The plugin feeds the popup its scan in pages, receives the confirmed selection back in pages, and stores each page on the site before telling Livid it arrived, so a lost acknowledgement never causes duplicate work. Replacement jobs only start once the complete selection is stored, and a crash between storing it and scheduling the jobs is repaired automatically. Reopening the popup and confirming again replaces an unfinished transfer; a scan that has already been sent refuses a second transfer until a new search is run. If Livid does not offer the V2 popup yet, the admin page offers the classic flow as an explicit choice. Manifest post groups are now keyed by post id.
- 673d886: Large scans are now handed to Livid in batches sized to Livid's request limits, instead of one manifest that failed to confirm above roughly 3,000 videos. The Livid window is reused for each batch, every batch's selection is queued into the same run so one progress bar covers the whole migration, and a batch with nothing to confirm can be skipped. Scan results are stored one batch per option rather than in one growing option, and the manifest primes post caches so building it no longer issues a query per video.
- fd4c19d: Embeds are now verified before they are rewritten. Each embed found by a scan records where it sits among all embeds of its kind (every iframe, block or shortcode, not just the Vimeo ones) plus a fingerprint of its original source. A migration job rewrites an embed only when the saved position still holds that exact original, recognises its own replacement if it is re-run, and otherwise reports a conflict and leaves the post untouched. This fixes two bugs: when a post held the same Vimeo video twice and only one was chosen, the first occurrence was rewritten regardless; and a YouTube iframe ahead of a Vimeo one inside an Elementor or Bricks HTML widget could make the wrong iframe get rewritten. Conflicts are listed on the completion screen with a link to each post. Scans made by earlier plugin versions keep migrating exactly as before.

### Patch Changes

- a5afb6a: Bricks' native Video element now plays a Livid link given as its "File URL" source, including one pulled from dynamic data such as an ACF field inside a template or popup. Bricks treated the link as a media file and rendered a `<video>` the browser rejected; the plugin now swaps it for the Livid embed on the frontend, keeping the element's overlay and play icon, and carrying over autoplay, loop and mute.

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
