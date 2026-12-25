<?php
/**
 * AR-196: the try-on's face tracker (Google's MediaPipe), kept on this site.
 *
 * The plugin does not ship these files (about 15 MB). An administrator downloads them once, with one
 * click on AtlasAR › Try-on, into uploads/atlasar/mediapipe/<version>/; shoppers then get them from the shop's
 * own site. This class is the one place that knows the files, checks them and says where a shopper's
 * browser gets them from:
 *   self  this site (downloaded)
 *   cdn   jsDelivr and Google: only a shop that already used try-on before AR-196, until it downloads
 *   ''    nowhere yet: the shop shows no try-on button
 *
 * More trackers (hand, body) join through the filter `atlas_ar_tracker_packs`.
 *
 * @package AR_TRY_ON
 */

namespace AR_TRY_ON; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- Stable internal namespace (see AR-66).

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AR_TRY_ON_Tracker_Files {

	/** { local: bool use the files on this site, cdn: bool this shop used try-on before AR-196 } */
	const OPTION = 'atlas_ar_tracker';

	/**
	 * First request after the update (or the installation): decide once. Now, not on a hook: the
	 * plugin itself starts on `init`, and the 2.x move or a settings save would change what is read.
	 * The option is autoloaded, so later requests cost nothing.
	 */
	public static function init() {
		if ( ! is_array( get_option( self::OPTION ) ) ) {
			self::decide();
		}
	}

	/* ------------------------------------------------------------------------ files */

	/**
	 * The trackers and their files: name in the folder → url, exact size (bytes), sha256.
	 *
	 * @return array<string,array<string,array>>
	 */
	public static function packs() {
		// phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- Not loaded by a page: the server downloads these files once, when an administrator clicks (listed under External services in the readme).
		$cdn   = 'https://cdn.jsdelivr.net/npm/@mediapipe/tasks-vision@' . AR_TRY_ON_Viewer::MEDIAPIPE . '/wasm/';
		$packs = array(
			'face' => array(
				'wasm/vision_wasm_module_internal.js'   => array(
					'url'    => $cdn . 'vision_wasm_module_internal.js',
					'size'   => 322082,
					'sha256' => '1f1d6215324a1fe62f6742d49a3db911170987ca18ad8c1b75f1a1c82acf2b44',
				),
				'face_landmarker.task'                  => array(
					'url'    => AR_TRY_ON_Viewer::FACE_MODEL_URL,
					'size'   => 3758596,
					'sha256' => '64184e229b263107bc2b804c6625db1341ff2bb731874b0bcc2fe6544e0bc9ff',
				),
				'wasm/vision_wasm_module_internal.wasm' => array(
					'url'    => $cdn . 'vision_wasm_module_internal.wasm',
					'size'   => 11153641,
					'sha256' => '617b8e0248dbd27e9d7ece4218004eae4cefb499196d1bb4fa0e3fef21708756',
				),
			),
		);

		/**
		 * Add trackers that are downloaded together with the face tracker (hand, body).
		 *
		 * @param array $packs name => files: name in the folder => { url, size, sha256 }
		 */
		return (array) apply_filters( 'atlas_ar_tracker_packs', $packs );
	}

	/** @return array every pack's files in one list */
	private static function files() {
		$files = array();
		foreach ( self::packs() as $pack ) {
			$files += (array) $pack;
		}
		return $files;
	}

	/** The folder of every version, below uploads. */
	private static function root() {
		return AR_TRY_ON_Library::DIR . '/mediapipe/';
	}

	/** @return string folder of this version (absolute). Browsers keep the files for a year, so another version needs another address. */
	public static function dir() {
		$up = wp_upload_dir( null, false );
		return trailingslashit( $up['basedir'] ) . self::root() . AR_TRY_ON_Viewer::MEDIAPIPE . '/';
	}

	/** @return string folder of this version (address) */
	public static function url() {
		$up = wp_upload_dir( null, false );
		return trailingslashit( $up['baseurl'] ) . self::root() . AR_TRY_ON_Viewer::MEDIAPIPE . '/';
	}

	/** This file is here and whole. The size is exact, so files of another tracker version do not count. */
	private static function has( $name, array $file ) {
		$path = self::dir() . $name;
		return is_file( $path ) && (int) filesize( $path ) === (int) $file['size'];
	}

	/** @return bool the pack's files are all on this site */
	public static function present( $pack = 'face' ) {
		$packs = self::packs();
		if ( empty( $packs[ $pack ] ) ) {
			return false;
		}
		foreach ( $packs[ $pack ] as $name => $file ) {
			if ( ! self::has( $name, $file ) ) {
				return false;
			}
		}
		return true;
	}

	/* ----------------------------------------------------------------------- source */

	/** @return string self | cdn | '' (no tracker yet: no try-on button) */
	public static function source() {
		$state = self::state();
		if ( $state['local'] && self::present() ) {
			return 'self';
		}
		return $state['cdn'] ? 'cdn' : '';
	}

	/** @return array { local, cdn } */
	private static function state() {
		$state = get_option( self::OPTION );
		if ( ! is_array( $state ) ) {
			$state = self::decide();
		}
		return array(
			'local' => ! empty( $state['local'] ),
			'cdn'   => ! empty( $state['cdn'] ),
		);
	}

	/** Decide once: a shop that already offers try-on keeps it exactly as it is. */
	private static function decide() {
		$saved = get_option( AR_TRY_ON_Settings::OPTION );
		$old   = get_option( AR_TRY_ON_Migration::OLD_SETTINGS );
		$local = is_array( $saved )
			? isset( $saved['tryon']['tracker'] ) && 'self' === $saved['tryon']['tracker']
			: is_array( $old ) && ! empty( $old['tryon_self_host'] );
		$state = array(
			'local' => $local,
			'cdn'   => self::shop_uses_tryon(),
		);
		update_option( self::OPTION, $state, true );
		return $state;
	}

	/** One product with a try-on type is enough (3.x data, or 2.x data that is not moved yet). Runs once per site, on the meta_key index. */
	private static function shop_uses_tryon() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- once per site; the answer is kept in an option.
		return (bool) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT meta_id FROM {$wpdb->postmeta} WHERE ( meta_key = %s AND meta_value REGEXP %s ) OR ( meta_key = %s AND meta_value REGEXP %s ) LIMIT 1",
				AR_TRY_ON_Product::META,
				'"tryon";s:[1-9]',
				AR_TRY_ON_Migration::OLD_PRODUCT,
				'face-(glasses|hat)'
			)
		);
	}

	/** Shoppers get the files from this site from now on. */
	public static function use_local() {
		$state          = self::state();
		$state['local'] = true;
		update_option( self::OPTION, $state, true );
		AR_TRY_ON_Cards::forget();
	}

	/**
	 * For the admin screens.
	 *
	 * @return array { source, present, done, total (bytes), version, check: addresses of the files on this site }
	 */
	public static function status() {
		$done  = 0;
		$total = 0;
		$check = array();
		foreach ( self::files() as $name => $file ) {
			$total  += (int) $file['size'];
			$done   += self::has( $name, $file ) ? (int) $file['size'] : 0;
			$check[] = self::url() . $name;
		}
		return array(
			'source'  => self::source(),
			'present' => $done === $total,
			'done'    => $done,
			'total'   => $total,
			'version' => AR_TRY_ON_Viewer::MEDIAPIPE,
			'check'   => $check,
		);
	}

	/* --------------------------------------------------------------------- download */

	/**
	 * Download the missing files (an administrator's click). Every file is checked against its known
	 * checksum before it is put in place. What the shop uses does not change here: see use_local().
	 *
	 * @param bool $one only the next missing file (short requests, real progress)
	 * @return array|\WP_Error status()
	 */
	public static function download( $one = false ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		global $wp_filesystem;
		foreach ( self::files() as $name => $file ) {
			if ( self::has( $name, $file ) ) {
				continue;
			}
			if ( ( ! $wp_filesystem && ! WP_Filesystem() ) || ! wp_mkdir_p( dirname( self::dir() . $name ) ) ) {
				return new \WP_Error( 'atlas_ar_fs', __( 'The download stopped: the uploads folder cannot be written. Nothing was changed. Ask your host to make wp-content/uploads writable, then try again.', 'ar-vr-3d-model-try-on' ) );
			}
			$tmp = download_url( $file['url'], 120 );
			if ( is_wp_error( $tmp ) ) {
				return new \WP_Error( 'atlas_ar_download', self::unreachable( $file['url'] ) );
			}
			$real = hash_equals( $file['sha256'], (string) hash_file( 'sha256', $tmp ) );
			if ( ! $real || ! $wp_filesystem->move( $tmp, self::dir() . $name, true ) ) {
				wp_delete_file( $tmp );
				return $real
					? new \WP_Error( 'atlas_ar_fs', __( 'The download stopped: the uploads folder cannot be written. Nothing was changed. Ask your host to make wp-content/uploads writable, then try again.', 'ar-vr-3d-model-try-on' ) )
					/* translators: %s: file name */
					: new \WP_Error( 'atlas_ar_checksum', sprintf( __( 'The download stopped: %s did not arrive complete. Nothing was changed. Please try again.', 'ar-vr-3d-model-try-on' ), wp_basename( $name ) ) );
			}
			$wp_filesystem->chmod( self::dir() . $name, defined( 'FS_CHMOD_FILE' ) ? FS_CHMOD_FILE : 0644 ); // the temp file may be private to PHP
			clearstatcache( true, self::dir() . $name );
			if ( $one ) {
				break;
			}
		}
		if ( self::present() ) {
			self::speed_up();
		}
		return self::status();
	}

	/**
	 * Many servers send these file types uncompressed and without a caching rule (15 MB for every
	 * visit). Put a compressed copy beside each file (about 7 MB together) and tell Apache and
	 * LiteSpeed to send it and to let browsers keep it. Other servers ignore the rules and send the
	 * files as before; so does a server on which any of this fails.
	 */
	private static function speed_up() {
		global $wp_filesystem;
		$rules = self::dir() . '.htaccess';
		if ( is_file( $rules ) || ! function_exists( 'gzencode' ) || ( ! $wp_filesystem && ! WP_Filesystem() ) ) {
			return;
		}
		foreach ( array_keys( self::files() ) as $name ) {
			$body = $wp_filesystem->get_contents( self::dir() . $name );
			$gz   = is_string( $body ) ? gzencode( $body, 9 ) : false;
			if ( ! is_string( $gz ) || ! $wp_filesystem->put_contents( self::dir() . $name . '.gz', $gz ) ) {
				$wp_filesystem->delete( self::dir() . $name . '.gz' ); // never a half copy
				return;
			}
		}
		$wp_filesystem->put_contents( $rules, self::rules() );
		// A host may forbid such rules and answer with an error: then without them.
		$file = array_keys( self::files() );
		$code = (int) wp_remote_retrieve_response_code( wp_remote_head( self::url() . $file[0], array( 'timeout' => 10, 'headers' => array( 'Accept-Encoding' => 'gzip' ) ) ) );
		if ( $code >= 400 ) {
			$wp_filesystem->delete( $rules );
		}
	}

	/** @return string the .htaccess of the folder */
	private static function rules() {
		return implode(
			"\n",
			array(
				'# AtlasAR: the face tracker is sent compressed and kept by the browser.',
				'<IfModule mod_mime.c>',
				'AddType application/wasm .wasm',
				'</IfModule>',
				'<IfModule mod_rewrite.c>',
				'<IfModule mod_headers.c>',
				'RewriteEngine On',
				'RewriteCond %{HTTP:Accept-Encoding} gzip',
				'RewriteCond %{REQUEST_FILENAME}.gz -f',
				'RewriteRule ^(.+)\.(js|wasm|task)$ $1.$2.gz [L]',
				'RewriteRule \.js\.gz$ - [T=text/javascript,E=no-gzip:1]',
				'RewriteRule \.wasm\.gz$ - [T=application/wasm,E=no-gzip:1]',
				'RewriteRule \.task\.gz$ - [T=application/octet-stream,E=no-gzip:1]',
				'<FilesMatch "\.(js|wasm|task)\.gz$">',
				'Header set Content-Encoding gzip',
				'</FilesMatch>',
				'<FilesMatch "\.(js|wasm|task)(\.gz)?$">',
				'Header append Vary Accept-Encoding',
				'Header set Cache-Control "public, max-age=31536000, immutable"',
				'</FilesMatch>',
				'</IfModule>',
				'</IfModule>',
				'',
			)
		);
	}

	/** The reason, with the addresses to ask the host for. */
	private static function unreachable( $url ) {
		$hosts = array();
		foreach ( self::files() as $file ) {
			$hosts[] = (string) wp_parse_url( $file['url'], PHP_URL_HOST );
		}
		$name = false !== strpos( $url, 'jsdelivr' ) ? 'jsDelivr' : 'Google';
		/* translators: 1: name of a service (jsDelivr or Google), 2: web addresses */
		return sprintf( __( 'The download stopped: this site could not reach %1$s. Nothing was changed. Ask your host to allow %2$s, then try again.', 'ar-vr-3d-model-try-on' ), $name, wp_sprintf( '%l', array_values( array_unique( $hosts ) ) ) );
	}

	/** Remove the files. A shop that used the CDN before goes back to it; any other shop has no try-on until the next download. */
	public static function remove() {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		global $wp_filesystem;
		$state          = self::state();
		$state['local'] = false;
		update_option( self::OPTION, $state, true );
		$up  = wp_upload_dir( null, false );
		$all = trailingslashit( $up['basedir'] ) . self::root(); // every version
		if ( ( $wp_filesystem || WP_Filesystem() ) && $wp_filesystem->is_dir( $all ) ) {
			$wp_filesystem->rmdir( $all, true );
		}
		clearstatcache();
		AR_TRY_ON_Cards::forget();
		return self::status();
	}
}
