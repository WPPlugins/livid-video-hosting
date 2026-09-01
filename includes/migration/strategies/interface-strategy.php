<?php

namespace Livid\Migration\Strategies;

use Livid\Migration\Embed_Match;
use Livid\Migration\Rewrite_Context;

interface Strategy_Interface {

    /**
     * Unique identifier for this strategy, used as embed_type in selection
     * payloads and to route rewrite jobs back to the right strategy.
     * e.g. 'iframe', 'gutenberg_embed', 'bare_url'.
     */
    public function get_type(): string;

    /**
     * Where this strategy reads from and writes to.
     *
     * 'post_content' — the strategy operates on $post->post_content (the
     *   default for all built-in strategies).
     * 'meta:<key>'   — the strategy operates on the given post meta value
     *   (e.g. 'meta:_elementor_data' for Elementor's JSON tree).
     * 'meta_serialized:<key>' — the meta value is an array; the pipeline
     *   passes it through PHP serialize()/unserialize() so the strategy
     *   still sees a string (e.g. Bricks' element list).
     * 'learndash_setting:<key>' — the pipeline uses LearnDash's public
     *   settings getter/updater instead of touching serialized meta.
     *
     * Scanner and Migrator use this to fetch the right source and route
     * the writeback to the right place.
     */
    public function get_source(): string;

    /**
     * Scan a post's content for embeds this strategy handles.
     *
     * $content is whatever string this strategy's get_source() points at —
     * post_content for the built-in strategies, _elementor_data JSON for
     * the Elementor strategy, etc.
     *
     * @return Embed_Match[]
     */
    public function scan( int $post_id, string $content ): array;

    /**
     * Rewrite a single embed in the strategy's source content.
     *
     * The embed is identified by positional data the strategy stored on
     * the Embed_Match during scan (in locator).
     *
     * Must be idempotent: rewriting already-rewritten content is a no-op
     * (returns $content unchanged).
     * Must only modify the exact embed identified; all other bytes untouched.
     *
     * @throws \Livid\Migration\Rewrite_Exception If the embed can't be safely located.
     */
    public function rewrite(
        string $content,
        Embed_Match $match,
        Rewrite_Context $context
    ): string;
}
