<?php

namespace Livid\Migration;

/**
 * A selection page the plugin will not stage. `code` is a stable machine
 * string for the admin JS; `retryable` says whether the popup re-sending the
 * same page could succeed (a lock, a storage failure) or whether the transfer
 * has to be restarted.
 */
class Transfer_Exception extends \RuntimeException {

    /** @var string */
    private $error_code;

    /** @var bool */
    private $retryable;

    public function __construct( string $code, string $message, bool $retryable = false ) {
        parent::__construct( $message );
        $this->error_code = $code;
        $this->retryable  = $retryable;
    }

    public function get_error_code(): string {
        return $this->error_code;
    }

    public function is_retryable(): bool {
        return $this->retryable;
    }
}
