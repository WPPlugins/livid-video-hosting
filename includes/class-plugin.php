<?php

namespace Livid;

defined( 'ABSPATH' ) || exit;

use Livid\Migration\Livid_Client;
use Livid\Migration\Manifest_Builder;
use Livid\Migration\Selection_Processor;
use Livid\Migration\Transfer_Receiver;
use Livid\Migration\Jobs\Transfer_Schedule_Job;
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
use Livid\Migration\Strategies\Anchor_Strategy;
use Livid\Migration\Strategies\Wpbakery_Strategy;
use Livid\Migration\Strategies\Divi_Strategy;
use Livid\Migration\Strategies\Essential_Grid_Strategy;
use Livid\Migration\Strategies\Avada_Strategy;
use Livid\Migration\Strategies\Avada_Attribute_Strategy;
use Livid\Migration\Strategies\Avada_Post_Meta_Strategy;
use Livid\Migration\Strategies\Avada_Code_Strategy;
use Livid\Migration\Strategies\Avada_Slider_Strategy;
use Livid\Migration\Strategies\Avada_Legacy_Meta_Strategy;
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

    /** @var Transfer_Receiver */
    private $transfer_receiver;

    public function __construct() {
        // Avada maps its elements before WordPress init on some versions.
        new \Livid\Avada\Bootstrap();

        $this->strategies = new Strategy_Registry();
        $this->register_strategies();

        $this->scanner  = new Scanner( $this->strategies );
        $this->migrator = new Migrator( $this->strategies );

        $scan_job    = new Scan_Job( $this->scanner );
        $migrate_job = new Migrate_Job( $this->migrator );
        $scan_job->register();
        $migrate_job->register();

        // The V2 scheduling action runs wherever Action Scheduler runs, so it
        // is registered on every request, not only in wp-admin.
        $this->transfer_receiver = new Transfer_Receiver( new Manifest_Builder(), $migrate_job );
        ( new Transfer_Schedule_Job( $this->transfer_receiver ) )->register();

        add_action( 'init', [ $this, 'init' ] );
        register_activation_hook( LIVID_PLUGIN_FILE, [ $this, 'activate' ] );
    }

    public function init(): void {
        new OEmbed();
        new Block();
        new \Livid\Elementor\Bootstrap();
        new \Livid\WPBakery\Bootstrap();
        new \Livid\Divi\Bootstrap();
        new \Livid\Essential_Grid\Bootstrap();
        new \Livid\Bricks\Bootstrap();
        new \Livid\RevSlider\Bootstrap();
        new \Livid\LearnDash\Bootstrap();
        new \Livid\Sensei\Bootstrap();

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
                $selection_processor,
                $this->transfer_receiver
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
        $this->strategies->register( new Anchor_Strategy() );
        $this->strategies->register( new Gutenberg_Embed_Strategy() );
        $this->strategies->register( new Bare_Url_Strategy() );
        $this->strategies->register( new Wp_Embed_Shortcode_Strategy() );
        $this->strategies->register( new Vimeo_Shortcode_Strategy() );
        $this->strategies->register( new Elementor_Strategy() );
        $this->strategies->register( new Wpbakery_Strategy() );
        $this->strategies->register( new Divi_Strategy() );
        $this->strategies->register( new Essential_Grid_Strategy() );
        $this->strategies->register( new Avada_Strategy() );
        $this->strategies->register( new Avada_Attribute_Strategy() );
        $this->strategies->register( new Avada_Post_Meta_Strategy() );
        $this->strategies->register( new Avada_Code_Strategy() );
        $this->strategies->register( new Avada_Slider_Strategy() );
        foreach ( [ 'video_url', 'video', 'vimeo_id' ] as $field ) {
            $this->strategies->register( new Avada_Legacy_Meta_Strategy( $field ) );
        }
        $this->strategies->register( new Bricks_Strategy() );
        $this->strategies->register( new Learndash_Video_Strategy() );
        $this->strategies->register( new Acf_Field_Strategy() );

        do_action( 'livid_register_migration_strategies', $this->strategies );
    }
}
