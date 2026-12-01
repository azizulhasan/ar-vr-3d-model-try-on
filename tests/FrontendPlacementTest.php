<?php
/**
 * AR-192: the 3D view and its buttons on a product page show on every theme. A page builder's
 * product template (Impreza, and others) runs the gallery template and the add-to-cart form, but
 * not WooCommerce's summary hooks or tabs; what was hooked there must still show, once.
 * Integration tests on a local site (tests/bootstrap.php).
 *
 * @package AR_TRY_ON
 */

use AR_TRY_ON\AR_TRY_ON_Frontend;
use AR_TRY_ON\AR_TRY_ON_Library;
use AR_TRY_ON\AR_TRY_ON_Product;
use AR_TRY_ON\AR_TRY_ON_Settings;
use AR_TRY_ON\AR_TRY_ON_Viewer;
use PHPUnit\Framework\TestCase;

final class FrontendPlacementTest extends TestCase {

	/** The WooCommerce single-product hooks place() uses, plus the footer (restored after each test). */
	const HOOKS = array(
		'woocommerce_before_single_product_summary',
		'woocommerce_single_product_summary',
		'woocommerce_product_thumbnails',
		'woocommerce_before_add_to_cart_form',
		'woocommerce_after_add_to_cart_form',
		'woocommerce_product_tabs',
		'wp_footer',
	);

	/** @var array */
	private $saved_settings;

	/** @var array hook name => WP_Hook copy (or null) */
	private $saved_hooks = array();

	/** @var int[] */
	private $posts = array();

	/** @var WP_Query|null */
	private $saved_query;

	protected function setUp(): void {
		$this->saved_settings = AR_TRY_ON_Settings::all();
		foreach ( self::HOOKS as $hook ) {
			$this->saved_hooks[ $hook ] = isset( $GLOBALS['wp_filter'][ $hook ] ) ? clone $GLOBALS['wp_filter'][ $hook ] : null;
			// Only AtlasAR's own output on the WooCommerce hooks (WooCommerce's templates need a whole page).
			if ( 0 === strpos( $hook, 'woocommerce_' ) ) {
				unset( $GLOBALS['wp_filter'][ $hook ] );
			}
		}
		$this->saved_query = isset( $GLOBALS['wp_query'] ) ? $GLOBALS['wp_query'] : null;
		AR_TRY_ON_Settings::update( array( 'general' => array( 'post_types' => array( 'product' ) ), 'placement' => array( 'product_tab' => false ) ) );
		$this->reset_request();
	}

	protected function tearDown(): void {
		foreach ( $this->saved_hooks as $hook => $copy ) {
			if ( null === $copy ) {
				unset( $GLOBALS['wp_filter'][ $hook ] );
			} else {
				$GLOBALS['wp_filter'][ $hook ] = $copy;
			}
		}
		foreach ( $this->posts as $id ) {
			wp_delete_post( $id, true );
		}
		$this->posts = array();
		AR_TRY_ON_Settings::update( $this->saved_settings );
		$GLOBALS['wp_the_query'] = $GLOBALS['wp_query'] = $this->saved_query; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- put the test's query back
		$this->reset_request();
	}

	/* ------------------------------------------------------------------ helpers */

	/** What one page view collects (printed viewers, the "SDK needed" flag, the shop script). */
	private function reset_request(): void {
		if ( method_exists( AR_TRY_ON_Frontend::class, 'forget' ) ) {
			AR_TRY_ON_Frontend::forget();
		}
		$used = new ReflectionProperty( AR_TRY_ON_Viewer::class, 'used' );
		$used->setAccessible( true );
		$used->setValue( null, false );
		wp_dequeue_script( AR_TRY_ON_Frontend::FRONT_HANDLE );
		wp_dequeue_style( AR_TRY_ON_Frontend::FRONT_HANDLE );
	}

	/** A published, purchasable product with a 3D Library model; $data = AtlasAR product fields. */
	private function product( array $data = array() ): int {
		$model = wp_insert_post( array( 'post_type' => AR_TRY_ON_Library::POST_TYPE, 'post_title' => 'AR-192 test model', 'post_status' => 'publish' ) );
		update_post_meta( $model, AR_TRY_ON_Library::FILES_META, array( 'glb' => array( 'file' => 'atlasar/ar192/cube.glb', 'size' => 1200 ) ) );
		$this->posts[] = $model;
		$p = new WC_Product_Simple();
		$p->set_name( 'AR-192 test tapestry' );
		$p->set_regular_price( '444' );
		$p->set_status( 'publish' );
		$id            = $p->save();
		$this->posts[] = $id;
		$data['model_id'] = $model;
		AR_TRY_ON_Product::update( $id, $data );
		return $id;
	}

	/** This request is the product's page (is_product()), then AtlasAR places its output. */
	private function visit( int $id ): void {
		$GLOBALS['wp_the_query'] = $GLOBALS['wp_query'] = new WP_Query( array( 'p' => $id, 'post_type' => 'product' ) ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the product page request
		$GLOBALS['post'] = get_post( $id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$this->assertTrue( is_product(), 'the test request is a single product page' );
		AR_TRY_ON_Frontend::register_assets();
		AR_TRY_ON_Frontend::place();
	}

	/** The page as a theme draws it: these hooks run (in this order), then the footer. */
	private function draw( array $hooks ): string {
		ob_start();
		foreach ( $hooks as $hook ) {
			if ( 'woocommerce_product_tabs' === $hook ) {
				foreach ( (array) apply_filters( 'woocommerce_product_tabs', array() ) as $tab ) {
					if ( isset( $tab['callback'] ) && is_callable( $tab['callback'] ) ) {
						call_user_func( $tab['callback'] );
					}
				}
				continue;
			}
			do_action( $hook );
		}
		$this->footer();
		return (string) ob_get_clean();
	}

	/**
	 * The end of the page: AtlasAR's own wp_footer callbacks, in their order (the whole footer
	 * would print every script and style of the site).
	 */
	private function footer(): void {
		$hook = isset( $GLOBALS['wp_filter']['wp_footer'] ) ? $GLOBALS['wp_filter']['wp_footer'] : null;
		if ( ! $hook ) {
			return;
		}
		$callbacks = $hook->callbacks;
		ksort( $callbacks );
		foreach ( $callbacks as $at_priority ) {
			foreach ( $at_priority as $item ) {
				$fn = $item['function'];
				if ( is_array( $fn ) && is_string( $fn[0] ) && AR_TRY_ON_Frontend::class === ltrim( $fn[0], '\\' ) ) {
					call_user_func( $fn );
				}
			}
		}
	}

	/** Impreza's builder product template: the gallery template and the add-to-cart form only. */
	const BUILDER = array( 'woocommerce_product_thumbnails', 'woocommerce_before_add_to_cart_form', 'woocommerce_after_add_to_cart_form' );

	/** WooCommerce's classic content-single-product.php, in its order. */
	const CLASSIC = array( 'woocommerce_before_single_product_summary', 'woocommerce_product_thumbnails', 'woocommerce_before_add_to_cart_form', 'woocommerce_after_add_to_cart_form', 'woocommerce_single_product_summary', 'woocommerce_product_tabs' );

	/* -------------------------------------------------------------------- tests */

	public function test_gallery_view_shows_on_a_builder_template(): void {
		AR_TRY_ON_Settings::update( array( 'placement' => array( 'mode' => 'gallery' ) ) );
		$this->visit( $this->product() );
		$html = $this->draw( self::BUILDER );
		$this->assertSame( 1, substr_count( $html, '<atlasar-viewer' ), 'one 3D view, though the summary hooks never ran' );
		$this->assertStringContainsString( 'class="atlas-ar-gallery"', $html, 'as a gallery view, which the shop script puts over the main image' );
		$this->assertTrue( wp_script_is( AR_TRY_ON_Frontend::FRONT_HANDLE, 'enqueued' ), 'the viewer scripts load' );
	}

	public function test_gallery_3d_first_shows_on_a_builder_template(): void {
		AR_TRY_ON_Settings::update( array( 'placement' => array( 'mode' => 'gallery3d' ) ) );
		$this->visit( $this->product() );
		$html = $this->draw( self::BUILDER );
		$this->assertSame( 1, substr_count( $html, '<atlasar-viewer' ) );
		$this->assertStringContainsString( 'data-atlas-ar-start="3d"', $html );
	}

	public function test_gallery_view_prints_once_in_its_place_on_a_classic_template(): void {
		AR_TRY_ON_Settings::update( array( 'placement' => array( 'mode' => 'gallery' ) ) );
		$this->visit( $this->product() );
		ob_start();
		do_action( 'woocommerce_before_single_product_summary' );
		$in_place = (string) ob_get_clean();
		$this->assertStringContainsString( '<atlasar-viewer', $in_place, 'printed at its hook, as before' );
		$rest = $this->draw( array_slice( self::CLASSIC, 1 ) );
		$this->assertStringNotContainsString( '<atlasar-viewer', $rest, 'not a second time at the end of the page' );
	}

	public function test_button_after_the_summary_shows_on_a_builder_template(): void {
		AR_TRY_ON_Settings::update( array( 'placement' => array( 'mode' => 'button', 'button_position' => 'after_summary' ) ) );
		$this->visit( $this->product() );
		$html = $this->draw( self::BUILDER );
		$this->assertSame( 1, substr_count( $html, '<atlasar-viewer' ), 'the 3D button (a popup viewer) shows once' );
		$this->assertStringContainsString( 'data-atlas-ar-to="cart"', $html, 'the shop script moves it next to the add-to-cart form' );
	}

	public function test_button_after_the_cart_form_prints_in_its_place(): void {
		AR_TRY_ON_Settings::update( array( 'placement' => array( 'mode' => 'button', 'button_position' => 'after_cart' ) ) );
		$this->visit( $this->product() );
		$html = $this->draw( self::BUILDER );
		$this->assertSame( 1, substr_count( $html, '<atlasar-viewer' ) );
		$this->assertStringNotContainsString( 'data-atlas-ar-to=', $html, 'its hook ran: nothing to move' );
	}

	public function test_tab_only_view_shows_when_the_template_has_no_tabs(): void {
		AR_TRY_ON_Settings::update( array( 'placement' => array( 'mode' => 'tab' ) ) );
		$this->visit( $this->product() );
		$html = $this->draw( self::BUILDER );
		$this->assertSame( 1, substr_count( $html, '<atlasar-viewer' ) );
		$this->assertStringContainsString( 'data-atlas-ar-to="cart"', $html );
	}

	public function test_tab_view_prints_once_in_the_tab_on_a_classic_template(): void {
		AR_TRY_ON_Settings::update( array( 'placement' => array( 'mode' => 'tab' ) ) );
		$this->visit( $this->product() );
		$html = $this->draw( self::CLASSIC );
		$this->assertSame( 1, substr_count( $html, '<atlasar-viewer' ) );
		$this->assertStringContainsString( 'atlas-ar-viewer--tab', $html );
		$this->assertStringNotContainsString( 'data-atlas-ar-to=', $html );
	}

	public function test_a_page_without_a_model_prints_nothing(): void {
		$id = $this->product();
		AR_TRY_ON_Product::update( $id, array( 'model_id' => 0 ) );
		$this->visit( $id );
		$html = $this->draw( self::BUILDER );
		$this->assertStringNotContainsString( '<atlasar-viewer', $html );
		$this->assertStringNotContainsString( 'atlas-ar-moved', $html );
		$this->assertFalse( wp_script_is( AR_TRY_ON_Frontend::FRONT_HANDLE, 'enqueued' ) );
	}
}
