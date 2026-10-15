<?php

namespace Livid\Migration\Strategies;

use Livid\Migration\Embed_Match;
use Livid\Migration\Locator_Conflict_Exception;
use Livid\Migration\Rewrite_Context;
use Livid\Migration\Rewrite_Exception;
use Livid\Migration\Vimeo_Url_Parser;

/**
 * Migrates LearnDash's dedicated lesson/topic video-progression URL.
 */
final class Learndash_Video_Strategy implements Strategy_Interface, Candidate_Post_Types_Interface {

    public const SETTING = 'lesson_video_url';

    public function get_type(): string {
        return 'learndash_video';
    }

    public function get_source(): string {
        return 'learndash_setting:' . self::SETTING;
    }

    /** @return string[] */
    public function get_candidate_post_types(): array {
        if ( ! function_exists( 'learndash_get_setting' ) || ! function_exists( 'learndash_update_setting' ) ) {
            return [];
        }

        if ( function_exists( 'learndash_get_post_type_slug' ) ) {
            $types = [
                learndash_get_post_type_slug( 'lesson' ),
                learndash_get_post_type_slug( 'topic' ),
            ];
        } else {
            // LearnDash 2.1-2.5 expose the settings API but predate the
            // post-type helper.
            $types = [ 'sfwd-lessons', 'sfwd-topic' ];
        }

        return array_values(
            array_unique(
                array_filter(
                    array_map( 'strval', $types )
                )
            )
        );
    }

    public function scan( int $post_id, string $content ): array {
        $vimeo_id = self::extract_vimeo_id( $content );
        if ( $vimeo_id === null ) {
            return [];
        }

        return [
            new Embed_Match(
                wp_generate_uuid4(),
                $post_id,
                $this->get_type(),
                $vimeo_id,
                [
                    'setting'         => self::SETTING,
                    'value_hash'      => hash( 'sha256', $content ),
                    'locator_version' => 2,
                ],
                [ 'label' => sprintf( 'LearnDash lesson/topic video progression (video %s)', $vimeo_id ) ]
            ),
        ];
    }

    public function rewrite(
        string $content,
        Embed_Match $match,
        Rewrite_Context $context
    ): string {
        $locator = $match->get_locator();
        if ( ( $locator['setting'] ?? '' ) !== self::SETTING ) {
            throw new Rewrite_Exception( 'Invalid LearnDash setting locator' );
        }

        $player_url = trim( $context->get_livid_player_url() );
        if ( $player_url === '' ) {
            throw new Rewrite_Exception( 'Missing Livid player URL' );
        }

        // An Action Scheduler retry after a successful write is harmless.
        if ( $content === $player_url ) {
            return $content;
        }

        if (
            ! isset( $locator['value_hash'] )
            || ! is_string( $locator['value_hash'] )
            || ! hash_equals( $locator['value_hash'], hash( 'sha256', $content ) )
        ) {
            throw new Locator_Conflict_Exception( 'LearnDash video URL changed after it was scanned' );
        }

        $vimeo_id = self::extract_vimeo_id( $content );
        if ( $vimeo_id === null || $vimeo_id !== $match->get_vimeo_id() ) {
            throw new Locator_Conflict_Exception( 'LearnDash video target is no longer the scanned Vimeo video' );
        }

        return $player_url;
    }

    private static function extract_vimeo_id( string $content ): ?string {
        $value = trim( html_entity_decode( $content, ENT_QUOTES, 'UTF-8' ) );
        if ( $value === '' ) {
            return null;
        }

        $direct = Vimeo_Url_Parser::extract_id( $value );
        if ( $direct !== null ) {
            return $direct;
        }

        if ( preg_match( '#^\[embed(?:\s[^\]]*)?\]\s*(https?://[^\s<]+)\s*\[/embed\]$#i', $value, $matches ) === 1 ) {
            return Vimeo_Url_Parser::extract_id( html_entity_decode( $matches[1], ENT_QUOTES, 'UTF-8' ) );
        }

        if ( stripos( $value, '<iframe' ) === false ) {
            return null;
        }

        $processor = new \WP_HTML_Tag_Processor( $value );
        if ( ! $processor->next_tag( 'iframe' ) ) {
            return null;
        }
        $src = $processor->get_attribute( 'src' );

        return is_string( $src )
            ? Vimeo_Url_Parser::extract_id( html_entity_decode( $src, ENT_QUOTES, 'UTF-8' ) )
            : null;
    }
}
