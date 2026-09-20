<?php

namespace Livid;

defined( 'ABSPATH' ) || exit;

use Livid\Migration\Livid_Client;
use Livid\Migration\Manifest_Builder;
use Livid\Migration\Selection_Processor;
use Livid\Migration\Strategy_Registry;
use Livid\Migration\Scanner;
use Livid\Migration\Migrator;
use Livid\Migration\Jobs\Scan_Job;
use Livid\Migration\Jobs\Migrate_Job;
use Livid\Migration\Strategies\Iframe_Strategy;
use Livid\Migration\Strategies\Gutenberg_Embed_Strategy;
use Livid\Migration\Strategies\Bare_Url_Strategy;
use Livid\Migration\Strategies\Wp_Embed_Shortcode_Strategy;
use Livid\Migration\Strategies\Vimeo_Shortcode_Strategy;
use Livid\Migration\Strategies\Elementor_Strategy;
use Livid\Migration\Strategies\Wpbakery_Strategy;
use Livid\Migration\Strategies\Bricks_Strategy;
use Livid\Migration\Strategies\Learndash_Video_Strategy;
use Livid\Migration\Strategies\Acf_Field_Strategy;

final class Plugin {

    /** @var Strategy_Registry */
    private $strategies;

    /** @var Scanner */
    private $scanner;

    /** @var Migrator */
    private $migrator;

    public function __construct() {
        $this->strategies = new Strategy_Registry();
        $this->register_strategies();

        $this->scanner  = new Scanner( $this->strategies );
        $this->migrator = new Migrator( $this->strategies );

        $scan_job    = new Scan_Job( $this->scanner );
        $migrate_job = new Migrate_Job( $this->migrator );
        $scan_job->register();
        $migrate_job->register();

        add_action( 'init', [ $this, 'init' ] );
        register_activation_hook( LIVID_PLUGIN_FILE, [ $this, 'activate' ] );
    }

    public function init(): void {
        new OEmbed();
        new Block();
        new \Livid\Elementor\Bootstrap();
        new \Livid\WPBakery\Bootstrap();
        new \Livid\Bricks\Bootstrap();
        new \Livid\RevSlider\Bootstrap();
        new \Livid\LearnDash\Bootstrap();

        if ( is_admin() ) {
            $manifest_builder    = new Manifest_Builder();
            $livid_client        = new Livid_Client( Config::api_url() );
            $migrate_job         = new Migrate_Job( $this->migrator );
            $selection_processor = new Selection_Processor(
                $manifest_builder,
                $this->strategies,
                $migrate_job
            );

            new Admin(
                $this->scanner,
                $manifest_builder,
                $livid_client,
                $selection_processor
            );

            new Diagnostics( $this->scanner, $this->strategies );
        }
    }

    public function activate(): void {
        new OEmbed();
        Manifest_Builder::ensure_signing_secret();
    }

    public function get_strategies(): Strategy_Registry {
        return $this->strategies;
    }

    public function get_scanner(): Scanner {
        return $this->scanner;
    }

    public function get_migrator(): Migrator {
        return $this->migrator;
    }

    private function register_strategies(): void {
        $this->strategies->register( new Iframe_Strategy() );
        $this->strategies->register( new Gutenberg_Embed_Strategy() );
        $this->strategies->register( new Bare_Url_Strategy() );
        $this->strategies->register( new Wp_Embed_Shortcode_Strategy() );
        $this->strategies->register( new Vimeo_Shortcode_Strategy() );
        $this->strategies->register( new Elementor_Strategy() );
        $this->strategies->register( new Wpbakery_Strategy() );
        $this->strategies->register( new Bricks_Strategy() );
        $this->strategies->register( new Learndash_Video_Strategy() );
        $this->strategies->register( new Acf_Field_Strategy() );

        do_action( 'livid_register_migration_strategies', $this->strategies );
    }
}
