<?php

namespace Livid\Migration;

defined( 'ABSPATH' ) || exit;

use Livid\Migration\Strategies\Strategy_Interface;

final class Strategy_Registry {

    /** @var array<string, Strategy_Interface> */
    private $strategies = [];

    public function register( Strategy_Interface $strategy ): void {
        $type = $strategy->get_type();
        if ( isset( $this->strategies[ $type ] ) ) {
            throw new \LogicException( esc_html( "Strategy already registered: {$type}" ) );
        }
        $this->strategies[ $type ] = $strategy;
    }

    public function get( string $type ): Strategy_Interface {
        if ( ! isset( $this->strategies[ $type ] ) ) {
            throw new \InvalidArgumentException( esc_html( "No strategy for type: {$type}" ) );
        }
        return $this->strategies[ $type ];
    }

    /** @return Strategy_Interface[] */
    public function all(): array {
        return array_values( $this->strategies );
    }
}
