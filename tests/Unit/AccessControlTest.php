<?php
/**
 * Regression tests for the broken-access-control fixes reported against 1.2.12:
 * - GET meetings/payment/payment-method must not return the raw integration settings (secrets).
 * - CreateBooking must not let a host book into another host's meeting, must take host_id from
 *   the meeting record, must allowlist the status and must not return the site-wide booking list.
 * - updateBulkStatus / DeleteBooking must scope the returned list from the session (host-table id).
 * - getPreBookingsData must only list a host's own meetings.
 */

use HydraBooking\Admin\Controller\BookingController;
use HydraBooking\Admin\Controller\MeetingController;
use PHPUnit\Framework\TestCase;

// Minimal WordPress fakes used by the controllers under test (guarded: other tests may define them).
if ( ! function_exists( 'current_user_can' ) ) {
	function current_user_can( $capability ) {
		return ! empty( $GLOBALS['tfhb_test_caps'][ $capability ] );
	}
}
if ( ! function_exists( 'get_current_user_id' ) ) {
	function get_current_user_id() {
		return isset( $GLOBALS['tfhb_test_user_id'] ) ? (int) $GLOBALS['tfhb_test_user_id'] : 0;
	}
}
if ( ! function_exists( 'rest_ensure_response' ) ) {
	function rest_ensure_response( $response ) {
		return $response;
	}
}
if ( ! function_exists( 'sanitize_key' ) ) {
	function sanitize_key( $key ) {
		return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
	}
}
if ( ! function_exists( 'sanitize_email' ) ) {
	function sanitize_email( $email ) {
		return trim( (string) $email );
	}
}
if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		public $code;
		public $message;
		public $data;
		public function __construct( $code = '', $message = '', $data = '' ) {
			$this->code    = $code;
			$this->message = $message;
			$this->data    = $data;
		}
		public function get_error_code() {
			return $this->code;
		}
		public function get_error_data() {
			return $this->data;
		}
	}
}

/**
 * Serves a fixed body for php://input so controllers that read the raw JSON request can be driven.
 */
class Tfhb_Test_Php_Input_Stream {
	public static $body = '';
	public $context;
	private $position = 0;

	public function stream_open( $path, $mode, $options, &$opened_path ) {
		return 'php://input' === $path;
	}
	public function stream_read( $count ) {
		$chunk           = substr( self::$body, $this->position, $count );
		$this->position += strlen( $chunk );
		return $chunk;
	}
	public function stream_eof() {
		return $this->position >= strlen( self::$body );
	}
	public function stream_stat() {
		return array();
	}
}

class AccessControlTest extends TestCase {

	const HOST_A_USER = 10;
	const HOST_B_USER = 20;
	const ADMIN_USER  = 1;

	protected function setUp(): void {
		Tfhb_Test_Store::reset();
		$GLOBALS['tfhb_test_caps']    = array();
		$GLOBALS['tfhb_test_user_id'] = 0;

		// Host-table ids (1, 2) intentionally differ from WordPress user ids (10, 20).
		Tfhb_Test_Store::$hosts[1] = (object) array( 'id' => 1, 'user_id' => self::HOST_A_USER );
		Tfhb_Test_Store::$hosts[2] = (object) array( 'id' => 2, 'user_id' => self::HOST_B_USER );

		Tfhb_Test_Store::$meetings[100] = (object) array( 'id' => 100, 'host_id' => 1, 'title' => 'Host A meeting' );
		Tfhb_Test_Store::$meetings[200] = (object) array( 'id' => 200, 'host_id' => 2, 'title' => 'Host B meeting' );
	}

	protected function tearDown(): void {
		$GLOBALS['tfhb_test_caps']    = array();
		$GLOBALS['tfhb_test_user_id'] = 0;
	}

	private function act_as_host( $user_id ) {
		$GLOBALS['tfhb_test_user_id'] = $user_id;
		$GLOBALS['tfhb_test_caps']    = array( 'tfhb_manage_booking' => true, 'tfhb_manage_meetings' => true );
	}

	private function act_as_admin() {
		$GLOBALS['tfhb_test_user_id'] = self::ADMIN_USER;
		$GLOBALS['tfhb_test_caps']    = array( 'manage_options' => true );
	}

	private function with_request_body( array $body, callable $call ) {
		Tfhb_Test_Php_Input_Stream::$body = json_encode( $body );
		stream_wrapper_unregister( 'php' );
		stream_wrapper_register( 'php', 'Tfhb_Test_Php_Input_Stream' );
		try {
			return $call();
		} finally {
			stream_wrapper_restore( 'php' );
		}
	}

	private function booking_request( $meeting_id, array $extra = array() ) {
		return array_merge(
			array(
				'meeting'   => $meeting_id,
				'host'      => '',
				'name'      => 'Jane Doe',
				'email'     => 'jane@example.com',
				'time_zone' => 'UTC',
				'date'      => '2030-01-15',
				'time'      => array(
					'host_date'  => '2030-01-15',
					'host_start' => '10:00 AM',
					'host_end'   => '10:30 AM',
				),
				'status'    => 'pending',
			),
			$extra
		);
	}

	private function create_booking( array $body ) {
		$controller = new BookingController();
		return $this->with_request_body( $body, function () use ( $controller ) {
			return $controller->CreateBooking();
		} );
	}

	private function add_booking( $id, $host_id ) {
		Tfhb_Test_Store::$bookings[ $id ] = (object) array(
			'id'            => $id,
			'host_id'       => $host_id,
			'meeting_id'    => 1 === $host_id ? 100 : 200,
			'status'        => 'pending',
			'meeting_dates' => '2030-01-15',
			'start_time'    => '10:00 AM',
			'end_time'      => '10:30 AM',
		);
	}

	// ---- Payment-method route -------------------------------------------------------------

	public function test_payment_method_route_does_not_return_integration_secrets() {
		$GLOBALS['tfhb_test_options']['_tfhb_integration_settings'] = array(
			'paypal'      => array( 'status' => true, 'client_id' => 'CANARY_PAYPAL_CLIENT', 'secret_key' => 'CANARY_PAYPAL_SECRET' ),
			'stripe'      => array( 'status' => true, 'public_key' => 'pk_test_public', 'secret_key' => 'CANARY_STRIPE_SECRET' ),
			'zoom_meeting' => array( 'status' => true, 'app_secret' => 'CANARY_ZOOM_SECRET' ),
			'mailchimp'   => array( 'status' => true, 'key' => 'CANARY_MAILCHIMP_KEY' ),
			'telegram'    => array( 'status' => true, 'bot_token' => 'CANARY_TELEGRAM_TOKEN' ),
		);
		$this->act_as_host( self::HOST_A_USER );

		$response = ( new MeetingController() )->fetchMeetingsPaymentIntegration();

		$this->assertArrayNotHasKey( '_tfhb_integration_settings', $response );
		$this->assertStringNotContainsString( 'CANARY_', json_encode( $response ) );

		// The meeting editor still gets what it needs (false = enabled, matching the existing contract).
		$this->assertTrue( $response['status'] );
		$this->assertFalse( $response['integrations']['paypal'] );
		$this->assertFalse( $response['integrations']['stripe'] );
		$this->assertTrue( $response['integrations']['woo_payment'] );
		$this->assertArrayHasKey( 'currency_list', $response );
	}

	// ---- CreateBooking --------------------------------------------------------------------

	public function test_host_cannot_create_booking_in_another_hosts_meeting() {
		$this->act_as_host( self::HOST_A_USER );

		$response = $this->create_booking( $this->booking_request( 200, array( 'host' => 2 ) ) );

		$this->assertInstanceOf( 'WP_Error', $response );
		$this->assertSame( 'rest_forbidden', $response->get_error_code() );
		$this->assertSame( 403, $response->get_error_data()['status'] );
		$this->assertCount( 0, Tfhb_Test_Store::$bookings );
		$this->assertCount( 0, Tfhb_Test_Store::$attendees );
	}

	public function test_host_can_create_booking_in_own_meeting_and_host_id_comes_from_meeting() {
		$this->act_as_host( self::HOST_A_USER );

		// A forged 'host' value is ignored; host_id is taken from the meeting record.
		$response = $this->create_booking( $this->booking_request( 100, array( 'host' => 2 ) ) );

		$this->assertIsArray( $response );
		$this->assertTrue( $response['status'] );
		$this->assertCount( 1, Tfhb_Test_Store::$bookings );
		$booking = reset( Tfhb_Test_Store::$bookings );
		$this->assertSame( 1, $booking->host_id );
		$this->assertSame( 'pending', $booking->status );
		$attendee = reset( Tfhb_Test_Store::$attendees );
		$this->assertSame( 1, $attendee->host_id );
	}

	public function test_create_booking_response_does_not_include_site_wide_booking_list() {
		$this->add_booking( 50, 2 ); // another host's booking already on the site
		$this->act_as_host( self::HOST_A_USER );

		$response = $this->create_booking( $this->booking_request( 100 ) );

		$this->assertTrue( $response['status'] );
		$this->assertArrayNotHasKey( 'booking', $response );
	}

	public function test_admin_can_create_booking_in_any_meeting() {
		$this->act_as_admin();

		$response = $this->create_booking( $this->booking_request( 200, array( 'host' => 2 ) ) );

		$this->assertTrue( $response['status'] );
		$booking = reset( Tfhb_Test_Store::$bookings );
		$this->assertSame( 2, $booking->host_id );
	}

	public function test_host_cannot_move_own_booking_onto_another_hosts_meeting() {
		$this->add_booking( 5, 1 );
		$this->act_as_host( self::HOST_A_USER );

		$response = $this->create_booking( $this->booking_request( 200, array( 'id' => 5 ) ) );

		$this->assertInstanceOf( 'WP_Error', $response );
		$this->assertSame( 403, $response->get_error_data()['status'] );
		$this->assertSame( 100, Tfhb_Test_Store::$bookings[5]->meeting_id );
	}

	public function test_unknown_status_is_rejected() {
		$this->act_as_admin();

		$response = $this->create_booking( $this->booking_request( 100, array( 'status' => 'hacked' ) ) );

		$this->assertInstanceOf( 'WP_Error', $response );
		$this->assertSame( 400, $response->get_error_data()['status'] );
		$this->assertCount( 0, Tfhb_Test_Store::$bookings );
	}

	public function test_empty_status_falls_back_to_pending() {
		$this->act_as_admin();

		$response = $this->create_booking( $this->booking_request( 100, array( 'status' => '' ) ) );

		$this->assertTrue( $response['status'] );
		$booking = reset( Tfhb_Test_Store::$bookings );
		$this->assertSame( 'pending', $booking->status );
	}

	public function test_every_status_the_admin_forms_send_is_accepted() {
		$this->act_as_admin();
		foreach ( array( 'pending', 'confirmed', 'canceled', 'schedule' ) as $status ) {
			$response = $this->create_booking( $this->booking_request( 100, array( 'status' => $status ) ) );
			$this->assertIsArray( $response, $status );
			$this->assertTrue( $response['status'], $status );
		}
	}

	public function test_missing_meeting_is_rejected() {
		$this->act_as_admin();

		$response = $this->create_booking( $this->booking_request( 999 ) );

		$this->assertInstanceOf( 'WP_Error', $response );
		$this->assertSame( 400, $response->get_error_data()['status'] );
	}

	// ---- Bulk status / delete list scoping ------------------------------------------------

	public function test_bulk_status_returns_only_the_hosts_own_bookings() {
		$this->add_booking( 1, 1 );
		$this->add_booking( 2, 2 );
		$this->act_as_host( self::HOST_A_USER );

		// The list screen sends no 'host' value.
		$controller = new BookingController();
		$response   = $this->with_request_body(
			array( 'items' => array( 1, 2 ), 'status' => 'confirmed' ),
			function () use ( $controller ) {
				return $controller->updateBulkStatus();
			}
		);

		$this->assertTrue( $response['status'] );
		$this->assertSame( array( 1 ), array_map( function ( $b ) { return $b->id; }, $response['booking'] ) );
		// Only the host's own booking was changed.
		$this->assertSame( 'confirmed', Tfhb_Test_Store::$bookings[1]->status );
		$this->assertSame( 'pending', Tfhb_Test_Store::$bookings[2]->status );
	}

	public function test_bulk_status_admin_gets_every_booking() {
		$this->add_booking( 1, 1 );
		$this->add_booking( 2, 2 );
		$this->act_as_admin();

		$controller = new BookingController();
		$response   = $this->with_request_body(
			array( 'items' => array( 1, 2 ), 'status' => 'completed' ),
			function () use ( $controller ) {
				return $controller->updateBulkStatus();
			}
		);

		$this->assertCount( 2, $response['booking'] );
		$this->assertSame( 'completed', Tfhb_Test_Store::$bookings[2]->status );
	}

	public function test_bulk_status_rejects_unknown_status() {
		$this->add_booking( 1, 1 );
		$this->act_as_admin();

		$controller = new BookingController();
		$response   = $this->with_request_body(
			array( 'items' => array( 1 ), 'status' => 'hacked' ),
			function () use ( $controller ) {
				return $controller->updateBulkStatus();
			}
		);

		$this->assertInstanceOf( 'WP_Error', $response );
		$this->assertSame( 'pending', Tfhb_Test_Store::$bookings[1]->status );
	}

	public function test_delete_returns_only_the_hosts_own_bookings() {
		$this->add_booking( 1, 1 );
		$this->add_booking( 2, 1 );
		$this->add_booking( 3, 2 );
		$this->act_as_host( self::HOST_A_USER );

		$controller = new BookingController();
		$response   = $this->with_request_body(
			array( 'id' => 1 ),
			function () use ( $controller ) {
				return $controller->DeleteBooking();
			}
		);

		$this->assertTrue( $response['status'] );
		$this->assertSame( array( 2 ), array_map( function ( $b ) { return $b->id; }, $response['bookings'] ) );
	}

	// ---- Pre-booking meeting list ---------------------------------------------------------

	public function test_pre_booking_meeting_list_is_scoped_for_hosts() {
		$this->act_as_host( self::HOST_A_USER );
		$response = ( new BookingController() )->getPreBookingsData();
		$this->assertSame( array( '100' ), array_column( $response['meetings'], 'value' ) );
	}

	public function test_pre_booking_meeting_list_is_complete_for_admins() {
		$this->act_as_admin();
		$response = ( new BookingController() )->getPreBookingsData();
		$this->assertSame( array( '100', '200' ), array_column( $response['meetings'], 'value' ) );
	}
}
