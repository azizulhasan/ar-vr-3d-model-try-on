<?php
/**
 * AR-119: the AtlasAR › 3D Library admin page, and the model picker script the product editor
 * opens instead of the Media Library.
 *
 * The page and the picker are one plain-JavaScript file on WordPress's own React (wp.element,
 * wp.components, wp.apiFetch): no build step, no extra bundle. The preview is the same viewer SDK
 * the shop uses.
 *
 * @package AR_TRY_ON
 */

namespace AR_TRY_ON_Admin; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- Stable internal namespace (see AR-66).

use AR_TRY_ON\AR_TRY_ON_Claude;
use AR_TRY_ON\AR_TRY_ON_Frontend;
use AR_TRY_ON\AR_TRY_ON_Library;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AR_TRY_ON_Library_Page {

	const SLUG   = 'atlas-ar-library';
	const HANDLE = 'atlas-ar-library';
	const CLAUDE = 'atlas-ar-claude';

	/** @var string the page's hook suffix */
	private static $hook = '';

	public static function init() {
		add_action( 'atlas_ar_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'register' ), 5 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_page' ) );
	}

	public static function menu() {
		self::$hook = (string) add_submenu_page(
			'ar-vr-3d-model-try-on',
			__( '3D Library', 'ar-vr-3d-model-try-on' ),
			__( '3D Library', 'ar-vr-3d-model-try-on' ),
			'upload_files',
			self::SLUG,
			array( __CLASS__, 'render' ),
			1 // AR-138: right after the dashboard
		);
	}

	/** AR-180: the hook name WordPress gave the page ('' before the menu is built). */
	public static function hook() {
		return self::$hook;
	}

	public static function render() {
		// AR-180: .wp-header-end tells WordPress where to put admin notices (the shell's bell collects them).
		echo '<div class="wrap atlas-ar-library-wrap"><hr class="wp-header-end"><div id="atlas-ar-library"></div></div>';
	}

	/** Register the library script (the page and the product editor's picker use it). */
	public static function register() {
		$js  = ATLAS_AR_PLUGIN_PATH . 'admin/js/atlas-ar-library.js';
		$css = ATLAS_AR_PLUGIN_PATH . 'admin/css/atlas-ar-library.css';
		AR_TRY_ON_Frontend::register_assets(); // the viewer SDK, for the 3D preview
		$deps = array( 'wp-element', 'wp-components', 'wp-api-fetch', 'wp-i18n', 'wp-hooks' );
		if ( wp_script_is( AR_TRY_ON_Frontend::SDK_HANDLE, 'registered' ) ) {
			$deps[] = AR_TRY_ON_Frontend::SDK_HANDLE;
		}
		wp_register_script( self::HANDLE, ATLAS_AR_PLUGIN_URL . 'admin/js/atlas-ar-library.js', $deps, (string) filemtime( $js ), true );
		wp_set_script_translations( self::HANDLE, 'ar-vr-3d-model-try-on' );
		wp_localize_script(
			self::HANDLE,
			'atlasArLibrary',
			array(
				'maxBytes'   => AR_TRY_ON_Library::max_bytes(),
				'largeBytes' => AR_TRY_ON_Library::large_bytes(),
				'accept'     => '.' . implode( ',.', array_unique( array_merge( ...array_values( AR_TRY_ON_Library::KINDS ) ) ) ),
				'pageUrl'    => admin_url( 'admin.php?page=' . self::SLUG ),
				'brand'      => \AR_TRY_ON_Admin\AR_TRY_ON_Admin::brand(), // AR-138
				// AR-121: Optimise.
				'autoOptimise' => (bool) \AR_TRY_ON\AR_TRY_ON_Settings::get( 'general.auto_optimise' ),
				'optimiseLevel' => (string) \AR_TRY_ON\AR_TRY_ON_Settings::get( 'general.optimise_level', 'high' ), // AR-162
				'cloud'        => \AR_TRY_ON\AR_TRY_ON_Cloud::available() && \AR_TRY_ON\AR_TRY_ON_Cloud::connected(),
				// AR-144: the free 3D model library (needs AtlasAR Cloud, any plan).
				'cloudAvailable'  => \AR_TRY_ON\AR_TRY_ON_Cloud::available(),
				'canConnect'      => current_user_can( 'manage_options' ),
				'integrationsUrl' => admin_url( 'admin.php?page=ar-vr-3d-model-try-on#integrations' ),
				// The AtlasAR Cloud plans page, for library models marked Cloud Premium.
				'cloudPricingUrl' => \AR_TRY_ON_Admin\AR_TRY_ON_Admin::link( \AR_TRY_ON\AR_TRY_ON_Cloud::links()['pricing'], 'library', 'premium_model' ),
				'proUrl'          => \AR_TRY_ON_Admin\AR_TRY_ON_Admin::link( \AR_TRY_ON_Admin\AR_TRY_ON_Admin::PRO_URL, 'library', 'library_note' ), // AR-146
			)
		);
		wp_register_style( self::HANDLE, ATLAS_AR_PLUGIN_URL . 'admin/css/atlas-ar-library.css', array( 'wp-components' ), (string) filemtime( $css ) );
	}

	/** On the 3D Library page only. */
	public static function enqueue_page( $hook ) {
		if ( self::$hook && $hook === self::$hook ) {
			self::enqueue_shell();
			self::enqueue();
			self::enqueue_claude();
			/**
			 * The 3D Library page is loading: add-ons enqueue their scripts here (AtlasAR Pro's
			 * "Make with AI" uses the atlasAr.library.actions filter).
			 */
			do_action( 'atlas_ar_library_enqueue' );
		}
	}

	/**
	 * AR-180: the same desktop-app frame as the dashboard, around the 3D Library. Enqueued before
	 * the library script, so Page() finds window.AtlasARAdminUI.shell when it starts.
	 *
	 * The light boot holds no settings, no AtlasAR Cloud details and no email: users with
	 * upload_files only (Authors) open this page too. The map (every setting's name, for the
	 * search) is loaded only for users who may open the settings.
	 */
	private static function enqueue_shell() {
		if ( ! wp_script_is( AR_TRY_ON_Dashboard::SHELL, 'registered' ) ) {
			return;
		}
		wp_localize_script(
			AR_TRY_ON_Dashboard::UI,
			'atlasArAdmin',
			array(
				'version' => ATLAS_AR_VERSION,
				'shell'   => \ATLAS_AR_API\AR_TRY_ON_Admin_Routes::shell_boot(),
			)
		);
		if ( current_user_can( 'manage_options' ) ) {
			wp_enqueue_script( AR_TRY_ON_Dashboard::MAP );
		}
		wp_enqueue_script( AR_TRY_ON_Dashboard::SHELL );
		wp_enqueue_style( AR_TRY_ON_Dashboard::SHELL );
	}

	/**
	 * "Make with Claude": only for people who may use it. The page never waits for AtlasAR Cloud:
	 * it starts with what is remembered, and the script asks for the rest.
	 */
	private static function enqueue_claude() {
		if ( ! AR_TRY_ON_Claude::can_use() || ! \AR_TRY_ON\AR_TRY_ON_Cloud::available() ) {
			return;
		}
		$js  = ATLAS_AR_PLUGIN_PATH . 'admin/js/atlas-ar-claude.js';
		$css = ATLAS_AR_PLUGIN_PATH . 'admin/css/atlas-ar-claude.css';
		wp_enqueue_media(); // choose the photo from the Media Library
		wp_enqueue_script( self::CLAUDE, ATLAS_AR_PLUGIN_URL . 'admin/js/atlas-ar-claude.js', array( self::HANDLE, 'wp-date' ), (string) filemtime( $js ), true );
		wp_set_script_translations( self::CLAUDE, 'ar-vr-3d-model-try-on' );
		$job = AR_TRY_ON_Claude::job();
		if ( isset( $job['model'] ) ) {
			$job['model'] = AR_TRY_ON_Library::for_user( $job['model'] );
		}
		wp_add_inline_script(
			self::CLAUDE,
			'atlasArLibrary.claude = ' . wp_json_encode(
				array(
					'offer'      => AR_TRY_ON_Claude::offer( false ),
					'job'        => $job,
					'maxBytes'   => AR_TRY_ON_Claude::MAX_BYTES,
					'maxUpload'  => min( AR_TRY_ON_Claude::MAX_BYTES, wp_max_upload_size() ),
					'privacyUrl' => AR_TRY_ON_Claude::PRIVACY_URL,
					'proUrl'     => AR_TRY_ON_Admin::link( AR_TRY_ON_Admin::PRO_URL, 'library', 'claude_limit' ),
				),
				JSON_HEX_TAG | JSON_HEX_AMP
			) . ';',
			'before'
		);
		wp_enqueue_style( self::CLAUDE, ATLAS_AR_PLUGIN_URL . 'admin/css/atlas-ar-claude.css', array( self::HANDLE ), (string) filemtime( $css ) );
	}

	/** Load the library script and style (also for the picker on product screens). */
	public static function enqueue() {
		wp_enqueue_script( self::HANDLE );
		wp_enqueue_style( self::HANDLE );
	}
}
