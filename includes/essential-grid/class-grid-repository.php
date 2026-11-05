<?php

namespace Livid\Essential_Grid;

/** Exact raw-row access; never invoke WordPress post or revision APIs for grids. */
class Grid_Repository {
    private const REQUIRED_COLUMNS = [ 'id', 'name', 'handle', 'postparams', 'params', 'layers' ];
    private const SOURCE_COLUMNS = [ 'name', 'handle', 'postparams', 'params', 'layers', 'settings' ];
    private $wpdb;
    private $table;
    private $available;
    private $has_settings = false;

    public function __construct( $wpdb = null ) {
        $this->wpdb = $wpdb ?? ( $GLOBALS['wpdb'] ?? null );
        $suffix = defined( 'Essential_Grid::TABLE_GRID' ) ? constant( 'Essential_Grid::TABLE_GRID' ) : 'eg_grids';
        $prefix = $this->wpdb->prefix ?? '';
        $this->table = is_string( $prefix ) && is_string( $suffix ) && preg_match( '/^[A-Za-z0-9_]+$/D', $prefix . $suffix ) ? $prefix . $suffix : null;
    }

    /** Existing native table and required columns only; never create storage. */
    public function is_available(): bool {
        if ( $this->available !== null ) { return $this->available; }
        $this->available = false;
        if ( ! $this->table || ! $this->wpdb || ! method_exists( $this->wpdb, 'get_var' ) || ! method_exists( $this->wpdb, 'get_results' ) ) { return false; }
        $like = method_exists( $this->wpdb, 'esc_like' ) ? $this->wpdb->esc_like( $this->table ) : addcslashes( $this->table, '_%\\' );
        $found = $this->wpdb->get_var( $this->wpdb->prepare( 'SHOW TABLES LIKE %s', $like ) );
        if ( $found !== $this->table || ! empty( $this->wpdb->last_error ) ) { return false; }
        $rows = $this->wpdb->get_results( "SHOW COLUMNS FROM `{$this->table}`", ARRAY_A );
        if ( ! is_array( $rows ) || ! empty( $this->wpdb->last_error ) ) { return false; }
        $columns = array_column( $rows, 'Field' );
        if ( array_diff( self::REQUIRED_COLUMNS, $columns ) ) { return false; }
        $this->has_settings = in_array( 'settings', $columns, true );
        $this->available = true;
        return true;
    }

    /** Bounded keyset page; strategy decides which native custom rows are eligible. */
    public function fetch_page( int $after_id = 0, int $limit = 50 ): array {
        $this->require_available();
        $limit = max( 1, min( 100, $limit ) );
        $rows = $this->wpdb->get_results( $this->wpdb->prepare(
            'SELECT ' . $this->select_columns() . " FROM `{$this->table}` WHERE id > %d ORDER BY id ASC LIMIT %d",
            max( 0, $after_id ), $limit
        ), ARRAY_A );
        if ( ! is_array( $rows ) || ! empty( $this->wpdb->last_error ) ) { throw new \RuntimeException( 'Essential Grid sources could not be read.' ); }
        $result = [];
        $cursor = max( 0, $after_id );
        foreach ( $rows as $row ) {
            $row = self::normalize( $row );
            if ( $row['id'] <= $cursor ) { throw new \RuntimeException( 'Essential Grid source pagination did not advance.' ); }
            $result[] = $row;
            $cursor = $row['id'];
        }
        return $result;
    }

    public function fetch( int $grid_id ): ?array {
        $this->require_available();
        if ( $grid_id <= 0 ) { throw new \InvalidArgumentException( 'Essential Grid ID must be positive.' ); }
        $row = $this->wpdb->get_row( $this->wpdb->prepare(
            'SELECT ' . $this->select_columns() . " FROM `{$this->table}` WHERE id = %d LIMIT 1", $grid_id
        ), ARRAY_A );
        if ( ! empty( $this->wpdb->last_error ) ) { throw new \RuntimeException( 'Essential Grid source could not be read.' ); }
        if ( $row === null ) { return null; }
        $row = self::normalize( $row );
        if ( $row['id'] !== $grid_id ) { throw new \RuntimeException( 'Essential Grid source identity did not match.' ); }
        return $row;
    }

    public static function encode( array $row ): string {
        $encoded = wp_json_encode( self::normalize( $row ) );
        if ( ! is_string( $encoded ) ) { throw new \RuntimeException( 'Essential Grid source cannot be encoded safely.' ); }
        return $encoded;
    }

    /** False means another editor/worker changed or deleted the row; no overwrite. */
    public function compare_and_swap_layers( array $before, array $after ): bool {
        $this->require_available();
        $before = self::normalize( $before );
        $after = self::normalize( $after );
        foreach ( array_merge( [ 'id' ], array_diff( self::SOURCE_COLUMNS, [ 'layers' ] ) ) as $column ) {
            if ( $before[ $column ] !== $after[ $column ] ) { throw new \InvalidArgumentException( 'Essential Grid migration may only alter layers.' ); }
        }
        if ( $before['layers'] === $after['layers'] ) { return true; }
        $where = [ 'id = %d' ];
        $args = [ $after['layers'], $before['id'] ];
        foreach ( self::SOURCE_COLUMNS as $column ) {
            if ( $column === 'settings' && ! $this->has_settings ) { continue; }
            if ( $before[ $column ] === null ) {
                $where[] = "`{$column}` IS NULL";
            } else {
                // Default DB collations ignore case and trailing whitespace.
                // The selected source must still match every original byte.
                $where[] = "BINARY `{$column}` = BINARY %s";
                $args[] = $before[ $column ];
            }
        }
        $updated = $this->wpdb->query( $this->wpdb->prepare(
            "UPDATE `{$this->table}` SET `layers` = %s WHERE " . implode( ' AND ', $where ) . ' LIMIT 1', ...$args
        ) );
        if ( $updated === false || ! empty( $this->wpdb->last_error ) ) { throw new \RuntimeException( 'Essential Grid source could not be updated.' ); }
        if ( (int) $updated > 1 ) { throw new \RuntimeException( 'Essential Grid update affected an unexpected number of rows.' ); }
        if ( (int) $updated !== 1 ) { return false; }
        self::invalidate_render_cache( $before['id'] );
        return true;
    }

    /** Native transients only, scoped to the row whose source bytes changed. */
    private static function invalidate_render_cache( int $grid_id ): void {
        $codes = [ '' ];
        $sitepress = $GLOBALS['sitepress'] ?? null;
        // Migration workers need the active language list without requiring
        // the frontend wp action used by WPML's language-switcher filter.
        if ( is_object( $sitepress ) && is_callable( [ $sitepress, 'get_active_languages' ] ) ) {
            $languages = $sitepress->get_active_languages();
        } elseif ( function_exists( 'icl_get_languages' ) ) {
            $languages = icl_get_languages( 'skip_missing=0' );
        } else {
            $languages = [];
        }
        foreach ( is_array( $languages ) ? $languages : [] as $key => $language ) {
            $code = is_array( $language ) ? ( $language['language_code'] ?? $language['code'] ?? $key ) : null;
            // A numeric suffix could target a different grid ID. Accept only
            // language identifiers, without changing their original case.
            if ( is_string( $code ) && preg_match( '/^[a-z][a-z0-9_-]{0,63}$/iD', $code ) ) { $codes[] = $code; }
        }
        $variants = [
            'query' => [ '', '_m' ],
            // EG 3.0.14 also keys full HTML by detect_device(). Its older
            // admin invalidation omits these desktop/tablet/mobile entries.
            'full_grid' => [ '', '_m', '_desktop', '_tablet', '_mobile', '_m_desktop', '_m_tablet', '_m_mobile' ],
        ];
        foreach ( array_unique( $codes ) as $code ) {
            foreach ( $variants as $kind => $suffixes ) {
                foreach ( $suffixes as $suffix ) {
                    $separator = $suffix !== '' && $code !== '' ? '_' : '';
                    delete_transient( 'ess_grid_trans_' . $kind . '_' . $grid_id . $suffix . $separator . $code );
                }
            }
        }
    }

    private function require_available(): void {
        if ( ! $this->is_available() ) { throw new \RuntimeException( 'Essential Grid storage is unavailable or has an unsupported schema.' ); }
    }

    private function select_columns(): string {
        return '`id`, `name`, `handle`, `postparams`, `params`, `layers`' . ( $this->has_settings ? ', `settings`' : '' );
    }

    private static function normalize( $row ): array {
        if ( ! is_array( $row ) || ! isset( $row['id'] ) || ( ! is_int( $row['id'] ) && ! is_string( $row['id'] ) )
            || ! preg_match( '/^[1-9][0-9]*$/D', (string) $row['id'] ) || (int) $row['id'] <= 0 || (string) (int) $row['id'] !== (string) $row['id'] ) {
            throw new \RuntimeException( 'Essential Grid source has an invalid identity.' );
        }
        $result = [ 'id' => (int) $row['id'] ];
        foreach ( self::SOURCE_COLUMNS as $column ) {
            if ( $column === 'settings' && ( ! array_key_exists( $column, $row ) || $row[ $column ] === null ) ) {
                $result[ $column ] = null;
            } elseif ( ! isset( $row[ $column ] ) || ! is_string( $row[ $column ] ) ) {
                throw new \RuntimeException( 'Essential Grid source has an unsupported field type.' );
            } else {
                $result[ $column ] = $row[ $column ];
            }
        }
        return $result;
    }
}
