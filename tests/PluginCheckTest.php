<?php
/**
 * Regressions found by Plugin Check. Integration tests on a local site (tests/bootstrap.php):
 *   - the card button and the dashboard work on WordPress 5.7 and 5.8, which have no
 *     wp_is_block_theme() (they stopped with a fatal error);
 *   - "More plugins" uses the built-in list and icons: nothing comes from GitHub.
 *
 * @package AR_TRY_ON
 */

// phpcs:disable Universal.Namespaces.DisallowCurlyBraceSyntax, Universal.Namespaces.OneDeclarationPerFile, Universal.Files.SeparateFunctionsFromOO -- Stand-ins for core functions need the plugin's own namespaces.
namespace AR_TRY_ON {

	/** WordPress before 5.9, as seen by the plugin's code: the function does not exist. */
	function function_exists( $name ) {
		return empty( $GLOBALS['atlas_ar_test_old_wp'] ) || 'wp_is_block_theme' !== $name ? \function_exists( $name ) : false;
	}

	function wp_is_block_theme() {
		if ( ! empty( $GLOBALS['atlas_ar_test_old_wp'] ) ) {
			throw new \Error( 'Call to undefined function wp_is_block_theme()' );
		}
		return \wp_is_block_theme();
	}
}

namespace ATLAS_AR_API {

	function wp_is_block_theme() {
		return \AR_TRY_ON\wp_is_block_theme();
	}
}

namespace {

	use AR_TRY_ON\AR_TRY_ON_Cards;
	use AR_TRY_ON\AR_TRY_ON_Library;
	use AR_TRY_ON\AR_TRY_ON_Product;
	use AR_TRY_ON\AR_TRY_ON_Settings;
	use AR_TRY_ON_Admin\AR_TRY_ON_Admin;
	use ATLAS_AR_API\AR_TRY_ON_Admin_Routes;
	use PHPUnit\Framework\TestCase;

	final class PluginCheckTest extends TestCase {

		/** @var array the site's settings before the test */
		private $saved_settings;

		/** @var int[] posts to delete */
		private $posts = array();

		protected function setUp(): void {
			$this->saved_settings = AR_TRY_ON_Settings::all();
		}

		protected function tearDown(): void {
			unset( $GLOBALS['atlas_ar_test_old_wp'] );
			foreach ( $this->posts as $id ) {
				wp_delete_post( $id, true );
			}
			AR_TRY_ON_Settings::update( $this->saved_settings );
			AR_TRY_ON_Cards::forget();
		}

		public function test_card_button_works_before_wordpress_5_9(): void {
			AR_TRY_ON_Settings::update( array( 'cards' => array_merge( AR_TRY_ON_Settings::defaults()['cards'], array( 'button' => true ) ), 'general' => array( 'post_types' => array( 'product' ) ) ) );
			AR_TRY_ON_Cards::forget();
			$model         = wp_insert_post( array( 'post_type' => AR_TRY_ON_Library::POST_TYPE, 'post_title' => 'Plugin Check test model', 'post_status' => 'publish' ) );
			$this->posts[] = $model;
			update_post_meta( $model, AR_TRY_ON_Library::FILES_META, array( 'glb' => array( 'file' => 'atlasar/ar176/cube.glb', 'size' => 1200 ) ) );
			$product       = wp_insert_post( array( 'post_type' => 'product', 'post_title' => 'Plugin Check test product', 'post_status' => 'publish' ) );
			$this->posts[] = $product;
			AR_TRY_ON_Product::update( $product, array( 'model_id' => $model ) );

			$GLOBALS['atlas_ar_test_old_wp'] = true;
			$html                            = AR_TRY_ON_Cards::button( $product );
			$this->assertStringContainsString( 'class="button atlas-ar-card-button', $html, 'the classic theme button' );
		}

		public function test_dashboard_works_before_wordpress_5_9(): void {
			$GLOBALS['atlas_ar_test_old_wp'] = true;
			$this->assertFalse( AR_TRY_ON_Admin_Routes::boot()['blockTheme'] );
		}

		public function test_block_theme_is_still_detected(): void {
			$this->assertSame( \wp_is_block_theme(), AR_TRY_ON_Cards::is_block_theme() );
			$this->assertSame( \wp_is_block_theme(), AR_TRY_ON_Admin_Routes::boot()['blockTheme'] );
		}

		public function test_the_plugin_list_is_built_in_and_asks_no_server(): void {
			$calls = array();
			$spy   = function ( $pre, $args, $url ) use ( &$calls ) {
				$calls[] = $url;
				return new \WP_Error( 'blocked', 'no network in this test' );
			};
			// A list an older version cached from GitHub must not be used any more.
			$old = function () {
				return array( array( 'slug' => 'text-to-audio', 'name' => 'old', 'icon' => 'https://ps.w.org/x.gif' ) );
			};
			add_filter( 'pre_http_request', $spy, 10, 3 );
			add_filter( 'pre_transient_atlas_plugins_remote_data', $old );
			$list = AR_TRY_ON_Admin::get_atlas_plugins();
			remove_filter( 'pre_http_request', $spy, 10 );
			remove_filter( 'pre_transient_atlas_plugins_remote_data', $old );

			$this->assertSame( array(), $calls );
			$this->assertSame( array( 'text-to-audio', 'ar-vr-3d-model-try-on', 'ai-workflow-automation-ai-agent-hub', 'smart-local-ai' ), array_column( $list, 'slug' ) );
			foreach ( $list as $p ) {
				$this->assertSame( ATLAS_AR_PLUGIN_URL . 'admin/images/plugins/' . $p['slug'] . '.webp', $p['icon'] );
				$this->assertFileExists( ATLAS_AR_PLUGIN_PATH . 'admin/images/plugins/' . $p['slug'] . '.webp' );
				$this->assertNotEmpty( $p['features'] );
				$this->assertStringContainsString( 'utm_', $p['learnMoreUrl'] );
			}
		}

		/** Our other plugins answer atlas_plugins_refresh too; the first one replied to our button with its own list. */
		public function test_check_for_updates_is_answered_by_this_plugin(): void {
			$answers = function ( $hook ) {
				$classes = array();
				foreach ( isset( $GLOBALS['wp_filter'][ $hook ] ) ? $GLOBALS['wp_filter'][ $hook ]->callbacks : array() as $list ) {
					foreach ( $list as $cb ) {
						$classes[] = is_array( $cb['function'] ) && is_object( $cb['function'][0] ) ? get_class( $cb['function'][0] ) : '';
					}
				}
				return $classes;
			};
			$other = array( new ArrayObject(), 'count' ); // one of our other plugins
			add_action( 'wp_ajax_atlas_plugins_refresh', $other );
			$js = file_get_contents( ATLAS_AR_PLUGIN_PATH . 'admin/js/atlas-plugins.js' );
			$this->assertSame( 1, preg_match( '/action=(\w+)&/', $js, $m ) );
			new AR_TRY_ON_Admin( 'ar-vr-3d-model-try-on', ATLAS_AR_VERSION );
			$this->assertSame( array( AR_TRY_ON_Admin::class ), array_values( array_unique( $answers( 'wp_ajax_' . $m[1] ) ) ) );
			remove_action( 'wp_ajax_atlas_plugins_refresh', $other );
		}
	}
}
