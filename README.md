# Livid — WordPress Plugin

WordPress plugin that registers Livid as an oEmbed provider and migrates existing Vimeo embeds to Livid.

**Requires:** WordPress 6.5+ &middot; PHP 7.4+

## Features

- **Livid oEmbed** — Paste any `livid.com/watch/…`, `livid.com/video/…`, or `livid.com/embed/…` URL into the editor and it auto-embeds, just like YouTube or Vimeo.
- **Gutenberg block** — A first-class **Livid Video** block in the embed category.
- **Elementor widget** — A first-class **Livid Video** widget, plus Livid URL support in the background Video Link control.
- **WPBakery element** — A **Livid Video** element and a general-purpose `[livid_video]` shortcode, plus Livid URL support in the row/section/column background video control.
- **Divi** — Migrate native shortcode Video, Video Slider and Slide URLs while retaining Divi modules, responsive sources, overlays and layout settings. Includes saved Library and Theme Builder layouts; see the support matrix below.
- **Avada Builder** — An editable **Livid Video** element and `[fusion_livid_video]` shortcode, click-to-load previews, native on-page lightboxes, container backgrounds, and playback controls for supported post/portfolio FlexSlider embeds. Migration covers the static content and metadata fields listed below.
- **Bricks element** — A **Livid Video** element registered from the plugin (no child theme needed), plus Livid URL support in Bricks' background video and lightbox video controls and in the native Video element's **File URL** / dynamic-data source (including ACF values inside templates and popups), with Bricks' poster click-to-load, iframe title, builder preview and pause-on-popup-close behaviour matched.
- **Slider Revolution** — Livid as a video type in Slider Revolution 7 video layers and slide backgrounds, with full playback control (autoplay, loop, start/end, volume, mute, next-slide-on-end) driven over the embed's Player.js API.
- **LearnDash LMS** — Livid lesson and topic embeds work with LearnDash video progression, including resume tracking and completion at the natural end of playback.
- **Sensei LMS** — Livid iframes in lesson content support required-video completion, automatic lesson completion, and tab-away pausing through Sensei's progression hooks. Tested against Sensei 4.26.4. Course settings and per-block required/optional overrides are respected, including lessons with other supported video providers. Completion requires the player's natural `ended` event; looping videos do not complete lessons. This does not add support for Sensei interactive-video overlays or migrate Sensei-specific custom fields.
- **Vimeo Migration** — Scan post content, page-builder data (Elementor, WPBakery, Divi, Avada, Bricks), and LearnDash lesson/topic progression URLs for Vimeo embeds, select which to migrate via the Livid platform, and rewrite them in-place as background jobs.

## Installation

Install **Livid - Video Hosting** from WordPress.org, or upload the release ZIP under **Plugins → Add Plugin → Upload Plugin** and activate. The release installs under `wp-content/plugins/livid-video-hosting/`. Livid embeds work immediately. Migration is available under **Settings → Livid**.

## How Migration Works

### Scope

The scanner searches public post types (posts, pages, CPTs), plus registered Avada content types `fusion_element`, `fusion_template`, `fusion_tb_section`, `awb_off_canvas` and Divi content types `et_pb_layout`, `et_header_layout`, `et_body_layout`, `et_footer_layout`, and `divi_overlay`, in `publish`, `draft`, `future`, `pending`, and `private` statuses. Other private post types are not added. For each candidate post it reads these sources:

- `wp_posts.post_content` — for the classic editor / Gutenberg formats, WPBakery elements, and supported Divi and Avada shortcode attributes.
- `wp_postmeta._elementor_data` — for pages built with Elementor.
- `wp_postmeta._bricks_page_content_2` — for pages built with Bricks.
- `wp_postmeta._fusion` — Avada's `video_url` lightbox URL, raw iframe HTML in `video`, and the active Vimeo `vimeo_id` on Avada Slider records. Other fields remain unchanged.
- Legacy `pyre_video_url`, `pyre_video`, and active slide `pyre_vimeo_id` — only when Avada still reads the legacy source. Any existing `_fusion` array, including an empty array, takes precedence. Content layouts can also suppress legacy metadata; those potentially inactive sources are excluded and reported for inspection.
- ACF top-level text, textarea, URL, oEmbed and WYSIWYG fields — only when **Also check ACF custom fields (advanced)** is selected. Each post's field reference determines the source; nested/group/repeater, options, user and term fields are excluded.
- LearnDash's `lesson_video_url` setting — for lesson and topic video progression, read and written through LearnDash's public settings API.
- Essential Grid custom Vimeo items — a separate scan reads the current site's `eg_grids` table, preserving its nested JSON strings and changing only selected `custom-vimeo` values. Grid identities are separate from post IDs.

The migration scan does not rewrite global options, widgets, or arbitrary post meta beyond these fields. Diagnostics separately audits every Vimeo-bearing option record and every Avada global-settings leaf, without row or leaf sample limits. It also reports authored dynamic video bindings and their known source owners; it does not execute arbitrary callbacks or rewrite template fallbacks.

### Embed Formats

Each embed format has a dedicated strategy class that knows how to find and rewrite it:

| Format | Example | Strategy |
|--------|---------|----------|
| **Gutenberg embed block** | `<!-- wp:embed {"url":"https://vimeo.com/123",...} -->` | `Gutenberg_Embed_Strategy` |
| **Raw iframe** | `<iframe src="https://player.vimeo.com/video/123">` | `Iframe_Strategy` |
| **Bare URL** (auto-embed) | `https://vimeo.com/123` on its own line | `Bare_Url_Strategy` |
| **`[embed]` shortcode** | `[embed]https://vimeo.com/123[/embed]` | `Wp_Embed_Shortcode_Strategy` |
| **`[vimeo]` shortcode** | `[vimeo 123]` or `[vimeo url="..."]` | `Vimeo_Shortcode_Strategy` |
| **Elementor widgets** | Video / HTML / Text Editor widgets containing Vimeo | `Elementor_Strategy` |
| **WPBakery elements** | `[vc_video]` links and Vimeo iframes in `[vc_raw_html]`/`[vc_raw_js]` blocks | `Wpbakery_Strategy` |
| **Essential Grid custom Vimeo items** | Custom-source grid `layers` entries with `custom-type="vimeo"` and `custom-vimeo` | `Essential_Grid_Strategy` |
| **Divi modules** | `[et_pb_video src="…"]`, `[et_pb_video_slider_item src="…"]`, `[et_pb_slide video_url="…"]` and their enabled responsive/hover sources | `Divi_Strategy` |
| **Avada Vimeo elements** | `[fusion_vimeo id="123" /]`, also accepting a Vimeo URL | `Avada_Strategy` |
| **Avada native URL controls** | Lightbox `video_url`, button/column `link`, container `video_url` | `Avada_Attribute_Strategy` |
| **Avada post/portfolio video fields** | `_fusion.video_url` and iframe sources in `_fusion.video` | `Avada_Post_Meta_Strategy` |
| **Avada Slider source** | Active slide `_fusion.type="vimeo"` with `vimeo_id` | `Avada_Slider_Strategy` |
| **Avada legacy video fields** | Active `pyre_video_url`, `pyre_video`, `pyre_vimeo_id` | `Avada_Legacy_Meta_Strategy` |
| **Avada encoded Code Blocks** | Base64 `fusion_code` payloads containing supported iframes, anchors, Vimeo elements or native video URL controls | `Avada_Code_Strategy` |
| **Bricks elements** | Video elements and Vimeo iframes in rich-text elements | `Bricks_Strategy` |
| **ACF fields (opt-in)** | Vimeo URLs and iframe sources in top-level text, textarea, URL, oEmbed and WYSIWYG values, including `[embed]` shortcodes | `Acf_Field_Strategy` |
| **LearnDash progression** | Lesson/topic `lesson_video_url` setting | `Learndash_Video_Strategy` |

### Flow

```
┌────────────┐     ┌──────────────────┐     ┌────────────────┐
│  1. SCAN   │────>│  2. SELECT       │────>│  3. MIGRATE    │
│  (WP admin)│     │  (Livid popup)   │     │  (background)  │
└────────────┘     └──────────────────┘     └────────────────┘
```

1. **Scan** — Admin clicks "Find Vimeo videos" (or "Search again"). An Action Scheduler job queries posts whose `post_content LIKE '%vimeo%'`, whose supported builder meta contains `vimeo`, plus LearnDash lesson/topic posts, in batches of 500. Each post is run through every applicable strategy's `scan()` method — each strategy declares the source it reads via `get_source()` (`post_content`, `meta:<key>`, `meta_serialized:<key>`, or the API-backed `learndash_setting:lesson_video_url`). A separate keyset scan reads Essential Grid rows in batches of 50. Each batch's results are stored in their own non-autoloaded `wp_options` row (`Scan_Results`), so large scans never rewrite one growing blob.

2. **Select (V2)** — The plugin opens Livid's V2 popup (`/x-site-migration-v2`) and, once the popup advertises `protocolVersions: [2]`, sends `livid_manifest_start` with the scan id, the installation's persistent `siteIdentifier`, and the exact item count. The popup then requests manifest pages (`livid_manifest_page_request`, up to 500 items and a byte cap per page); the plugin serves them from the scan results (`Manifest_Page_Server`), caching page boundaries so retries return identical content. The user reviews the whole scan in the popup and confirms once. Livid revalidates the destinations and the popup sends the selected mappings back in pages (`livid_selection_page`, up to 250 per page). Each page is POSTed to the site's authenticated `livid_v2_stage_page` endpoint, which stages it durably (`Transfer_Receiver`) and only then is `livid_selection_page_received` posted to the popup. Nothing is rewritten until the final page is in and the unique mapping count equals `totalSelected`; at that point the transfer is recorded complete together with an Action Scheduler action (`livid_v2_schedule_transfer`) that turns the staged pages into replacement jobs. If the action is lost, `reconcile()` re-enqueues it from the admin page's polling. Replayed pages are acknowledged again without side effects, a page with different content under the same number is refused, reopening the popup and confirming again starts a new transfer id and discards the unfinished one, and a completed scan refuses a second transfer until a new search is run. All V2 state on the Livid side lives in the popup's memory: closing or reloading it means reviewing and confirming again.

   If the Livid deployment does not serve the V2 route (no ready message, or one without protocol 2), the admin page offers an explicit "Use the classic flow instead" button. The plugin never switches protocols mid-transfer.

   **Select (classic, V1)** — The plugin builds a signed manifest of the found embeds and opens the original Livid popup. The user picks which videos to migrate. Livid confirms the selection and returns a single-use pickup token. The plugin makes a server-to-server call to retrieve the final mapping.

   Large classic scans are handed over in pages (`Manifest_Pager`). Pages are sized by the encoded size of their signed refs so that both the manifest (10 MiB limit) and the confirm step, which posts every selected ref back through a 1 MiB body limit, stay well under Livid's limits — roughly 1,800 embeds per page. The popup window is reused for each page; every page's selection is queued into the same run, so one progress bar covers the whole migration. A page with nothing to confirm can be skipped from the admin page.

3. **Migrate** — Each scheduling batch groups selected embeds into one Action Scheduler job per post or grid. Oversized grouped payloads are stored in immutable, non-autoloaded options and queued by an integrity-checked reference so the scheduler's argument limit cannot silently drop large grids. Enqueue failures are counted as failures rather than reported as queued. Each job loads the post, reads the strategy's declared source, calls the appropriate strategy's `rewrite()` method, and writes the result back to `post_content` (via `wp_update_post`, with a revision tagged by run ID), to supported builder meta, or to LearnDash through `learndash_update_setting()`. Every changed post source, including `post_content`, gets an immutable, non-autoloaded pre-write snapshot keyed by run, post, and source. Native revisions remain available when enabled, but backup coverage does not depend on revision retention. Draft dates and stored GUIDs are preserved.

### Locators

Every match a strategy emits carries a locator, and a locator is verified before anything is rewritten (`Unit_Locator`):

- **Position** is the embed's place among *all* units of its kind in document order — every iframe, every embed block, every `[embed]` shortcode — not just the Vimeo ones. Migrating a sibling, or a YouTube embed sitting before the target, never shifts it. Builder widgets are addressed by their stable element id, plus an absolute iframe index inside HTML widgets.
- **Fingerprint** is the exact original source: the iframe `src`, the block URL, the shortcode text, the widget field value.
- **At rewrite time** the strategy accepts exactly two outcomes at the saved position: the unit still matches the fingerprint (rewrite it), or it already holds this item's Livid replacement (done; a replay after a crash writes nothing). One exception is allowed: if the original was unique in the content when scanned and is unique now, it simply moved and is rewritten where it is. Anything else raises `Locator_Conflict_Exception`; the migrator records the conflict, counts it separately, lists the post on the completion screen, and writes nothing. It never falls back to "the first embed with this Vimeo ID", which is what previously let an unselected duplicate be rewritten.
- **Legacy locators** from scans made by earlier plugin versions carry no `locator_version`. The migrator relocates those by re-scanning for the Vimeo ID, exactly as before, so jobs already queued when the plugin is updated finish unchanged.

### Rewrite Details

- **Gutenberg blocks** are rewritten using `parse_blocks()` → mutate attrs/innerHTML → `serialize_blocks()`. This correctly handles WordPress's JSON encoding in block comments (e.g. `\u0026` for `&`).
- **Iframes** are rewritten using `WP_HTML_Tag_Processor` for surgical `src` attribute replacement. Vimeo query parameters (`autoplay`, `loop`, `muted`, etc.) are carried over to the Livid player URL.
- **Bare URLs** and **shortcodes** use targeted string replacement at the verified unit's current offset.
- **Elementor widgets** are rewritten by parsing `_elementor_data`, walking the element tree, and mutating the target widget by its stable `id`. Video widgets are converted to the first-class `livid-video` widget (settings re-mapped); HTML and Text Editor widgets keep their type but get their iframe `src` swapped. Elementor's per-post CSS cache is invalidated after the write.
- **Elementor dynamic ACF video URLs** keep the native Video widget and its dynamic tag. Enable **also check ACF fields** when scanning, then migrate the course/lesson's field value. When the Vimeo URL control resolves to a Livid watch/video/embed URL, the frontend renders a Livid player for the current post. Legacy escaped iframe values are accepted. Static fallback URLs in dynamically bound widgets are not migrated. ACF writeback clears Elementor and oEmbed caches; external page caches may also need purging. The player preserves autoplay, mute, loop, start time and aspect ratio, and renders inline (Elementor's Vimeo overlay/lightbox is not used).

- **ACF fields** remain opt-in and include top-level text, textarea, URL, oEmbed and WYSIWYG values, resolved through each post's field reference. Complete URL tokens have independent locators, so multiple videos and duplicate URLs can be selected separately without replacing URL prefixes. Iframe sources receive player URLs; ordinary links and `[embed]` URLs receive watch URLs. Rich-text HTML, other providers and shortcode wrappers remain intact, including a closing `[/embed]` immediately after a URL or query string. Changed or ambiguous field definitions produce conflicts. Number controls are excluded because Livid IDs can contain letters; bare numeric IDs remain opt-in for text-like fields.

- **WPBakery** `[vc_video]` shortcodes are converted to `[livid_video]`; Vimeo iframes inside `[vc_raw_html]`/`[vc_raw_js]` blocks are swapped within the base64-encoded payload.
- **Avada** static `[fusion_vimeo]` shortcodes become `[fusion_livid_video url="…"]`. Native lightbox, button, column and background controls retain their original shortcode and receive a Livid URL. The `_fusion` strategy changes only the selected video field or iframe and snapshots the whole original option map before writeback. Selected duplicates have separate locators, changed source values produce conflicts, and retries recognize the exact replacement. Escaped shortcodes and dynamically bound source attributes are skipped; unrelated title or layout bindings remain intact. Encoded Code Block selections are rewritten inside their payload and retain native base64 storage.
- **Bricks elements** are rewritten by walking the serialized element list in `_bricks_page_content_2` and mutating the target element by its stable `id`. Video elements are converted to the first-class `livid-video` element (settings re-mapped, underscore-prefixed style settings preserved); rich-text elements keep their type but get their iframe `src` swapped. Signature-verified code elements are deliberately skipped.
- **LearnDash progression URLs** are replaced with the clean Livid `/embed/…` player URL through LearnDash's public settings API. Other progression settings and lesson content are untouched. Because LearnDash keys partial playback resume data by video URL, learners' in-progress playback positions reset for replaced videos; completed lesson/course records are not modified.

### Cancellation & Resume

- An in-progress migration can be cancelled from the admin UI. Pending Action Scheduler jobs check a cancellation flag before executing.
- If the admin leaves the page mid-flow (after selection but before pickup), a "Resume" button appears on return.

## Divi

Paste a Livid watch URL into a native Divi Video module. The plugin registers Livid with WordPress oEmbed and supplies a responsive player through Divi's `et_builder_get_oembed` filter. Migration keeps native module shortcodes editable and changes only selected URL attributes. Keep the plugin active after migration.

| Surface | Support |
|---------|---------|
| Video (`et_pb_video`) and Video Slider items (`et_pb_video_slider_item`) | Static `src` URL migration and native playback |
| Slider / Fullwidth Slider slides (`et_pb_slide`) | Static `video_url` migration and native playback |
| Tablet, phone and hover video sources | Separate selections when enabled by Divi's responsive/hover flags |
| Library modules, Theme Builder header/body/footer layouts and Divi Overlays | Registered source post types are scanned, including private and draft layouts |
| Linked global-module instances | Native URL fields in `global_module` instances and descendants are skipped; migrate the saved Library source. Selectively unsynced local overrides need manual review |
| Raw iframe / anchor in a Text or Code module | Existing iframe/link strategies; module content remains in place |
| Native Text (`et_pb_text`) with dynamic ACF rich text | Opt-in migration of the owning WYSIWYG field; trusted resolved Livid iframes receive Player.js ready/play/pause/seek/time-update hooks, pause while hidden, and detach when removed. Missing portable iframe permissions are filled while authored restrictions and native layout remain intact |
| Image overlays and video sliders | Overlay play; slide changes stop outgoing playback; return/replay after native iframe resets; automatic slideshow hold during playback and release on pause/end. Authored posters remain intact and automatic thumbnails use oEmbed metadata |
| Video Popup (`vp-a` / `vp-s`) | Native legacy 1.1.4 dialogs and modern provider integration; Livid links retain supported URL/settings and close controls. Close/replacement cancels playback, including pending loads |
| Essential Grid custom sources | Scan and select individual custom Vimeo items, grouped by grid; immutable backups, exact-row concurrent-edit guards and safe retries. A selected shared grid affects every page using it |
| Essential Grid 3 / esgBox | Runtime provider for trusted Livid links: native gallery groups, captions, hash/keyboard navigation, outgoing-player cancellation, close/next/end lifecycle and controls above fixed Divi headers; lazy inline players follow grid mute/loop/control settings and stop on filter/page/hide |
| Divi Machine ACF Item | Trusted Livid oEmbed/video fields retain native labels and responsive playback; deferred click-to-load and Player.js lifecycle support for unambiguous top-level post fields. ACF migration stays opt-in; user, taxonomy, options and repeater contexts require separate review |
| Dynamic source bindings | Preserved; migrate the actual source separately. Resolved Livid URLs can render through oEmbed |
| Background video fields, third-party module fields, Essential Grid post-based/alternate sources, global presets and Divi 5 native block data | Not automatically migrated; review diagnostics and the owning source |

The integration targets Divi 4's shortcode storage and native module hooks. Divi 5 native block data is not covered. Elegant Themes documents the [Video module](https://help.elegantthemes.com/en/articles/8650243-the-divi-video-module) and [Divi 5's different storage format](https://www.elegantthemes.com/blog/divi-resources/shortcodes-are-gone-in-divi-5).

The playback controller speaks the official Player.js message protocol with iframe-source, origin and listener validation. It reconnects after responsive source changes, pauses hidden/tab-inactive content, preserves a visitor's manual pause, acknowledges already-paused receivers without inventing pause events, and cleans up removed players. `window.LividDivi.attach(iframe)` returns a controller with `ready()`, `on()`, `off()`, `play()`, `pause()`, `seek(seconds)` and `destroy()`. Bubbling `livid:ready`, `livid:play`, `livid:pause`, `livid:ended` and `livid:timeupdate` events carry `{player, value}`. Arbitrary authored `Vimeo.Player` calls still require review; retaining their SDK does not translate that API.

### Known playback limits

- Very narrow hosted embeds (observed at 204px wide) can clip fullscreen, picture-in-picture and settings controls when More controls is expanded or after resizing from desktop to a narrow viewport. Core playback still works. This hosted-player issue is not corrected by the WordPress plugin.
- Divi slider transitions may replace the outgoing iframe before its player sends a `pause` reply. Playback stops, but custom integrations must not require a `pause` event before iframe replacement or removal.

### Tested integration versions

| Integration | Tested version | Validation scope |
| --- | --- | --- |
| Divi | 4.27.4 | Shortcode modules, saved layouts, Text dynamic content, overlays and slider playback |
| Essential Grid | 3.0.14 | Custom-source migration, native gallery/inline playback and targeted cache invalidation |
| Video Popup | 1.1.4 | Native legacy dialog playback and close/reopen behavior; modern provider fixtures are tested separately |
| Advanced Custom Fields | 6.5.0 | Top-level post-field discovery, native writeback and dynamic rendering |
| Divi Machine | 8.2.15 | Native ACF Item oEmbed/video formatting and deferred playback in the supported post contexts |

These are tested baselines, not a claim that every version or configuration is compatible. Divi Machine, Divi and Essential Grid remain separately installed integrations; their licensed bundles are not included in Livid. Schema checks prevent migration against unsupported grid storage, but a recognized schema alone does not verify the frontend plugin's behavior.

### Migration setup and review

Enable **Also check ACF custom fields (advanced)** when videos are stored in supported ACF fields. The scan distinguishes unique Vimeo videos from their source placements: one video used in several places has several independently selectable replacements. Shared layouts and grids are counted at their saved source rather than once per consuming page. The separate bare-ID option is for text-like fields that store Vimeo IDs without URLs.

Migrate the owning field or saved layout while retaining its dynamic binding. Plain text remains text unless its consuming module renders video. Nested/group/repeater, options, author, term and ambiguous linked-post contexts require separate review. A Vimeo page URL in a self-hosted WebM field is not a playable media-file source; malformed or non-Vimeo values in grid Vimeo fields are left for review.

After successful post-content or ACF writeback, migration clears only the source post's derived Divi excerpt/date/first-image caches. Unrelated posts, rejected writes and no-op retries retain their caches. External page/CDN caches need their normal purge. Trusted Text and Machine embeds receive missing portable iframe attributes while preserving explicit permissions and native layout; Essential Grid galleries also preserve configured iframe attributes.

### Validation scope

Automated tests cover discovery, independently selected replacements, source conflicts, backups, retries, cache invalidation and Player.js lifecycle handling. Native desktop Chrome checks have exercised Divi Video/Text/sliders, popup close/reopen, Essential Grid gallery/inline players and Divi Machine ACF playback. Completion checks used seeking near the end; a narrow desktop viewport is not a physical mobile-browser test.

Validate your installed integration versions and consuming templates before migrating. Live editor behavior, consent configurations, physical mobile browsers and the real cloud import/selection flow require separate integration testing. A successful stored-source scan does not verify remote Vimeo availability or every conditionally generated video.

Grid selection is separate from page selection: changing one shared grid can change every page using it. Grid backups use `livid_backup_*` options with `entity_type=essential_grid`, the grid ID and the original row envelope; WordPress post revisions do not cover them. Concurrent edits fail closed. Successful writeback invalidates only the changed grid's native query/output caches, including device and language variants; no-op or rejected writes leave caches alone. After an authorized migration, clear the site's page cache and verify desktop/mobile videos, overlays, sliders and the hero popup. Local tests do not establish live end-to-end compatibility.

Diagnostics include `divi_source_readiness`: a bounded, read-only audit of Divi-marked content even when the Vimeo URL is encoded. It reports dynamic/global source ownership, unsupported backgrounds, encoded/responsive Code/Text sources, native block sources and custom Vimeo hooks without exporting source values. Mixed posts remain marked for review; inspect `complete` and any truncation reason as well as the findings. Diagnostics also include `essential_grid_source_readiness`, with bounded grid/item counts and review reasons for unsupported custom values and post-source grids. A clean scan is not a guarantee of complete site compatibility.

`tests/local/divi-server.mjs` serves a browser fixture using supplied public Divi frontend, Video Popup, esgBox, Essential Grid and official Player.js Receiver scripts. Set all required `DIVI_*_SOURCE` paths listed in the server to readable local fixture files and run it with Node, then open `http://localhost:3098/divi.html`. Its media state is synthetic; it verifies plugin DOM interactions and the real message protocol, not production video streaming or browser autoplay permission. Upstream scripts are not bundled in the plugin or repository.

## Avada Builder

Add **Livid Video** in Avada Builder, or use `[fusion_livid_video url="https://livid.com/watch/VIDEO_ID" /]`. The element accepts Livid watch, video and embed URLs and has a Live Builder preview. Migration accepts numeric IDs and individual Vimeo URLs in static `[fusion_vimeo]` elements, including paired and self-closing forms nested inside containers and columns.

| Surface | Migration and playback support |
| --- | --- |
| Vimeo element | Converts to Livid Video while retaining dimensions, alignment, margins, responsive visibility, CSS class/ID, `title_attribute`, `start_time`, and supported autoplay/mute/loop parameters. |
| Video facade | Respects explicit `video_facade="on"` / `"off"` or Avada's inherited setting. Loads a Livid thumbnail and an accessible play button; the iframe is created on click. If the thumbnail is unavailable, the button remains usable. |
| Native lightbox links | Migrates `fusion_lightbox` video URLs and button/column links. Existing on-page galleries and native programmatic iLightbox URL/array calls retain captions, dimensions and navigation; Livid players mount for the active item and unload on change/close. Ordinary button/column links remain links. |
| Container background | Migrates Vimeo URLs and bare numeric Vimeo IDs in `fusion_builder_container.video_url`. Bound Livid sources are resolved through Avada before playback. Preserves the native container, image fallback and overlay, with cover sizing, mute, loop and aspect ratio controls. |
| Post/portfolio media | Migrates `_fusion.video_url` and iframe sources in `_fusion.video`. Supported `.full-video` / FlexSlider embeds receive Player.js controls for play/pause, slide changes, and natural ending. Active Slider `vimeo_id` fields and the three verified legacy `pyre_*` sources are scanned separately. |
| Dynamic sources | Native `fusion_vimeo` resolves its binding through Avada; a trusted Livid URL renders the Livid player with the binding unchanged. Non-source dynamic title/layout settings are retained. Arbitrary source fields and template fallbacks are not automatically rewritten. |
| Code Blocks | Decodes native base64 `fusion_code` payloads and migrates supported iframe, anchor and Fusion video sources independently. Rendered trusted Livid embed iframes receive playback lifecycle controls. Dynamically bound block content is audited rather than rewritten. |
| Reusable content | Scans supported elements in registered `fusion_element` library entries, `fusion_template` saved templates, `fusion_tb_section` layout sections and `awb_off_canvas` content, as well as public post types. |

Facade posters come from Livid's public oEmbed metadata, cached by WordPress for an hour (failed lookups for five minutes). Live Builder URL changes use an authenticated same-site metadata endpoint restricted to editors and supported Livid URLs. Preview playback remains available if a poster is missing.

Custom bound iLightBox galleries with global `smartRecognition: true` must initialize after `window.LividAvadaNative` is available. For an instance recovered after earlier initialization, reapply the setting through its adapter-wrapped `instance.setOption({ smartRecognition: true })`; the native API has no option getter, so existing custom global recognition cannot be recovered automatically.

The shared Player.js adapter accepts messages only from the matching iframe and trusted Livid origin. It reconnects after iframe loads, discovers dynamic renders, releases removed players, pauses hidden content, and coordinates supported FlexSlider playback. Native Modal and Off Canvas close events pause playback immediately, including during exit animations. Off Canvas opening rediscovers its content; backgrounds can resume after becoming visible, while ordinary videos wait for the visitor to play them again. An explicit user pause cancels background resume.

Native URL-field rewrites carry supported `autoplay`, `muted`, `loop`, `playsinline`, `dnt` and `transparent` flags, plus a positive start offset. Unsupported Vimeo query parameters are discarded. Explicit native background controls continue to determine autoplay, mute and loop for that container.

Diagnostics v4 adds `global_option_audit`, `avada_dynamic_sources` and `avada_legacy_layout_sources`. The option audit includes all Vimeo-matching rows, classifies cache/history/widget/settings records, and reports exact leaf paths and canonical public video references. Avada language settings, JSON and base64 values are inspected recursively. The dynamic audit reports exact element/attribute paths, known custom-field owners and video IDs, and distinguishes templates whose values depend on the rendering page. The legacy audit lists exact `pyre_*` owners and public video IDs excluded because a content layout or override filter may suppress the field. Global content sections take precedence; custom layout conditions depend on the rendering context, so discovery conservatively excludes legacy sources when such a content layout exists. Header/footer-only layouts do not cause this exclusion. The audit never invokes Avada's mutating metadata promotion or query-dependent layout resolver. Credentials, private URL query/hash values and full settings values are omitted; incomplete traversal or database errors are flagged. Discovery is separate from authorization to rewrite an option or source field.

Use Avada's native Code Block element for raw iframe HTML. On the tested site, placing a literal iframe inside a Text Block prevented Live Builder saves; the same full page saved with that iframe in an encoded Code Block. This integration does not alter Avada's save handler or encode authors' Text Block content.

Remaining limits: global options, widgets, arbitrary dynamic source fields/callbacks, and unrelated private post types are not automatically migrated. Context-dependent bindings stay intact and require inspection of the actual source record. Malformed encoded payloads and dynamically replaced Code Block content are not rewritten. Vimeo-specific structured data, animation controls and arbitrary API parameters are not reproduced by Livid Video. Autoplay remains subject to browser policy and video availability. Keep the plugin active, clear external page caches after migration, and verify each surface used by the site.

The implementation follows [ThemeFusion's element extension example](https://github.com/Theme-Fusion/Fusion-Builder-Sample-Add-On/tree/front-end), [Avada's Vimeo options](https://classic.avada.com/documentation/vimeo-element/) and [its iLightbox integration](https://classic.avada.com/documentation/how-to-show-videos-in-lightbox/). The native source/markup contract was checked against Avada Builder 3.16.2 and Core 5.16.2. Automated tests cover migration, snapshots, rendering and player lifecycle behavior; they do not establish parity across every Avada release or third-party extension.

## Sensei LMS completion

In the course editor, open **Course Settings → Video**. **Required** prevents lesson completion until required videos end; **Autocomplete lesson** submits completion automatically; **Autopause** pauses playback when the learner leaves the tab. These settings apply to the whole course. Per-block required/optional overrides are respected. Repeated embeds of the same Livid video are tracked separately, and mixed-provider lessons wait for all required players.

Completion uses the player's `ended` event, not a 100% time-update. This is not a watch-every-second or seek-prevention feature. Looping or unavailable required videos cannot finish the lesson. Sensei may still enqueue Vimeo's SDK even when a lesson contains only Livid; loading that SDK does not mean the video is playing through Vimeo.

To validate without changing a live course, create a temporary draft course and draft lesson, add a Livid embed and Sensei lesson-action blocks, enable **Required** and **Autocomplete lesson**, then use **Preview as Student**. Confirm the completion button is disabled before the ending, let the video end, and reopen the lesson to verify **Completed** persists. Exit student preview and move both drafts to Trash afterward. This validates Sensei's preview-student flow; separately verify your site's real enrollment and membership rules.

## Verification and recovery

Start with one selected video. Preview its replacement, test playback, and run a fresh scan; a migrated embed should disappear from the results. **Download diagnostics report** under Settings → Livid searches database text columns more broadly than the migration scan. Inspect its skipped/error/truncation fields before treating it as comprehensive; it does not inspect server files.

For main-content rollback, use the editor's **Revisions** and restore the pre-migration content when revisions are available. Restoring a revision can also undo later edits to that post. All migrated sources also have immutable snapshots, including main content when native revisions are unavailable. There is no general one-click snapshot rollback UI; restoring them requires developer assistance. Keep a database backup before a bulk migration.

Known limitation: re-executing an already-completed rewrite can increment the migration progress counter again even though the content remains unchanged. A fresh scan and the saved content are the verification sources when recovering interrupted jobs.

## oEmbed

The plugin registers Livid as a WordPress oEmbed provider for `/watch/*`, `/video/*`, and `/embed/*` paths. It also ensures that Livid embed iframes include `allow-same-origin` in their `sandbox` attribute so the player can load thumbnails and analytics from its own origin.

## Configuration

The plugin reads the `LIVID_ENV` PHP constant (typically set in `wp-config.php`) to determine which Livid environment to use:

| `LIVID_ENV` | Popup / Web URL | API URL |
|-------------|-----------------|---------|
| `production` (default) | `https://livid.com` | `https://api.livid.com/v1` |
| `staging` | `https://staging.livid.com` | `https://staging-api.livid.com/v1` |
| `stub` | `http://localhost:3091` (stub) | `http://livid-stub:3091/api` (Docker) |
| `livid-dev` | `http://localhost:3000` | `http://host.docker.internal:3001/v1` |

Unrecognized values, including `local` and `development`, fall back to production. In `livid-dev`, server-side web requests use `http://host.docker.internal:3000`.

The destination for rewritten URLs is configured independently with the `livid_target_env` WordPress option (`production` by default, or `staging`). The plugin validates that exact target origin, the `/watch/…` and `/embed/…` paths, and the matching Livid video ID before it queues any WordPress edit.

## Extending

Register custom migration strategies by hooking into the registration action:

```php
add_action( 'livid_register_migration_strategies', function ( $registry ) {
    $registry->register( new My_Custom_Strategy() );
});
```

Your strategy must implement `Livid\Migration\Strategies\Strategy_Interface`:

```php
interface Strategy_Interface {
    public function get_type(): string;
    public function get_source(): string; // 'post_content', 'meta:<key>', 'meta_serialized:<key>', or a supported API source
    public function scan( int $post_id, string $content ): array;
    public function rewrite( string $content, Embed_Match $match, Rewrite_Context $context ): string;
}
```

## Directory Structure

```
livid.php                          # Plugin entry point
includes/
  class-plugin.php                 # Bootstrapper — wires everything together
  class-admin.php                  # Admin page, AJAX endpoints, script enqueue
  class-config.php                 # Environment configuration
  class-oembed.php                 # oEmbed provider registration + sandbox fix
  class-block.php                  # Gutenberg block registration + render
  class-iframe-renderer.php        # Shared iframe HTML builder (block + builder elements)
  elementor/
    class-bootstrap.php            # Hooks into elementor/widgets/register
    class-widget-video.php         # First-class Livid Video widget
  wpbakery/
    class-bootstrap.php            # vc_map + [livid_video] shortcode registration
    class-element-video.php        # First-class Livid Video element
  avada/
    class-bootstrap.php            # Early builder mapping and playback assets
    class-element-video.php        # Livid Video shortcode, facade and controls
    class-native-surfaces.php      # Native container background integration
    class-thumbnail.php            # Authenticated Live Builder poster metadata
    video-view.js                  # Live Builder values and custom view
    video-preview.php              # Live Builder preview template
  bricks/
    class-bootstrap.php            # Element registration, frontend script, builder i18n
    class-element-video.php        # First-class Livid Video element
  migration/
    class-scanner.php              # Runs all strategies against a post
    class-migrator.php             # Executes a single rewrite + wp_update_post
    class-embed-match.php          # DTO: scan result for one embed
    class-rewrite-context.php      # DTO: Livid URLs + run metadata
    class-manifest-builder.php     # Builds signed manifest for Livid API
    class-manifest-pager.php       # V1: splits scan results into manifest pages sized to Livid's limits
    class-manifest-page-server.php # V2: serves manifest pages to the popup within its item/byte caps
    class-scan-results.php         # Per-batch wp_options storage for scan results
    class-transfer-receiver.php    # V2: durable staging of selection pages, completion, crash-safe scheduling
    class-transfer-exception.php   # V2: a page the receiver refuses (code + retryable)
    class-selection-processor.php  # Validates pickup response, enqueues jobs
    class-livid-url-validator.php  # Enforces the signed pickup URL origin/path contract
    class-migration-backup.php     # Immutable snapshots independent of native revisions
    class-livid-client.php         # Server-to-server Livid API client
    class-vimeo-url-parser.php     # Extracts Vimeo video IDs from URLs
    class-strategy-registry.php    # Strategy collection
    class-rewrite-exception.php    # Rewrite failure exception
    class-pickup-exception.php     # Livid API error exception
    jobs/
      class-scan-job.php           # Action Scheduler: batch scan
      class-migrate-job.php        # Action Scheduler: single embed rewrite
      class-transfer-schedule-job.php # Action Scheduler: V2 transfer -> replacement jobs
    strategies/
      interface-strategy.php       # Strategy_Interface
      class-iframe-strategy.php
      class-gutenberg-embed-strategy.php
      class-bare-url-strategy.php
      class-wp-embed-shortcode-strategy.php
      class-vimeo-shortcode-strategy.php
      class-elementor-strategy.php
      class-wpbakery-strategy.php
      class-avada-strategy.php
      class-avada-attribute-strategy.php
      class-avada-post-meta-strategy.php
      class-avada-url-options.php
      class-bricks-strategy.php
      class-learndash-video-strategy.php
      interface-candidate-post-types.php
assets/
  js/livid-admin.js                # Admin UI: scan, popup coordinator, progress
  js/livid-elementor-background.js # Livid URLs in Elementor background videos
  js/livid-avada-player.js         # Player.js lifecycle, facade and FlexSlider controls
  js/livid-avada-native.js         # Native on-page iLightbox and container backgrounds
  js/livid-bricks-frontend.js      # Livid URLs in Bricks background/lightbox videos (File URL videos are swapped server-side in bricks/class-bootstrap.php)
  css/livid-admin.css              # Admin styles
tests/
  bootstrap.php                    # Loads real WP core from roots/wordpress-no-content
  strategies/                      # Golden-file strategy tests
  unit/                            # Unit tests for other classes
  fixtures/                        # HTML input/expected pairs per strategy
```

## Testing

```bash
composer install
php vendor/bin/phpunit
```

Tests load real WordPress implementations of `parse_blocks`, `serialize_blocks`, `WP_HTML_Tag_Processor`, and the block parser from `roots/wordpress-no-content`. Only a thin shim layer is used for functions that require a full WP runtime (`get_post`, `get_option`, `wp_remote_post`, etc.).

Each strategy has golden-file tests: an `input.html` fixture containing Vimeo embeds and an `expected.html` fixture showing the correct post-migration output. Idempotence is also verified — running a rewrite twice produces the same result.

Sensei adapter regression tests run with `node --test tests/js/livid-sensei.test.mjs`.
To also exercise the upstream Sensei completion manager, download
`assets/js/frontend/course-video/video-blocks-manager.js` from the
`Automattic/sensei` tag `version/4.26.4` and set `SENSEI_MANAGER_SOURCE` to its
local path when running the test. The upstream file is evaluated without
behavior changes (only its ES-module import/export syntax is removed).

For database-backed jobs, pagination, mock popup/player, cache variants, and real-player checks, see [local integration test instructions](tests/local/README.md) and the dated [test results](tests/local/RESULTS.txt). Test fixtures are excluded from release ZIPs.
