<?php

namespace Livid\Migration\Strategies;

/**
 * Optional companion interface for strategies whose meta source keys are
 * discovered at runtime rather than fixed (e.g. ACF, whose field names are
 * defined per-site). The Scanner folds these into the scan job's candidate
 * query so posts holding a matching value become candidates.
 *
 * get_meta_source_keys() feeds the '%vimeo%' LIKE branch (URL values).
 * get_numeric_meta_source_keys() feeds a numeric REGEXP branch for bare video
 * IDs; it returns [] unless the strategy's bare-ID matching is opted in, so the
 * broader (and costlier) numeric sweep never runs by default.
 */
interface Meta_Keys_Provider {

    /** @return string[] */
    public function get_meta_source_keys(): array;

    /** @return string[] */
    public function get_numeric_meta_source_keys(): array;
}
