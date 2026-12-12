<?php

namespace MeuMouse\Hubgo\Core\Shipments;

use WC_Order;
use WP_Error;
use WP_REST_Request;

// Exit if accessed directly.
defined('ABSPATH') || exit;

/**
 * Base class of a carrier or platform HubGo reads shipment progress from.
 *
 * A provider is the translation layer between one carrier and
 * {@see Shipment_Event}. It declares which channels it offers through
 * {@see self::supports()} and implements only those:
 *
 * - `webhook` — {@see self::verify_webhook()} and {@see self::parse_webhook()},
 *   reached through `POST hubgo/v1/webhooks/<slug>`;
 * - `polling` — {@see self::get_poll_targets()} and {@see self::poll()}, driven by
 *   {@see Tracking_Poller};
 * - `remote_registration` — {@see self::register_webhook()}, for a platform that
 *   lets a webhook be created through its API instead of by hand.
 *
 * Channels that need no code here — a carrier plugin that already fires a hook
 * of its own — are wired by the integration class that owns the provider.
 *
 * The webhook secret is HubGo's, generated on first use and kept apart from the
 * settings map (option `hubgo_webhook_secrets`), so it never travels to the
 * settings screen as an editable field and a settings reset does not silently
 * break every configured webhook.
 *
 * @since 3.4.0
 * @package MeuMouse\Hubgo\Core\Shipments
 * @author MeuMouse.com
 */
abstract class Abstract_Shipment_Provider {

    /**
     * Option holding one generated webhook secret per provider slug.
     *
     * @since 3.4.0
     * @var string
     */
    const SECRETS_OPTION = 'hubgo_webhook_secrets';

    /**
     * Query argument carrying the URL secret.
     *
     * @since 3.4.0
     * @var string
     */
    const URL_SECRET_ARG = 'key';

    /**
     * Header a sender may carry the secret in instead of the URL.
     *
     * @since 3.4.0
     * @var string
     */
    const SECRET_HEADER = 'X-Hubgo-Token';


    /**
     * Provider slug, also the last segment of the webhook URL.
     *
     * @since 3.4.0
     * @return string
     */
    abstract public function get_slug();


    /**
     * Display name.
     *
     * @since 3.4.0
     * @return string
     */
    abstract public function get_label();


    /**
     * Whether the provider is switched on: plugin present, integration enabled
     * and delivery confirmation turned on for it.
     *
     * @since 3.4.0
     * @return bool
     */
    abstract public function is_active();


    /**
     * Channels the provider implements.
     *
     * @since 3.4.0
     * @return array<int,string> Any of `webhook`, `polling`, `remote_registration`.
     */
    protected function get_features() {
        return array();
    }


    /**
     * Whether the provider implements a channel.
     *
     * @since 3.4.0
     * @param string $feature Channel name.
     * @return bool
     */
    public function supports( $feature ) {
        return in_array( $feature, $this->get_features(), true );
    }


    /**
     * Whether the webhook is authenticated by HubGo's own secret.
     *
     * A provider that signs its requests (Melhor Envio's HMAC) answers false and
     * overrides {@see self::verify_webhook()}.
     *
     * @since 3.4.0
     * @return bool
     */
    protected function uses_url_secret() {
        return true;
    }


    /**
     * Address the platform must send its webhook to.
     *
     * @since 3.4.0
     * @return string
     */
    public function get_webhook_url() {
        $url = rest_url( 'hubgo/v1/webhooks/' . $this->get_slug() );

        if ( $this->uses_url_secret() ) {
            $url = add_query_arg( self::URL_SECRET_ARG, rawurlencode( $this->get_webhook_secret() ), $url );
        }

        return $url;
    }


    /**
     * HubGo's secret for this provider, generated on first use.
     *
     * @since 3.4.0
     * @return string
     */
    public function get_webhook_secret() {
        $secrets = get_option( self::SECRETS_OPTION, array() );
        $secrets = is_array( $secrets ) ? $secrets : array();
        $slug = $this->get_slug();

        if ( empty( $secrets[ $slug ] ) ) {
            $secrets[ $slug ] = wp_generate_password( 40, false, false );
            update_option( self::SECRETS_OPTION, $secrets, false );
        }

        return (string) $secrets[ $slug ];
    }


    /**
     * Replace the secret, invalidating every URL handed out before.
     *
     * @since 3.4.0
     * @return string The new secret.
     */
    public function rotate_webhook_secret() {
        $secrets = get_option( self::SECRETS_OPTION, array() );
        $secrets = is_array( $secrets ) ? $secrets : array();
        $secrets[ $this->get_slug() ] = wp_generate_password( 40, false, false );

        update_option( self::SECRETS_OPTION, $secrets, false );

        return $secrets[ $this->get_slug() ];
    }


    /**
     * Authenticate a webhook request.
     *
     * The default accepts HubGo's secret either in the URL or in the
     * `X-Hubgo-Token` header, compared in constant time.
     *
     * @since 3.4.0
     * @param WP_REST_Request $request Incoming request.
     * @return true|WP_Error
     */
    public function verify_webhook( WP_REST_Request $request ) {
        $given = (string) $request->get_param( self::URL_SECRET_ARG );

        if ( '' === $given ) {
            $given = (string) $request->get_header( self::SECRET_HEADER );
        }

        if ( '' === $given || ! hash_equals( $this->get_webhook_secret(), $given ) ) {
            return new WP_Error( 'hubgo_webhook_unauthorized', __( 'Invalid webhook credentials.', 'hubgo' ), array( 'status' => 401 ) );
        }

        return true;
    }


    /**
     * Translate a webhook request into events.
     *
     * @since 3.4.0
     * @param WP_REST_Request $request Authenticated request.
     * @return array<int,Shipment_Event>
     */
    public function parse_webhook( WP_REST_Request $request ) {
        return array();
    }


    /**
     * Steps the shop manager follows to configure the webhook on the platform.
     *
     * @since 3.4.0
     * @return array<int,string>
     */
    public function get_webhook_instructions() {
        return array();
    }


    /**
     * Create the webhook on the platform through its API.
     *
     * @since 3.4.0
     * @return true|WP_Error
     */
    public function register_webhook() {
        return new WP_Error( 'hubgo_webhook_registration_unsupported', __( 'This platform does not let the webhook be registered automatically. Follow the steps to set it up by hand.', 'hubgo' ) );
    }


    /**
     * Shipments of an order this provider can be asked about.
     *
     * @since 3.4.0
     * @param WC_Order $order Order being polled.
     * @return array<int,array{order_id:int,code:string,service?:string,external_id?:string}>
     */
    public function get_poll_targets( WC_Order $order ) {
        return array();
    }


    /**
     * Ask the platform about a batch of shipments.
     *
     * @since 3.4.0
     * @param array $targets Targets built by {@see self::get_poll_targets()}.
     * @return array<int,Shipment_Event>|WP_Error
     */
    public function poll( array $targets ) {
        return array();
    }


    /**
     * How many targets one {@see self::poll()} call accepts.
     *
     * @since 3.4.0
     * @return int
     */
    public function get_poll_batch_size() {
        return 1;
    }


    /**
     * Everything the admin webhook panel shows for this provider.
     *
     * @since 3.4.0
     * @return array<string,mixed>
     */
    public function get_admin_payload() {
        $webhook = $this->supports('webhook');

        return array(
            'provider'      => $this->get_slug(),
            'label'         => $this->get_label(),
            'active'        => $this->is_active(),
            'webhook'       => $webhook,
            'polling'       => $this->supports('polling'),
            'can_register'  => $this->supports('remote_registration'),
            'webhook_url'   => $webhook ? $this->get_webhook_url() : '',
            'secret'        => $webhook && $this->uses_url_secret() ? $this->get_webhook_secret() : '',
            'secret_header' => $webhook && $this->uses_url_secret() ? self::SECRET_HEADER : '',
            'instructions'  => $webhook ? array_values( array_map( 'strval', $this->get_webhook_instructions() ) ) : array(),
            'log'           => Shipment_Log::get( $this->get_slug() ),
        );
    }
}
