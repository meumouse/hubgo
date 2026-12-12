<?php
/**
 * Delivered order email (plain text).
 *
 * This template can be overridden by copying it to yourtheme/woocommerce/emails/plain/hubgo-delivered-order.php.
 *
 * @package Hubgo
 * @since 3.4.0
 * @var WC_Order $order
 * @var array $delivery Delivery stored on the order (delivered_at, source, event).
 */

defined('ABSPATH') || exit;

$hubgo_delivered_on = ! empty( $delivery['delivered_at'] ) ? \MeuMouse\Hubgo\Core\Date_Display::day( substr( (string) $delivery['delivered_at'], 0, 10 ) ) : '';
$hubgo_receiver = ! empty( $delivery['event']['receiver']['name'] ) ? $delivery['event']['receiver']['name'] : '';

echo '= ' . wp_strip_all_tags( $email_heading ) . " =\n\n";
echo wp_strip_all_tags( __( 'Your order has been delivered. We hope you enjoy it!', 'hubgo' ) ) . "\n\n";

if ( '' !== $hubgo_delivered_on ) {
    /* translators: %s: delivery date. */
    echo wp_strip_all_tags( sprintf( __( 'Delivered on %s.', 'hubgo' ), $hubgo_delivered_on ) );

    if ( '' !== $hubgo_receiver ) {
        /* translators: %s: name of the person who received the parcel. */
        echo ' ' . wp_strip_all_tags( sprintf( __( 'Received by %s.', 'hubgo' ), $hubgo_receiver ) );
    }

    echo "\n\n";
}

echo wp_strip_all_tags( __( 'If anything is missing or you did not receive your order, reply to this e-mail and we will sort it out.', 'hubgo' ) ) . "\n\n";

do_action( 'woocommerce_email_order_details', $order, $sent_to_admin, $plain_text, $email );
do_action( 'woocommerce_email_order_meta', $order, $sent_to_admin, $plain_text, $email );
do_action( 'woocommerce_email_customer_details', $order, $sent_to_admin, $plain_text, $email );
