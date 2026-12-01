<?php
 /**
 Plugin Name:  Captivate Sync&trade;
 Plugin URI:   https://captivate.fm/sync
 Description:  Captivate Sync&trade; is the WordPress podcasting plugin from Captivate.fm. Publish directly from your WordPress site or your Captivate podcast hosting account and stay in-sync wherever you are!
 Version:      3.3.5
 Author:       Captivate Audio Ltd
 Author URI:   https://www.captivate.fm
 **/

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

if ( ! defined( 'CFMH' ) ) {
	define( 'CFMH', plugin_dir_path( __FILE__ ) );
}

if ( ! defined( 'CFMH_URL' ) ) {
	define( 'CFMH_URL', plugin_dir_url( __FILE__ ) );
}

if ( ! defined( 'CFMH_VERSION' ) ) {
	define( 'CFMH_VERSION', '3.3.5' );
}

if ( ! defined( 'CFMH_API_URL' ) ) {
	define( 'CFMH_API_URL', 'https://api.captivate.fm' );
}

if ( ! defined( 'CFMH_CAPTIVATE_URL' ) ) {
	define( 'CFMH_CAPTIVATE_URL', 'https://my.captivate.fm' );
}

if ( ! defined( 'CFMH_PLAYER_URL' ) ) {
	define( 'CFMH_PLAYER_URL', 'https://player.captivate.fm' );
}

if ( ! defined( 'CFMH_MSP_INTERVAL' ) ) {
	define( 'CFMH_MSP_INTERVAL', 15 * MINUTE_IN_SECONDS );
}

if ( ! defined( 'CFMH_WP_ERROR' ) ) {
	define( 'CFMH_WP_ERROR', 'wp_error' );
}

if ( ! defined( 'CFMH_ACF_FIELD_PREFIX' ) ) {
	define( 'CFMH_ACF_FIELD_PREFIX', 'cfm_acf_' );
}

if ( ! defined( 'CFMH_ACF_FIELDS_ALLOWED' ) ) {
	define( 'CFMH_ACF_FIELDS_ALLOWED', ['text', 'textarea', 'select', 'radio', 'wysiwyg', 'number', 'range', 'email', 'url', 'oembed'] );
}

// Check if CFM_Hosting class already exists.
if ( ! class_exists( 'CFM_Hosting' ) ) :

	/**
	 * Main sync class
	 *
	 * @since 1.0
	 */
	class CFM_Hosting {

		/**
		 * Construct
		 *
		 * @since 1.0
		 */
		public function __construct() {
			$this->_init();
		}

		/**
		 * Initialize hooks and includes
		 *
		 * @since 1.0
		 */
		public function _init() {

			// Insert initial data.
			register_activation_hook( __FILE__, array( $this, '_install' ) );

			// Scheduler
			add_filter( 'cron_schedules', array( $this, '_custom_cron_schedules' ) );
			register_activation_hook( __FILE__, array( $this, '_set_scheduler' ) );
			register_deactivation_hook( __FILE__, array( $this, '_clear_scheduler' ) );

			// Hooks, includes and authentication.
			$this->_load_includes();
			$this->_load_hooks();
			$this->_authentication();

			add_action( 'rest_api_init', function () {
				register_rest_route(
					'captivate-sync/v1',
					'/sync',
					array(
						'methods'             => WP_REST_Server::CREATABLE,
						'callback'            => '_captivate_sync',
						'permission_callback' => '_captivate_sync_permission_check',
					)
				);
			} );

			function _captivate_sync_permission_check( WP_REST_Request $request ) {
				$params   = $request->get_params();
				$sync_key = isset( $params['sync_key'] ) ? $params['sync_key'] : null;

				// Reject missing, non-string, or boolean/array/numeric-juggled keys early.
				if ( ! is_string( $sync_key ) || '' === $sync_key ) {
					return new WP_Error(
						'rest_forbidden',
						__( 'Missing or invalid sync key.', 'captivate-sync' ),
						array( 'status' => 401 )
					);
				}

				return true;
			}

			function _captivate_sync( WP_REST_Request $request ) {
				$data            = $request->get_params();
				$sync_key        = isset( $data['sync_key'] ) ? $data['sync_key'] : null;
				$show_id         = isset( $data['show_id'] ) ? sanitize_text_field( (string) $data['show_id'] ) : '';
				$episode_id      = isset( $data['episode_id'] ) ? sanitize_text_field( (string) $data['episode_id'] ) : '';
				$event_operation = isset( $data['event_operation'] ) && is_string( $data['event_operation'] )
					? strtoupper( trim( $data['event_operation'] ) )
					: '';

				if ( ! is_string( $sync_key ) || '' === $sync_key || '' === $show_id ) {
					return new WP_Error(
						'captivate_sync_bad_request',
						__( 'Sync key and show ID are required.', 'captivate-sync' ),
						array( 'status' => 400 )
					);
				}

				$current_shows = cfm_get_show_ids();
				if ( ! is_array( $current_shows ) || ! in_array( $show_id, $current_shows, true ) ) {
					return new WP_Error(
						'captivate_sync_invalid_show',
						__( 'Unknown show ID.', 'captivate-sync' ),
						array( 'status' => 404 )
					);
				}

				$stored_key = cfm_get_show_info( $show_id, 'sync_key' );
				if ( ! is_string( $stored_key ) || '' === $stored_key || ! hash_equals( $stored_key, $sync_key ) ) {
					return new WP_Error(
						'captivate_sync_forbidden',
						__( 'Invalid sync key.', 'captivate-sync' ),
						array( 'status' => 403 )
					);
				}

				if ( $episode_id ) {
					switch ( $event_operation ) {
						case 'CREATE':
							cfm_sync_wp_episode( $show_id, $episode_id, 'create' );
							break;
						case 'UPDATE':
							cfm_sync_wp_episode( $show_id, $episode_id, 'update' );
							break;
						case 'DELETE':
							// Verify deletion with Captivate before trashing or deleting the local episode.
							if ( function_exists( 'cfm_verify_episode_deleted' ) ) {
								$verified = cfm_verify_episode_deleted( $show_id, $episode_id );
								if ( true !== $verified ) {
									return new WP_Error(
										'captivate_sync_unverified_delete',
										__( 'Episode deletion could not be verified with Captivate.', 'captivate-sync' ),
										array( 'status' => 409 )
									);
								}
							}
							cfm_sync_wp_episode( $show_id, $episode_id, 'delete' );
							break;
						default:
							return new WP_Error(
								'captivate_sync_invalid_operation',
								__( 'Unsupported event operation.', 'captivate-sync' ),
								array( 'status' => 400 )
							);
					}

					return new WP_REST_Response(
						array(
							'status'          => 'ok',
							'show_id'         => $show_id,
							'episode_id'      => $episode_id,
							'event_operation' => $event_operation,
						),
						200
					);
				} else {
					if ( 'UPDATE' === $event_operation ) {
						// sync show information.
						cfm_sync_shows( $show_id );

						return new WP_REST_Response(
							array(
								'status'          => 'ok',
								'show_id'         => $show_id,
								'event_operation' => 'UPDATE',
							),
							200
						);
					}
				}

				return new WP_Error(
					'captivate_sync_invalid_operation',
					__( 'Invalid sync parameters.', 'captivate-sync' ),
					array( 'status' => 400 )
				);
			}

		}

		/**
		 * Create database table for shows
		 *
		 * @since 1.0
		 */
		public static function _install() {

			global $wpdb;

			// cfm_shows table.
			$cfm_shows           = $wpdb->prefix . 'cfm_shows';
			$cfm_shows_structure = "
				CREATE TABLE IF NOT EXISTS $cfm_shows(
					id bigint(20) NOT NULL AUTO_INCREMENT,
					show_id varchar(40) NOT NULL,
					cfm_option varchar(100) NOT NULL,
					cfm_value longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci NULL DEFAULT '',
					PRIMARY KEY (id)
				) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci;
			";

			require_once ABSPATH . 'wp-admin/includes/upgrade.php';

			dbDelta( $cfm_shows_structure );

			// change table collation - for existing users.
			$wpdb->query( "ALTER TABLE $cfm_shows CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci" );

			// clear plugin update notice.
			update_option( 'cfm_plugin_updated', '1' );

		}

		/**
		 * Set scheduler
		 *
		 * @since 1.0
		 */
		public static function _set_scheduler() {

			// Set schedule to get new episodes from captivate and insert to WP.
			if ( ! wp_next_scheduled( 'cfm_sync_new_episodes' ) ) {
				wp_schedule_event( time(), 'hourly', 'cfm_sync_new_episodes' );
			}

			// Set schedule to update existing episodes
			if ( ! wp_next_scheduled( 'cfm_sync_existing_episodes' ) ) {
				// 30-minute offset
				wp_schedule_event( time() + 1800, 'cfm_90min', 'cfm_sync_existing_episodes' );
			}

			// Set schedule to update show information
			if ( ! wp_next_scheduled( 'cfm_sync_show_information' ) ) {
				// 15-minute offset
				wp_schedule_event( time() + 900, 'cfm_150min', 'cfm_sync_show_information' );
			}

			// clear old schedules if exists
			if ( wp_next_scheduled( 'cfm_sync_update_episodes' ) ) {
				wp_clear_scheduled_hook( 'cfm_sync_update_episodes' );
			}

		}

		/**
		 * Clear scheduler
		 *
		 * @since 1.0
		 */
		public static function _clear_scheduler() {
			wp_clear_scheduled_hook( 'cfm_sync_new_episodes' );
			wp_clear_scheduled_hook( 'cfm_sync_existing_episodes' );
			wp_clear_scheduled_hook( 'cfm_sync_show_information' );
		}

		/**
		 * Custom schedules
		 *
		 * @since 3.2.0
		 */
		public static function _custom_cron_schedules($schedules = array()) {

			// every 90 minutes (1.5 hours)
			$schedules['cfm_90min'] = array(
				'interval' => 5400,
				'display'  => __( 'Every 90 minutes' ),
			);

			 // every 150 minutes (2.5 hours)
			 $schedules['cfm_150min'] = array(
				'interval' => 9000,
				'display'  => __( 'Every 150 minutes' ),
			);

			return $schedules;
		}

		/**
		 * Load includes
		 *
		 * @since 1.0
		 */
		private function _load_includes() {

			include_once CFMH . 'inc/functions.php';
			include_once CFMH . 'inc/class-captivate-sync-data.php';
			include_once CFMH . 'inc/class-captivate-sync-front.php';
			include_once CFMH . 'inc/class-captivate-sync-shortcode.php';

			include_once CFMH . 'inc/class-captivate-sync-settings.php';

			if ( is_admin() ) :
				include_once CFMH . 'inc/class-captivate-sync-admin.php';
				include_once CFMH . 'inc/class-captivate-sync-authentication.php';
				include_once CFMH . 'inc/class-captivate-sync-manage-shows.php';
				include_once CFMH . 'inc/class-captivate-sync-manage-episodes.php';
				include_once CFMH . 'inc/class-captivate-sync-publish-episode.php';
			endif;
		}

		/**
		 * Load hooks
		 *
		 * @since 1.0
		 */
		private function _load_hooks() {

			add_action( 'init', array( 'CFMH_Hosting_Data', 'register' ) );
			add_action( 'init', array( 'CFMH_Hosting_Data', 'unregister' ), 100 );

			// publish missed scheduled episodes
			add_action( 'init', array( $this, 'publish_missed_scheduled' ), 0 );

			// set show page.
			add_action( 'pre_get_posts', array( 'CFMH_Hosting_Front', 'index_page' ), 100 );

			// deactivate episodes.
			add_action( 'pre_get_posts', array( 'CFMH_Hosting_Front', 'deactivate_episodes' ), 100 );
			add_filter( 'wp_robots', array( 'CFMH_Hosting_Front', 'deactivate_episodes_robots' ), 100 );

			// captivate_podcast rewrite slug.
			add_filter( 'register_post_type_args', array( 'CFMH_Hosting_Front', 'register_post_type_args' ), 10, 2 );

			add_filter( 'the_title', array( 'CFMH_Hosting_Front', 'title_filter' ), 10, 2 );

			// remove captivate_podcast edit link.
			add_filter( 'edit_post_link', array( 'CFMH_Hosting_Front', 'edit_post_link' ) );

			// meta data.
			add_action( 'wp_head', array( 'CFMH_Hosting_Front', 'add_meta_data' ), 30 );

			// rss feed.
			add_action( 'wp_head', array( 'CFMH_Hosting_Front', 'add_show_feed_rss' ), 1 );

			// player api.
			add_action( 'wp_enqueue_scripts', array( 'CFMH_Hosting_Front', 'assets' ) );

			// replace content with shownotes_rendered.
			add_filter( 'the_content', array( 'CFMH_Hosting_Front', 'shownotes_rendered' ), 10 );

			// add custom field to episodes.
			add_filter( 'the_content', array( 'CFMH_Hosting_Front', 'pw_content_filter' ), 11 );

			// ACF
			add_filter( 'the_content', array( 'CFMH_Hosting_Front', 'acf_fields_on_content' ), 11 );

			// add episode video to single episode.
			add_filter( 'the_content', array( 'CFMH_Hosting_Front', 'embed_episode_video' ), 11 );

			// add player to episodes.
			add_filter( 'the_excerpt', array( 'CFMH_Hosting_Front', 'content_filter' ), 12 );
			add_filter( 'the_content', array( 'CFMH_Hosting_Front', 'content_filter' ), 12 );

			// transcription.
			add_filter( 'the_content', array( 'CFMH_Hosting_Front', 'content_transcript' ), 13 );

			// auto-timestamp.
			add_filter( 'the_content', array( 'CFMH_Hosting_Front', 'content_auto_timestamp' ), 13 );

			// dynamic text.
			add_filter( 'the_excerpt', array( 'CFMH_Hosting_Front', 'content_dynamic_text' ), 14 );
			add_filter( 'the_content', array( 'CFMH_Hosting_Front', 'content_dynamic_text' ), 14 );

			// use artwork as featured image.
			add_filter( 'wp_get_attachment_image_src', array( 'CFMH_Hosting_Front', 'use_artwork' ), 20, 4 );
			add_filter( 'has_post_thumbnail', array( 'CFMH_Hosting_Front', 'filter_has_post_thumbnail' ), 10, 2 );
			add_filter( 'post_thumbnail_html', array( 'CFMH_Hosting_Front', 'default_post_thumbnail_html' ), 20, 5 );

			// redirect old slug to new slug - for podcasts with selected page mapping.
			add_filter( 'template_redirect', array( 'CFMH_Hosting_Front', 'redirect_old_slug' ) );

			// shortcode.
			add_action( 'admin_enqueue_scripts', array( 'CFM_Hosting_Shortcode', 'assets' ) );
			add_shortcode( 'cfm_captivate_episodes', array( 'CFM_Hosting_Shortcode', 'episodes_list' ) );

			add_action('wp_ajax_shortcode-loadmore', array( 'CFM_Hosting_Shortcode', 'shortcode_loadmore' ) );
			add_action('wp_ajax_nopriv_shortcode-loadmore', array( 'CFM_Hosting_Shortcode', 'shortcode_loadmore' ) );

			// Get new episodes from captivate and insert to WP
			add_action( 'cfm_sync_new_episodes', array( $this, 'get_new_episodes' ) );

			// Update episodes on WP
			add_action( 'cfm_sync_existing_episodes', array( $this, 'update_existing_episodes' ) );

			// Update show information on WP
			add_action( 'cfm_sync_show_information', array( $this, 'sync_show_information' ) );

			if ( is_admin() ) :

				// restrictions.
				add_action( 'current_screen', array( 'CFMH_Hosting_Admin', 'restrict_other_admin_pages' ) );

				// show settings.
				add_action( 'admin_enqueue_scripts', array( 'CFMH_Hosting_Admin', 'assets' ), 20 );
				add_action( 'admin_menu', array( 'CFMH_Hosting_Admin', 'menus' ) );

				// user authentication.
				add_action( 'admin_enqueue_scripts', array( 'CFMH_Hosting_Authentication', 'assets' ), 20 );
				add_action( 'admin_init', array( 'CFMH_Hosting_Authentication', 'redirect_to_authentication' ) );
				add_action( 'wp_ajax_create-authentication', array( 'CFMH_Hosting_Authentication', 'create_authentication' ) );
				add_action( 'wp_ajax_remove-authentication', array( 'CFMH_Hosting_Authentication', 'remove_authentication' ) );

				// my podcasts.
				add_action( 'admin_enqueue_scripts', array( 'CFMH_Hosting_Manage_Shows', 'assets' ), 20 );
				add_action( 'wp_ajax_manage-captivate-shows', array( 'CFMH_Hosting_Manage_Shows', 'manage_captivate_shows' ) );
				add_action( 'wp_ajax_select-captivate-shows', array( 'CFMH_Hosting_Manage_Shows', 'select_captivate_shows' ) );
				add_action( 'wp_ajax_load-shows', array( 'CFMH_Hosting_Manage_Shows', 'load_shows' ) );
				add_action( 'wp_ajax_sync-shows', array( 'CFMH_Hosting_Manage_Shows', 'sync_shows' ) );
				add_action( 'wp_ajax_sync-show', array( 'CFMH_Hosting_Manage_Shows', 'sync_show' ) );
				add_action( 'wp_ajax_load-show-settings', array( 'CFMH_Hosting_Manage_Shows', 'load_show_settings' ) );
				add_action( 'wp_ajax_save-show-settings', array( 'CFMH_Hosting_Manage_Shows', 'save_show_settings' ) );

				add_action( 'wp_ajax_set-show-page', array( 'CFMH_Hosting_Manage_Shows', 'set_show_page' ) );
				add_action( 'wp_ajax_set-show-author', array( 'CFMH_Hosting_Manage_Shows', 'set_show_author' ) );
				add_action( 'wp_ajax_set-display-episodes', array( 'CFMH_Hosting_Manage_Shows', 'set_display_episodes' ) );

				// my episodes.
				add_action( 'admin_enqueue_scripts', array( 'CFMH_Hosting_Manage_Episodes', 'assets' ), 20 );
				add_action( 'wp_ajax_share-episode', array( 'CFMH_Hosting_Manage_Episodes', 'share_episode' ) );
				add_action( 'wp_ajax_toggle-episode', array( 'CFMH_Hosting_Manage_Episodes', 'toggle_episode' ) );
				add_action( 'wp_ajax_trash-episode', array( 'CFMH_Hosting_Manage_Episodes', 'delete_episode' ) );

				// publish episode.
				add_action( 'admin_enqueue_scripts', array( 'CFMH_Hosting_Publish_Episode', 'assets' ), 20 );
				add_action( 'admin_post_form_publish_episode', array( 'CFMH_Hosting_Publish_Episode', 'publish_episode_save' ) );
				add_action( 'wp_ajax_add-webcategory', array( 'CFMH_Hosting_Publish_Episode', 'add_webcategory' ) );
				add_action( 'wp_ajax_add-webtags', array( 'CFMH_Hosting_Publish_Episode', 'add_webtags' ) );

				add_action( 'wp_ajax_duplicate-episode', array( 'CFMH_Hosting_Publish_Episode', 'duplicate_episode' ) );
				add_action( 'wp_ajax_save-acf-fields', array( 'CFMH_Hosting_Publish_Episode', 'save_acf_fields' ) );

				add_action( 'wp_ajax_change-shownotes-template', array( 'CFMH_Hosting_Publish_Episode', 'change_shownotes_template' ) );
				add_action( 'wp_ajax_insert-static-block', array( 'CFMH_Hosting_Publish_Episode', 'insert_static_block' ) );
				add_action( 'wp_ajax_insert-static-shortcode', array( 'CFMH_Hosting_Publish_Episode', 'insert_static_shortcode' ) );

				add_action( 'wp_ajax_render-dt-variables', array( 'CFMH_Hosting_Publish_Episode', 'render_dt_variables' ) );

				// settings.
				add_action( 'wp_ajax_save-settings', array( 'CFMH_Hosting_Settings', 'save_settings' ) );

				// shortcode.
				add_action( 'wp_ajax_shortcode-load-episodes', array( 'CFM_Hosting_Shortcode', 'shortcode_load_episodes' ) );
				add_action( 'wp_ajax_save-shortcode', array( 'CFM_Hosting_Shortcode', 'save_shortcode' ) );

				// user podcast management.
				add_action( 'edit_user_profile', array( 'CFMH_Hosting_Admin', 'add_user_podcast_management' ) );
				add_action( 'edit_user_profile_update', array( 'CFMH_Hosting_Admin', 'update_user_podcast_management' ) );

				// admin footer.
				add_action( 'admin_footer', array( 'CFMH_Hosting_Admin', 'admin_footer' ) );

				// body class.
				add_filter( 'admin_body_class', array( 'CFMH_Hosting_Admin', 'body_class' ) );

				// extend timeout.
				add_filter( 'http_request_timeout', 'CFMH_timeout_extend' );
				function CFMH_timeout_extend( $time ) {
					// Default timeout is 5.
					return 500;
				}

			endif;

		}

		/**
		 * Generate user authentication
		 *
		 * @since 1.0
		 *
		 * @return void
		 */
		private function _authentication() {

			if ( is_admin() ) :

				if ( ! get_transient( 'cfm_authentication_token' ) && get_option( 'cfm_authentication_id' ) ) {

					$request = wp_remote_post( CFMH_API_URL . '/authenticate/pw', array(
						'timeout' => 500,
						'body' => array(
							'username' => get_option( 'cfm_authentication_id' ),
							'token'    => get_option( 'cfm_authentication_key' ),
						),
					) );

					// Debugging.
					cfm_generate_log( 'GENERATE AUTHENTICATION', $request );

					if ( ! is_wp_error( $request ) && 'Unauthorized' != $request['body'] && is_array( $request ) ) {

						$request = json_decode( $request['body'] );
						$user_name = $request->user->first_name . ' ' . $request->user->last_name;

						set_transient( 'cfm_authentication_token', $request->user->token, 3600 * 24 * 7 );
						update_option( 'cfm_authentication_name', $user_name );

						return $request->user->token;

					}
					else {
						set_transient( 'cfm_authentication_token', 'FAILED', 3600 );
					}
				}

			endif;
		}

		/**
		 * Check timestamp from transient and publish all missed scheduled episodes
		 *
		 * @since 1.1.0
		 * @return none
		 */
		public static function publish_missed_scheduled() {

			$last_scheduled_missed_time = get_transient( 'wp_scheduled_missed_time' );

			$time = current_time( 'timestamp', 0 );

			if ( false !== $last_scheduled_missed_time && absint( $last_scheduled_missed_time ) > ( $time - CFMH_MSP_INTERVAL ) ) {
				return;
			}

			set_transient( 'wp_scheduled_missed_time', $time, CFMH_MSP_INTERVAL );

			global $wpdb;

			$sql_query = "
				SELECT
				ID
				FROM {$wpdb->posts}
				WHERE ( ( post_date > 0 && post_date <= %s ) )
				AND post_status = 'future'
				AND post_type = 'captivate_podcast'
				LIMIT 0, %d
			";

			$sql = $wpdb->prepare( $sql_query, current_time( 'mysql', 0 ), 5 );

			$scheduled_post_ids = $wpdb->get_col( $sql );

			if ( ! count( $scheduled_post_ids ) ) {
				return;
			}

			foreach ( $scheduled_post_ids as $scheduled_post_id ) {
				if ( ! $scheduled_post_id ) {
					continue;
				}

				wp_publish_post( $scheduled_post_id );
			}
		}

		/**
		 * Get new episodes
		 *
		 * @since 1.0
		 * @return void
		 */
		public static function get_new_episodes() {

			$autosync_new_episodes = CFMH_Hosting_Settings::get_settings( 'autosync_new_episodes', '1' );

			if ( $autosync_new_episodes !== '0' ) {
				$current_shows = cfm_get_show_ids();

				if ( !empty($current_shows) ) {
					foreach ($current_shows as $show_id) {
						try {
							cfm_sync_episodes($show_id, array('create'));
						} catch (Exception $e) {
							cfm_generate_log("AUTOSYNC-NEW-EPISODES ({$show_id})", $e->getMessage());
							continue;
						}
					}
				}
			}

		}

		/**
		 * Update existing episodes
		 *
		 * @since 3.2.0
		 * @return void
		 */
		public static function update_existing_episodes() {

			$autosync_existing_episodes = CFMH_Hosting_Settings::get_settings( 'autosync_existing_episodes', '1' );

			if ( $autosync_existing_episodes !== '0' ) {
				$current_shows = cfm_get_show_ids();

				if ( !empty($current_shows) ) {
					foreach ($current_shows as $show_id) {
						try {
							cfm_sync_episodes($show_id, array('update', 'delete'));
						} catch (Exception $e) {
							cfm_generate_log("AUTOSYNC-UPDATE-EPISODES ({$show_id})", $e->getMessage());
							continue;
						}
					}
				}
			}

		}

		/**
		 * Sync show info
		 *
		 * @since 3.2.0
		 * @return void
		 */
		public static function sync_show_information() {

			$autosync_show_information = CFMH_Hosting_Settings::get_settings( 'autosync_show_information', '1' );

			if ( $autosync_show_information !== '0' ) {
				$current_shows = cfm_get_show_ids();

				if ( !empty($current_shows) ) {
					foreach ($current_shows as $show_id) {
						try {
							cfm_sync_shows($show_id);
						} catch (Exception $e) {
							cfm_generate_log("AUTOSYNC-SHOWINFO ({$show_id})", $e->getMessage());
							continue;
						}
					}
				}
			}

		}

	}

	new CFM_Hosting();

endif;
