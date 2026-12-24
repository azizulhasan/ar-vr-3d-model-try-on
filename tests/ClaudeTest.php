<?php
/**
 * "Make with Claude": the offer, sending a photo, following the job and bringing the model in.
 * AtlasAR Cloud is played by a pre_http_request filter: nothing leaves the computer. Integration
 * tests on a local site (tests/bootstrap.php); the site's own connection and job are put back.
 *
 * @package AR_TRY_ON
 */

use AR_TRY_ON\AR_TRY_ON_Claude;
use AR_TRY_ON\AR_TRY_ON_Cloud;
use AR_TRY_ON\AR_TRY_ON_Library;
use PHPUnit\Framework\TestCase;

final class ClaudeTest extends TestCase {

	const ROUTE = '/ar_try_on/v1/library/claude';
	const KEY   = 'ar_test_0123456789abcdefghijABCD';

	/** @var array the site's own options, put back afterwards */
	private $saved = array();

	/** @var callable[] filters to remove */
	private $filters = array();

	/** @var array[] requests to AtlasAR Cloud: { method, path, args } */
	private $calls = array();

	/** @var array<string,array> path prefix with method → { code, body } or a WP_Error */
	private $answers = array();

	private $users  = array();
	private $before = array();
	private $photo;
	private $attachment = 0;

	protected function setUp(): void {
		require_once ABSPATH . 'wp-admin/includes/user.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		foreach ( array( AR_TRY_ON_Claude::JOB, AR_TRY_ON_Claude::UNSURE, AR_TRY_ON_Claude::LOCK . '.lock' ) as $name ) {
			$this->saved[ $name ] = get_option( $name );
			delete_option( $name );
		}
		delete_transient( AR_TRY_ON_Claude::OFFER );
		$this->before = $this->models();
		$this->filter( 'atlas_ar_cloud_url', function () { return 'https://cloud.example.com'; } );
		$this->connect();
		$this->filter( 'pre_http_request', array( $this, 'answer' ), 10, 3 );
		$this->filter( 'wp_doing_cron', '__return_true' );

		$this->answers = array(
			'GET /v1/claude-models'  => array( 200, $this->offer( 'open', 4 ) ),
			'POST /v1/claude-models' => array( 202, array( 'id' => 'mdl_claude1', 'status' => 'queued' ) ),
			'GET /v1/models/'        => array( 200, array( 'id' => 'mdl_claude1', 'status' => 'processing' ) ),
		);
		$this->photo = $this->image( 'photo.jpg', 'jpeg' );
		wp_set_current_user( $this->user( 'editor' ) );
	}

	protected function tearDown(): void {
		foreach ( $this->filters as $f ) {
			remove_filter( $f[0], $f[1], $f[2] );
		}
		foreach ( array_diff( $this->models(), $this->before ) as $id ) {
			wp_delete_post( $id, true );
		}
		if ( $this->attachment ) {
			wp_delete_attachment( $this->attachment, true );
		}
		foreach ( $this->saved as $name => $value ) {
			delete_option( $name );
			if ( false !== $value ) {
				update_option( $name, $value, false );
			}
		}
		delete_transient( AR_TRY_ON_Claude::OFFER );
		wp_set_current_user( 0 );
		foreach ( $this->users as $id ) {
			wp_delete_user( $id );
		}
		wp_delete_file( $this->photo );
	}

	/* ------------------------------------------------------------------ offer */

	public function test_the_offer_shows_what_the_service_says_and_is_remembered() {
		$offer = AR_TRY_ON_Claude::offer();
		$this->assertSame( 'open', $offer['status'] );
		$this->assertSame( array( 5, 4 ), array( $offer['limit'], $offer['left'] ) );
		AR_TRY_ON_Claude::offer();
		$this->assertCount( 1, $this->calls, 'asked once in ten minutes' );
		AR_TRY_ON_Claude::offer( true, true );
		$this->assertCount( 2, $this->calls, 'fresh asks again' );
	}

	public function test_the_limit_is_never_fixed_in_the_plugin() {
		$this->answers['GET /v1/claude-models'] = array( 200, array( 'status' => 'open', 'limit' => 3, 'left' => 1 ) );
		$this->assertSame( 3, AR_TRY_ON_Claude::offer()['limit'] );
		$this->assertSame( 3, AR_TRY_ON_Claude::offered() );
	}

	public function test_a_page_never_waits_for_the_service() {
		$this->assertSame( 'unknown', AR_TRY_ON_Claude::offer( false )['status'] );
		$this->assertSame( 0, AR_TRY_ON_Claude::offered() );
		$this->assertCount( 0, $this->calls );
	}

	public function test_the_reasons_it_is_not_open() {
		$this->answers['GET /v1/claude-models'] = array( 200, array( 'status' => 'no_credit', 'limit' => 5, 'left' => 4, 'credit_resets_at' => '2027-01-01T00:00:00.000Z' ) );
		$offer                                  = AR_TRY_ON_Claude::offer( true, true );
		$this->assertSame( array( 'no_credit', '2027-01-01T00:00:00+00:00' ), array( $offer['status'], $offer['credit_resets_at'] ) );

		$cases = array(
			'closed'  => array( 200, $this->offer( 'closed', 0 ) ),
			'pending' => array( 403, array( 'error' => array( 'code' => 'approval_required' ) ) ),
		);
		foreach ( $cases as $status => $answer ) {
			$this->answers['GET /v1/claude-models'] = $answer;
			$this->assertSame( $status, AR_TRY_ON_Claude::offer( true, true )['status'] );
		}
		$this->answers['GET /v1/claude-models'] = array( 404, array( 'error' => array( 'code' => 'not_found' ) ) );
		$this->assertSame( 'closed', AR_TRY_ON_Claude::offer( true, true )['status'], 'a service from before this offer' );
		$this->answers['GET /v1/claude-models'] = array( 200, array( 'status' => 'something_new', 'limit' => 5, 'left' => 5 ) );
		$this->assertSame( 'closed', AR_TRY_ON_Claude::offer( true, true )['status'], 'an unknown status is not open' );
	}

	public function test_a_service_that_does_not_answer_keeps_the_last_known_offer() {
		AR_TRY_ON_Claude::offer();
		$this->answers['GET /v1/claude-models'] = new WP_Error( 'http_request_failed', 'timeout' );
		$this->assertSame( 'open', AR_TRY_ON_Claude::offer( true, true )['status'] );
	}

	public function test_a_site_without_an_account_is_asked_to_connect() {
		$this->connect( '' );
		$this->assertSame( 'connect', AR_TRY_ON_Claude::offer()['status'] );
		$this->assertCount( 0, $this->calls );
	}

	/* ------------------------------------------------------------------ start */

	public function test_nothing_is_sent_without_consent() {
		foreach ( array( false, null ) as $consent ) {
			$res = $this->post( array( 'consent' => $consent ) );
			$this->assertSame( 400, $res->get_status() );
		}
		$this->assertCount( 0, $this->calls );
	}

	public function test_the_photo_is_sent_with_its_name_height_consent_and_a_key() {
		$res = $this->post( array( 'name' => 'Stoneware mug & saucer', 'height_cm' => 9.5 ) );
		$this->assertSame( 200, $res->get_status(), wp_json_encode( $res->get_data() ) );
		$this->assertSame( 'working', $res->get_data()['job']['status'] );
		$sent = $this->sent( 'POST' )[0];
		parse_str( (string) wp_parse_url( $sent['path'], PHP_URL_QUERY ), $query );
		$this->assertSame( array( 'name' => 'Stoneware mug & saucer', 'height_cm' => '9.5', 'consent' => '1' ), $query );
		$this->assertSame( file_get_contents( get_attached_file( $this->attachment ) ), $sent['args']['body'] );
		$this->assertSame( 'image/jpeg', $sent['args']['headers']['Content-Type'] );
		$this->assertMatchesRegularExpression( '/^cl-[A-Za-z0-9_-]{8,77}$/', $sent['args']['headers']['Idempotency-Key'] );
		$this->assertStringNotContainsString( self::KEY, wp_json_encode( $res->get_data() ), 'the key never reaches the browser' );
	}

	public function test_only_real_photos_at_a_possible_height_are_sent() {
		foreach ( array( 0, 0.4, 1000.5, -3 ) as $height ) {
			$this->assertGreaterThanOrEqual( 400, $this->post( array( 'height_cm' => $height ) )->get_status(), "height {$height}" );
		}
		$fake = wp_tempnam( 'fake.jpg' );
		file_put_contents( $fake, '<?php echo 1;' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- test fixture.
		$gif = $this->image( 'photo.gif', 'gif' );
		foreach ( array( $fake, $gif, ABSPATH . 'no-such-photo.jpg' ) as $path ) {
			$this->assertWPError( AR_TRY_ON_Claude::start( array( 'path' => $path, 'photo_id' => 0 ), 'x', 10 ) );
		}
		wp_delete_file( $fake );
		wp_delete_file( $gif );
		$this->assertCount( 0, $this->sent( 'POST' ) );
	}

	public function test_a_post_that_is_not_a_photo_cannot_be_named_as_one() {
		$id  = wp_insert_post( array( 'post_title' => 'Not a photo', 'post_status' => 'private' ) );
		$res = $this->post( array( 'photo_id' => $id ) );
		wp_delete_post( $id, true );
		$this->assertSame( 400, $res->get_status() );
	}

	public function test_one_model_at_a_time() {
		$this->post();
		$this->assertGreaterThanOrEqual( 400, $this->post()->get_status() );
		$this->assertCount( 1, $this->sent( 'POST' ) );
	}

	public function test_a_refusal_is_explained_and_the_next_try_gets_a_new_key() {
		foreach ( array( 'claude_limit_reached' => 403, 'claude_no_credit' => 503, 'claude_closed' => 503, 'invalid_image' => 422 ) as $code => $status ) {
			$this->answers['POST /v1/claude-models'] = array( $status, array( 'error' => array( 'code' => $code ) ) );
			$res                                     = $this->post();
			$this->assertGreaterThanOrEqual( 400, $res->get_status() );
			$this->assertSame( $code, $res->get_data()['code'] );
			$this->assertNull( AR_TRY_ON_Claude::job() );
		}
		$keys = array_map( function ( $c ) { return $c['args']['headers']['Idempotency-Key']; }, $this->sent( 'POST' ) );
		$this->assertSame( $keys, array_unique( $keys ) );
	}

	public function test_after_a_lost_answer_the_same_photo_does_not_use_a_second_model() {
		$this->answers['POST /v1/claude-models'] = new WP_Error( 'http_request_failed', 'timeout' );
		$this->post();
		$this->answers['POST /v1/claude-models'] = array( 200, array( 'id' => 'mdl_claude1', 'status' => 'processing' ) );
		$this->post();
		$sent = $this->sent( 'POST' );
		$this->assertCount( 2, $sent );
		$this->assertSame( $sent[0]['args']['headers']['Idempotency-Key'], $sent[1]['args']['headers']['Idempotency-Key'] );
		$this->assertSame( 'working', AR_TRY_ON_Claude::job()['status'] );
	}

	/* ----------------------------------------------------------------- finish */

	public function test_a_finished_model_arrives_in_the_library_once() {
		$this->post( array( 'name' => 'Oak "side" table \\ 2' ) );
		$editor = get_current_user_id();
		$this->ready();
		wp_set_current_user( 0 );
		AR_TRY_ON_Claude::on_event( 'model_ready', array( 'id' => 'mdl_claude1' ) ); // the webhook: nobody is logged in
		wp_set_current_user( $editor );
		$data = $this->rest( 'GET' )->get_data();
		AR_TRY_ON_Claude::check();

		$new = array_values( array_diff( $this->models(), $this->before ) );
		$this->assertCount( 1, $new, 'webhook and page together save it once' );
		$this->assertSame( 'ready', $data['job']['status'] );
		$model = $data['job']['model'];
		$this->assertSame( $new[0], $model['id'] );
		$this->assertSame( 'Oak "side" table \\ 2', get_post( $model['id'] )->post_title );
		$this->assertSame( 'claude', $model['generator'] );
		$this->assertNotEmpty( $model['files']['glb']['url'] );
		$this->assertSame( $editor, (int) get_post( $model['id'] )->post_author );
		$this->assertNotSame( '', $data['job']['photo_url'] );
	}

	public function test_someone_elses_event_does_nothing() {
		$this->post();
		$this->ready();
		AR_TRY_ON_Claude::on_event( 'model_ready', array( 'id' => 'mdl_other' ) );
		$this->assertSame( 'working', AR_TRY_ON_Claude::job()['status'] );
	}

	public function test_a_failed_model_says_why_and_can_be_cleared() {
		$this->post();
		$this->answers['GET /v1/models/'] = array( 200, array( 'id' => 'mdl_claude1', 'status' => 'failed', 'error' => array( 'code' => 'claude_no_model' ) ) );
		$job                              = AR_TRY_ON_Claude::check();
		$this->assertSame( 'failed', $job['status'] );
		$this->assertNotSame( '', $job['text'] );
		$this->assertSame( $this->before, $this->models() );
		$this->assertNull( $this->rest( 'DELETE' )->get_data()['job'] );
	}

	public function test_a_finished_job_keeps_the_offer_on_the_integrations_screen_and_counts_again() {
		AR_TRY_ON_Claude::offer();
		$this->post();
		$this->ready();
		AR_TRY_ON_Claude::check();
		$this->assertSame( 5, AR_TRY_ON_Claude::offered(), 'still shown, without a request' );
		$this->answers['GET /v1/claude-models'] = array( 200, $this->offer( 'open', 3 ) );
		$this->assertSame( 3, AR_TRY_ON_Claude::offer()['left'], 'asked again although ten minutes are not over' );
	}

	public function test_a_running_job_cannot_be_cleared_and_survives_a_lost_connection() {
		$this->post();
		$this->rest( 'DELETE' );
		$this->answers['GET /v1/models/'] = new WP_Error( 'http_request_failed', 'timeout' );
		$this->assertSame( 'working', AR_TRY_ON_Claude::check()['status'] );
	}

	public function test_a_model_that_could_not_be_saved_can_be_saved_again() {
		$this->post();
		$this->ready();
		$this->answers['GET /files/'] = array( 200, 'this is not a GLB' );
		$this->assertSame( 'unsaved', AR_TRY_ON_Claude::check()['status'] );
		$this->assertSame( $this->before, $this->models(), 'nothing half-made stays behind' );
		unset( $this->answers['GET /files/'] );
		$this->assertSame( 'ready', AR_TRY_ON_Claude::check()['status'] );
	}

	public function test_a_model_the_service_lost_ends_the_job() {
		$this->post();
		$this->answers['GET /v1/models/'] = array( 404, array( 'error' => array( 'code' => 'not_found' ) ) );
		$this->assertSame( 'failed', AR_TRY_ON_Claude::check()['status'] );
	}

	public function test_replacing_the_glb_removes_made_with_claude() {
		$this->post();
		$this->ready();
		$id = AR_TRY_ON_Claude::check()['model']['id'];
		$this->assertSame( 'claude', AR_TRY_ON_Library::get( $id )['generator'] );
		$tmp = wp_tempnam( 'own.glb' );
		copy( ATLAS_AR_PLUGIN_PATH . 'admin/images/atlas-ar-demo.glb', $tmp );
		$model = AR_TRY_ON_Library::add_file( $id, array( 'tmp_name' => $tmp, 'name' => 'own.glb' ) );
		wp_delete_file( $tmp );
		$this->assertSame( '', $model['generator'] );
	}

	/* ------------------------------------------------------------- permission */

	public function test_only_people_who_manage_the_shops_content_may_use_it() {
		foreach ( array( 'administrator' => 200, 'editor' => 200, 'author' => 403, 'contributor' => 403, 'subscriber' => 403 ) as $role => $status ) {
			wp_set_current_user( $this->user( $role ) );
			$this->assertSame( $status, $this->rest( 'GET' )->get_status(), $role );
		}
		foreach ( array( 'GET', 'POST', 'DELETE' ) as $method ) {
			wp_set_current_user( 0 );
			$this->assertSame( 401, $this->rest( $method, array( 'height_cm' => 5, 'consent' => true ) )->get_status(), $method );
		}
		$this->assertCount( 0, $this->sent( 'POST' ) );
	}

	/* ---------------------------------------------------------------- helpers */

	/** AtlasAR Cloud, as far as these tests need it. */
	public function answer( $pre, $args, $url ) {
		if ( 0 !== strpos( $url, 'https://cloud.example.com/' ) ) {
			return new WP_Error( 'http_request_failed', 'no requests in tests: ' . $url );
		}
		$path          = substr( $url, strlen( 'https://cloud.example.com' ) );
		$method        = $args['method'];
		$this->calls[] = array( 'method' => $method, 'path' => $path, 'args' => $args );
		$found         = null;
		foreach ( $this->answers as $rule => $answer ) {
			if ( 0 === strpos( $method . ' ' . $path, $rule ) ) {
				$found = $answer;
			}
		}
		if ( null === $found && 0 === strpos( $path, '/files/' ) ) {
			$found = array( 200, file_get_contents( ATLAS_AR_PLUGIN_PATH . 'admin/images/atlas-ar-demo.glb' ) );
		}
		if ( null === $found || is_wp_error( $found ) ) {
			return $found ? $found : new WP_Error( 'http_request_failed', 'no answer for ' . $method . ' ' . $path );
		}
		$body = is_array( $found[1] ) ? wp_json_encode( $found[1] ) : $found[1];
		if ( ! empty( $args['filename'] ) ) {
			file_put_contents( $args['filename'], $body ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- what the HTTP API does for a streamed download.
			$body = '';
		}
		return array( 'headers' => array(), 'body' => $body, 'response' => array( 'code' => $found[0], 'message' => '' ), 'cookies' => array(), 'filename' => $args['filename'] ?? null );
	}

	private function offer( $status, $left ) {
		return array( 'status' => $status, 'available' => 'open' === $status, 'limit' => 5, 'used' => 5 - $left, 'left' => $left, 'in_progress' => 0, 'credit_resets_at' => null, 'ends_at' => null, 'consent_required' => true );
	}

	private function ready() {
		$this->answers['GET /v1/models/'] = array( 200, array( 'id' => 'mdl_claude1', 'status' => 'ready', 'generator' => 'claude', 'files' => array( 'glb' => 'https://cloud.example.com/files/mug.glb' ) ) );
	}

	/** Play a connected site without touching the site's own connection. */
	private function connect( $key = self::KEY ) {
		$seal = new ReflectionMethod( AR_TRY_ON_Cloud::class, 'seal' );
		$seal->setAccessible( true );
		$value = array( 'key' => '' === $key ? '' : $seal->invoke( null, $key ), 'approval' => 'active', 'key_prefix' => 'ar_test_0123' );
		$this->filter( 'pre_option_' . AR_TRY_ON_Cloud::OPTION, function () use ( $value ) { return $value; }, 20 + count( $this->filters ) );
	}

	private function post( array $args = array() ) {
		if ( ! $this->attachment ) {
			$copy = wp_upload_bits( 'claude-test-photo.jpg', null, file_get_contents( $this->photo ) );
			$this->attachment = wp_insert_attachment( array( 'post_mime_type' => 'image/jpeg', 'post_title' => 'Claude test photo', 'post_status' => 'inherit' ), $copy['file'] );
		}
		return $this->rest( 'POST', array_filter( array_merge( array( 'photo_id' => $this->attachment, 'name' => 'Mug', 'height_cm' => 9.5, 'consent' => true ), $args ), function ( $v ) { return null !== $v; } ) );
	}

	private function rest( $method, array $args = array() ) {
		$r = new WP_REST_Request( $method, self::ROUTE );
		foreach ( $args as $k => $v ) {
			$r->set_param( $k, $v );
		}
		return rest_ensure_response( rest_do_request( $r ) );
	}

	private function sent( $method ) {
		return array_values( array_filter( $this->calls, function ( $c ) use ( $method ) { return $method === $c['method']; } ) );
	}

	private function models() {
		return array_map( 'intval', get_posts( array( 'post_type' => AR_TRY_ON_Library::POST_TYPE, 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids', 'orderby' => 'ID', 'order' => 'ASC' ) ) );
	}

	private function image( $name, $kind ) {
		$path = trailingslashit( get_temp_dir() ) . wp_generate_password( 8, false ) . '-' . $name;
		$im   = imagecreatetruecolor( 40, 30 );
		imagefill( $im, 0, 0, imagecolorallocate( $im, 160, 96, 48 ) );
		call_user_func( 'image' . $kind, $im, $path );
		return $path;
	}

	private function user( $role ) {
		$id = wp_insert_user( array( 'user_login' => 'arclaude_' . $role . '_' . wp_generate_password( 6, false ), 'user_pass' => wp_generate_password( 24 ), 'role' => $role ) );
		$this->users[] = $id;
		return $id;
	}

	private function filter( $name, $fn, $priority = 10, $args = 1 ) {
		add_filter( $name, $fn, $priority, $args );
		$this->filters[] = array( $name, $fn, $priority );
	}

	private function assertWPError( $value ) {
		$this->assertInstanceOf( WP_Error::class, $value );
	}
}
