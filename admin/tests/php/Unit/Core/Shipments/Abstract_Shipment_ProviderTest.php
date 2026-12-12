<?php

namespace MeuMouse\Hubgo\Tests\Unit\Core\Shipments;

use MeuMouse\Hubgo\Core\Shipments\Abstract_Shipment_Provider;
use MeuMouse\Hubgo\Tests\TestCase;
use WP_Error;
use WP_REST_Request;

/**
 * HubGo's own webhook secret: generation, rotation and authentication.
 *
 * @covers \MeuMouse\Hubgo\Core\Shipments\Abstract_Shipment_Provider
 */
class Abstract_Shipment_ProviderTest extends TestCase {

    private function provider( $slug = 'acme' ) {
        return new class( $slug ) extends Abstract_Shipment_Provider {

            private $slug;

            public function __construct( $slug ) {
                $this->slug = $slug;
            }

            public function get_slug() {
                return $this->slug;
            }

            public function get_label() {
                return 'Acme';
            }

            public function is_active() {
                return true;
            }
        };
    }

    public function test_secret_is_generated_once_and_kept_per_provider() {
        $acme = $this->provider( 'acme' );
        $other = $this->provider( 'other' );

        $secret = $acme->get_webhook_secret();

        $this->assertSame( 40, strlen( $secret ) );
        $this->assertSame( $secret, $acme->get_webhook_secret() );
        $this->assertNotSame( $secret, $other->get_webhook_secret() );
        $this->assertSame( $secret, $this->options[ Abstract_Shipment_Provider::SECRETS_OPTION ]['acme'] );
    }

    public function test_rotation_invalidates_the_old_secret() {
        $provider = $this->provider();
        $old = $provider->get_webhook_secret();
        $new = $provider->rotate_webhook_secret();

        $this->assertNotSame( $old, $new );

        $request = new WP_REST_Request();
        $request->set_param( Abstract_Shipment_Provider::URL_SECRET_ARG, $old );

        $this->assertInstanceOf( WP_Error::class, $provider->verify_webhook( $request ) );
    }

    public function test_accepts_the_secret_in_the_url() {
        $provider = $this->provider();
        $request = new WP_REST_Request();
        $request->set_param( Abstract_Shipment_Provider::URL_SECRET_ARG, $provider->get_webhook_secret() );

        $this->assertTrue( $provider->verify_webhook( $request ) );
    }

    public function test_accepts_the_secret_in_the_header() {
        $provider = $this->provider();
        $request = new WP_REST_Request();
        $request->set_header( Abstract_Shipment_Provider::SECRET_HEADER, $provider->get_webhook_secret() );

        $this->assertTrue( $provider->verify_webhook( $request ) );
    }

    public function test_rejects_a_wrong_or_missing_secret() {
        $provider = $this->provider();
        $provider->get_webhook_secret();

        $wrong = new WP_REST_Request();
        $wrong->set_param( Abstract_Shipment_Provider::URL_SECRET_ARG, 'guess' );

        foreach ( array( $wrong, new WP_REST_Request() ) as $request ) {
            $result = $provider->verify_webhook( $request );

            $this->assertInstanceOf( WP_Error::class, $result );
            $this->assertSame( 'hubgo_webhook_unauthorized', $result->get_error_code() );
            $this->assertSame( 401, $result->get_error_data()['status'] );
        }
    }

    public function test_an_empty_secret_never_authenticates() {
        // A corrupted option must not turn "no secret" into "any empty token passes".
        $this->options[ Abstract_Shipment_Provider::SECRETS_OPTION ] = array( 'acme' => '' );

        $request = new WP_REST_Request();
        $request->set_param( Abstract_Shipment_Provider::URL_SECRET_ARG, '' );

        $this->assertInstanceOf( WP_Error::class, $this->provider()->verify_webhook( $request ) );
    }
}
