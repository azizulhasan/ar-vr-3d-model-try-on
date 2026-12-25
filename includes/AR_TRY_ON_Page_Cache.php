<?php
/**
 * AR-211: a page cache keeps the shop's pages as they were, for days. The pages hold AtlasAR's
 * settings, the addresses of the face tracker and each product's 3D data, so when one of them changes
 * the page cache is cleared; otherwise visitors get the old page while the administrator already sees
 * the new one. All pages, not one: a model can be on many products, and product lists show it too.
 *
 * Once, at the end of the request, however many changes it made. A cache outside WordPress (a CDN or
 * the host's own, without a plugin) cannot be reached from here.
 *
 * @package AR_TRY_ON
 */

namespace AR_TRY_ON; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- Stable internal namespace (see AR-66).

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Clears the page cache of the active caching plugins when what shoppers see has changed.
 */
class AR_TRY_ON_Page_Cache {

	/** Clearing is an action of these plugins: LiteSpeed Cache, WP Fastest Cache, Cache Enabler, Breeze, Hummingbird, Nginx Helper. */
	const ACTIONS = array( 'litespeed_purge_all', 'wpfc_clear_all_cache', 'cache_enabler_clear_site_cache', 'breeze_clear_all_cache', 'wphb_clear_page_cache', 'rt_nginx_helper_purge_all' );

	/** … and a function of these: WP Rocket, W3 Total Cache, WP-Optimize, SiteGround Optimizer (WP Super Cache: see clear()). */
	const FUNCTIONS = array( 'rocket_clean_domain', 'w3tc_flush_posts', 'wpo_cache_flush', 'sg_cachepress_purge_cache' );

	/** The product and model data the pages are made from (AtlasAR Pro adds its own). */
	const META = array( AR_TRY_ON_Product::META, AR_TRY_ON_Library::PRODUCT_KEY, AR_TRY_ON_Library::FILES_META );

	/**
	 * Something the pages show changed in this request.
	 *
	 * @var bool
	 */
	private static $changed = false;

	/** Watch what the pages are made from. */
	public static function init() {
		$changed = array( __CLASS__, 'changed' );
		// WordPress runs these only when the stored value really changed.
		add_action( 'add_option_' . AR_TRY_ON_Settings::OPTION, $changed, 10, 0 );
		add_action( 'update_option_' . AR_TRY_ON_Settings::OPTION, $changed, 10, 0 );
		add_action( 'delete_option_' . AR_TRY_ON_Settings::OPTION, $changed, 10, 0 );
		// Not when it is added: that only writes down what the shop already used.
		add_action( 'update_option_' . AR_TRY_ON_Tracker_Files::OPTION, $changed, 10, 0 );
		foreach ( array( 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ) as $hook ) {
			add_action( $hook, array( __CLASS__, 'meta_changed' ), 10, 3 );
		}
		// Before the output is sent (WordPress does that at 1) and before LiteSpeed Cache sends its headers (at 0).
		add_action( 'shutdown', array( __CLASS__, 'clear_if_changed' ), -10 );
	}

	/** Remember it until the end of the request. */
	public static function changed() {
		self::$changed = true;
	}

	/**
	 * A post's data changed (WordPress runs this only when it really did): is it on our pages?
	 *
	 * @param int|int[] $meta_id  Not used.
	 * @param int       $post_id  The product or the 3D model.
	 * @param string    $meta_key Which data.
	 */
	public static function meta_changed( $meta_id, $post_id, $meta_key ) {
		if ( self::$changed || 0 !== strpos( (string) $meta_key, '_atlas_ar' ) ) {
			return; // Every other plugin's data: nothing to do.
		}
		/**
		 * The post data keys that change what shoppers see.
		 *
		 * @param string[] $keys
		 */
		if ( in_array( $meta_key, (array) apply_filters( 'atlas_ar_page_meta_keys', self::META ), true ) ) {
			self::changed();
		}
	}

	/** The end of the request. */
	public static function clear_if_changed() {
		if ( ! self::$changed ) {
			return;
		}
		self::$changed = false;
		/**
		 * Whether AtlasAR clears the page cache after its settings or the face tracker changed.
		 *
		 * @param bool $clear Default true.
		 */
		if ( apply_filters( 'atlas_ar_clear_page_cache', true ) ) {
			self::clear();
		}
	}

	/** Every caching plugin that is active; the others do not listen, or their function is not there. */
	private static function clear() {
		foreach ( self::ACTIONS as $action ) {
			self::attempt(
				function () use ( $action ) {
					do_action( $action ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- the caching plugin's own public action.
				}
			);
		}
		foreach ( self::FUNCTIONS as $clear ) {
			if ( function_exists( $clear ) ) {
				self::attempt( $clear );
			}
		}
		if ( function_exists( 'wp_cache_clear_cache' ) ) { // WP Super Cache: without a number it clears every site of a network.
			self::attempt(
				function () {
					wp_cache_clear_cache( is_multisite() ? get_current_blog_id() : 0 );
				}
			);
		}
	}

	/**
	 * A fault in a caching plugin must not break the save, nor keep the other caches from being cleared.
	 *
	 * @param callable $clear What to run.
	 */
	private static function attempt( callable $clear ) {
		try {
			$clear();
		} catch ( \Throwable $e ) {
			unset( $e );
		}
	}
}
