<?php

namespace MeuMouse\Hubgo\Integrations;

use MeuMouse\Hubgo\Admin\Settings;

use WP_Error;

// Exit if accessed directly.
defined('ABSPATH') || exit;

/**
 * Minimal client for the Correios API (api.correios.com.br, "CWS").
 *
 * Covers what delivery confirmation needs: the card token, SRO Rastro and the
 * AR Eletrônico. Credentials are not asked twice: the client reuses those the
 * store already typed into a Correios plugin, in this order —
 *
 * 1. "Claudio Sanches – Correios for WooCommerce" (`woocommerce_correios-integration_settings`);
 * 2. "Virtuaria Correios", unless it runs in its "easy mode", which goes
 *    through Virtuaria's own proxy and keeps no Correios credentials;
 * 3. "Correios Automático" by Infixs, when its authentication is switched on;
 * 4. the fields on HubGo's own Correios card.
 *
 * The token is HubGo's own (a transient per user, card and environment): the
 * plugins keep theirs in their own formats, and sharing one would mean reading
 * internals they are free to change.
 *
 * @since 3.4.0
 * @package MeuMouse\Hubgo\Integrations
 * @author MeuMouse.com
 */
class Correios_Api {

    /**
     * API hosts per environment.
     *
     * @since 3.4.0
     * @var array<string,string>
     */
    const HOSTS = array(
        'production' => 'https://api.correios.com.br/',
        'staging'    => 'https://apihom.correios.com.br/',
    );

    /**
     * Most object codes one SRO request may carry.
     *
     * @since 3.4.0
     * @var int
     */
    const MAX_CODES = 50;

    /**
     * Credentials in use.
     *
     * @since 3.4.0
     * @var array
     */
    private $credentials;


    /**
     * Constructor.
     *
     * @since 3.4.0
     * @param array|null $credentials Credentials, or null to resolve them.
     */
    public function __construct( $credentials = null ) {
        $this->credentials = is_array( $credentials ) ? $credentials : self::get_credentials();
    }


    /**
     * Whether usable credentials were found.
     *
     * @since 3.4.0
     * @return bool
     */
    public function has_credentials() {
        return ! empty( $this->credentials['username'] ) && ! empty( $this->credentials['access_code'] ) && ! empty( $this->credentials['posting_card'] );
    }


    /**
     * Credentials in use, without the access code.
     *
     * @since 3.4.0
     * @return array{source:string,label:string,environment:string}
     */
    public function describe() {
        return array(
            'source'      => (string) ( $this->credentials['source'] ?? '' ),
            'label'       => (string) ( $this->credentials['label'] ?? '' ),
            'environment' => (string) ( $this->credentials['environment'] ?? 'production' ),
        );
    }


    /**
     * Latest event of each object.
     *
     * @since 3.4.0
     * @param array<int,string> $codes Object codes.
     * @param string $result `U` for the latest event, `T` for every event.
     * @return array<string,array>|WP_Error Objects keyed by code.
     */
    public function get_objects( array $codes, $result = 'U' ) {
        $codes = array_values( array_unique( array_filter( array_map( 'strtoupper', array_map( 'trim', $codes ) ) ) ) );

        if ( empty( $codes ) ) {
            return array();
        }

        $objects = array();

        foreach ( array_chunk( $codes, self::MAX_CODES ) as $chunk ) {
            $data = $this->request( 'GET', 'srorastro/v1/objetos', array(
                'codigosObjetos' => implode( ',', $chunk ),
                'resultado'      => 'T' === $result ? 'T' : 'U',
            ) );

            if ( is_wp_error( $data ) ) {
                return $data;
            }

            foreach ( (array) ( $data['objetos'] ?? array() ) as $object ) {
                if ( is_array( $object ) && ! empty( $object['codObjeto'] ) ) {
                    $objects[ strtoupper( (string) $object['codObjeto'] ) ] = $object;
                }
            }
        }

        return $objects;
    }


    /**
     * Call the API with a bearer token, renewing it once if it was refused.
     *
     * @since 3.4.0
     * @param string $method HTTP method.
     * @param string $path Path below the host.
     * @param array $query Query arguments.
     * @param array|null $body JSON body.
     * @return array|WP_Error Decoded answer.
     */
    public function request( $method, $path, $query = array(), $body = null ) {
        if ( ! $this->has_credentials() ) {
            return new WP_Error( 'hubgo_correios_credentials', __( 'No Correios API credentials were found. Fill them in on a Correios plugin or on the HubGo Correios card.', 'hubgo' ) );
        }

        $response = null;

        foreach ( array( false, true ) as $renew ) {
            $token = $this->get_token( $renew );

            if ( is_wp_error( $token ) ) {
                return $token;
            }

            // SRO reads `codigosObjetos` as a plain comma list.
            $url = add_query_arg( array_map( array( __CLASS__, 'encode_query_value' ), $query ), $this->get_host() . ltrim( $path, '/' ) );
            $args = array(
                'method'  => $method,
                'timeout' => 20,
                'headers' => array(
                    'Authorization' => 'Bearer ' . $token,
                    'Accept'        => 'application/json',
                    'Content-Type'  => 'application/json',
                ),
            );

            if ( null !== $body ) {
                $args['body'] = wp_json_encode( $body );
            }

            $response = wp_remote_request( $url, $args );

            if ( is_wp_error( $response ) ) {
                return $response;
            }

            $status = (int) wp_remote_retrieve_response_code( $response );

            if ( ! in_array( $status, array( 401, 403 ), true ) ) {
                break;
            }
        }

        $status = (int) wp_remote_retrieve_response_code( $response );
        $data = json_decode( (string) wp_remote_retrieve_body( $response ), true );

        if ( $status < 200 || $status >= 300 ) {
            return new WP_Error( 'hubgo_correios_http', self::error_message( $data, $status ), array( 'status' => $status ) );
        }

        return is_array( $data ) ? $data : array();
    }


    /**
     * Card token, from the cache or freshly issued.
     *
     * @since 3.4.0
     * @param bool $renew Whether to discard the cached token.
     * @return string|WP_Error
     */
    public function get_token( $renew = false ) {
        $key = 'hubgo_correios_token_' . md5( $this->credentials['username'] . '|' . $this->credentials['posting_card'] . '|' . $this->get_environment() );

        if ( $renew ) {
            delete_transient( $key );
        } else {
            $cached = get_transient( $key );

            if ( is_string( $cached ) && '' !== $cached ) {
                return $cached;
            }
        }

        $response = wp_remote_post( $this->get_host() . 'token/v1/autentica/cartaopostagem', array(
            'timeout' => 20,
            'headers' => array(
                'Authorization' => 'Basic ' . base64_encode( $this->credentials['username'] . ':' . $this->credentials['access_code'] ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- HTTP Basic authentication.
                'Accept'        => 'application/json',
                'Content-Type'  => 'application/json',
            ),
            'body'    => wp_json_encode( array( 'numero' => (string) $this->credentials['posting_card'] ) ),
        ) );

        if ( is_wp_error( $response ) ) {
            return $response;
        }

        $status = (int) wp_remote_retrieve_response_code( $response );
        $data = json_decode( (string) wp_remote_retrieve_body( $response ), true );

        if ( ! in_array( $status, array( 200, 201 ), true ) || empty( $data['token'] ) ) {
            return new WP_Error( 'hubgo_correios_token', sprintf(
                /* translators: %s: error returned by the Correios API. */
                __( 'The Correios API refused the credentials: %s', 'hubgo' ),
                self::error_message( $data, $status )
            ) );
        }

        // Kept until half an hour before Correios expires it (tokens last a day).
        $expires = ! empty( $data['expiraEm'] ) ? strtotime( (string) $data['expiraEm'] ) : false;
        $ttl = $expires ? $expires - time() - 30 * MINUTE_IN_SECONDS : 6 * HOUR_IN_SECONDS;

        set_transient( $key, (string) $data['token'], max( 5 * MINUTE_IN_SECONDS, min( $ttl, DAY_IN_SECONDS ) ) );

        return (string) $data['token'];
    }


    /**
     * Encode a query value, keeping commas literal.
     *
     * @since 3.4.0
     * @param mixed $value Value.
     * @return string
     */
    private static function encode_query_value( $value ) {
        return str_replace( '%2C', ',', rawurlencode( (string) $value ) );
    }


    /**
     * Readable message out of a Correios error answer.
     *
     * @since 3.4.0
     * @param mixed $data Decoded answer.
     * @param int $status HTTP status.
     * @return string
     */
    private static function error_message( $data, $status ) {
        if ( is_array( $data ) ) {
            foreach ( array( 'msgs', 'mensagem', 'message', 'causa' ) as $key ) {
                if ( ! empty( $data[ $key ] ) ) {
                    $message = is_array( $data[ $key ] ) ? implode( ' ', array_map( 'strval', $data[ $key ] ) ) : (string) $data[ $key ];

                    return sanitize_text_field( $message );
                }
            }
        }

        return sprintf(
            /* translators: %d: HTTP status code. */
            __( 'HTTP %d', 'hubgo' ),
            (int) $status
        );
    }


    /**
     * Host of the environment in use.
     *
     * @since 3.4.0
     * @return string
     */
    private function get_host() {
        return self::HOSTS[ $this->get_environment() ];
    }


    /**
     * Environment in use.
     *
     * @since 3.4.0
     * @return string `production` or `staging`.
     */
    private function get_environment() {
        return 'staging' === ( $this->credentials['environment'] ?? '' ) ? 'staging' : 'production';
    }


    /**
     * Find the credentials to use.
     *
     * @since 3.4.0
     * @return array{source:string,label:string,username:string,access_code:string,posting_card:string,environment:string}|array
     */
    public static function get_credentials() {
        $candidates = array();

        if ( Correios::claudio_active() ) {
            $options = get_option( 'woocommerce_correios-integration_settings', array() );
            $options = is_array( $options ) ? $options : array();

            $candidates[] = array(
                'source'       => 'woocommerce-correios',
                'label'        => 'Correios for WooCommerce',
                'username'     => (string) ( $options['cws_username'] ?? '' ),
                'access_code'  => (string) ( $options['cws_access_code'] ?? '' ),
                'posting_card' => (string) ( $options['cws_posting_card'] ?? '' ),
                'environment'  => 'staging' === ( $options['cws_environment'] ?? '' ) ? 'staging' : 'production',
            );
        }

        if ( Correios::virtuaria_active() ) {
            $options = get_option( 'virtuaria_correios_settings', array() );
            $options = is_array( $options ) ? $options : array();

            if ( empty( $options['easy_mode'] ) || 'no' === $options['easy_mode'] ) {
                $candidates[] = array(
                    'source'       => 'virtuaria-correios',
                    'label'        => 'Virtuaria Correios',
                    'username'     => (string) ( $options['username'] ?? '' ),
                    'access_code'  => (string) ( $options['password'] ?? '' ),
                    'posting_card' => (string) ( $options['post_card'] ?? '' ),
                    'environment'  => 'production' === ( $options['enviroment'] ?? '' ) ? 'production' : 'staging',
                );
            }
        }

        if ( Correios::infixs_active() ) {
            $options = get_option( 'infixs_correios_automatico_settings', array() );
            $auth = is_array( $options ) && isset( $options['auth'] ) && is_array( $options['auth'] ) ? $options['auth'] : array();

            if ( ! empty( $auth['active'] ) && 'no' !== $auth['active'] ) {
                $candidates[] = array(
                    'source'       => 'infixs-correios-automatico',
                    'label'        => 'Correios Automático',
                    'username'     => (string) ( $auth['user_name'] ?? '' ),
                    'access_code'  => (string) ( $auth['access_code'] ?? '' ),
                    'posting_card' => (string) ( $auth['postcard'] ?? '' ),
                    'environment'  => 'production' === ( $auth['environment'] ?? 'production' ) ? 'production' : 'staging',
                );
            }
        }

        $candidates[] = array(
            'source'       => 'hubgo',
            'label'        => 'HubGo',
            'username'     => (string) Settings::get_setting( 'correios_api_username', '' ),
            'access_code'  => (string) Settings::get_setting( 'correios_api_access_code', '' ),
            'posting_card' => (string) Settings::get_setting( 'correios_api_posting_card', '' ),
            'environment'  => 'staging' === Settings::get_setting( 'correios_api_environment', 'production' ) ? 'staging' : 'production',
        );

        foreach ( $candidates as $candidate ) {
            $candidate = array_map( 'trim', $candidate );

            if ( '' !== $candidate['username'] && '' !== $candidate['access_code'] && '' !== $candidate['posting_card'] ) {
                /**
                 * Filter the Correios API credentials HubGo uses.
                 *
                 * @since 3.4.0
                 * @param array $candidate Credentials (source, label, username, access_code, posting_card, environment).
                 */
                return (array) apply_filters( 'Hubgo/Correios/Credentials', $candidate );
            }
        }

        return (array) apply_filters( 'Hubgo/Correios/Credentials', array() );
    }
}
