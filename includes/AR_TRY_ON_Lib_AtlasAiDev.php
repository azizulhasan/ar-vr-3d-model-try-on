<?php

namespace AR_TRY_ON; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- Stable internal namespace; renaming risks a Free/Pro update-window fatal (see plan/AR-66).


/**
 * class AR_TRY_ON_Lib_AtlasAiDev
 */
final class AR_TRY_ON_Lib_AtlasAiDev {

    /**
     * Singleton instance
     *
     * @var AR_TRY_ON_Lib_AtlasAiDev
     */
    protected static $instance;

    /**
     * @var AR_TRY_ON
     */
    protected $client = null;

    /**
     * @var AR_TRY_ON
     */
    protected $insights = null;

    /**
     * Promotions Class Instance
     *
     * @var AR_TRY_ON
     */
    public $promotion = null;

    /**
     * Initialize
     *
     * @return AR_TRY_ON_Lib_AtlasAiDev
     */
    public static function instance() {
        if ( is_null( self::$instance ) ) {
            self::$instance = new self();
        }

        return self::$instance;
    }

    /**
     * Class constructor
     *
     * @return void
     * @since 1.0.0
     */
    public function init() {
        if ( ! class_exists( '\AtlasAiDev\AppService\Client' ) ) {
            /** @noinspection PhpIncludeInspection */
            require_once ATLAS_AR_PLUGIN_PATH . 'libs/AtlasAiDev/Client.php';
        }
        // Load Client
        $this->client = new \AtlasAiDev\AppService\Client( 'e0212edbb7ce82838c61d71951c5cb2c', ATLAS_AR_PLUGIN_NAME, ATLAS_AR_ROOT_FILE );
        // Load
        $this->insights  = $this->client->insights(); // Plugin Insights


        // AR-172: admin notices from AtlasAiDev's public GitHub file (like AtlasVoice, TTS-262), for
        // news such as the AtlasAR 3.0 beta. Disclosed in the readme (External services); replaces the
        // old undisclosed gist (AR-61). Only for administrators, in the admin; cached 12 hours; each
        // notice has dates and can be dismissed per user. Editing the file publishes or retires a
        // notice without a release. One file in the free plugin serves Pro users too: a notice's
        // `audience` (free | pro | all) is matched against whether AtlasAR Pro is active.
        // AtlasAR's own class (not the library's shared Promotions, which another plugin may load first).
        $this->promotion = new AR_TRY_ON_Promotions( $this->client );
        // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- Text notices only (JSON), read by the server for administrators; no script, style or picture is loaded from there. Disclosed in the readme.
        $this->promotion->set_source( 'https://raw.githubusercontent.com/atlasaidev/plugins/main/ar-vr-3d-model-try-on-promotions.json' );
        $this->promotion->init();
        add_filter( $this->client->getSlug() . '_promo_audience', array( __CLASS__, 'promo_audience' ) );

        // Initialize
        $this->insightInit();


        // Filter updater api data
        add_filter(
            'AtlasAiDev_' . $this->client->getSlug() . '_plugin_api_info',
            array(
                $this,
                '__plugin_api_info',
            ),
            10,
            1
        );
    }

    /**
     * AR-172: who a notice is for. "pro" only for a site whose AtlasAR Pro has a valid licence (it can
     * unlock the Pro beta); Pro installed without one, or the free plugin alone, is "free". Reads Pro's
     * own licence state when Pro is loaded; nothing is gated by it, it only picks the notice.
     *
     * @return string 'pro' or 'free'
     */
    public static function promo_audience() {
        // Pro running (its constant), not only listed as active.
        if ( ! defined( 'AR_TRY_ON_PRO_VERSION' ) ) {
            return 'free';
        }
        if ( function_exists( 'av3mto_fs' ) ) {
            $fs = av3mto_fs();
            if ( is_object( $fs ) && method_exists( $fs, 'can_use_premium_code' ) ) {
                return $fs->can_use_premium_code() ? 'pro' : 'free';
            }
        }
        return 'pro';
    }

    /**
     * Exclude License data from option dropdown
     *
     * @param $exclude
     *
     * @return array
     */
    public function __exclude_license_option( $exclude ) {
        $exclude[] = 'AtlasAiDev_%_manage_license';

        return $exclude;
    }

    /**
     * Cloning is forbidden.
     *
     * @since 1.0.2
     */
    public function __clone() {
        _doing_it_wrong( __FUNCTION__, esc_html__( 'Cloning is forbidden.', 'ar-vr-3d-model-try-on' ), '1.0.2' );
    }

    /**
     * Initialize Insights
     *
     * @return void
     */
    private function insightInit() {

        $projectSlug = $this->client->getSlug();
        add_filter( $projectSlug . '_what_tracked', array( $this, 'data_we_collect' ), 10, 1 );
        // AR-204: AtlasAR's own notice and deactivation form, so what they say and send is right also
        // when another AtlasAiDev plugin's copy of the library is the one that runs.
        $this->insights->hide_notice();
        $this->insights->init();
        add_action( 'admin_notices', array( $this, 'usage_data_notice' ) );
        AR_TRY_ON_Deactivation::init( $this->insights );
    }

    /**
     * AR-204: asks once whether usage data may be sent, and says exactly what (guideline 7).
     * Same pages, buttons and saved answer as the library's notice it replaces.
     */
    public function usage_data_notice() {
        $slug = $this->client->getSlug();
        if ( ! current_user_can( 'manage_options' ) || $this->insights->__is_local_server()
            || $this->is_tracking_allowed() || 'hide' === get_option( $slug . '_tracking_notice', 'no' ) ) {
            return;
        }
        global $pagenow;
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only reads which admin page this is.
        $page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
        if ( ! ( in_array( $pagenow, array( 'index.php', 'plugins.php' ), true ) && '' === $page ) && $slug !== $page ) {
            return;
        }
        ?>
        <div class="notice notice-info">
            <p><?php esc_html_e( 'Help improve AtlasAR: may it send usage data to AtlasAiDev once a week? It includes your name and email address.', 'ar-vr-3d-model-try-on' ); ?></p>
            <details>
                <summary><?php esc_html_e( 'What is sent', 'ar-vr-3d-model-try-on' ); ?></summary>
                <ul class="ul-disc">
                    <?php foreach ( self::usage_data() as $item ) : ?>
                        <li><?php echo esc_html( $item ); ?></li>
                    <?php endforeach; ?>
                </ul>
                <p><?php esc_html_e( 'Never your products, files or visitors. You can change this any time in AtlasAR under Settings.', 'ar-vr-3d-model-try-on' ); ?>
                    <a href="https://atlasaidev.com/privacy-policy/" target="_blank" rel="noopener"><?php esc_html_e( 'Privacy policy', 'ar-vr-3d-model-try-on' ); ?></a></p>
            </details>
            <p>
                <a href="<?php echo esc_url( $this->insights->get_opt_out_url() ); ?>" class="button"><?php esc_html_e( 'No thanks', 'ar-vr-3d-model-try-on' ); ?></a>
                <a href="<?php echo esc_url( $this->insights->get_opt_in_url() ); ?>" class="button"><?php esc_html_e( 'Allow', 'ar-vr-3d-model-try-on' ); ?></a>
            </p>
        </div>
        <?php
    }

    /**
     * What the weekly usage data holds: Insights::get_tracking_data(), in words. Keep the two, the
     * help texts in the setup and Settings, and the readme (External services) the same.
     *
     * @return string[]
     */
    public static function usage_data() {
        return array(
            __( 'This site’s name, address and language', 'ar-vr-3d-model-try-on' ),
            __( 'The administrator’s name and email addresses', 'ar-vr-3d-model-try-on' ),
            __( 'The site’s public IP address, looked up at icanhazip.com', 'ar-vr-3d-model-try-on' ),
            __( 'WordPress, PHP, database and server versions and settings', 'ar-vr-3d-model-try-on' ),
            __( 'The list of installed plugins (active and inactive) and the theme', 'ar-vr-3d-model-try-on' ),
        );
    }

    /**
     * Set Data Collection description for the tracker
     *
     * @param array $data the library's own line; the list below says it all
     *
     * @return array
     */
    public function data_we_collect( $data ) {
        return array_map( 'esc_html', self::usage_data() );
    }

    /**
     * Get Tracker Data Collection Description Array
     *
     * @return array
     */
    public function get_data_collection_description() {
        return $this->insights->get_data_collection_description();
    }

    /**
     * Add Missing Info for plugin details after fetching through api
     *
     * @param $data
     *
     * @return array
     */
    public function __plugin_api_info( $data ) {
        // house keeping
        if ( isset( $data['homepage'], $data['author'] ) && false === strpos( $data['author'], '<a' ) ) {
            /** @noinspection HtmlUnknownTarget */
            $data['author'] = sprintf( '<a href="%s">%s</a>', $data['homepage'], $data['author'] );
        }
        if ( ! isset( $data['contributors'] ) ) {
            $data['contributors'] = array(
                'hasanazizul' => array(
                    'profile'      => 'https://atlasaidev.com/',
                    'avatar'       => 'https://en.gravatar.com/userimage/227637086/c835cfe932588050eec49c4e0d0e017b.jpeg',
                    'display_name' => 'Azizul Hasan',
                ),
            );
        }
        $sections = array( 'description', 'installation', 'faq', 'screenshots', 'changelog', 'reviews', 'other_notes' );
        foreach ( $sections as $section ) {
            if ( isset( $data['sections'][ $section ] ) && empty( $data['sections'][ $section ] ) ) {
                unset( $data['sections'][ $section ] );
            }
        }

        return $data;
    }

    /**
     * Update Tracker OptIn
     *
     * @param bool $override optional. ignore last send datetime settings if true.
     *
     * @see Insights::send_tracking_data()
     * @return void
     */
    public function trackerOptIn( $override = false ) {
        $this->insights->optIn( $override );
    }

    /**
     * Update Tracker OptOut
     *
     * @return void
     */
    public function trackerOptOut() {
        $this->insights->optOut();
    }

    /**
     * Check if tracking is enable
     *
     * @return bool
     */
    public function is_tracking_allowed() {
        return $this->insights->is_tracking_allowed();
    }

}

