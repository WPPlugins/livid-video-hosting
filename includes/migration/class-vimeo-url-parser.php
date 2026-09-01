<?php

namespace Livid\Migration;

final class Vimeo_Url_Parser {

    /**
     * Matches Vimeo video URLs in all common forms and extracts the numeric video ID.
     *
     * Supported patterns:
     *   https://vimeo.com/123456789
     *   https://www.vimeo.com/123456789
     *   http://vimeo.com/123456789
     *   https://player.vimeo.com/video/123456789
     *   https://vimeo.com/channels/staffpicks/123456789
     *   https://vimeo.com/groups/name/videos/123456789
     *   https://vimeo.com/album/123/video/456
     *   All of the above with trailing slash, query params (?h=abc&autoplay=1), fragments
     */
    private const PATTERN = '{
        ^                                   # start of URL
        https?://                          # scheme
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

    /**
     * Loose, UNANCHORED search for a Vimeo video ID anywhere inside a string.
     *
     * Unlike extract_id(), this does not require the whole string to be a clean
     * URL — it finds the ID inside a pasted <iframe> embed, an attribute, or
     * surrounding markup. This mirrors how Elementor's own Video widget greps
     * the ID out of whatever you type into its URL field, which is why embeds
     * stored as raw iframes still render there.
     */
    private const FIND_PATTERN = '{
        (?:player\.)?vimeo\.com/      # vimeo host (player. optional)
        (?:[^/\s"\'<>]+/)*?           # lazily skip path segments (video/, channels/…)
        (\d+)                         # (1) the numeric video ID
    }xi';

    public static function extract_id( string $url ): ?string {
        $url = trim( $url );
        if ( preg_match( self::PATTERN, $url, $m ) ) {
            return $m[1];
        }
        return null;
    }

    public static function find_id_in_text( string $text ): ?string {
        if ( preg_match( self::FIND_PATTERN, $text, $m ) ) {
            return $m[1];
        }
        return null;
    }

    public static function is_vimeo_url( string $url ): bool {
        return self::extract_id( $url ) !== null;
    }
}
