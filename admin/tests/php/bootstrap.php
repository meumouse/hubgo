<?php
/**
 * PHPUnit bootstrap of the HubGo unit suite.
 *
 * The suite runs without WordPress or WooCommerce: WordPress functions are
 * stubbed per test through Brain Monkey ({@see \MeuMouse\Hubgo\Tests\TestCase}),
 * and the few core classes the code type-hints against (`WC_Order`, `WP_Error`,
 * `WP_REST_Request`…) are replaced by the small in-memory doubles under `Stubs/`.
 *
 * @since 3.4.0
 */

require_once __DIR__ . '/../vendor/autoload.php';

// Every source file opens with `defined('ABSPATH') || exit;`.
if ( ! defined( 'ABSPATH' ) ) {
    define( 'ABSPATH', __DIR__ . '/' );
}

foreach ( array(
    'MINUTE_IN_SECONDS' => 60,
    'HOUR_IN_SECONDS'   => 3600,
    'DAY_IN_SECONDS'    => 86400,
    'WEEK_IN_SECONDS'   => 604800,
) as $name => $value ) {
    if ( ! defined( $name ) ) {
        define( $name, $value );
    }
}

require_once __DIR__ . '/Stubs/WordPress.php';
require_once __DIR__ . '/Stubs/WooCommerce.php';
