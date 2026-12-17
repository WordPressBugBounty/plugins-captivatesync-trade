<?php
/**
 * Used for general settings
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

if ( ! class_exists( 'CFMH_Hosting_Settings' ) ) :

	/**
	 * Hosting Dashboard Settings class
	 *
	 * @since 3.2.0
	 */
	class CFMH_Hosting_Settings {

		/**
		 * Save settings
		 *
		 * @since 3.0
		 * @return string
		 */
		public static function save_settings() {

			if ( ! current_user_can( 'manage_options' ) ) {
				echo esc_html__( 'ERROR: Unauthorized request.', 'text-domain' );
				wp_die();
			}

			$nonce = isset( $_POST['_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_nonce'] ) ) : '';

			if ( ! $nonce || ! wp_verify_nonce( $nonce, '_cfm_nonce' ) ) {
				echo esc_html__( 'Something went wrong! Please refresh the page and try again.', 'text-domain' );
				wp_die();
			}

			if ( ! isset( $_POST['form_data'] ) ) {
				echo esc_html__( 'Missing settings data. Please refresh the page and try again.', 'text-domain' );
				wp_die();
			}

			// Unslash serialized form array before processing each row.
			$form_data = wp_unslash( $_POST['form_data'] );

			if ( ! is_array( $form_data ) || empty( $form_data ) ) {
				echo esc_html__( 'Invalid settings data. Please refresh the page and try again.', 'text-domain' );
				wp_die();
			}

			$general_settings = array();
			$shows            = cfm_get_shows();
			$index_page_info  = array();

			foreach ( $form_data as $row ) {
				if ( ! is_array( $row ) || ! isset( $row['name'], $row['value'] ) ) {
					continue;
				}

				$name  = sanitize_text_field( $row['name'] );
				$value = $row['value'];

				// Make sure slugs are saved as slugs.
				if ( 'archive_slug' === $name || 'category_archive_slug' === $name || 'tag_archive_slug' === $name ) {
					$general_settings[ $name ] = sanitize_title( $value );
				} elseif ( 'single_slug' === $name ) {
					$slug                        = sanitize_title( $value );
					$general_settings[ $name ] = $slug;

					// Get shows with no index_page assigned.
					if ( ! empty( $shows ) ) {
						foreach ( $shows as $show ) {
							// Update Captivate shows URL that is not mapped.
							if ( '0' == $show['index_page'] || '' == $show['index_page'] ) {
								$index_page_info['captivate_sync_url'] = home_url( '/' . $slug . '/' );

								$update_index_page = wp_remote_request(
									CFMH_API_URL . '/shows/' . $show['id'] . '/sync/url',
									array(
										'timeout' => 500,
										'body'    => $index_page_info,
										'method'  => 'PUT',
										'headers' => array(
											'Authorization' => 'Bearer ' . get_transient( 'cfm_authentication_token' ),
										),
									)
								);

								// Debugging.
								cfm_generate_log( 'SETTINGS - UPDATE INDEX PAGE', $update_index_page );
							}
						}
					}
				} elseif ( 'season_episode_number_text' === $name || 'bonus_trailer_text' === $name ) {
					// Accept extra whitespace for season/episode and bonus/trailer text formats.
					$general_settings[ $name ] = wp_filter_kses( $value );
				} else {
					$general_settings[ $name ] = sanitize_text_field( $value );
				}
			}

			update_option( 'cfm_general_settings', $general_settings );

			echo 'success';
			wp_die();
		}

		/**
		 * Get settings
		 *
		 * @since 3.2.0
		 * @return string
		 */
		public static function get_settings( $key, $default = '' ) {
			$settings = get_option( 'cfm_general_settings', array() );
			return ( isset( $settings[ $key ] ) && $settings[ $key ] !== '' ) ? $settings[ $key ] : $default;
		}
	}

endif;
