<?php
/**
 * AR-204: the "Why are you deactivating AtlasAR?" form on the Plugins page.
 *
 * It replaces the form of the bundled AtlasAiDev library, which sent the person's name, emails, the
 * site's address and its IP address with every answer, also after "I rather wouldn't say".
 * Now (WordPress.org guideline 7, informed consent):
 *   - "Skip and deactivate" and "Cancel" send nothing;
 *   - an answer is sent alone, with the plugin version, so nobody can see who it came from;
 *   - contact details go along only when the person ticks the box, which is never ticked for them.
 *
 * A class of AtlasAR's own, not a change in the library: every AtlasAiDev plugin bundles the library
 * and the first copy loaded serves them all, so a fix in our copy would not always run (AR-171).
 *
 * @package AR_TRY_ON
 */

namespace AR_TRY_ON; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- Stable internal namespace (see plan/AR-66).

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The deactivation form: puts it on the Plugins page and sends the answer.
 */
class AR_TRY_ON_Deactivation {

	const ACTION   = 'atlas_ar_deactivation_reason';
	const HANDLE   = 'atlas-ar-deactivate';
	const ENDPOINT = 'https://track.atlasaidev.com/wp-json/atlasaidev_tracker/v1/tracker/reason';
	/** AtlasAR's product id at the tracker (the same for every site). */
	const PRODUCT = 'e0212edbb7ce82838c61d71951c5cb2c';
	/** Longest text a person can send with a reason. */
	const MAX_NOTE = 1000;

	/**
	 * The library's object, for its "is this a local site" rule.
	 *
	 * @var \AtlasAiDev\AppService\Insights
	 */
	private static $insights;

	/**
	 * Takes the library's form off the Plugins page and puts ours there.
	 *
	 * @param \AtlasAiDev\AppService\Insights $insights The library's object, after its init().
	 */
	public static function init( $insights ) {
		self::$insights = $insights;
		$slug           = dirname( plugin_basename( ATLAS_AR_ROOT_FILE ) );

		remove_action( 'plugin_action_links_' . plugin_basename( ATLAS_AR_ROOT_FILE ), array( $insights, 'plugin_action_links' ) );
		remove_action( 'admin_footer', array( $insights, 'deactivate_scripts' ) );
		// The library's two form handlers for AtlasAR: without them its old requests get no answer and send nothing.
		remove_action( 'wp_ajax_' . $slug . '_submit-uninstall-reason', array( $insights, 'uninstall_reason_submission' ) );
		remove_action( 'wp_ajax_' . $slug . '_submit-support-ticket', array( $insights, 'support_ticket_submission' ) );

		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_action( 'wp_ajax_' . self::ACTION, array( __CLASS__, 'submit' ) );
	}

	/**
	 * Only on the Plugins page; not on a local test site, as before.
	 *
	 * @param string $hook The admin page.
	 */
	public static function enqueue( $hook ) {
		if ( 'plugins.php' !== $hook || ! current_user_can( 'activate_plugins' ) || self::$insights->__is_local_server() ) {
			return;
		}
		$ver = function ( $file ) {
			return (string) filemtime( ATLAS_AR_PLUGIN_PATH . $file );
		};
		wp_enqueue_style( self::HANDLE, ATLAS_AR_PLUGIN_URL . 'admin/css/atlas-ar-deactivate.css', array(), $ver( 'admin/css/atlas-ar-deactivate.css' ) );
		wp_enqueue_script( self::HANDLE, ATLAS_AR_PLUGIN_URL . 'admin/js/atlas-ar-deactivate.js', array(), $ver( 'admin/js/atlas-ar-deactivate.js' ), true );
		add_action( 'admin_footer', array( __CLASS__, 'render' ) );
	}

	/**
	 * The reasons. The ids are the ones the old form used, so the statistics go on.
	 *
	 * @return array id => { text, question: '' = no text field, help: offers our support page }
	 */
	public static function reasons() {
		return array(
			'could-not-understand'     => array(
				'text'     => __( 'I could not work out how to use it', 'ar-vr-3d-model-try-on' ),
				'question' => __( 'What was unclear?', 'ar-vr-3d-model-try-on' ),
				'help'     => true,
			),
			'is-not-working'           => array(
				'text'     => __( 'It is not working', 'ar-vr-3d-model-try-on' ),
				'question' => __( 'What is not working?', 'ar-vr-3d-model-try-on' ),
				'help'     => true,
			),
			'did-not-work-as-expected' => array(
				'text'     => __( 'It did not do what I expected', 'ar-vr-3d-model-try-on' ),
				'question' => __( 'What did you expect?', 'ar-vr-3d-model-try-on' ),
				'help'     => false,
			),
			'not-have-that-feature'    => array(
				'text'     => __( 'It lacks a feature I need', 'ar-vr-3d-model-try-on' ),
				'question' => __( 'Which feature?', 'ar-vr-3d-model-try-on' ),
				'help'     => false,
			),
			'found-better-plugin'      => array(
				'text'     => __( 'I found a better plugin', 'ar-vr-3d-model-try-on' ),
				'question' => __( 'Which plugin?', 'ar-vr-3d-model-try-on' ),
				'help'     => false,
			),
			'looking-for-other'        => array(
				'text'     => __( 'It is not what I was looking for', 'ar-vr-3d-model-try-on' ),
				'question' => '',
				'help'     => false,
			),
			'debugging'                => array(
				'text'     => __( 'I am only turning it off for a short time', 'ar-vr-3d-model-try-on' ),
				'question' => '',
				'help'     => false,
			),
			'other'                    => array(
				'text'     => __( 'Another reason', 'ar-vr-3d-model-try-on' ),
				'question' => __( 'Can you tell us more?', 'ar-vr-3d-model-try-on' ),
				'help'     => false,
			),
		);
	}

	/** The form's request: the answer goes to AtlasAiDev, contact details only with the ticked box. */
	public static function submit() {
		check_ajax_referer( self::ACTION );
		if ( ! current_user_can( 'activate_plugins' ) ) {
			wp_send_json_error( null, 403 );
		}
		$reason = isset( $_POST['reason'] ) ? sanitize_key( wp_unslash( $_POST['reason'] ) ) : '';
		if ( ! array_key_exists( $reason, self::reasons() ) ) {
			wp_send_json_error( null, 400 );
		}
		$note    = isset( $_POST['note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['note'] ) ) : '';
		$contact = isset( $_POST['contact'] ) && '1' === sanitize_key( wp_unslash( $_POST['contact'] ) );

		wp_safe_remote_post(
			self::ENDPOINT,
			array(
				'blocking'   => false,
				'timeout'    => 5,
				// WordPress's own user agent carries the site's address.
				'user-agent' => 'AtlasAR',
				'body'       => self::payload( $reason, $note, $contact ),
			)
		);
		wp_send_json_success();
	}

	/**
	 * What is sent.
	 *
	 * @param string $reason  A key of reasons().
	 * @param string $note    The person's own words.
	 * @param bool   $contact The person ticked "You may contact me".
	 * @return array
	 */
	public static function payload( $reason, $note, $contact ) {
		$data = array(
			// The tracker needs an id and keeps one report per id + address. A new random id for each
			// answer keeps anonymous answers apart without telling where they came from.
			'hash'        => md5( wp_generate_uuid4() ),
			'plugin'      => 'AtlasAR',
			'url'         => '',
			'version'     => self::version(),
			'reason_id'   => $reason,
			'reason_info' => mb_substr( trim( $note ), 0, self::MAX_NOTE ),
		);
		if ( ! $contact ) {
			return $data;
		}
		$user = wp_get_current_user();
		return array_merge(
			$data,
			array(
				'hash'        => self::PRODUCT,
				'url'         => esc_url_raw( home_url() ),
				'first_name'  => $user->first_name ? $user->first_name : $user->display_name,
				'last_name'   => $user->last_name,
				'admin_email' => $user->user_email,
				'wp_version'  => get_bloginfo( 'version' ),
				'php_version' => PHP_VERSION,
			)
		);
	}

	/** The free plugin's own version (ATLAS_AR_VERSION is Pro's when Pro is active). */
	private static function version() {
		$plugin = get_file_data( ATLAS_AR_ROOT_FILE, array( 'version' => 'Version' ) );
		return $plugin['version'];
	}

	/** The dialog; atlas-ar-deactivate.js opens it from the plugin's "Deactivate" link. */
	public static function render() {
		?>
		<dialog id="atlas-ar-deactivate" class="atlas-ar-dr" aria-labelledby="atlas-ar-dr-title" aria-describedby="atlas-ar-dr-intro"
			data-plugin="<?php echo esc_attr( plugin_basename( ATLAS_AR_ROOT_FILE ) ); ?>"
			data-url="<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>">
			<form method="dialog">
				<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>">
				<input type="hidden" name="_ajax_nonce" value="<?php echo esc_attr( wp_create_nonce( self::ACTION ) ); ?>">
				<div class="atlas-ar-dr-head">
					<svg width="28" height="28" viewBox="0 0 32 32" aria-hidden="true" focusable="false"><rect width="32" height="32" rx="7" fill="#0e6b5c"></rect><ellipse cx="16" cy="23.6" rx="10.5" ry="3.2" fill="none" stroke="#7ff0cf" stroke-width="1.6" stroke-opacity=".7"></ellipse><path d="M16 6.5l7 4v8.2l-7 4-7-4v-8.2z" fill="#2fbf96"></path><path d="M16 6.5l7 4-7 4-7-4z" fill="#c8f8e8"></path><path d="M9 10.5l7 4v8.2l-7-4z" fill="#62e2bf"></path></svg>
					<h2 id="atlas-ar-dr-title"><?php esc_html_e( 'Why are you deactivating AtlasAR?', 'ar-vr-3d-model-try-on' ); ?></h2>
					<button type="button" class="atlas-ar-dr-close" data-do="cancel" aria-label="<?php esc_attr_e( 'Close', 'ar-vr-3d-model-try-on' ); ?>"><span class="dashicons dashicons-no-alt" aria-hidden="true"></span></button>
				</div>
				<div class="atlas-ar-dr-body">
					<p id="atlas-ar-dr-intro"><?php esc_html_e( 'Answering is optional. Your 3D models and settings stay on this site.', 'ar-vr-3d-model-try-on' ); ?></p>
					<fieldset>
						<legend><?php esc_html_e( 'Reason', 'ar-vr-3d-model-try-on' ); ?></legend>
						<?php foreach ( self::reasons() as $id => $reason ) : ?>
							<label class="atlas-ar-dr-choice"><input type="radio" name="reason" value="<?php echo esc_attr( $id ); ?>"> <span><?php echo esc_html( $reason['text'] ); ?></span></label>
							<?php if ( $reason['question'] ) : ?>
								<div class="atlas-ar-dr-more" data-for="<?php echo esc_attr( $id ); ?>" hidden>
									<label><?php echo esc_html( $reason['question'] ); ?>
										<textarea rows="2" maxlength="<?php echo (int) self::MAX_NOTE; ?>"></textarea>
									</label>
									<?php if ( $reason['help'] ) : ?>
										<a href="https://atlasaidev.com/contact/" target="_blank" rel="noopener"><?php esc_html_e( 'Get help from our team instead', 'ar-vr-3d-model-try-on' ); ?><span class="screen-reader-text"> <?php esc_html_e( '(opens in a new tab)', 'ar-vr-3d-model-try-on' ); ?></span></a>
									<?php endif; ?>
								</div>
							<?php endif; ?>
						<?php endforeach; ?>
					</fieldset>
					<div class="atlas-ar-dr-consent">
						<label class="atlas-ar-dr-choice"><input type="checkbox" name="contact" value="1"> <span><?php esc_html_e( 'You may contact me about this. Also send my name, my email address, this site’s address, and its WordPress and PHP versions.', 'ar-vr-3d-model-try-on' ); ?></span></label>
						<p aria-live="polite">
							<strong><?php esc_html_e( 'Sent to AtlasAiDev:', 'ar-vr-3d-model-try-on' ); ?></strong>
							<span data-sent="none"><?php esc_html_e( 'nothing until you choose a reason and press Send.', 'ar-vr-3d-model-try-on' ); ?></span>
							<span data-sent="answer" hidden><?php esc_html_e( 'your answer and the plugin version. Not your name, email or site.', 'ar-vr-3d-model-try-on' ); ?></span>
							<span data-sent="contact" hidden><?php esc_html_e( 'your answer, the plugin version, your name, your email address, this site’s address, and its WordPress and PHP versions.', 'ar-vr-3d-model-try-on' ); ?></span>
							<a href="https://atlasaidev.com/privacy-policy/" target="_blank" rel="noopener"><?php esc_html_e( 'Privacy policy', 'ar-vr-3d-model-try-on' ); ?><span class="screen-reader-text"> <?php esc_html_e( '(opens in a new tab)', 'ar-vr-3d-model-try-on' ); ?></span></a>
						</p>
					</div>
				</div>
				<div class="atlas-ar-dr-foot">
					<button type="button" class="button button-primary" data-do="send" disabled><?php esc_html_e( 'Send and deactivate', 'ar-vr-3d-model-try-on' ); ?></button>
					<button type="button" class="button" data-do="skip"><?php esc_html_e( 'Skip and deactivate', 'ar-vr-3d-model-try-on' ); ?></button>
					<button type="button" class="button-link" data-do="cancel"><?php esc_html_e( 'Cancel', 'ar-vr-3d-model-try-on' ); ?></button>
				</div>
			</form>
		</dialog>
		<?php
	}
}
