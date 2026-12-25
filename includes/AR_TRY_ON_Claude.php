<?php
/**
 * "Make with Claude": a 3D model built by Claude (Anthropic) from one product photo, through
 * AtlasAR Cloud, saved in the 3D Library.
 *
 * AtlasAR Cloud decides everything about the offer: whether it is open, how many models a user may
 * make (the same for the free plugin and AtlasAR Pro), and whether there is credit. This class asks
 * it, sends the photo after the user agreed, and brings the finished model back.
 *
 * One model at a time per site. The job is kept in an option, so closing the page does not lose it:
 * AtlasAR Cloud's webhook finishes it, or the next look at the 3D Library does.
 *
 * @package AR_TRY_ON
 */

namespace AR_TRY_ON; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- Stable internal namespace (see AR-66).

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AR_TRY_ON_Claude {

	/** The running or just finished job: { key, status, name, height_cm, user, photo_id, cloud_id, model_id, code, time }. */
	const JOB = 'atlas_ar_claude_job';

	/** What AtlasAR Cloud last said about the offer (transient). Older than OFFER_TTL: only good to draw a page with. */
	const OFFER     = 'atlas_ar_claude_offer';
	const OFFER_TTL = 600;

	/** A request whose answer never came: { print, key, time }. The same photo sent again reuses its key. */
	const UNSURE = 'atlas_ar_claude_unsure';

	const LOCK = 'atlas_ar_claude';

	/** Which AI built a 3D Library model (post meta; AtlasAR Cloud may stop saying it once its copy is deleted). */
	const GENERATOR_META = '_atlas_ar_generator';

	/** The offer in numbers for a site that is not connected yet; a connected site shows the service's own. */
	const USUAL_LIMIT = 5;

	const MAX_BYTES = 26214400; // 25 MB, the service's limit
	const TYPES     = array( 'image/jpeg', 'image/png', 'image/webp' );

	const PRIVACY_URL = 'https://www.anthropic.com/legal/privacy';

	public static function init() {
		add_action( 'atlas_ar_cloud_event', array( __CLASS__, 'on_event' ), 10, 2 );
		add_action( 'atlas_ar_cloud_connected', array( __CLASS__, 'forget_offer' ) );
	}

	/** Uses the shop's own models: people who manage the shop's content, not authors (as AtlasAR Pro's "Make with AI"). */
	public static function can_use() {
		return current_user_can( 'upload_files' ) && current_user_can( 'edit_others_posts' );
	}

	/* ------------------------------------------------------------------- offer */

	/**
	 * What the offer is right now.
	 *
	 * status: open | no_credit | closed | connect (no AtlasAR Cloud account yet) | pending (the
	 * account waits for approval) | unknown (the service did not answer, or was not asked yet).
	 *
	 * @param bool $ask  ask the service when its last answer is old (false: never a request)
	 * @param bool $fresh ask the service now
	 * @return array { status, limit, left, credit_resets_at }
	 */
	public static function offer( $ask = true, $fresh = false ) {
		if ( ! AR_TRY_ON_Cloud::available() ) {
			return self::offer_of( 'closed' );
		}
		if ( ! AR_TRY_ON_Cloud::connected() ) {
			return self::offer_of( 'connect' );
		}
		$hit   = get_transient( self::OFFER );
		$known = isset( $hit['offer'], $hit['until'] ) ? $hit['offer'] : self::offer_of( 'unknown' );
		if ( ! $ask || ( ! $fresh && isset( $hit['until'] ) && time() < $hit['until'] ) ) {
			return $known;
		}
		$res   = AR_TRY_ON_Cloud::request( 'GET', '/v1/claude-models' );
		$offer = is_wp_error( $res ) ? self::offer_from_error( $res ) : self::offer_from( $res );
		$wait  = self::OFFER_TTL;
		if ( 'unknown' === $offer['status'] ) { // no answer: keep what was known, ask again soon
			$offer = $known;
			$wait  = MINUTE_IN_SECONDS;
		}
		set_transient( self::OFFER, array( 'offer' => $offer, 'until' => time() + $wait ), DAY_IN_SECONDS );
		return $offer;
	}

	/** How many models the offer gives, for the Integrations screen; 0 when it is not on. A request only with $ask. */
	public static function offered( $ask = false ) {
		$offer = self::offer( $ask );
		return in_array( $offer['status'], array( 'closed', 'unknown' ), true ) ? 0 : $offer['limit'];
	}

	/** Another account, or none: nothing known is true any more. */
	public static function forget_offer() {
		delete_transient( self::OFFER );
	}

	/** The count changed: the next question goes to the service (pages may show the old answer until then). */
	private static function refresh_offer() {
		$hit = get_transient( self::OFFER );
		if ( is_array( $hit ) ) {
			$hit['until'] = 0;
			set_transient( self::OFFER, $hit, DAY_IN_SECONDS );
		}
	}

	private static function offer_of( $status, $limit = self::USUAL_LIMIT, $left = 0, $resets = '' ) {
		return array( 'status' => $status, 'limit' => $limit, 'left' => $left, 'credit_resets_at' => $resets );
	}

	private static function offer_from( array $res ) {
		$status = isset( $res['status'] ) ? (string) $res['status'] : '';
		if ( ! in_array( $status, array( 'open', 'no_credit' ), true ) || ! isset( $res['limit'], $res['left'] ) ) {
			return self::offer_of( 'closed' ); // also a status this version does not know
		}
		$resets = isset( $res['credit_resets_at'] ) ? strtotime( (string) $res['credit_resets_at'] ) : 0;
		return self::offer_of( $status, max( 0, (int) $res['limit'] ), max( 0, (int) $res['left'] ), $resets ? gmdate( 'c', $resets ) : '' );
	}

	private static function offer_from_error( \WP_Error $e ) {
		$data = (array) $e->get_error_data();
		if ( 'approval_required' === $e->get_error_code() ) {
			return self::offer_of( 'pending' );
		}
		// 404: a service from before this offer.
		return self::offer_of( 'claude_closed' === $e->get_error_code() || 404 === (int) ( $data['status'] ?? 0 ) ? 'closed' : 'unknown' );
	}

	/* ------------------------------------------------------------------- start */

	/**
	 * Send a photo to be made into a 3D model. The caller has checked that the user agreed.
	 *
	 * @param array $photo { path, photo_id (Media Library ID, 0 for an upload) }
	 * @param string $name
	 * @param float  $height_cm
	 * @return array|\WP_Error the job (see job())
	 */
	public static function start( array $photo, $name, $height_cm ) {
		if ( ! AR_TRY_ON_Cloud::connected() ) {
			return new \WP_Error( 'atlas_ar_cloud_off', __( 'Connect AtlasAR Cloud first (AtlasAR › Integrations).', 'ar-vr-3d-model-try-on' ) );
		}
		$height_cm = round( (float) $height_cm, 2 );
		if ( $height_cm < 0.5 || $height_cm > 1000 ) {
			return new \WP_Error( 'invalid_height', __( 'Enter the real height, from 0.5 to 1000 cm.', 'ar-vr-3d-model-try-on' ) );
		}
		$type = self::photo_type( $photo['path'] );
		if ( is_wp_error( $type ) ) {
			return $type;
		}
		$name = mb_substr( trim( sanitize_text_field( (string) $name ) ), 0, 100 );
		$name = '' !== $name ? $name : __( 'Product', 'ar-vr-3d-model-try-on' );

		$busy = new \WP_Error( 'atlas_ar_claude_busy', __( 'A model is being made already. Wait until it is ready.', 'ar-vr-3d-model-try-on' ) );
		if ( ! self::lock() ) {
			return $busy;
		}
		$job = self::stored();
		if ( $job && 'working' === $job['status'] ) {
			self::unlock();
			return $busy;
		}

		$print = md5( md5_file( $photo['path'] ) . '|' . $name . '|' . $height_cm );
		$key   = self::key_for( $print );
		$res   = AR_TRY_ON_Cloud::request(
			'POST',
			'/v1/claude-models?' . http_build_query( array( 'name' => $name, 'height_cm' => $height_cm, 'consent' => 1 ) ),
			null,
			null,
			array(
				'body'    => file_get_contents( $photo['path'] ), // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local photo sent as the request body.
				'type'    => $type,
				'headers' => array( 'Idempotency-Key' => $key ),
			)
		);
		if ( ! is_wp_error( $res ) && ( empty( $res['id'] ) || ! preg_match( '/^[A-Za-z0-9_-]{4,64}$/', (string) $res['id'] ) ) ) {
			$res = new \WP_Error( 'atlas_ar_cloud', __( 'AtlasAR Cloud gave an unexpected answer. Please try again later.', 'ar-vr-3d-model-try-on' ) );
		}
		if ( is_wp_error( $res ) ) {
			// A refusal is final: nothing was made. Without a clear answer the model may be on its way,
			// so the key is kept and the same photo sent again gets that model, not a second one.
			if ( ! self::is_unsure( $res ) ) {
				delete_option( self::UNSURE );
			}
			self::refresh_offer(); // closed, no credit or used up: show the new state
			self::unlock();
			return $res;
		}

		delete_option( self::UNSURE );
		self::save(
			array(
				'key'       => $key,
				'status'    => 'working',
				'name'      => $name,
				'height_cm' => $height_cm,
				'user'      => get_current_user_id(),
				'photo_id'  => (int) $photo['photo_id'],
				'cloud_id'  => (string) $res['id'],
				'model_id'  => 0,
				'code'      => '',
				'time'      => time(),
			)
		);
		self::refresh_offer();
		self::unlock();
		// A repeated request may be answered with a model that is finished already (no webhook then).
		return isset( $res['status'] ) && in_array( $res['status'], array( 'ready', 'failed' ), true ) ? self::finish( $res ) : self::job();
	}

	/** The photo's type by its content, or why it cannot be used. */
	private static function photo_type( $path ) {
		$size = is_readable( $path ) ? (int) filesize( $path ) : 0;
		if ( ! $size ) {
			return new \WP_Error( 'atlas_ar_photo', __( 'That photo could not be read. Upload it from your computer instead.', 'ar-vr-3d-model-try-on' ) );
		}
		if ( $size > self::MAX_BYTES ) {
			return new \WP_Error( 'atlas_ar_photo', __( 'This photo is larger than 25 MB. Choose a smaller one.', 'ar-vr-3d-model-try-on' ) );
		}
		$info = wp_getimagesize( $path );
		if ( ! is_array( $info ) || ! in_array( $info['mime'], self::TYPES, true ) ) {
			return new \WP_Error( 'atlas_ar_photo', __( 'Choose a JPEG, PNG or WebP photo.', 'ar-vr-3d-model-try-on' ) );
		}
		return $info['mime'];
	}

	/** A new key per try, except when the last try with exactly this photo never got an answer. */
	private static function key_for( $print ) {
		$last = get_option( self::UNSURE );
		if ( is_array( $last ) && isset( $last['print'], $last['key'], $last['time'] ) && $print === $last['print'] && time() - $last['time'] < DAY_IN_SECONDS ) {
			return (string) $last['key'];
		}
		$key = 'cl-' . wp_generate_uuid4();
		update_option( self::UNSURE, array( 'print' => $print, 'key' => $key, 'time' => time() ), false ); // before sending: PHP may stop while it waits
		return $key;
	}

	/** No answer, or a server error without the service's own code: the model may have been started. */
	private static function is_unsure( \WP_Error $e ) {
		return in_array( $e->get_error_code(), array( 'atlas_ar_cloud', 'atlas_ar_cloud_down' ), true ) || (bool) preg_match( '/^atlas_ar_cloud_[25]/', (string) $e->get_error_code() );
	}

	/* --------------------------------------------------------------- follow a job */

	/**
	 * The job as the screen may see it, null when there is none.
	 *
	 * @return array|null { status: working | ready | failed | unsaved, name, photo_url, text, model? }
	 */
	public static function job() {
		$job = self::stored();
		if ( ! $job ) {
			return null;
		}
		$out = array(
			'status'    => $job['status'],
			'name'      => $job['name'],
			'photo_url' => $job['photo_id'] ? (string) wp_get_attachment_image_url( $job['photo_id'], 'large' ) : '',
			'text'      => 'failed' === $job['status'] ? self::failure_text( $job['code'] ) : ( 'unsaved' === $job['status'] ? $job['code'] : '' ),
		);
		if ( 'ready' === $job['status'] ) {
			$out['model'] = AR_TRY_ON_Library::get( $job['model_id'] );
			if ( ! $out['model'] ) { // deleted from the library since
				self::clear();
				return null;
			}
		}
		return $out;
	}

	/**
	 * Look at the running job and bring the model in when it is ready. When the service does not
	 * answer, the job simply stays as it is and the next look asks again.
	 *
	 * @return array|null job()
	 */
	public static function check() {
		$job = self::stored();
		if ( ! $job || ! in_array( $job['status'], array( 'working', 'unsaved' ), true ) ) {
			return self::job();
		}
		if ( ! AR_TRY_ON_Cloud::connected() ) {
			return self::end( $job, 'failed', 'lost' );
		}
		$res = AR_TRY_ON_Cloud::request( 'GET', '/v1/models/' . rawurlencode( $job['cloud_id'] ) );
		if ( is_wp_error( $res ) ) {
			$data = (array) $res->get_error_data();
			return 404 === (int) ( $data['status'] ?? 0 ) ? self::end( $job, 'failed', 'lost' ) : self::job();
		}
		return self::finish( $res );
	}

	/** AtlasAR Cloud's webhook: this site's Claude model is ready or failed. */
	public static function on_event( $type, $model ) {
		$job = self::stored();
		if ( $job && 'working' === $job['status'] && is_array( $model ) && isset( $model['id'] ) && $model['id'] === $job['cloud_id'] ) {
			self::check(); // asks the service itself
		}
	}

	/** The user has seen the result (or closed it): the next one starts clean. A running job stays. */
	public static function dismiss() {
		$job = self::stored();
		if ( $job && 'working' !== $job['status'] ) {
			self::clear();
		}
	}

	/** @param array $res the service's model (GET /v1/models/:id) */
	private static function finish( array $res ) {
		$status = isset( $res['status'] ) ? (string) $res['status'] : '';
		if ( ! in_array( $status, array( 'ready', 'failed' ), true ) || ! self::lock() ) {
			return self::job(); // still being made, or another request (the webhook) is saving it right now
		}
		$job = self::stored(); // again, now that nobody else can change it
		if ( $job && in_array( $job['status'], array( 'working', 'unsaved' ), true ) && isset( $res['id'] ) && $res['id'] === $job['cloud_id'] ) {
			if ( 'failed' === $status ) {
				self::end( $job, 'failed', isset( $res['error']['code'] ) ? sanitize_key( $res['error']['code'] ) : '' );
			} else {
				$model_id = self::import( $job, $res );
				if ( is_wp_error( $model_id ) ) {
					self::end( $job, 'unsaved', $model_id->get_error_message() );
				} else {
					$job['model_id'] = $model_id;
					self::end( $job, 'ready', '' );
				}
			}
		}
		self::unlock();
		return self::job();
	}

	/** Download the finished GLB into the 3D Library. @return int|\WP_Error the model's ID */
	private static function import( array $job, array $res ) {
		$glb = isset( $res['files']['glb'] ) ? $res['files']['glb'] : '';
		$tmp = AR_TRY_ON_Cloud::download( is_array( $glb ) ? (string) ( $glb['url'] ?? '' ) : (string) $glb );
		if ( is_wp_error( $tmp ) ) {
			return new \WP_Error( 'atlas_ar_cloud_down', __( 'The file could not be downloaded from AtlasAR Cloud.', 'ar-vr-3d-model-try-on' ) );
		}
		$slug    = sanitize_title( $job['name'] );
		$results = AR_TRY_ON_Library::add_uploads( array( array( 'tmp_name' => $tmp, 'name' => ( '' !== $slug ? $slug : 'product' ) . '.glb' ) ) );
		wp_delete_file( $tmp );
		if ( empty( $results[0]['model_id'] ) || ! empty( $results[0]['error'] ) ) {
			return new \WP_Error( 'atlas_ar_library', isset( $results[0]['error'] ) ? $results[0]['error'] : __( 'The model could not be added to the 3D Library.', 'ar-vr-3d-model-try-on' ) );
		}
		$id = (int) $results[0]['model_id'];
		// The webhook runs without a logged-in user: the model belongs to whoever asked for it.
		wp_update_post( array( 'ID' => $id, 'post_title' => wp_slash( $job['name'] ), 'post_author' => (int) $job['user'] ) );
		update_post_meta( $id, self::GENERATOR_META, 'claude' );
		return $id;
	}

	/** Why it failed and what helps, in plain words (the service's codes; none of these count). */
	private static function failure_text( $code ) {
		switch ( $code ) {
			case 'claude_no_credit':
				return __( 'The free credit was used up before it was done.', 'ar-vr-3d-model-try-on' );
			case 'claude_refused':
				return __( 'Claude did not want to work with this photo. Try a photo that shows only the product.', 'ar-vr-3d-model-try-on' );
			case 'claude_unavailable':
			case 'worker_stopped':
			case 'processing_failed':
				return __( 'The service stopped before it was done. Please try again in a few minutes.', 'ar-vr-3d-model-try-on' );
			case 'lost':
				return __( 'AtlasAR Cloud does not have this model any more.', 'ar-vr-3d-model-try-on' );
		}
		return __( 'Try a photo with the whole product in it, on a plain background.', 'ar-vr-3d-model-try-on' );
	}

	/* ------------------------------------------------------------------ helpers */

	/** @return array|null */
	private static function stored() {
		$job = get_option( self::JOB );
		return is_array( $job ) && ! empty( $job['cloud_id'] ) && ! empty( $job['status'] ) ? $job : null;
	}

	private static function save( array $job ) {
		update_option( self::JOB, $job, false );
	}

	private static function end( array $job, $status, $code ) {
		$job['status'] = $status;
		$job['code']   = $code;
		self::save( $job );
		self::refresh_offer(); // the count changed
		return self::job();
	}

	private static function clear() {
		delete_option( self::JOB );
	}

	/** One request at a time starts or saves a model (WordPress's own lock; it frees itself after 5 minutes). */
	private static function lock() {
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		if ( ! \WP_Upgrader::create_lock( self::LOCK, 5 * MINUTE_IN_SECONDS ) ) {
			return false;
		}
		wp_cache_delete( self::JOB, 'options' ); // read what the last holder saved, not this request's copy
		return true;
	}

	private static function unlock() {
		\WP_Upgrader::release_lock( self::LOCK );
	}
}
