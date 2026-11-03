<?php

namespace Livid\Avada;

use Livid\Migration\Vimeo_Url_Parser;

/** Complete, read-only option references, with exact Avada settings paths. */
final class Option_Audit {

    /** @var object */
    private $wpdb;

    public function __construct( $wpdb ) {
        $this->wpdb = $wpdb;
    }

    public function build(): array {
        $names = [ 'fusion_options' ];
        // Avada's application reads get_option( Avada::get_option_name() );
        // use that exact active-language name as well as the base record.
        if ( is_callable( [ '\Avada', 'get_option_name' ] ) ) {
            $active = \Avada::get_option_name();
            if ( is_string( $active ) && $active !== '' ) {
                $names[] = $active;
            }
        }
        // Enumerate every Vimeo-bearing option and every Avada language
        // variant, without a sample LIMIT. Only references, never full values,
        // leave this process; cache/history records remain visibly classified.
        $found = $this->wpdb->get_col( $this->wpdb->prepare(
            "SELECT option_name FROM {$this->wpdb->options} WHERE option_name = %s OR option_name LIKE %s OR option_value LIKE %s ORDER BY option_name",
            'fusion_options', $this->wpdb->esc_like( 'fusion_options_' ) . '%', '%vimeo%'
        ) );
        $names = array_values( array_unique( array_merge( $names, is_array( $found ) ? $found : [] ) ) );
        $report = [
            'scope' => 'Every Vimeo-matching option record, plus every leaf in fusion_options, its language variants, and Avada::get_option_name(). No row or leaf sample limit.',
            'migration_status' => 'Global options are audited only. A reference does not establish that the field renders a video; social links and inactive settings require classification before migration.',
            'complete' => is_array( $found ) && empty( $this->wpdb->last_error ),
            'option_records' => [],
            'references' => [],
            'sensitive_fields_omitted' => 0,
        ];
        foreach ( $names as $name ) {
            $classification = self::classification( $name );
            if ( self::sensitive( $name ) ) {
                ++$report['sensitive_fields_omitted'];
                $report['option_records'][] = [ 'option_name' => $name, 'classification' => 'credential_setting_omitted', 'reference_leaves' => 0 ];
                continue;
            }
            $value = get_option( $name, null );
            if ( $value === null ) {
                continue;
            }
            $start = count( $report['references'] );
            self::walk( $value, $name, [], [], $report, 0 );
            $report['option_records'][] = [ 'option_name' => $name, 'classification' => $classification, 'reference_leaves' => count( $report['references'] ) - $start ];
        }
        $report['reference_leaf_count'] = count( $report['references'] );
        return $report;
    }

    private static function sensitive( string $key ): bool {
        return (bool) preg_match( '/password|passwd|secret|token|api.?key|private.?key|credential/i', $key );
    }

    private static function classification( string $name ): string {
        if ( strpos( $name, '_transient_' ) === 0 || strpos( $name, '_site_transient_' ) === 0 || strpos( $name, '_oembed_' ) === 0 ) {
            return 'cache';
        }
        if ( strpos( $name, 'livid_' ) === 0 ) {
            return 'livid_migration_state';
        }
        if ( preg_match( '/(?:^|_)(?:backup|history|log)(?:_|$)/i', $name ) ) {
            return 'possible_history';
        }
        if ( strpos( $name, 'fusion_options' ) === 0 ) {
            return 'avada_global_settings';
        }
        if ( strpos( $name, 'widget_' ) === 0 ) {
            return 'widget_content';
        }
        return 'configuration_or_content';
    }

    private static function walk( $value, string $option, array $path, array $encoding, array &$report, int $depth ): void {
        if ( $depth > 64 ) {
            $report['complete'] = false;
            return;
        }
        if ( is_object( $value ) ) {
            // Inspect public data without calling methods or serializing an
            // arbitrary object. Private/protected object state is not audited.
            if ( ! $value instanceof \stdClass ) { $report['complete'] = false; }
            $value = get_object_vars( $value );
        }
        if ( is_array( $value ) ) {
            foreach ( $value as $key => $child ) {
                if ( self::sensitive( (string) $key ) ) {
                    ++$report['sensitive_fields_omitted'];
                    continue;
                }
                self::walk( $child, $option, array_merge( $path, [ (string) $key ] ), $encoding, $report, $depth + 1 );
            }
            return;
        }
        if ( ! is_scalar( $value ) || is_bool( $value ) ) {
            return;
        }
        $value = (string) $value;
        $json = json_decode( $value, true );
        if ( is_array( $json ) ) {
            self::walk( $json, $option, $path, array_merge( $encoding, [ 'json' ] ), $report, $depth + 1 );
            return;
        }
        $decoded = base64_decode( $value, true );
        if ( $value !== '' && $decoded !== false && base64_encode( $decoded ) === $value
            && preg_match( '//u', $decoded ) && stripos( $decoded, 'vimeo' ) !== false ) {
            self::walk( $decoded, $option, $path, array_merge( $encoding, [ 'base64' ] ), $report, $depth + 1 );
            return;
        }
        $path_text = implode( '/', $path );
        if ( stripos( $value, 'vimeo' ) === false && stripos( $path_text, 'vimeo' ) === false ) {
            return;
        }
        $references = [];
        foreach ( Vimeo_Url_Parser::urls_in_text( html_entity_decode( $value, ENT_QUOTES, 'UTF-8' ) ) as $url ) {
            $url = preg_match( '~^(?:https?:)?//~i', $url ) ? $url : 'https://' . $url;
            $id = Vimeo_Url_Parser::extract_id( $url );
            // Never include query strings, private-video hashes or fragments.
            $references[] = $id !== null
                ? [ 'kind' => 'video', 'vimeo_id' => $id, 'url' => 'https://vimeo.com/' . $id ]
                : [ 'kind' => 'non_video_url', 'host' => (string) wp_parse_url( $url, PHP_URL_HOST ), 'path' => (string) wp_parse_url( $url, PHP_URL_PATH ) ];
        }
        if ( empty( $references ) && preg_match( '/^\d+$/D', trim( $value ) ) && preg_match( '/(?:^|_)vimeo(?:_id)?$/i', (string) end( $path ) ) ) {
            $references[] = [ 'kind' => 'numeric_provider_field', 'vimeo_id' => trim( $value ) ];
        }
        $report['references'][] = [
            'option_name' => $option,
            'path' => '/' . implode( '/', array_map( static function ( $part ) { return str_replace( [ '~', '/' ], [ '~0', '~1' ], $part ); }, $path ) ),
            'encoding' => $encoding,
            'value_kind' => stripos( $value, '<iframe' ) !== false ? 'iframe_html' : ( strpos( $value, '[fusion_' ) !== false ? 'avada_shortcode' : 'setting' ),
            'references' => $references,
            'render_status' => 'not_verified',
        ];
    }
}
