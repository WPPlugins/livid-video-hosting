<?php

namespace Livid\Migration;

/**
 * Version 2 locators: verify before rewriting.
 *
 * A strategy numbers the embeds it finds among ALL units of the same kind in
 * document order (every iframe, every embed block, every shortcode of a tag),
 * not just the Vimeo ones, so migrating a sibling never shifts the number.
 * Alongside the position it stores a fingerprint: the exact original source
 * URL, block URL or shortcode text.
 *
 * At rewrite time exactly two outcomes are accepted at the saved position:
 * the unit still matches the fingerprint (rewrite it), or it already holds
 * this item's Livid replacement (done, touch nothing). The second is what makes
 * a replay after a crash safe. Anything else is a conflict, except the one
 * case where identity is still certain: the original was unique in the
 * content when scanned and is unique now, so it simply moved.
 *
 * Locators without a version predate this and are relocated by re-scanning,
 * exactly as older plugin versions did, so jobs already queued keep working.
 */
final class Unit_Locator {

    public const VERSION = 2;

    /**
     * Locator fields shared by every strategy.
     *
     * @param string   $fingerprint      This unit's fingerprint.
     * @param string[] $all_fingerprints Fingerprints of every unit of the kind
     *                                   in the content, nulls allowed.
     */
    public static function fields( string $fingerprint, array $all_fingerprints ): array {
        $total = 0;
        foreach ( $all_fingerprints as $candidate ) {
            if ( $candidate === $fingerprint ) {
                $total++;
            }
        }

        return [
            'locator_version'   => self::VERSION,
            'fingerprint'       => $fingerprint,
            'fingerprint_total' => max( 1, $total ),
        ];
    }

    public static function is_v2( array $locator ): bool {
        return (int) ( $locator['locator_version'] ?? 0 ) >= self::VERSION
            && isset( $locator['fingerprint'] )
            && is_string( $locator['fingerprint'] );
    }

    /**
     * Decide which unit, if any, to rewrite.
     *
     * @param array                    $locator        The stored locator.
     * @param int|string               $position       Key of the unit the locator points at.
     * @param array<int|string, mixed> $units          Every unit of the kind, in document order.
     * @param callable(mixed): ?string $fingerprint_of Current fingerprint of a unit.
     * @param callable(mixed): bool    $is_replacement Whether a unit already holds this item's replacement.
     * @return int|string|null Key of the unit to rewrite, or null when already migrated.
     * @throws Rewrite_Exception          For a locator without a version.
     * @throws Locator_Conflict_Exception When the embed cannot be identified safely.
     */
    public static function resolve( array $locator, $position, array $units, callable $fingerprint_of, callable $is_replacement ) {
        if ( ! self::is_v2( $locator ) ) {
            throw new Rewrite_Exception( 'This embed was found by an older plugin version; run a new search before migrating it' );
        }

        $fingerprint = $locator['fingerprint'];
        $total       = (int) ( $locator['fingerprint_total'] ?? 1 );
        $reason      = 'The embed is no longer where it was when the site was searched';

        if ( array_key_exists( $position, $units ) ) {
            $unit = $units[ $position ];
            if ( $fingerprint_of( $unit ) === $fingerprint ) {
                return $position;
            }
            if ( $is_replacement( $unit ) ) {
                return null;
            }
            $reason = 'The content where this embed was found has changed since the site was searched';
        }

        if ( $total === 1 ) {
            $hits = [];
            foreach ( $units as $key => $unit ) {
                if ( $fingerprint_of( $unit ) === $fingerprint ) {
                    $hits[] = $key;
                }
            }
            if ( count( $hits ) === 1 ) {
                return $hits[0];
            }
            if ( count( $hits ) === 0 ) {
                throw new Locator_Conflict_Exception( esc_html( $reason . ', and the original embed is no longer in the content' ) );
            }
            throw new Locator_Conflict_Exception( esc_html( $reason . ', and the same embed now appears more than once, so the selected one cannot be told apart' ) );
        }

        throw new Locator_Conflict_Exception( esc_html( $reason . ', and this video appears more than once here, so the selected embed cannot be identified safely' ) );
    }

    /**
     * Whether an iframe src is this item's Livid player URL, allowing for the
     * autoplay/loop/muted params carried over from the Vimeo src.
     */
    public static function is_player_replacement( $src, Rewrite_Context $context ): bool {
        if ( ! is_string( $src ) ) {
            return false;
        }
        $player = $context->get_livid_player_url();
        if ( $player === '' ) {
            return false;
        }
        return $src === $player
            || strpos( $src, $player . '?' ) === 0
            || strpos( $src, $player . '&' ) === 0;
    }

    public static function is_watch_replacement( $url, Rewrite_Context $context ): bool {
        return is_string( $url ) && $url !== '' && $url === $context->get_livid_url();
    }
}
