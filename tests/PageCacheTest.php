<?php
/**
 * AR-211: visitors keep a cached page with the old settings or the old tracker addresses, unless the
 * page cache is cleared when they change. Integration tests on a local site (tests/bootstrap.php).
 *
 * @package AR_TRY_ON
 */

use AR_TRY_ON\AR_TRY_ON_Library;
use AR_TRY_ON\AR_TRY_ON_Page_Cache;
use AR_TRY_ON\AR_TRY_ON_Product;
use AR_TRY_ON\AR_TRY_ON_Settings;
use AR_TRY_ON\AR_TRY_ON_Tracker_Files;
use PHPUnit\Framework\TestCase;

final class PageCacheTest extends TestCase {

	private $settings;
	private $tracker;
	private $cleared = 0;

	protected function setUp(): void {
		$this->settings = get_option( AR_TRY_ON_Settings::OPTION );
		$this->tracker  = get_option( AR_TRY_ON_Tracker_Files::OPTION );
		update_option( AR_TRY_ON_Tracker_Files::OPTION, array( 'local' => false, 'cdn' => true ) );
		AR_TRY_ON_Settings::update( array( 'cards' => array( 'button_text' => 'AR-211 before' ) ) );
		AR_TRY_ON_Page_Cache::clear_if_changed(); // what setUp itself changed
		// LiteSpeed, WP Fastest Cache … stand for every caching plugin: the call is an action.
		add_action( 'litespeed_purge_all', array( $this, 'purged' ) );
	}

	protected function tearDown(): void {
		remove_action( 'litespeed_purge_all', array( $this, 'purged' ) );
		remove_all_filters( 'atlas_ar_clear_page_cache' );
		false === $this->settings ? delete_option( AR_TRY_ON_Settings::OPTION ) : update_option( AR_TRY_ON_Settings::OPTION, $this->settings );
		false === $this->tracker ? delete_option( AR_TRY_ON_Tracker_Files::OPTION ) : update_option( AR_TRY_ON_Tracker_Files::OPTION, $this->tracker );
		AR_TRY_ON_Page_Cache::clear_if_changed();
	}

	public function purged() {
		++$this->cleared;
	}

	/** The end of the request. */
	private function cleared() {
		AR_TRY_ON_Page_Cache::clear_if_changed();
		return $this->cleared;
	}

	public function test_runs_at_the_end_of_the_request_before_the_output_is_sent() {
		$this->assertSame( -10, has_action( 'shutdown', array( AR_TRY_ON_Page_Cache::class, 'clear_if_changed' ) ), 'LiteSpeed Cache sends its headers at 0' );
	}

	public function test_the_tracker_on_this_site_clears_the_cache() {
		AR_TRY_ON_Tracker_Files::use_local();
		$this->assertSame( 1, $this->cleared() );
	}

	public function test_a_changed_setting_clears_the_cache() {
		AR_TRY_ON_Settings::update( array( 'cards' => array( 'button_text' => 'AR-211 after' ) ) );
		$this->assertSame( 1, $this->cleared() );
	}

	public function test_the_first_save_and_the_reset_clear_the_cache() {
		AR_TRY_ON_Settings::reset();
		$this->assertSame( 1, $this->cleared() );
		AR_TRY_ON_Settings::update( array( 'cards' => array( 'button_text' => 'AR-211 first' ) ) );
		$this->assertSame( 2, $this->cleared() );
	}

	public function test_nothing_changed_clears_nothing() {
		AR_TRY_ON_Settings::update( array( 'cards' => array( 'button_text' => 'AR-211 before' ) ) );
		update_option( AR_TRY_ON_Tracker_Files::OPTION, array( 'local' => false, 'cdn' => true ) );
		update_option( 'blogdescription', get_option( 'blogdescription' ) );
		$this->assertSame( 0, $this->cleared() );
	}

	public function test_the_first_look_at_the_tracker_clears_nothing() {
		delete_option( AR_TRY_ON_Tracker_Files::OPTION );
		AR_TRY_ON_Tracker_Files::init();
		$this->assertSame( 0, $this->cleared(), 'the shop keeps what it had: its pages are the same' );
	}

	public function test_a_products_3d_data_and_its_models_files_clear_the_cache() {
		$product = wp_insert_post( array( 'post_type' => 'product', 'post_title' => 'AR-211 product', 'post_status' => 'publish' ) );
		$model   = wp_insert_post( array( 'post_type' => AR_TRY_ON_Library::POST_TYPE, 'post_title' => 'AR-211 model', 'post_status' => 'publish' ) );
		try {
			AR_TRY_ON_Product::update( $product, array() );
			$this->cleared();
			$this->cleared = 0;

			AR_TRY_ON_Product::update( $product, array( 'model_id' => $model ) );
			$this->assertSame( 1, $this->cleared(), 'the model is shown now' );
			AR_TRY_ON_Product::update( $product, array( 'model_id' => $model ) );
			update_post_meta( $product, '_price', '5' );
			update_post_meta( $model, '_atlas_ar_health', array( 'stamp' => 1 ) );
			$this->assertSame( 1, $this->cleared(), 'the same again, another plugin and our own notes: nothing a shopper sees' );
			update_post_meta( $model, AR_TRY_ON_Library::FILES_META, array( 'glb' => array( 'size' => 1 ) ) );
			$this->assertSame( 2, $this->cleared(), 'the model has another file' );
			AR_TRY_ON_Product::update( $product, array( 'model_id' => 0 ) );
			$this->assertSame( 3, $this->cleared(), 'no model any more' );
		} finally {
			wp_delete_post( $product, true );
			wp_delete_post( $model, true );
		}
	}

	public function test_many_changes_in_one_request_clear_once() {
		AR_TRY_ON_Tracker_Files::use_local();
		AR_TRY_ON_Settings::update( array( 'cards' => array( 'button_text' => 'AR-211 a' ) ) );
		AR_TRY_ON_Settings::update( array( 'cards' => array( 'button_text' => 'AR-211 b' ) ) );
		$this->assertSame( 1, $this->cleared() );
		$this->assertSame( 1, $this->cleared(), 'and not again' );
	}

	public function test_a_site_can_switch_it_off() {
		add_filter( 'atlas_ar_clear_page_cache', '__return_false' );
		AR_TRY_ON_Tracker_Files::use_local();
		$this->assertSame( 0, $this->cleared() );
	}

	public function test_an_error_in_a_caching_plugin_does_not_break_the_request() {
		$break = function () {
			throw new RuntimeException( 'caching plugin' );
		};
		add_action( 'litespeed_purge_all', $break, 20 );
		$next = 0;
		$also = function () use ( &$next ) {
			++$next;
		};
		add_action( 'breeze_clear_all_cache', $also );
		AR_TRY_ON_Tracker_Files::use_local();
		$this->assertSame( 1, $this->cleared() );
		remove_action( 'litespeed_purge_all', $break, 20 );
		remove_action( 'breeze_clear_all_cache', $also );
		$this->assertSame( 1, $next, 'the other caches are still cleared' );
	}
}
