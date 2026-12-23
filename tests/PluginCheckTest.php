<?php
/**
 * Regressions found by Plugin Check. Integration tests on a local site (tests/bootstrap.php):
 *   - the card button and the dashboard work on WordPress 5.7 and 5.8, which have no
 *     wp_is_block_theme() (they stopped with a fatal error);
 *   - "More plugins" shows the icons shipped with this plugin, never a picture on another server.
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
			remove_all_filters( 'pre_transient_' . AR_TRY_ON_Admin::ATLAS_PLUGINS_TRANSIENT );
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

		public function test_plugin_icons_come_from_this_plugin(): void {
			$slugs = array( 'text-to-audio', 'ar-vr-3d-model-try-on', 'ai-workflow-automation-ai-agent-hub', 'smart-local-ai' );
			$list  = array();
			foreach ( array_merge( $slugs, array( 'a-future-plugin', '../../../wp-config' ) ) as $slug ) {
				$list[] = array( 'slug' => $slug, 'name' => $slug, 'icon' => 'https://ps.w.org/' . $slug . '/assets/icon-256x256.gif' );
			}
			// The published list, as it is cached (its icons are addresses on wordpress.org).
			add_filter(
				'pre_transient_' . AR_TRY_ON_Admin::ATLAS_PLUGINS_TRANSIENT,
				function () use ( $list ) {
					return $list;
				}
			);
			$icons = array_column( AR_TRY_ON_Admin::get_atlas_plugins(), 'icon', 'slug' );
			foreach ( $slugs as $slug ) {
				$this->assertSame( ATLAS_AR_PLUGIN_URL . 'admin/images/plugins/' . $slug . '.webp', $icons[ $slug ] );
				$this->assertFileExists( ATLAS_AR_PLUGIN_PATH . 'admin/images/plugins/' . $slug . '.webp' );
			}
			$this->assertSame( '', $icons['a-future-plugin'], 'no icon rather than a remote one' );
			$this->assertSame( '', $icons['../../../wp-config'] );
		}
	}
}
