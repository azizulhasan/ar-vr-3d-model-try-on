<?php
/**
 * AR-204: the deactivation form sends nothing without a press on "Send", only the answer without
 * the ticked box, and the usage-data texts say what is really sent. No request leaves the computer.
 *
 * @package AR_TRY_ON
 */

use AR_TRY_ON\AR_TRY_ON_Deactivation;
use AR_TRY_ON\AR_TRY_ON_Lib_AtlasAiDev;
use PHPUnit\Framework\TestCase;

class DeactivationTest extends TestCase {

	const SLUG = 'ar-vr-3d-model-try-on';

	private $sent = array();
	private $user;
	private $die;

	protected function setUp(): void {
		$name       = 'ar204_' . wp_generate_password( 8, false );
		$this->user = wp_insert_user( array( 'user_login' => $name, 'user_pass' => wp_generate_password(), 'user_email' => $name . '@example.test', 'first_name' => 'Ada', 'last_name' => 'Example', 'role' => 'administrator' ) );
		wp_set_current_user( $this->user );
		add_filter( 'pre_http_request', array( $this, 'http' ), 10, 3 );
		add_filter( 'wp_doing_ajax', '__return_true' );
		$this->die = function () {
			return function () {
				throw new RuntimeException( 'died' );
			};
		};
		add_filter( 'wp_die_ajax_handler', $this->die );
	}

	protected function tearDown(): void {
		remove_filter( 'pre_http_request', array( $this, 'http' ), 10 );
		remove_filter( 'wp_doing_ajax', '__return_true' );
		remove_filter( 'wp_die_ajax_handler', $this->die );
		$_POST    = array();
		$_REQUEST = array();
		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user( $this->user );
		wp_set_current_user( 0 );
	}

	public function http( $pre, $args, $url ) {
		$this->sent[] = array( 'url' => $url ) + $args;
		return array( 'headers' => array(), 'body' => '203.0.113.7', 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => null );
	}

	/** Runs a wp_ajax action the way admin-ajax.php does and returns its JSON (null: no answer). */
	private function ajax( $action, array $post, $nonce ) {
		$_POST    = wp_slash( $post + array( '_ajax_nonce' => $nonce, '_wpnonce' => $nonce ) );
		$_REQUEST = $_POST;
		ob_start();
		try {
			do_action( 'wp_ajax_' . $action );
		} catch ( RuntimeException $e ) {
			unset( $e );
		}
		return json_decode( ob_get_clean(), true );
	}

	private function answer( array $post ) {
		return $this->ajax( AR_TRY_ON_Deactivation::ACTION, $post, wp_create_nonce( AR_TRY_ON_Deactivation::ACTION ) );
	}

	/** Everything that could tell who or where the person is. */
	private function assertAnonymous( array $request ) {
		$all  = wp_json_encode( $request, JSON_UNESCAPED_SLASHES );
		$user = wp_get_current_user();
		foreach ( array( $user->user_email, 'Ada', 'Example', $user->display_name, get_option( 'admin_email' ), home_url(), wp_parse_url( home_url(), PHP_URL_HOST ), md5( esc_url( home_url() ) ), '203.0.113.7' ) as $secret ) {
			$this->assertStringNotContainsString( $secret, $all );
		}
	}

	public function test_the_old_form_and_its_requests_are_gone() {
		foreach ( array( 'no-comment', 'none', 'is-not-working' ) as $reason ) {
			$this->ajax( self::SLUG . '_submit-uninstall-reason', array( 'reason_id' => $reason, 'reason_info' => '' ), wp_create_nonce( self::SLUG . '_insight_action' ) );
		}
		$this->assertSame( array(), $this->sent, 'the library\'s handler still sends' );
		$this->assertFalse( has_action( 'wp_ajax_' . self::SLUG . '_submit-support-ticket' ) );
		foreach ( $GLOBALS['wp_filter']['admin_footer']->callbacks ?? array() as $callbacks ) {
			foreach ( $callbacks as $callback ) {
				$this->assertNotSame( 'deactivate_scripts', is_array( $callback['function'] ) ? $callback['function'][1] : '' );
			}
		}
	}

	public function test_an_answer_goes_alone_without_the_ticked_box() {
		$answer = $this->answer( array( 'reason' => 'is-not-working', 'note' => "It's  black" ) );
		$this->assertTrue( $answer['success'] );
		$this->assertCount( 1, $this->sent, 'one request, and no IP address lookup' );
		$body = $this->sent[0]['body'];
		$keys = array_keys( $body );
		sort( $keys );
		$this->assertSame( array( 'hash', 'plugin', 'reason_id', 'reason_info', 'url', 'version' ), $keys );
		$this->assertSame( 'is-not-working', $body['reason_id'] );
		$this->assertStringContainsString( "It's", $body['reason_info'] );
		$this->assertSame( '', $body['url'] );
		$this->assertAnonymous( $this->sent[0] );
	}

	public function test_anonymous_answers_cannot_be_linked_or_overwrite_each_other() {
		$this->answer( array( 'reason' => 'debugging' ) );
		$this->answer( array( 'reason' => 'debugging' ) );
		$this->assertNotSame( $this->sent[0]['body']['hash'], $this->sent[1]['body']['hash'] );
	}

	public function test_contact_details_go_only_with_the_ticked_box() {
		foreach ( array( '0', '', 'on' ) as $not_ticked ) {
			$this->answer( array( 'reason' => 'other', 'contact' => $not_ticked ) );
			$this->assertAnonymous( end( $this->sent ) );
		}
		$this->answer( array( 'reason' => 'other', 'contact' => '1' ) );
		$body = end( $this->sent )['body'];
		$this->assertSame( wp_get_current_user()->user_email, $body['admin_email'] );
		$this->assertSame( 'Ada', $body['first_name'] );
		$this->assertSame( home_url(), $body['url'] );
		$keys = array_keys( $body );
		sort( $keys );
		$this->assertSame( array( 'admin_email', 'first_name', 'hash', 'last_name', 'php_version', 'plugin', 'reason_id', 'reason_info', 'url', 'version', 'wp_version' ), $keys, 'nothing the form does not name' );
	}

	public function test_unknown_reason_wrong_nonce_and_other_users_send_nothing() {
		$this->assertFalse( $this->answer( array( 'reason' => 'no-comment' ) )['success'] );
		$this->assertFalse( $this->answer( array() )['success'] );
		$this->ajax( AR_TRY_ON_Deactivation::ACTION, array( 'reason' => 'other' ), 'wrong' );
		( new WP_User( $this->user ) )->set_role( 'editor' );
		wp_set_current_user( 0 );
		wp_set_current_user( $this->user );
		$this->assertFalse( $this->answer( array( 'reason' => 'other' ) )['success'] );
		$this->assertSame( array(), $this->sent );
	}

	public function test_a_long_note_is_cut() {
		$this->answer( array( 'reason' => 'other', 'note' => str_repeat( 'é', 5000 ) ) );
		$this->assertSame( AR_TRY_ON_Deactivation::MAX_NOTE, mb_strlen( $this->sent[0]['body']['reason_info'] ) );
	}

	public function test_the_form_starts_unticked_and_has_no_inline_code() {
		ob_start();
		AR_TRY_ON_Deactivation::render();
		$html = ob_get_clean();
		$this->assertStringNotContainsString( ' checked', $html );
		$this->assertStringNotContainsString( '<script', $html );
		$this->assertStringNotContainsString( '<style', $html );
		$this->assertStringContainsString( 'Skip and deactivate', $html );
		$this->assertSame( count( AR_TRY_ON_Deactivation::reasons() ), substr_count( $html, 'type="radio"' ) );
	}

	public function test_the_usage_data_text_names_what_is_sent() {
		$text = implode( ' ', AR_TRY_ON_Lib_AtlasAiDev::instance()->get_data_collection_description() );
		foreach ( array( 'list of installed plugins', 'IP address', 'email', 'theme', 'language' ) as $word ) {
			$this->assertStringContainsString( $word, $text );
		}
		$this->assertStringNotContainsString( 'Number of', $text );
		foreach ( array( 'admin/js/atlas-ar-dashboard.js', 'admin/js/atlas-ar-map.js', 'readme.txt' ) as $file ) {
			$source = file_get_contents( dirname( __DIR__ ) . '/' . $file );
			$this->assertStringContainsString( 'icanhazip.com', $source, $file );
			$this->assertMatchesRegularExpression( '/list of (installed )?plugins/', $source, $file );
		}
	}
}
