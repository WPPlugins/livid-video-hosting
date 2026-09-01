<?php

namespace Livid\Migration\Strategies;

/**
 * Optional companion interface for strategies whose source cannot be found by
 * searching post_content or a known post-meta key.
 *
 * Every eligible post of the returned types is passed through the strategy's
 * scanner. Implementing this separately keeps existing third-party migration
 * strategies source-compatible with Strategy_Interface.
 */
interface Candidate_Post_Types_Interface {

    /** @return string[] */
    public function get_candidate_post_types(): array;
}
