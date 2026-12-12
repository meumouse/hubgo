<?php
/**
 * Minimal doubles of the WordPress core classes HubGo type-hints against.
 *
 * Only the surface the code under test touches is implemented.
 *
 * @since 3.4.0
 */

// phpcs:disable

if ( ! class_exists( 'WP_Error' ) ) {
    class WP_Error {

        /** @var string */
        public $code;

        /** @var string */
        public $message;

        /** @var mixed */
        public $data;

        public function __construct( $code = '', $message = '', $data = '' ) {
            $this->code = (string) $code;
            $this->message = (string) $message;
            $this->data = $data;
        }

        public function get_error_code() {
            return $this->code;
        }

        public function get_error_message() {
            return $this->message;
        }

        public function get_error_data() {
            return $this->data;
        }
    }
}

if ( ! class_exists( 'WP_REST_Request' ) ) {
    class WP_REST_Request {

        /** @var array */
        private $params = array();

        /** @var array Header name (lowercase) => value. */
        private $headers = array();

        /** @var string */
        private $body = '';

        public function __construct( $method = 'POST', $route = '' ) {}

        public function set_param( $key, $value ) {
            $this->params[ $key ] = $value;
        }

        public function get_param( $key ) {
            return $this->params[ $key ] ?? null;
        }

        public function set_header( $key, $value ) {
            $this->headers[ strtolower( str_replace( '-', '_', $key ) ) ] = $value;
        }

        public function get_header( $key ) {
            return $this->headers[ strtolower( str_replace( '-', '_', $key ) ) ] ?? null;
        }

        public function set_body( $body ) {
            $this->body = (string) $body;
        }

        public function get_body() {
            return $this->body;
        }
    }
}
