<?php
/**
 * Delivered order email (HTML).
 *
 * This template can be overridden by copying it to yourtheme/woocommerce/emails/hubgo-delivered-order.php.
 *
 * @package Hubgo
 * @since 3.4.0
 * @var WC_Order $order
 * @var array $delivery Delivery stored on the order (delivered_at, source, event).
 */

defined('ABSPATH') || exit;

$hubgo_delivered_on = ! empty( $delivery['delivered_at'] ) ? \MeuMouse\Hubgo\Core\Date_Display::day( substr( (string) $delivery['delivered_at'], 0, 10 ) ) : '';
$hubgo_receiver = ! empty( $delivery['event']['receiver']['name'] ) ? $delivery['event']['receiver']['name'] : '';

do_action( 'woocommerce_email_header', $email_heading, $email );
?>
<p><?php esc_html_e( 'Your order has been delivered. We hope you enjoy it!', 'hubgo' ); ?></p>
<?php if ( '' !== $hubgo_delivered_on ) : ?>
    <p>
        <?php
        /* translators: %s: delivery date. */
        echo esc_html( sprintf( __( 'Delivered on %s.', 'hubgo' ), $hubgo_delivered_on ) );
        ?>
        <?php if ( '' !== $hubgo_receiver ) : ?>
            <?php
            /* translators: %s: name of the person who received the parcel. */
            echo esc_html( sprintf( __( 'Received by %s.', 'hubgo' ), $hubgo_receiver ) );
            ?>
        <?php endif; ?>
    </p>
<?php endif; ?>
<p><?php esc_html_e( 'If anything is missing or you did not receive your order, reply to this e-mail and we will sort it out.', 'hubgo' ); ?></p>
<?php

do_action( 'woocommerce_email_order_details', $order, $sent_to_admin, $plain_text, $email );
do_action( 'woocommerce_email_order_meta', $order, $sent_to_admin, $plain_text, $email );
do_action( 'woocommerce_email_customer_details', $order, $sent_to_admin, $plain_text, $email );
do_action( 'woocommerce_email_footer', $email );
