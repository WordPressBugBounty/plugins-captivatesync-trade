<?php
/**
 * Used for admin data
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

if ( ! class_exists( 'CFMH_Hosting_Authentication' ) ) :

	if ( function_exists( 'set_time_limit' ) ) {
		set_time_limit( 0 );
	}

	/**
	 * Hosting Dashboard Admin class
	 *
	 * @since 1.0
	 */
	class CFMH_Hosting_Authentication {

		/**
		 * Enqueueu assets
		 *
		 * @since 1.0
		 */
		public static function assets() {

			$current_screen = get_current_screen();

			$allowed_screens = array(
				'toplevel_page_cfm-hosting-credentials',
				'admin_page_cfm-hosting-credentials',
				'captivate-sync_page_cfm-hosting-credentials',
			);

			if ( in_array( $current_screen->id, $allowed_screens ) ) :
				wp_enqueue_script( 'cfm-authentication', CFMH_URL . 'captivate-sync-assets/js/dist/authentication-min.js', array( 'jquery' ), CFMH_VERSION, true );
			endif;

		}

		/**
		 * Redirect if unauthorized.
		 *
		 * Redirect my shows to authentication page if not authorized.
		 *
		 * @return redirect
		 * @since 1.0
		 */
		public static function redirect_to_authentication() {

		    global $pagenow;

		    # Check current admin page.
		    if ( $pagenow == 'admin.php' && isset($_GET['page']) && $_GET['page'] == 'cfm-hosting-podcasts' ) {

		    	if ( ! cfm_user_authentication() ) {
					wp_redirect( admin_url( 'admin.php?page=cfm-hosting-credentials' ) );
					exit;
				}

		    }

		}

		/**
		 * Create authentication
		 *
		 * @since 1.0
		 * @return redirect
		 */
		public static function create_authentication() {

			if ( ! current_user_can( 'edit_others_posts' ) ) {
				echo esc_html__( 'ERROR: Unauthorized request.', 'text-domain' );
				wp_die();
			}

			$nonce = isset( $_POST['_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_nonce'] ) ) : '';

			if ( ! $nonce || ! wp_verify_nonce( $nonce, '_cfm_nonce' ) ) {
				echo esc_html__( 'Something went wrong! Please refresh the page and try again.', 'text-domain' );
				wp_die();
			}

			$auth_id  = isset( $_POST['auth_id'] ) ? sanitize_text_field( wp_unslash( $_POST['auth_id'] ) ) : '';
			$auth_key = isset( $_POST['auth_key'] ) ? sanitize_text_field( wp_unslash( $_POST['auth_key'] ) ) : '';

			if ( empty( $auth_id ) || empty( $auth_key ) ) {
				echo esc_html__( 'Please fill in the required fields.', 'text-domain' );
				wp_die();
			}

			if ( get_transient( 'cfm_authentication_token' ) ) {
				echo esc_html__( 'Authentication token already exists.', 'text-domain' );
				wp_die();
			}

			$request = wp_remote_post(
				CFMH_API_URL . '/authenticate/pw',
				array(
					'timeout' => 500,
					'body'    => array(
						'username' => $auth_id,
						'token'    => $auth_key,
					),
				)
			);

			// Debugging.
			cfm_generate_log( 'CREATE AUTHENTICATION', $request );

			if ( is_wp_error( $request ) || ! is_array( $request ) || 'Unauthorized' === wp_remote_retrieve_body( $request ) ) {
				set_transient( 'cfm_authentication_token', 'FAILED', 3600 );
				echo esc_html__( 'Authentication failed.', 'text-domain' );
				wp_die();
			}

			$data      = json_decode( wp_remote_retrieve_body( $request ) );
			$user_name = $data->user->first_name . ' ' . $data->user->last_name;

			set_transient( 'cfm_authentication_token', $data->user->token, 3600 * 24 * 7 );

			update_option( 'cfm_authentication_id', $auth_id );
			update_option( 'cfm_authentication_key', $auth_key );
			update_option( 'cfm_authentication_name', $user_name );
			update_option( 'cfm_authentication_date_added', current_time( 'mysql' ) );

			// create own db table for subsite.
			if ( is_multisite() ) {
				global $wpdb;

				// cfm_shows table.
				$cfm_shows           = $wpdb->prefix . 'cfm_shows';
				$cfm_shows_structure = "
					CREATE TABLE IF NOT EXISTS `{$cfm_shows}`(
						id bigint(20) NOT NULL AUTO_INCREMENT,
						show_id varchar(40) NOT NULL,
						cfm_option varchar(100) NOT NULL,
						cfm_value longtext CHARACTER SET utf8 COLLATE utf8_general_ci NULL DEFAULT '',
						PRIMARY KEY (id)
					) DEFAULT CHARACTER SET utf8 COLLATE utf8_general_ci;
				";

				require_once ABSPATH . 'wp-admin/includes/upgrade.php';

				dbDelta( $cfm_shows_structure );
			}

			echo 'success';

			wp_die();

		}

		/**
		 * Remove authentication
		 *
		 * @since 1.0
		 * @return array | string
		 */
		public static function remove_authentication() {

			if ( ! current_user_can( 'manage_options' ) ) {
				echo esc_html__( 'ERROR: Unauthorized request.', 'text-domain' );
				wp_die();
			}

			$nonce = isset( $_POST['_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_nonce'] ) ) : '';

			if ( ! $nonce || ! wp_verify_nonce( $nonce, '_cfm_nonce' ) ) {
				echo esc_html__( 'Something went wrong! Please refresh the page and try again.', 'text-domain' );
				wp_die();
			}

			// delete all shows.
			$current_shows = cfm_get_show_ids();

			if ( ! empty( $current_shows ) ) {

				foreach ( $current_shows as $show_id ) {
					$disconnect_show = cfm_disconnect_captivate_show( $show_id );
					if ( $disconnect_show ) {
						// success - do nothing.
					}
				}

				// delete show info.
				global $wpdb;
				$table_name = $wpdb->prefix . 'cfm_shows';
				$wpdb->query( "TRUNCATE TABLE `{$table_name}`" );
			}

			// delete user credentials.
			delete_option( 'cfm_authentication_id' );
			delete_option( 'cfm_authentication_key' );
			delete_transient( 'cfm_authentication_token' );
			update_option( 'cfm_authentication_date_removed', current_time( 'mysql' ) );

			echo 'success';

			wp_die();

		}

	}

endif;
