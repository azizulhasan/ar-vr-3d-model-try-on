<?php
/**
 * AR-196: the try-on's face tracker: who gets it from where, the checked download, and no try-on
 * button without a tracker. Integration tests on a local site (tests/bootstrap.php). Nothing is
 * downloaded and the site's own tracker folder is not touched: the addresses are answered here and
 * uploads is a temporary folder.
 *
 * @package AR_TRY_ON
 */

use AR_TRY_ON\AR_TRY_ON_Cards;
use AR_TRY_ON\AR_TRY_ON_Library;
use AR_TRY_ON\AR_TRY_ON_Migration;
use AR_TRY_ON\AR_TRY_ON_Product;
use AR_TRY_ON\AR_TRY_ON_Settings;
use AR_TRY_ON\AR_TRY_ON_Tracker_Files;
use AR_TRY_ON\AR_TRY_ON_Viewer;
use PHPUnit\Framework\TestCase;

final class TrackerFilesTest extends TestCase {

	private $option;
	private $settings;
	private $posts = array();
	private $dir;
	private $asked = array();

	/** name => content of a small stand-in tracker */
	private $files = array(
		'wasm/a.js'  => 'console',
		'face.task'  => 'model model',
		'wasm/a.wasm' => "\0asm-binary",
	);

	/** what an address answers: null = the right file, a string = that body, WP_Error = no connection */
	private $answer = null;

	/** the code the shop's own server answers with after the rules are written */
	private $own_site = 200;

	protected function setUp(): void {
		$this->option   = get_option( AR_TRY_ON_Tracker_Files::OPTION );
		$this->settings = get_option( AR_TRY_ON_Settings::OPTION );
		$this->dir      = trailingslashit( get_temp_dir() ) . 'ar196-' . wp_generate_password( 8, false );
		wp_mkdir_p( $this->dir );
		add_filter( 'upload_dir', array( $this, 'uploads' ) );
		add_filter( 'atlas_ar_tracker_packs', array( $this, 'packs' ) );
		add_filter( 'pre_http_request', array( $this, 'http' ), 10, 3 );
		AR_TRY_ON_Settings::update( array( 'general' => array( 'post_types' => array( 'product' ) ), 'tryon' => array( 'enabled' => true ) ) );
	}

	protected function tearDown(): void {
		foreach ( $this->posts as $id ) {
			wp_delete_post( $id, true );
		}
		AR_TRY_ON_Tracker_Files::remove(); // the temporary folder: the filter is still on
		remove_filter( 'upload_dir', array( $this, 'uploads' ) );
		remove_filter( 'atlas_ar_tracker_packs', array( $this, 'packs' ) );
		remove_filter( 'pre_http_request', array( $this, 'http' ), 10 );
		@rmdir( $this->dir . '/' . AR_TRY_ON_Library::DIR ); // phpcs:ignore
		@rmdir( $this->dir ); // phpcs:ignore
		false === $this->settings ? delete_option( AR_TRY_ON_Settings::OPTION ) : update_option( AR_TRY_ON_Settings::OPTION, $this->settings );
		false === $this->option ? delete_option( AR_TRY_ON_Tracker_Files::OPTION ) : update_option( AR_TRY_ON_Tracker_Files::OPTION, $this->option );
		AR_TRY_ON_Settings::all();
		AR_TRY_ON_Cards::forget();
	}

	/* ------------------------------------------------------------------ helpers */

	public function uploads( $up ) {
		return array_merge( $up, array( 'basedir' => $this->dir, 'baseurl' => 'https://shop.test/uploads', 'path' => $this->dir, 'url' => 'https://shop.test/uploads' ) );
	}

	public function packs() {
		$out = array();
		foreach ( $this->files as $name => $body ) {
			$host         = 'face.task' === $name ? 'https://storage.googleapis.com/' : 'https://cdn.jsdelivr.net/';
			$out[ $name ] = array( 'url' => $host . $name, 'size' => strlen( $body ), 'sha256' => hash( 'sha256', $body ) );
		}
		return array( 'face' => $out );
	}

	public function http( $pre, $args, $url ) {
		if ( 0 === strpos( $url, 'https://shop.test/' ) ) {
			return array( 'headers' => array(), 'body' => '', 'response' => array( 'code' => $this->own_site, 'message' => '' ), 'cookies' => array(), 'filename' => null );
		}
		$this->asked[] = $url;
		if ( is_wp_error( $this->answer ) ) {
			return $this->answer;
		}
		$name = ltrim( (string) wp_parse_url( $url, PHP_URL_PATH ), '/' );
		file_put_contents( $args['filename'], null === $this->answer ? $this->files[ $name ] : $this->answer ); // phpcs:ignore
		return array( 'headers' => array(), 'body' => '', 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => $args['filename'] );
	}

	private function state( $local, $cdn ) {
		update_option( AR_TRY_ON_Tracker_Files::OPTION, array( 'local' => $local, 'cdn' => $cdn ) );
		AR_TRY_ON_Cards::forget();
	}

	/** A glasses product with a model (or only a try-on picture). */
	private function glasses( $with_model = true ) {
		$model = 0;
		if ( $with_model ) {
			$model = wp_insert_post( array( 'post_type' => AR_TRY_ON_Library::POST_TYPE, 'post_title' => 'AR-196 test model', 'post_status' => 'publish' ) );
			update_post_meta( $model, AR_TRY_ON_Library::FILES_META, array( 'glb' => array( 'file' => 'atlasar/ar196/g.glb', 'size' => 1200 ) ) );
			$this->posts[] = $model;
		}
		$id            = wp_insert_post( array( 'post_type' => 'product', 'post_title' => 'AR-196 test glasses', 'post_status' => 'publish' ) );
		$this->posts[] = $id;
		AR_TRY_ON_Product::update( $id, array( 'tryon' => 'glasses', 'model_id' => $model, 'tryon_image' => $with_model ? 0 : 999999 ) );
		AR_TRY_ON_Cards::forget();
		return $id;
	}

	/** Decide again as on the first request, while only $rows exist as AtlasAR product data. */
	private function first_request( array $rows, $saved = false, $old = false ) {
		global $wpdb;
		delete_option( AR_TRY_ON_Tracker_Files::OPTION );
		$real  = $wpdb->postmeta;
		$table = $wpdb->prefix . 'ar196_meta';
		$wpdb->query( "CREATE TEMPORARY TABLE {$table} ( meta_id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, post_id bigint, meta_key varchar(255), meta_value longtext )" ); // phpcs:ignore
		foreach ( $rows as $row ) {
			$wpdb->insert( $table, array( 'post_id' => 1, 'meta_key' => $row[0], 'meta_value' => maybe_serialize( $row[1] ) ) ); // phpcs:ignore
		}
		$give_saved = function () use ( $saved ) { return $saved; };
		$give_old   = function () use ( $old ) { return $old; };
		add_filter( 'option_' . AR_TRY_ON_Settings::OPTION, $give_saved );
		add_filter( 'default_option_' . AR_TRY_ON_Settings::OPTION, $give_saved );
		add_filter( 'option_' . AR_TRY_ON_Migration::OLD_SETTINGS, $give_old );
		add_filter( 'default_option_' . AR_TRY_ON_Migration::OLD_SETTINGS, $give_old );
		$wpdb->postmeta = $table;
		try {
			AR_TRY_ON_Tracker_Files::init();
		} finally {
			$wpdb->postmeta = $real;
			$wpdb->query( "DROP TEMPORARY TABLE {$table}" ); // phpcs:ignore
			remove_filter( 'option_' . AR_TRY_ON_Settings::OPTION, $give_saved );
			remove_filter( 'default_option_' . AR_TRY_ON_Settings::OPTION, $give_saved );
			remove_filter( 'option_' . AR_TRY_ON_Migration::OLD_SETTINGS, $give_old );
			remove_filter( 'default_option_' . AR_TRY_ON_Migration::OLD_SETTINGS, $give_old );
		}
		return get_option( AR_TRY_ON_Tracker_Files::OPTION );
	}

	/* ------------------------------------------------------------- who gets what */

	public function test_a_new_shop_has_no_tracker_yet(): void {
		$this->assertSame( array( 'local' => false, 'cdn' => false ), $this->first_request( array() ) );
		$this->assertSame( '', AR_TRY_ON_Tracker_Files::source() );
	}

	public function test_a_shop_without_a_try_on_product_needs_the_download(): void {
		$rows = array( array( '_atlas_ar', array( 'tryon' => '', 'tryon_viewer' => true ) ), array( 'ar_try_on_product_settings', array( 'ar_placement' => 'floor' ) ) );
		$this->assertFalse( $this->first_request( $rows, array( 'tryon' => array( 'enabled' => true, 'tracker' => 'cdn' ) ) )['cdn'] );
	}

	public function test_a_shop_that_uses_try_on_keeps_the_cdn(): void {
		$this->assertTrue( $this->first_request( array( array( '_atlas_ar', array( 'tryon' => 'hat' ) ) ) )['cdn'] );
		$this->assertSame( 'cdn', AR_TRY_ON_Tracker_Files::source() );
		$this->assertStringStartsWith( 'https://cdn.jsdelivr.net/', AR_TRY_ON_Viewer::tracker_files()['wasmBase'] );
	}

	public function test_a_2x_shop_that_is_not_moved_yet_keeps_the_cdn(): void {
		$this->assertTrue( $this->first_request( array( array( 'ar_try_on_product_settings', array( 'ar_placement' => 'face-glasses' ) ) ) )['cdn'] );
	}

	public function test_a_shop_that_served_the_files_itself_goes_on_doing_so(): void {
		$rows = array( array( '_atlas_ar', array( 'tryon' => 'glasses' ) ) );
		$this->assertTrue( $this->first_request( $rows, array( 'tryon' => array( 'tracker' => 'self' ) ) )['local'] );
		$this->assertSame( 'cdn', AR_TRY_ON_Tracker_Files::source(), 'files are missing: as before, the CDN keeps try-on working' );
		$this->assertTrue( $this->first_request( $rows, false, array( 'tryon_self_host' => true ) )['local'], '2.x' );
	}

	public function test_it_is_decided_once(): void {
		$this->state( false, false );
		$this->glasses();
		AR_TRY_ON_Tracker_Files::init();
		$this->assertSame( '', AR_TRY_ON_Tracker_Files::source(), 'a new shop that adds glasses later does not fall back to the CDN' );
	}

	/* ------------------------------------------------------------------- the shop */

	public function test_no_tracker_no_try_on_button_and_the_card_opens_the_3d_view(): void {
		$this->state( false, false );
		$id = $this->glasses();
		$this->assertNull( AR_TRY_ON_Viewer::tryon_options( $id ) );
		$this->assertSame( '', (string) AR_TRY_ON_Viewer::tryon_button( $id ) );
		$this->assertSame( 'popup', AR_TRY_ON_Cards::decide( $id, true )['action'] );
		$this->assertFalse( AR_TRY_ON_Cards::decide( $this->glasses( false ), true )['button'], 'only a picture: nothing to open' );
	}

	public function test_the_button_shows_after_the_download_with_this_sites_addresses(): void {
		$this->state( false, false );
		$id = $this->glasses();
		$this->assertIsArray( AR_TRY_ON_Tracker_Files::download() );
		$this->assertNull( AR_TRY_ON_Viewer::tryon_options( $id ), 'downloaded, not used yet' );
		AR_TRY_ON_Tracker_Files::use_local();
		$opts = AR_TRY_ON_Viewer::tryon_options( $id );
		$base = 'https://shop.test/uploads/atlasar/mediapipe/' . AR_TRY_ON_Viewer::MEDIAPIPE . '/';
		$this->assertSame( array( 'face' => $base . 'face_landmarker.task', 'wasmBase' => $base . 'wasm' ), $opts['tryonModels'] );
		$this->assertSame( 'tryon', AR_TRY_ON_Cards::decide( $id, true )['action'] );
	}

	/* --------------------------------------------------------------- the download */

	public function test_one_file_per_step_and_kept_files_are_not_asked_again(): void {
		$this->state( false, false );
		$done = array();
		for ( $i = 0; $i < 3; $i++ ) {
			$res    = AR_TRY_ON_Tracker_Files::download( true );
			$done[] = $res['done'];
		}
		$this->assertTrue( $res['present'] );
		$this->assertSame( array( 7, 18, 29 ), $done );
		AR_TRY_ON_Tracker_Files::download();
		$this->assertCount( 3, $this->asked );
	}

	public function test_no_connection_changes_nothing_and_says_what_to_ask_for(): void {
		$this->state( false, true );
		$this->answer = new \WP_Error( 'http_request_failed', 'cURL error 28' );
		$res          = AR_TRY_ON_Tracker_Files::download();
		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertStringContainsString( 'could not reach jsDelivr', $res->get_error_message() );
		$this->assertStringContainsString( 'storage.googleapis.com', $res->get_error_message() );
		$this->assertSame( 'cdn', AR_TRY_ON_Tracker_Files::source() );
	}

	public function test_a_wrong_file_is_refused_and_not_kept(): void {
		$this->state( false, false );
		$this->answer = 'CONSOLE'; // the right size, another content
		$res          = AR_TRY_ON_Tracker_Files::download();
		$this->assertSame( 'atlas_ar_checksum', $res->get_error_code() );
		$this->assertFileDoesNotExist( AR_TRY_ON_Tracker_Files::dir() . 'wasm/a.js' );
	}

	public function test_the_files_get_a_compressed_copy_and_rules_when_all_are_here(): void {
		$this->state( false, false );
		AR_TRY_ON_Tracker_Files::download( true );
		$dir = AR_TRY_ON_Tracker_Files::dir();
		$this->assertFileDoesNotExist( $dir . '.htaccess', 'not before the last file' );
		AR_TRY_ON_Tracker_Files::download();
		foreach ( $this->files as $name => $body ) {
			$this->assertSame( $body, gzdecode( file_get_contents( $dir . $name . '.gz' ) ) ); // phpcs:ignore
		}
		$rules = file_get_contents( $dir . '.htaccess' ); // phpcs:ignore
		$this->assertStringContainsString( 'Content-Encoding gzip', $rules );
		$this->assertStringContainsString( 'max-age=31536000', $rules );
		$this->assertSame( substr_count( $rules, '<IfModule' ), substr_count( $rules, '</IfModule>' ) );
	}

	public function test_a_host_that_forbids_the_rules_goes_on_without_them(): void {
		$this->state( false, false );
		$this->own_site = 500;
		$this->assertTrue( AR_TRY_ON_Tracker_Files::download()['present'] );
		$this->assertFileDoesNotExist( AR_TRY_ON_Tracker_Files::dir() . '.htaccess' );
		AR_TRY_ON_Tracker_Files::use_local();
		$this->assertSame( 'self', AR_TRY_ON_Tracker_Files::source() );
	}

	public function test_remove_deletes_every_version(): void {
		$this->state( false, false );
		AR_TRY_ON_Tracker_Files::download();
		$root = dirname( AR_TRY_ON_Tracker_Files::dir() );
		wp_mkdir_p( $root . '/0.0.1' );
		AR_TRY_ON_Tracker_Files::remove();
		$this->assertDirectoryDoesNotExist( $root );
	}

	public function test_remove_goes_back_to_what_the_shop_had(): void {
		foreach ( array( 'cdn' => true, '' => false ) as $source => $cdn ) {
			$this->state( false, $cdn );
			AR_TRY_ON_Tracker_Files::download();
			AR_TRY_ON_Tracker_Files::use_local();
			$this->assertSame( 'self', AR_TRY_ON_Tracker_Files::source() );
			$this->assertSame( $source, AR_TRY_ON_Tracker_Files::remove()['source'] );
			$this->assertDirectoryDoesNotExist( AR_TRY_ON_Tracker_Files::dir() );
		}
	}

	public function test_the_route_is_for_administrators_and_a_step_does_not_switch_the_shop(): void {
		$this->state( false, false );
		do_action( 'rest_api_init', rest_get_server() );
		$before = get_current_user_id();
		$ask    = function ( $step ) {
			$r = new \WP_REST_Request( 'POST', '/ar_try_on/v1/tracker' );
			$r->set_param( 'step', $step );
			return rest_do_request( $r );
		};
		wp_set_current_user( 0 );
		$this->assertSame( 401, $ask( false )->get_status() );
		$this->assertSame( array(), $this->asked );
		wp_set_current_user( (int) get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0] );
		for ( $i = 0; $i < 3; $i++ ) {
			$last = $ask( true )->get_data();
		}
		$this->assertTrue( $last['tracker']['present'] );
		$this->assertSame( '', $last['tracker']['source'] );
		$this->assertSame( 'self', $ask( false )->get_data()['tracker']['source'] );
		wp_set_current_user( $before );
	}

	/* ----------------------------------------------------------- the real tracker */

	public function test_the_real_files_have_a_checksum_and_the_version_the_sdk_needs(): void {
		remove_filter( 'atlas_ar_tracker_packs', array( $this, 'packs' ) );
		$total = 0;
		foreach ( AR_TRY_ON_Tracker_Files::packs()['face'] as $file ) {
			$this->assertMatchesRegularExpression( '/^[0-9a-f]{64}$/', $file['sha256'] );
			$total += $file['size'];
		}
		add_filter( 'atlas_ar_tracker_packs', array( $this, 'packs' ) );
		$this->assertSame( 15, (int) round( $total / 1000000 ), 'the screens say 15 MB' );
		$this->assertStringContainsString( AR_TRY_ON_Viewer::MEDIAPIPE, file_get_contents( dirname( __DIR__ ) . '/public/js/atlasar-sdk/THIRD-PARTY-NOTICES.md' ) );
	}
}
