<?php
/**
 * In-memory doubles of the WooCommerce order classes.
 *
 * They keep meta, status, notes and save calls in plain properties, so a test
 * can assert on what the code under test wrote without a database. Meta follows
 * the WooCommerce contract the code relies on: `get_meta( $key, true )` returns
 * the first value or an empty string, `get_meta( $key, false )` returns the
 * `WC_Meta_Data`-like objects (`->key`, `->value`) of every row.
 *
 * @since 3.4.0
 */

// phpcs:disable

if ( ! class_exists( 'WC_Abstract_Order' ) ) {
    class WC_Abstract_Order {

        /** @var int */
        protected $id = 0;

        /** @var string Status without `wc-`. */
        protected $status = 'processing';

        /** @var array<int,object> Meta rows. */
        protected $meta = array();

        /** @var int How many times save() ran. */
        public $saves = 0;

        public function __construct( $id = 0, $status = 'processing', array $meta = array() ) {
            $this->id = (int) $id;
            $this->status = (string) $status;

            foreach ( $meta as $key => $value ) {
                $this->add_meta_data( $key, $value );
            }
        }

        public function get_id() {
            return $this->id;
        }

        public function get_status() {
            return $this->status;
        }

        public function has_status( $status ) {
            return in_array( $this->status, (array) $status, true );
        }

        public function get_meta( $key = '', $single = true ) {
            $rows = array_values( array_filter( $this->meta, function ( $row ) use ( $key ) {
                return $row->key === $key;
            } ) );

            if ( $single ) {
                return $rows ? $rows[0]->value : '';
            }

            return $rows;
        }

        public function add_meta_data( $key, $value, $unique = false ) {
            if ( $unique ) {
                $this->delete_meta_data( $key );
            }

            $this->meta[] = (object) array( 'key' => $key, 'value' => $value );
        }

        public function update_meta_data( $key, $value ) {
            $this->delete_meta_data( $key );
            $this->add_meta_data( $key, $value );
        }

        public function delete_meta_data( $key ) {
            $this->meta = array_values( array_filter( $this->meta, function ( $row ) use ( $key ) {
                return $row->key !== $key;
            } ) );
        }

        public function save() {
            $this->saves++;

            return $this->id;
        }
    }
}

if ( ! class_exists( 'WC_Order' ) ) {
    class WC_Order extends WC_Abstract_Order {

        /** @var array<int,string> Order notes added. */
        public $notes = array();

        /** @var array<int,array{from:string,to:string,note:string}> Status changes made. */
        public $status_changes = array();

        public function update_status( $new_status, $note = '', $manual = false ) {
            $new_status = 0 === strpos( $new_status, 'wc-' ) ? substr( $new_status, 3 ) : $new_status;

            $this->status_changes[] = array( 'from' => $this->status, 'to' => $new_status, 'note' => $note );
            $this->status = $new_status;

            if ( '' !== $note ) {
                $this->notes[] = $note;
            }

            $this->save();

            return true;
        }

        public function add_order_note( $note, $is_customer_note = 0, $added_by_user = false ) {
            $this->notes[] = (string) $note;

            return count( $this->notes );
        }
    }
}

if ( ! class_exists( 'WC_Shipping_Rate' ) ) {
    class WC_Shipping_Rate {

        /** @var array */
        private $meta_data;

        public function __construct( array $meta_data = array() ) {
            $this->meta_data = $meta_data;
        }

        public function get_meta_data() {
            return $this->meta_data;
        }
    }
}
