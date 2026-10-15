<?php

namespace Livid\Migration;

final class Vimeo_Url_Parser {

    /**
     * Matches Vimeo video URLs in all common forms and extracts the numeric video ID.
     *
     * Supported patterns:
     *   https://vimeo.com/123456789
     *   https://www.vimeo.com/123456789
     *   //player.vimeo.com/video/123456789
     *   //vimeo.com/123456789
     *   http://vimeo.com/123456789
     *   https://player.vimeo.com/video/123456789
     *   https://vimeo.com/channels/staffpicks/123456789
     *   https://vimeo.com/groups/name/videos/123456789
     *   https://vimeo.com/album/123/video/456
     *   All of the above with trailing slash, query params (?h=abc&autoplay=1), fragments
     */
    private const PATTERN = '{
        ^                                   # start of URL
        (?:https?:)?//                     # explicit or protocol-relative scheme
        (?:www\.)?                         # optional www
        (?:
            player\.vimeo\.com/video/      # player embed URL
            |
            vimeo\.com/                    # main domain, followed by...
            (?:
                channels/[a-zA-Z0-9_-]+/   # channel path
                |
                groups/[a-zA-Z0-9_-]+/videos/ # group path
                |
                album/\d+/video/           # album path
                |
                video/                     # explicit /video/ prefix
            )?
        )
        (\d+)                              # (1) the video ID
        (?:/[a-f0-9]+)?                    # optional unlisted hash segment
        /?                                 # optional trailing slash
        (?:[?#].*)?                         # optional query string / fragment
        $
    }xi';

    /** Extract host-bounded URLs, including collections for diagnostics. */
    public static function urls_in_text( string $text ): array {
        $text = str_replace( '\\/', '/', $text );
        preg_match_all( '~(?<![a-z0-9_./:?&%-])(?:(?:https?:)?//)?(?:www\.)?(?:player\.)?vimeo\.com/[^\s"\'<>\\\\]*~i', $text, $matches );
        return array_values( array_unique( $matches[0] ) );
    }

    public static function extract_id( string $url ): ?string {
        $url = trim( $url );
        if ( preg_match( self::PATTERN, $url, $m ) ) {
            return $m[1];
        }
        return null;
    }

    public static function find_id_in_text( string $text ): ?string {
        foreach ( self::urls_in_text( $text ) as $url ) {
            // Elementor also accepts a host/path pasted without a scheme.
            $candidate = preg_match( '~^(?:www\.)?(?:player\.)?vimeo\.com/~i', $url ) ? 'https://' . $url : $url;
            $id = self::extract_id( html_entity_decode( $candidate, ENT_QUOTES, 'UTF-8' ) );
            if ( $id !== null ) {
                return $id;
            }
        }
        return null;
    }

    public static function is_vimeo_url( string $url ): bool {
        return self::extract_id( $url ) !== null;
    }
}
