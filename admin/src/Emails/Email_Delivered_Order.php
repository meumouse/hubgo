<?php

namespace MeuMouse\Hubgo\Emails;

use MeuMouse\Hubgo\Core\Delivery_Service;
use MeuMouse\Hubgo\Core\Order_Status;

use WC_Email;

defined('ABSPATH') || exit;

/**
 * Class Email_Delivered_Order
 *
 * Sent to the customer when the order is delivered.
 *
 * Listens to `Hubgo/Delivery/Delivered` rather than to the status change, and
 * only sends when the order sits in HubGo's own "Order delivered" status: when
 * the store moves delivered orders to "Completed", WooCommerce already e-mails
 * the customer, and when a carrier plugin owns the delivered status it sends its
 * own — a second message about the same parcel is noise.
 *
 * @since 3.4.0
 * @package MeuMouse\Hubgo\Emails
 * @author MeuMouse.com
 */
class Email_Delivered_Order extends WC_Email {

    /**
     * Constructor
     *
     * @since 3.4.0
     */
    public function __construct() {
        $this->id = 'hubgo_delivered_order';
        $this->title = __( 'Order delivered', 'hubgo' );
        $this->description = __( 'Sent when the carrier confirms the delivery, or when the order is moved to Order delivered.', 'hubgo' );
        $this->customer_email = true;

        $this->template_html = 'emails/hubgo-delivered-order.php';
        $this->template_plain = 'emails/plain/hubgo-delivered-order.php';
        $this->template_base = HUBGO_PATH . 'templates/';

        add_action( 'Hubgo/Delivery/Delivered', array( $this, 'trigger' ), 10, 3 );

        parent::__construct();

        $this->subject = $this->get_option( 'subject', $this->get_default_subject() );
        $this->heading = $this->get_option( 'heading', $this->get_default_heading() );
    }


    /**
     * Get default email subject.
     *
     * @since 3.4.0
     * @return string
     */
    public function get_default_subject() {
        return __( 'Your order has been delivered', 'hubgo' );
    }


    /**
     * Get default email heading.
     *
     * @since 3.4.0
     * @return string
     */
    public function get_default_heading() {
        return __( 'Order delivered', 'hubgo' );
    }


    /**
     * Trigger email
     *
     * @since 3.4.0
     * @param int $order_id Order ID.
     * @param array $event Delivery event.
     * @param string $applied_status Status HubGo left the order in, or an empty string.
     * @return void
     */
    public function trigger( $order_id, $event = array(), $applied_status = '' ) {
        if ( ! $order_id || Order_Status::DELIVERED_SLUG !== $applied_status ) {
            return;
        }

        $this->object = wc_get_order( $order_id );

        if ( ! $this->object ) {
            return;
        }

        $this->recipient = $this->object->get_billing_email();

        if ( ! $this->is_enabled() || ! $this->recipient ) {
            return;
        }

        $this->send(
            $this->get_recipient(),
            $this->get_subject(),
            $this->get_content(),
            $this->get_headers(),
            $this->get_attachments()
        );
    }


    /**
     * Get email content HTML.
     *
     * @since 3.4.0
     * @return string
     */
    public function get_content_html() {
        return wc_get_template_html(
            $this->template_html,
            array(
                'order' => $this->object,
                'delivery' => Delivery_Service::get_delivery( $this->object ),
                'email_heading' => $this->get_heading(),
                'sent_to_admin' => false,
                'plain_text' => false,
                'email' => $this,
            ),
            '',
            $this->template_base
        );
    }


    /**
     * Get email content plain text.
     *
     * @since 3.4.0
     * @return string
     */
    public function get_content_plain() {
        return wc_get_template_html(
            $this->template_plain,
            array(
                'order' => $this->object,
                'delivery' => Delivery_Service::get_delivery( $this->object ),
                'email_heading' => $this->get_heading(),
                'sent_to_admin' => false,
                'plain_text' => true,
                'email' => $this,
            ),
            '',
            $this->template_base
        );
    }
}
