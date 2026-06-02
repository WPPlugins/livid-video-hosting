# Livid — WordPress Plugin

WordPress plugin that registers Livid as an oEmbed provider and migrates existing Vimeo embeds to Livid.

**Requires:** WordPress 6.5+ &middot; PHP 7.4+

## Features

- **Livid oEmbed** — Paste any `livid.com/watch/…`, `livid.com/video/…`, or `livid.com/embed/…` URL into the editor and it auto-embeds, just like YouTube or Vimeo.
- **Gutenberg block** — A first-class **Livid Video** block in the embed category.
- **Elementor widget** — A first-class **Livid Video** widget for sites built with Elementor.
- **Vimeo Migration** — Scan post content *and* Elementor data for Vimeo embeds, select which to migrate via the Livid platform, and rewrite them in-place as background jobs.

## Installation

Upload to `wp-content/plugins/livid/` and activate. Livid embeds work immediately. Migration is available under **Settings → Livid**.

## How Migration Works

### Scope

The scanner searches across all public post types (posts, pages, CPTs) in `publish`, `draft`, `future`, `pending`, and `private` statuses. For each candidate post it reads two sources:

- `wp_posts.post_content` — for the classic editor / Gutenberg formats.
- `wp_postmeta._elementor_data` — for pages built with Elementor.

It does **not** scan options, widgets (sidebars), or arbitrary post meta beyond Elementor's data blob.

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

### Flow

```
┌────────────┐     ┌──────────────────┐     ┌────────────────┐
│  1. SCAN   │────>│  2. SELECT       │────>│  3. MIGRATE    │
│  (WP admin)│     │  (Livid popup)   │     │  (background)  │
└────────────┘     └──────────────────┘     └────────────────┘
```

1. **Scan** — Admin clicks "Start Scan". An Action Scheduler job queries posts whose `post_content LIKE '%vimeo%'` *or* whose `_elementor_data` post meta contains `vimeo`, in batches of 500. Each post is run through every strategy's `scan()` method — each strategy declares the source it reads via `get_source()` (`post_content` or `meta:<key>`). Results are stored in `wp_options`.

2. **Select** — The plugin builds a signed manifest of all found embeds and opens the Livid migration popup. The user picks which videos to migrate and (optionally) provides Livid video IDs. Livid confirms the selection and returns a single-use pickup token. The plugin makes a server-to-server call to retrieve the final mapping.

3. **Migrate** — One Action Scheduler job is enqueued per embed (grouped per post). Each job loads the post, reads the strategy's declared source, calls the appropriate strategy's `rewrite()` method, and writes the result back to `post_content` (via `wp_update_post`, with a revision tagged by run ID) or to the relevant meta key (with Elementor's CSS cache invalidated for `_elementor_data` writes).

### Rewrite Details

- **Gutenberg blocks** are rewritten using `parse_blocks()` → mutate attrs/innerHTML → `serialize_blocks()`. This correctly handles WordPress's JSON encoding in block comments (e.g. `\u0026` for `&`).
- **Iframes** are rewritten using `WP_HTML_Tag_Processor` for surgical `src` attribute replacement. Vimeo query parameters (`autoplay`, `loop`, `muted`, etc.) are carried over to the Livid player URL.
- **Bare URLs** and **shortcodes** use targeted string replacement with offset-based locators.
- **Elementor widgets** are rewritten by parsing `_elementor_data`, walking the element tree, and mutating the target widget by its stable `id`. Video widgets are converted to the first-class `livid-video` widget (settings re-mapped); HTML and Text Editor widgets keep their type but get their iframe `src` swapped. Elementor's per-post CSS cache is invalidated after the write.

### Cancellation & Resume

- An in-progress migration can be cancelled from the admin UI. Pending Action Scheduler jobs check a cancellation flag before executing.
- If the admin leaves the page mid-flow (after selection but before pickup), a "Resume" button appears on return.

## oEmbed

The plugin registers Livid as a WordPress oEmbed provider for `/watch/*`, `/video/*`, and `/embed/*` paths. It also ensures that Livid embed iframes include `allow-same-origin` in their `sandbox` attribute so the player can load thumbnails and analytics from its own origin.

## Configuration

The plugin reads the `LIVID_ENV` PHP constant (typically set in `wp-config.php`) to determine which Livid environment to use:

| `LIVID_ENV` | Popup / Web URL | API URL |
|-------------|-----------------|---------|
| `production` (default) | `https://livid.com` | `https://livid.com/api` |
| `staging` | `https://staging.livid.com` | `https://staging.livid.com/api` |
| `local` / `development` | `http://localhost:3091` (stub) | `http://livid-stub:3091/api` (Docker) |

The target environment for migrated URLs (production or staging Livid) is selected independently via a dropdown in the admin UI — this controls what URLs the embeds are rewritten *to*, regardless of which API environment is used for coordination.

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
    public function get_source(): string; // 'post_content' or 'meta:<key>'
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
  class-iframe-renderer.php        # Shared iframe HTML builder (block + Elementor widget)
  elementor/
    class-bootstrap.php            # Hooks into elementor/widgets/register
    class-widget-video.php         # First-class Livid Video widget
  migration/
    class-scanner.php              # Runs all strategies against a post
    class-migrator.php             # Executes a single rewrite + wp_update_post
    class-embed-match.php          # DTO: scan result for one embed
    class-rewrite-context.php      # DTO: Livid URLs + run metadata
    class-manifest-builder.php     # Builds signed manifest for Livid API
    class-selection-processor.php  # Validates pickup response, enqueues jobs
    class-livid-client.php         # Server-to-server Livid API client
    class-vimeo-url-parser.php     # Extracts Vimeo video IDs from URLs
    class-strategy-registry.php    # Strategy collection
    class-rewrite-exception.php    # Rewrite failure exception
    class-pickup-exception.php     # Livid API error exception
    jobs/
      class-scan-job.php           # Action Scheduler: batch scan
      class-migrate-job.php        # Action Scheduler: single embed rewrite
    strategies/
      interface-strategy.php       # Strategy_Interface
      class-iframe-strategy.php
      class-gutenberg-embed-strategy.php
      class-bare-url-strategy.php
      class-wp-embed-shortcode-strategy.php
      class-vimeo-shortcode-strategy.php
      class-elementor-strategy.php
assets/
  js/livid-admin.js                # Admin UI: scan, popup coordinator, progress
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
