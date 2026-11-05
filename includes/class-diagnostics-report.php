<?php

namespace Livid;

defined( 'ABSPATH' ) || exit;

use Livid\Migration\Scanner;
use Livid\Migration\Strategy_Registry;

/**
 * Builds a "where does Vimeo live on this site?" diagnostic report.
 *
 * The migration scan only looks in post_content and Elementor's _elementor_data
 * meta. This report is deliberately broader: it sweeps EVERY text column of
 * EVERY table in the database for the string "vimeo", then cross-references what
 * it finds against what the migration would actually detect. The gap between the
 * two tells support exactly which storage location (a page-builder meta key, a
 * widget in wp_options, a custom plugin table, a non-public post type) holds the
 * videos the migration is missing.
 *
 * The output is a plain array, serialised to JSON for download by Diagnostics.
 */
final class Diagnostics_Report {

	private const NEEDLE = 'vimeo';

	/** Text column types worth scanning for an embed/URL string. */
	private const TEXT_TYPES = [ 'char', 'varchar', 'tinytext', 'text', 'mediumtext', 'longtext' ];

	/** Cap the gap analysis so a huge site can't time out the download. */
	private const GAP_POST_LIMIT = 3000;

	/** How many missed-post examples to include verbatim in the report. */
	private const GAP_SAMPLE_LIMIT = 40;

	/** Cap sample snippets per table column. */
	private const SWEEP_SAMPLE_LIMIT = 3;

	/**
	 * Soft wall-clock budget (seconds) for the whole-database sweep. A
	 * synchronous admin request can't run forever, so once this is exceeded we
	 * stop scanning further tables and flag the sweep as partial. Priority
	 * tables (posts, postmeta, options) are always scanned first.
	 */
	private const SWEEP_BUDGET_SECONDS = 25.0;

	/** @var Scanner */
	private $scanner;

	/** @var Strategy_Registry */
	private $strategies;

	/** @var \wpdb */
	private $wpdb;

	/** @var float */
	private $sweep_budget;

	public function __construct( Scanner $scanner, Strategy_Registry $strategies, $wpdb = null, ?float $sweep_budget = null ) {
		$this->scanner      = $scanner;
		$this->strategies   = $strategies;
		$this->wpdb         = $wpdb ?: $GLOBALS['wpdb'];
		$this->sweep_budget = $sweep_budget ?? self::SWEEP_BUDGET_SECONDS;
	}

	public function build(): array {
		$sweep     = $this->database_sweep();
		$breakdown = $this->wp_content_breakdown();

		return [
			'_about'              => self::about(),
			'meta'                => [
				'report_version'   => 4,
				'generated_at_gmt' => gmdate( 'c' ),
				'plugin_version'   => defined( 'LIVID_VERSION' ) ? LIVID_VERSION : 'unknown',
				'needle'           => self::NEEDLE,
			],
			'environment'         => $this->environment(),
			'plugin_health'       => $this->plugin_health(),
			'migration_coverage'  => $this->migration_coverage(),
			'database_sweep'      => $sweep,
			'wp_content_breakdown' => $breakdown,
			'migration_gap'       => $this->migration_gap(),
			'livid_blocks'        => $this->livid_blocks(),
			'strategy_inputs'     => $this->strategy_inputs( $sweep, $breakdown ),
			'global_option_audit' => ( new \Livid\Avada\Option_Audit( $this->wpdb ) )->build(),
			'avada_dynamic_sources' => \Livid\Avada\Dynamic_Audit::build( $this->wpdb ),
			'avada_legacy_layout_sources' => \Livid\Avada\Legacy_Layout_Guard::audit( $this->wpdb ),
			'divi_source_readiness' => \Livid\Divi\Source_Audit::build( $this->wpdb ),
			'essential_grid_source_readiness' => \Livid\Essential_Grid\Source_Audit::build( $this->wpdb ),
		];
	}

	/**
	 * Plain-English description of the report, embedded so the file is
	 * self-documenting for whoever opens it.
	 */
	private static function about(): array {
		return [
			'what_this_is'   => 'A read-only diagnostic for the Livid plugin. It locates every reference to "vimeo" across this site so support can see which videos the Vimeo→Livid migration is and isn\'t finding.',
			'what_we_collect' => [
				'WordPress / PHP versions, active theme, and the list of active plugin slugs.',
				'Local pickup HTTP status and outcome, cron configuration, and Livid Action Scheduler counts and failed action IDs. No remote library or token check is performed.',
				'The names of database tables and columns that contain the text "vimeo", with a count of matching rows.',
				'Short, single-line excerpts (~160 characters) of the text immediately around each "vimeo" match, so we can recognise the embed format.',
				'For posts the migration would miss: the post ID, type, status, and which field the Vimeo reference is in.',
				'A few longer excerpts (up to ~3,200 characters for structured fields) of the embed code / field around each "vimeo" reference, so we can build the fix without asking you for more.',
				'A count of Livid video blocks already placed on the site, split by whether each block has a video URL set — so we can spot blocks that were added but never given a URL (which render nothing).',
				'Every Vimeo-matching option record and Avada global-settings leaf: option name, classification, exact field path, encoding, and public video ID or collection path. Private URL hashes and query strings are omitted; the settings values themselves are never included.',
				'Divi source readiness: bounded inspection of Divi content, including encoded sources without literal Vimeo text, reporting post/module/field identifiers and review reasons only. Mixed posts remain flagged when another video in the post is detected.',
				'Essential Grid source readiness: bounded read-only inspection of native grid rows, reporting counts, grid/item identifiers and reasons for reviewing unsupported sources. No grid values or private video hashes are exported by this audit.',
			],
			'what_we_do_not_collect' => [
				'No full post content, page content, or custom-field values — only the truncated excerpts described above.',
				'No passwords, API keys, user emails, customer data, or order data.',
				'No edit history: excerpts are taken only from current, live content — never from post revisions, trashed items, or auto-drafts. (Row counts may still include them.)',
				'Nothing is sent anywhere automatically. This file only downloads to your computer; you choose whether to email it to us.',
			],
			'safe_to_run'    => 'This only reads from the database. It makes no changes to your site, posts, or settings.',
		];
	}

    /** Read-only, local evidence: no remote token probe or library download. */
    private function plugin_health(): array {
        $health = [
            'wp_cron_disabled' => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON,
            'connection' => get_option( 'livid_last_pickup_health', null ),
            'token_validity' => 'unknown: pickup tokens are single-session credentials, not persistent account tokens',
            'library_count' => null,
            'library_note' => 'The library picker runs in Livid. WordPress exchanges paginated manifests and does not fetch the library.',
            'queue' => null,
            'manual_review' => 'Albums, showcases, Vimeography tables and unregistered post types are not automatically migrated. Review database_sweep and migration_gap before retiring Vimeo.',
        ];
        if ( ! class_exists( '\ActionScheduler_Store' ) ) { return $health; }
        try {
            $store = \ActionScheduler_Store::instance();
            $health['queue'] = [];
            foreach ( [ 'livid_scan_batch', 'livid_scan_grid_batch', 'livid_migrate_embed', 'livid_v2_schedule_transfer' ] as $hook ) {
                $counts = [];
                foreach ( [ 'pending', 'in-progress', 'failed', 'complete', 'canceled' ] as $status ) {
                    $counts[ $status ] = (int) $store->query_actions( [ 'hook' => $hook, 'status' => $status ], 'count' );
                }
                $oldest = $store->query_actions( [ 'hook' => $hook, 'status' => 'pending', 'per_page' => 1, 'orderby' => 'date', 'order' => 'ASC' ] );
                $counts['oldest_pending_gmt'] = $oldest ? $store->get_date( reset( $oldest ) )->format( 'c' ) : null;
                $failed = $store->query_actions( [ 'hook' => $hook, 'status' => 'failed', 'per_page' => 1, 'orderby' => 'modified', 'order' => 'DESC' ] );
                $counts['last_failed_action_id'] = $failed ? (int) reset( $failed ) : null;
                $counts['error_log_note'] = 'Inspect the failed action in Tools > Scheduled Actions for its error. Raw logs are omitted because they can contain credentials.';
                $health['queue'][ $hook ] = $counts;
            }
        } catch ( \Throwable $e ) {
            $health['queue_error'] = 'Action Scheduler could not be queried. Check Tools > Scheduled Actions.';
        }
        return $health;
    }

	// ── Environment ───────────────────────────────────────────────────────

	private function environment(): array {
		return [
			'site_url'          => home_url(),
			'wp_version'        => get_bloginfo( 'version' ),
			'php_version'       => PHP_VERSION,
			'is_multisite'      => is_multisite(),
			'db_prefix'         => $this->wpdb->prefix,
			'action_scheduler'  => function_exists( 'as_enqueue_async_action' ),
			'active_theme'      => $this->active_theme(),
			'active_plugins'    => $this->active_plugins(),
			'known_tools'       => $this->known_tools(),
		];
	}

	private function active_theme(): array {
		if ( ! function_exists( 'wp_get_theme' ) ) {
			return [];
		}
		$theme = wp_get_theme();
		return [
			'name'     => $theme->get( 'Name' ),
			'stylesheet' => $theme->get_stylesheet(),
			'template' => $theme->get_template(),
		];
	}

	/** @return string[] */
	private function active_plugins(): array {
		$plugins = (array) get_option( 'active_plugins', [] );
		if ( is_multisite() ) {
			$network = (array) get_site_option( 'active_sitewide_plugins', [] );
			$plugins = array_merge( $plugins, array_keys( $network ) );
		}
		sort( $plugins );
		return array_values( array_unique( $plugins ) );
	}

	/**
	 * Flag well-known page builders / LMS / membership tools whose content the
	 * migration may not reach, based on active plugin slugs and the theme.
	 *
	 * @return string[]
	 */
	private function known_tools(): array {
		$haystack = strtolower( implode( ' ', $this->active_plugins() ) );
		$theme    = $this->active_theme();
		$haystack .= ' ' . strtolower( ( $theme['stylesheet'] ?? '' ) . ' ' . ( $theme['template'] ?? '' ) . ' ' . ( $theme['name'] ?? '' ) );

		$signatures = [
			'Vimeography'      => [ 'vimeography' ],
			'Elementor'        => [ 'elementor/' ],
			'Elementor Pro'    => [ 'elementor-pro/' ],
			'LearnPress'       => [ 'learnpress/' ],
			'LearnDash'        => [ 'sfwd-lms/' ],
			'Tutor LMS'        => [ 'tutor/' ],
			'WPBakery'         => [ 'js_composer/', 'js_composer_salient/' ],
			'Avada'            => [ 'avada', 'fusion-builder/', 'fusion-core/' ],
			'Divi'             => [ 'divi', 'et_builder', 'elegant' ],
			'Essential Grid'   => [ 'essential-grid/' ],
			'Beaver Builder'   => [ 'bb-plugin/', 'fl-builder' ],
			'Brizy'            => [ 'brizy/' ],
			'SiteOrigin'       => [ 'siteorigin-panels/' ],
			'Oxygen'           => [ 'oxygen/' ],
			'WooCommerce'      => [ 'woocommerce/' ],
			'BuddyPress'       => [ 'buddypress/' ],
			'Ultimate Member'  => [ 'ultimate-member/' ],
		];

		$found = [];
		foreach ( $signatures as $label => $needles ) {
			foreach ( $needles as $needle ) {
				if ( strpos( $haystack, $needle ) !== false ) {
					$found[] = $label;
					break;
				}
			}
		}
		return $found;
	}

	// ── Migration coverage ──────────────────────────────────────────────────

	private function migration_coverage(): array {
		$sources = [];
		foreach ( $this->strategies->all() as $strategy ) {
			if ( $strategy->get_source() === 'essential_grid' && ! ( new \Livid\Essential_Grid\Grid_Repository( $this->wpdb ) )->is_available() ) {
				continue;
			}
			if ( Scanner::source_is_available( $strategy->get_source() ) ) {
				$sources[] = $strategy->get_source();
			}
		}
		$sources = array_values( array_unique( $sources ) );

		$enumerated = Scanner::content_post_types();

		$all_types = [];
		foreach ( get_post_types( [], 'objects' ) as $type ) {
			$all_types[] = [
				'name'       => $type->name,
				'public'     => (bool) $type->public,
				'enumerated' => in_array( $type->name, $enumerated, true ),
			];
		}

		return [
			'sources_scanned'       => $sources,
			'post_types_enumerated' => $enumerated,
			'all_post_types'        => $all_types,
			'note'                  => 'Post sources are read on the enumerated post types; essential_grid reads custom Vimeo items from the native grid table separately. Anything in database_sweep that is NOT one of these sources is invisible to the migration. A detected video does not prove every source in its post is covered; also review divi_source_readiness, including its completeness flag.',
		];
	}

	// ── Full database sweep ──────────────────────────────────────────────────

	/**
	 * Sweep every text column of every table in the current database for the
	 * needle. This is the comprehensive net: it finds Vimeo references no matter
	 * which plugin/table/column they live in.
	 */
	private function database_sweep(): array {
		$like = '%' . $this->wpdb->esc_like( self::NEEDLE ) . '%';

		$columns = $this->wpdb->get_results(
			'SELECT TABLE_NAME AS t, COLUMN_NAME AS c, DATA_TYPE AS d
			 FROM information_schema.COLUMNS
			 WHERE TABLE_SCHEMA = DATABASE()
			   AND DATA_TYPE IN ( ' . self::quoted_text_types() . ' )
			 ORDER BY TABLE_NAME, ORDINAL_POSITION',
			ARRAY_A
		);

		if ( ! is_array( $columns ) ) {
			return [
				'supported' => false,
				'error'     => 'Could not read information_schema; database sweep unavailable.',
				'hits'      => [],
			];
		}

		// Group valid columns per table.
		$by_table = [];
		$types    = [];
		foreach ( $columns as $col ) {
			$table  = (string) $col['t'];
			$column = (string) $col['c'];
			if ( ! self::valid_identifier( $table ) || ! self::valid_identifier( $column ) ) {
				continue;
			}
			$by_table[ $table ][] = $column;
			$types[ $table . '.' . $column ] = (string) $col['d'];
		}

		// Scan the most likely tables first so that, even if we run out of time
		// budget on a huge site, the high-value locations are always covered.
		$ordered = $this->prioritise_tables( array_keys( $by_table ) );

		$hits            = [];
		$tables_scanned  = 0;
		$tables_errored  = [];
		$tables_skipped  = [];
		$started         = microtime( true );
		$budget_exceeded = false;

		foreach ( $ordered as $table ) {
			if ( $budget_exceeded || ( microtime( true ) - $started ) > $this->sweep_budget ) {
				$budget_exceeded  = true;
				$tables_skipped[] = $table;
				continue;
			}

			$counts = $this->count_matches_per_column( $table, $by_table[ $table ], $like );
			++$tables_scanned;
			if ( $counts === null ) {
				$tables_errored[] = $table;
				continue;
			}
			foreach ( $counts as $column => $n ) {
				if ( $n <= 0 ) {
					continue;
				}
				$hits[] = [
					'table'       => $table,
					'column'      => $column,
					'type'        => $types[ $table . '.' . $column ] ?? '',
					'match_count' => $n,
					'samples'     => $this->column_samples( $table, $column, $like ),
				];
			}
		}

		usort(
			$hits,
			static function ( $a, $b ) {
				return $b['match_count'] <=> $a['match_count'];
			}
		);

		return [
			'supported'      => true,
			'complete'       => ! $budget_exceeded,
			'tables_scanned' => $tables_scanned,
			'tables_errored' => $tables_errored,
			'tables_skipped' => $tables_skipped,
			'hits'           => $hits,
		];
	}

	/**
	 * Order tables so the locations most likely to hold embeds are scanned
	 * first: core content tables, then everything else alphabetically.
	 *
	 * @param string[] $tables
	 * @return string[]
	 */
	private function prioritise_tables( array $tables ): array {
		$priority = [
			$this->wpdb->posts,
			$this->wpdb->postmeta,
			$this->wpdb->options,
			$this->wpdb->termmeta,
			$this->wpdb->comments,
			$this->wpdb->commentmeta,
			$this->wpdb->usermeta,
		];

		$front = [];
		foreach ( $priority as $table ) {
			if ( in_array( $table, $tables, true ) ) {
				$front[] = $table;
			}
		}

		$rest = array_diff( $tables, $front );
		sort( $rest );

		return array_merge( $front, array_values( $rest ) );
	}

	/**
	 * Count needle matches for each column of a table in a single table scan.
	 *
	 * @param string[] $cols
	 * @return array<string,int>|null Map of column => match count, or null on error.
	 */
	private function count_matches_per_column( string $table, array $cols, string $like ): ?array {
		$selects = [];
		$args    = [];
		foreach ( $cols as $i => $col ) {
			$selects[] = "SUM(CASE WHEN `{$col}` LIKE %s THEN 1 ELSE 0 END) AS col_{$i}";
			$args[]    = $like;
		}

		// $table and $col are validated against ^[A-Za-z0-9_]+$ before reaching
		// here; the LIKE values are parameterised. phpcs can't see through the
		// dynamic identifier interpolation, hence the suppressions.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$sql = 'SELECT ' . implode( ', ', $selects ) . " FROM `{$table}`";
		$row = $this->wpdb->get_row( $this->wpdb->prepare( $sql, ...$args ), ARRAY_A );
		// phpcs:enable

		if ( ! is_array( $row ) ) {
			return null;
		}

		$out = [];
		foreach ( $cols as $i => $col ) {
			$out[ $col ] = (int) ( $row[ "col_{$i}" ] ?? 0 );
		}
		return $out;
	}

	/**
	 * Pull a few truncated example values for a hit column.
	 *
	 * Excerpts are taken from live content only — for wp_posts / wp_postmeta we
	 * exclude revisions, trash, and auto-drafts so the report never surfaces a
	 * site's edit history. (The match counts above remain comprehensive.)
	 *
	 * @return string[]
	 */
	private function column_samples( string $table, string $column, string $like ): array {
		// Identifiers validated upstream; LIKE/LIMIT parameterised.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( $table === $this->wpdb->posts ) {
			$sql = "SELECT `{$column}` FROM `{$this->wpdb->posts}`
				WHERE `{$column}` LIKE %s AND post_status NOT IN ( 'auto-draft', 'trash', 'inherit' )
				LIMIT %d";
		} elseif ( $table === $this->wpdb->postmeta ) {
			$sql = "SELECT pm.`{$column}` FROM `{$this->wpdb->postmeta}` pm
				INNER JOIN `{$this->wpdb->posts}` p ON p.ID = pm.post_id
				WHERE pm.`{$column}` LIKE %s AND p.post_status NOT IN ( 'auto-draft', 'trash', 'inherit' )
				LIMIT %d";
		} else {
			$sql = "SELECT `{$column}` FROM `{$table}` WHERE `{$column}` LIKE %s LIMIT %d";
		}

		$rows = $this->wpdb->get_col( $this->wpdb->prepare( $sql, $like, self::SWEEP_SAMPLE_LIMIT ) );
		// phpcs:enable

		$samples = [];
		foreach ( (array) $rows as $value ) {
			$snippet = self::snippet( (string) $value );
			if ( $snippet !== '' ) {
				$samples[] = $snippet;
			}
		}
		return $samples;
	}

	// ── wp_posts / wp_postmeta breakdown ─────────────────────────────────────

	private function wp_content_breakdown(): array {
		$like = '%' . $this->wpdb->esc_like( self::NEEDLE ) . '%';

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$post_content = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT post_type, post_status, COUNT(*) AS n
				 FROM {$this->wpdb->posts}
				 WHERE post_content LIKE %s
				 GROUP BY post_type, post_status
				 ORDER BY n DESC",
				$like
			),
			ARRAY_A
		);

		$postmeta = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT pm.meta_key AS meta_key, p.post_type AS post_type, COUNT(*) AS n
				 FROM {$this->wpdb->postmeta} pm
				 INNER JOIN {$this->wpdb->posts} p ON p.ID = pm.post_id
				 WHERE pm.meta_value LIKE %s
				   AND pm.meta_key NOT LIKE %s
				   AND pm.meta_key NOT LIKE %s
				 GROUP BY pm.meta_key, p.post_type
				 ORDER BY n DESC
				 LIMIT 100",
				$like,
				$this->wpdb->esc_like( '_oembed_' ) . '%',
				'%' . $this->wpdb->esc_like( 'livid' ) . '%'
			),
			ARRAY_A
		);
		// phpcs:enable

		return [
			'post_content_by_type' => self::intify( (array) $post_content, 'n' ),
			'postmeta_by_key'      => self::intify( (array) $postmeta, 'n' ),
		];
	}

	// ── Migration gap: posts with Vimeo the scan would miss ──────────────────

	private function migration_gap(): array {
		$like = '%' . $this->wpdb->esc_like( self::NEEDLE ) . '%';

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT p.ID AS ID, p.post_type AS post_type, p.post_status AS post_status
				 FROM {$this->wpdb->posts} p
				 WHERE ( p.post_content LIKE %s
				    OR EXISTS (
				        SELECT 1 FROM {$this->wpdb->postmeta} pm
				        WHERE pm.post_id = p.ID AND pm.meta_value LIKE %s
				    ) )
				   AND p.post_status NOT IN ( 'auto-draft', 'trash', 'inherit' )
				 ORDER BY p.ID
				 LIMIT %d",
				$like,
				$like,
				self::GAP_POST_LIMIT + 1
			),
			ARRAY_A
		);
		// phpcs:enable

		$rows      = (array) $rows;
		$truncated = count( $rows ) > self::GAP_POST_LIMIT;
		if ( $truncated ) {
			$rows = array_slice( $rows, 0, self::GAP_POST_LIMIT );
		}

		$detected         = 0;
		$missed           = 0;
		$cache_only       = 0;
		$missed_by_type   = [];
		$missed_by_source = [];
		$samples          = [];

		foreach ( $rows as $row ) {
			$post_id = (int) $row['ID'];
			$matches = $this->scanner->scan_post( $post_id );
			if ( ! empty( $matches ) ) {
				++$detected;
				continue;
			}

			// Where does the Vimeo reference actually live? (oEmbed caches and
			// Livid's own meta are filtered out inside locate_vimeo.)
			$locations = $this->locate_vimeo( $post_id, $like );
			if ( empty( $locations ) ) {
				// The only references are oEmbed cache / plugin bookkeeping — not
				// a real un-migrated embed, so not actionable.
				++$cache_only;
				continue;
			}

			++$missed;
			$type                    = (string) $row['post_type'];
			$missed_by_type[ $type ] = ( $missed_by_type[ $type ] ?? 0 ) + 1;

			foreach ( array_keys( $locations ) as $source ) {
				$missed_by_source[ $source ] = ( $missed_by_source[ $source ] ?? 0 ) + 1;
			}

			if ( count( $samples ) < self::GAP_SAMPLE_LIMIT ) {
				$samples[] = [
					'post_id'     => $post_id,
					'post_type'   => $type,
					'post_status' => (string) $row['post_status'],
					'locations'   => $locations,
				];
			}
		}

		arsort( $missed_by_type );
		arsort( $missed_by_source );

		return [
			'posts_examined'                      => count( $rows ),
			'truncated'                           => $truncated,
			'posts_with_detectable_embeds'        => $detected,
			'posts_with_vimeo_but_no_detection'   => $missed,
			'posts_with_only_cache_or_plugin_refs' => $cache_only,
			'missed_by_post_type'                 => $missed_by_type,
			'missed_by_source'                    => $missed_by_source,
			'samples'                             => $samples,
			'note'                                => 'missed_by_source names where the un-detected Vimeo references live (post_content, meta:<key>). Adding support for those sources/keys is the fix. oEmbed caches and Livid\'s own data are excluded here (counted as posts_with_only_cache_or_plugin_refs) because they are not real embed locations.',
		];
	}

	/**
	 * For a post the migration missed, find where "vimeo" actually appears.
	 *
	 * @return array<string,string> Map of source descriptor => sample snippet.
	 */
	private function locate_vimeo( int $post_id, string $like ): array {
		$out  = [];
		$post = get_post( $post_id );
		if ( $post && stripos( (string) $post->post_content, self::NEEDLE ) !== false ) {
			$out['post_content'] = self::snippet( (string) $post->post_content );
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$meta = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT meta_key, meta_value
				 FROM {$this->wpdb->postmeta}
				 WHERE post_id = %d AND meta_value LIKE %s",
				$post_id,
				$like
			),
			ARRAY_A
		);
		// phpcs:enable

		foreach ( (array) $meta as $row ) {
			$meta_key = (string) $row['meta_key'];
			if ( self::is_noise_meta_key( $meta_key ) ) {
				continue;
			}
			$key = 'meta:' . $meta_key;
			if ( ! isset( $out[ $key ] ) ) {
				$out[ $key ] = self::snippet( (string) $row['meta_value'] );
			}
		}
		return $out;
	}

	// ── Livid block health: blocks placed, but is a URL actually set? ────────

	/**
	 * Report the Livid Gutenberg blocks already placed across the site, split by
	 * whether each has a video URL set.
	 *
	 * A block with an empty `url` renders nothing on the front end (the editor
	 * placeholder never reaches visitors), so "block added but no video shows" is
	 * almost always an empty-URL block. The Vimeo sweep can't see this — an
	 * empty-URL block contains no "vimeo" and no URL to match — so it gets its own
	 * section. Blocks may be nested inside page-builder containers (Stackable
	 * columns, Group blocks, …), so the scan recurses into innerBlocks.
	 */
	private function livid_blocks(): array {
		$like = '%' . $this->wpdb->esc_like( 'wp:livid/video' ) . '%';

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT ID, post_type, post_status, post_content
				 FROM {$this->wpdb->posts}
				 WHERE post_content LIKE %s
				   AND post_status NOT IN ( 'auto-draft', 'trash', 'inherit' )
				 ORDER BY ID
				 LIMIT %d",
				$like,
				self::GAP_POST_LIMIT
			),
			ARRAY_A
		);
		// phpcs:enable

		if ( ! function_exists( 'parse_blocks' ) ) {
			return [
				'supported' => false,
				'note'      => 'parse_blocks() is unavailable on this WordPress version; Livid block health could not be assessed.',
			];
		}

		$total          = 0;
		$with_url       = 0;
		$empty_url      = 0;
		$empty_by_type  = [];
		$empty_samples  = [];

		foreach ( (array) $rows as $row ) {
			$blocks = self::collect_blocks_by_name( parse_blocks( (string) $row['post_content'] ), 'livid/video' );
			foreach ( $blocks as $block ) {
				++$total;
				$url = isset( $block['attrs']['url'] ) ? trim( (string) $block['attrs']['url'] ) : '';
				if ( $url === '' ) {
					++$empty_url;
					$type                   = (string) $row['post_type'];
					$empty_by_type[ $type ] = ( $empty_by_type[ $type ] ?? 0 ) + 1;
					if ( count( $empty_samples ) < self::GAP_SAMPLE_LIMIT ) {
						$empty_samples[] = [
							'post_id'     => (int) $row['ID'],
							'post_type'   => $type,
							'post_status' => (string) $row['post_status'],
							'edit_link'   => (string) get_edit_post_link( (int) $row['ID'], 'raw' ),
						];
					}
				} else {
					++$with_url;
				}
			}
		}

		arsort( $empty_by_type );

		return [
			'supported'                => true,
			'posts_scanned'            => count( (array) $rows ),
			'blocks_found'             => $total,
			'blocks_with_url'          => $with_url,
			'blocks_without_url'       => $empty_url,
			'blocks_without_url_by_type' => $empty_by_type,
			'empty_url_samples'        => $empty_samples,
			'note'                     => 'blocks_without_url are Livid video blocks that were placed but never given a URL — they render nothing on the front end. Open each edit_link, paste the Livid video URL into the block, and update the post.',
		];
	}

	/**
	 * Recursively collect every block with the given name, descending into
	 * innerBlocks so blocks nested inside containers are found.
	 *
	 * @param array<int,array<string,mixed>> $blocks Parsed blocks from parse_blocks().
	 * @return array<int,array<string,mixed>>
	 */
	private static function collect_blocks_by_name( array $blocks, string $name ): array {
		$found = [];
		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}
			if ( ( $block['blockName'] ?? '' ) === $name ) {
				$found[] = $block;
			}
			if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
				$found = array_merge( $found, self::collect_blocks_by_name( $block['innerBlocks'], $name ) );
			}
		}
		return $found;
	}

	// ── Strategy inputs: enough to author a fix in one pass ──────────────────

	/**
	 * For every place Vimeo appears, capture a generous excerpt of the stored
	 * value plus a format fingerprint (JSON? serialized? iframe? which shortcode
	 * tags? which Vimeo URL forms?). This is the information a developer needs to
	 * write a scan/rewrite strategy without a second round-trip to the site.
	 */
	private function strategy_inputs( array $sweep, array $breakdown ): array {
		$like     = '%' . $this->wpdb->esc_like( self::NEEDLE ) . '%';
		$examples = [];

		// 1. post_content, per post type that contains Vimeo.
		foreach ( (array) ( $breakdown['post_content_by_type'] ?? [] ) as $row ) {
			$type = (string) ( $row['post_type'] ?? '' );
			if ( $type === '' || $type === 'revision' ) {
				continue; // revisions are edit history, not live content.
			}
			$examples[] = $this->describe_source(
				'post_content',
				$type,
				(int) ( $row['n'] ?? 0 ),
				$this->fetch_post_content_examples( $type, $like )
			);
		}

		// 2. each postmeta key that contains Vimeo (e.g. _elementor_data, _lp_lesson_video).
		$seen_keys = [];
		foreach ( (array) ( $breakdown['postmeta_by_key'] ?? [] ) as $row ) {
			$key = (string) ( $row['meta_key'] ?? '' );
			if ( $key === '' || isset( $seen_keys[ $key ] ) || self::is_noise_meta_key( $key ) ) {
				continue;
			}
			$seen_keys[ $key ] = true;
			$examples[]        = $this->describe_source(
				'meta:' . $key,
				(string) ( $row['post_type'] ?? '' ),
				(int) ( $row['n'] ?? 0 ),
				$this->fetch_postmeta_examples( $key, $like )
			);
		}

		// 3. any non-post table column — widgets in options, custom plugin tables.
		foreach ( (array) ( $sweep['hits'] ?? [] ) as $hit ) {
			if ( in_array( $hit['table'], [ $this->wpdb->posts, $this->wpdb->postmeta ], true ) ) {
				continue; // covered by 1 & 2 with richer context.
			}
			if ( self::is_noise_table( $hit['table'] ) ) {
				continue; // Livid's own job queue, not site content.
			}
			$examples[] = $this->describe_source(
				'table:' . $hit['table'] . '.' . $hit['column'],
				null,
				(int) $hit['match_count'],
				$this->fetch_column_examples( $hit['table'], $hit['column'], $like )
			);
		}

		return [
			'note'     => 'For each place Vimeo appears: a longer excerpt of the stored value plus a format fingerprint (is_json / is_serialized_php / has_iframe / shortcode_tags / vimeo_urls). This is what we need to author a migration strategy for this site.',
			'examples' => array_slice( array_values( array_filter( $examples ) ), 0, 40 ),
		];
	}

	/**
	 * @param array<int,array{ref:string,value:string}> $values
	 * @return array|null Null when there are no representative values to show
	 *                    (e.g. every match was filtered out as plugin noise),
	 *                    so the caller can drop the empty entry.
	 */
	private function describe_source( string $source, ?string $post_type, int $occurrences, array $values ): ?array {
		if ( empty( $values ) ) {
			return null;
		}

		$merged = [
			'is_json'           => false,
			'is_serialized_php' => false,
			'has_iframe'        => false,
			'shortcode_tags'    => [],
			'vimeo_urls'        => [],
		];
		$examples = [];

		foreach ( $values as $value ) {
			$raw                       = $value['value'];
			$fp                        = self::fingerprint( $raw );
			$merged['is_json']         = $merged['is_json'] || $fp['is_json'];
			$merged['is_serialized_php'] = $merged['is_serialized_php'] || $fp['is_serialized_php'];
			$merged['has_iframe']      = $merged['has_iframe'] || $fp['has_iframe'];
			$merged['shortcode_tags']  = array_values( array_unique( array_merge( $merged['shortcode_tags'], $fp['shortcode_tags'] ) ) );
			$merged['vimeo_urls']      = array_values( array_unique( array_merge( $merged['vimeo_urls'], $fp['vimeo_urls'] ) ) );

			// Structured values (JSON/serialized) need a wider window so the
			// whole enclosing node — e.g. an Elementor widget with its
			// video_type + every *_url field — lands in one excerpt rather than
			// being clipped mid-object.
			$window = ( $fp['is_json'] || $fp['is_serialized_php'] ) ? 1600 : 600;

			$examples[] = [
				'ref'          => $value['ref'],
				'value_length' => strlen( $raw ),
				'excerpt'      => self::snippet( $raw, $window ),
			];
		}

		$merged['shortcode_tags'] = array_slice( $merged['shortcode_tags'], 0, 12 );
		$merged['vimeo_urls']     = array_slice( $merged['vimeo_urls'], 0, 8 );

		return [
			'source'       => $source,
			'post_type'    => $post_type,
			'occurrences'  => $occurrences,
			'fingerprint'  => $merged,
			'examples'     => $examples,
		];
	}

	/** @return array<int,array{ref:string,value:string}> */
	private function fetch_post_content_examples( string $post_type, string $like ): array {
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT ID, post_content FROM {$this->wpdb->posts}
				 WHERE post_type = %s AND post_content LIKE %s
				   AND post_status NOT IN ( 'auto-draft', 'trash', 'inherit' )
				 ORDER BY ID LIMIT 2",
				$post_type,
				$like
			),
			ARRAY_A
		);
		// phpcs:enable
		$out = [];
		foreach ( (array) $rows as $row ) {
			$out[] = [ 'ref' => 'post ' . (int) $row['ID'], 'value' => (string) $row['post_content'] ];
		}
		return $out;
	}

	/** @return array<int,array{ref:string,value:string}> */
	private function fetch_postmeta_examples( string $meta_key, string $like ): array {
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT pm.post_id AS post_id, pm.meta_value AS meta_value
				 FROM {$this->wpdb->postmeta} pm
				 INNER JOIN {$this->wpdb->posts} p ON p.ID = pm.post_id
				 WHERE pm.meta_key = %s AND pm.meta_value LIKE %s
				   AND p.post_status NOT IN ( 'auto-draft', 'trash', 'inherit' )
				 LIMIT 2",
				$meta_key,
				$like
			),
			ARRAY_A
		);
		// phpcs:enable
		$out = [];
		foreach ( (array) $rows as $row ) {
			$out[] = [ 'ref' => 'post ' . (int) $row['post_id'], 'value' => (string) $row['meta_value'] ];
		}
		return $out;
	}

	/** @return array<int,array{ref:string,value:string}> */
	private function fetch_column_examples( string $table, string $column, string $like ): array {
		if ( ! self::valid_identifier( $table ) || ! self::valid_identifier( $column ) ) {
			return [];
		}

		// The options table carries widget/customizer content; the option_name is
		// the useful row reference, so fetch it alongside the value.
		if ( $table === $this->wpdb->options ) {
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = $this->wpdb->get_results(
				$this->wpdb->prepare(
					"SELECT option_name, option_value FROM {$this->wpdb->options}
					 WHERE option_value LIKE %s
					   AND option_name NOT LIKE %s
					   AND option_name NOT LIKE %s
					   AND option_name NOT LIKE %s
					 LIMIT 3",
					$like,
					$this->wpdb->esc_like( 'livid_' ) . '%',
					$this->wpdb->esc_like( '_transient_' ) . '%',
					$this->wpdb->esc_like( '_site_transient_' ) . '%'
				),
				ARRAY_A
			);
			// phpcs:enable
			$out = [];
			foreach ( (array) $rows as $row ) {
				$out[] = [ 'ref' => 'option_name=' . (string) $row['option_name'], 'value' => (string) $row['option_value'] ];
			}
			return $out;
		}

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$values = $this->wpdb->get_col(
			$this->wpdb->prepare(
				"SELECT `{$column}` FROM `{$table}` WHERE `{$column}` LIKE %s LIMIT 2",
				$like
			)
		);
		// phpcs:enable
		$out = [];
		foreach ( (array) $values as $value ) {
			$out[] = [ 'ref' => $table . '.' . $column, 'value' => (string) $value ];
		}
		return $out;
	}

	// ── Helpers ──────────────────────────────────────────────────────────────

	/**
	 * Extract a short, single-line excerpt centred on the first needle match.
	 */
	private static function snippet( string $haystack, int $window = 80 ): string {
		$pos = stripos( $haystack, self::NEEDLE );
		if ( $pos === false ) {
			return '';
		}
		$start   = (int) max( 0, $pos - $window );
		$length  = $window * 2 + strlen( self::NEEDLE );
		$excerpt = substr( $haystack, $start, $length );
		$excerpt = preg_replace( '/\s+/', ' ', $excerpt );
		$excerpt = trim( (string) $excerpt );

		$prefix = $start > 0 ? '…' : '';
		$suffix = ( $start + $length ) < strlen( $haystack ) ? '…' : '';
		return $prefix . $excerpt . $suffix;
	}

	/**
	 * Classify a stored value's embed format so a strategy can be written for it.
	 *
	 * @return array{is_json:bool,is_serialized_php:bool,has_iframe:bool,shortcode_tags:string[],vimeo_urls:string[]}
	 */
	public static function fingerprint( string $value ): array {
		$trimmed = ltrim( $value );

		$is_json = false;
		if ( $trimmed !== '' && ( $trimmed[0] === '{' || $trimmed[0] === '[' ) ) {
			json_decode( $trimmed );
			$is_json = ( json_last_error() === JSON_ERROR_NONE );
		}

		$is_serialized = (bool) preg_match( '/^(a:\d+:\{|O:\d+:"|s:\d+:")/', $trimmed );
		$has_iframe    = stripos( $value, '<iframe' ) !== false;

		$shortcode_tags = [];
		if ( preg_match_all( '/\[([a-z][a-z0-9_]*)\b/i', $value, $m ) ) {
			$shortcode_tags = array_values( array_unique( array_map( 'strtolower', $m[1] ) ) );
		}

		// Unescape JSON-style slashes so URLs inside _elementor_data blobs match.
		$unescaped = str_replace( '\\/', '/', $value );
		$urls = \Livid\Migration\Vimeo_Url_Parser::urls_in_text( $unescaped );

		return [
			'is_json'           => $is_json,
			'is_serialized_php' => $is_serialized,
			'has_iframe'        => $has_iframe,
			'shortcode_tags'    => array_slice( $shortcode_tags, 0, 12 ),
			'vimeo_urls'        => array_slice( $urls, 0, 8 ),
		];
	}

	private static function valid_identifier( string $name ): bool {
		return (bool) preg_match( '/^[A-Za-z0-9_]+$/', $name );
	}

	/**
	 * Derived / cache / own-plugin meta keys that aren't real embed locations:
	 * WordPress oEmbed caches (regenerated automatically from the embed in the
	 * content) and Livid's own bookkeeping. Surfacing these as "missed" would be
	 * noise — the real embed lives elsewhere.
	 */
	private static function is_noise_meta_key( string $key ): bool {
		// oEmbed caches, Livid's own meta, and Elementor's derived stats/cache
		// (_elementor_controls_usage, _elementor_element_cache) all mirror the
		// real embed in _elementor_data — they regenerate and aren't a source.
		return strncmp( $key, '_oembed_', 8 ) === 0
			|| stripos( $key, 'livid' ) !== false
			|| $key === '_elementor_controls_usage'
			|| $key === '_elementor_element_cache';
	}

	/** Transients and Livid's own options aren't authored content. */
	private static function is_noise_option( string $name ): bool {
		return strncmp( $name, 'livid_', 6 ) === 0
			|| strncmp( $name, '_transient_', 11 ) === 0
			|| strncmp( $name, '_site_transient_', 16 ) === 0;
	}

	/** Action Scheduler tables hold Livid's own migration job payloads. */
	private static function is_noise_table( string $table ): bool {
		return strpos( $table, 'actionscheduler' ) !== false;
	}

	private static function quoted_text_types(): string {
		return "'" . implode( "', '", self::TEXT_TYPES ) . "'";
	}

	/**
	 * Cast a known integer column on each row of a GROUP BY result set.
	 *
	 * @param array<int,array<string,mixed>> $rows
	 * @return array<int,array<string,mixed>>
	 */
	private static function intify( array $rows, string $key ): array {
		foreach ( $rows as &$row ) {
			if ( isset( $row[ $key ] ) ) {
				$row[ $key ] = (int) $row[ $key ];
			}
		}
		unset( $row );
		return $rows;
	}
}
