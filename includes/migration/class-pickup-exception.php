<?php

namespace Livid\Migration;

class Pickup_Exception extends \RuntimeException {

    /** @var int */
    private $status_code;

    public function __construct( string $message, int $status_code = 0, ?\Throwable $previous = null ) {
        parent::__construct( $message, 0, $previous );
        $this->status_code = $status_code;
    }

    public function get_status_code(): int {
        return $this->status_code;
    }
}
