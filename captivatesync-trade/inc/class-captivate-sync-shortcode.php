<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly
}

if ( ! class_exists( 'CFM_Hosting_Shortcode' ) ) :

class CFM_Hosting_Shortcode {

	/**
	 * Enqueue assets
	 *
	 * @since 2.0.1
	 */
	public static function assets() {

		$current_screen = get_current_screen();

		$generate_shortcode_screens = array(
			'toplevel_page_cfm-hosting-shortcode',
			'admin_page_cfm-hosting-shortcode',
			'captivate-sync_page_cfm-hosting-shortcode',
		);

		if ( in_array( $current_screen->id, $generate_shortcode_screens ) ) :

			wp_enqueue_style( 'wp-color-picker' );
			wp_enqueue_script( 'wp-color-picker');

			wp_enqueue_script( 'cfmsync-generate-shortcode', CFMH_URL . 'captivate-sync-assets/js/dist/generate-shortcode-min.js', array(), CFMH_VERSION, true );

		endif;
	}


	/**
	* Normalize episode shortcode attributes.
	* @since 3.3.4
	*/
	private static function normalize_episodes_atts( $atts ) {

		$defaults = array(
			'show_id'                 => '',
			'episode_id'              => '',
			'layout'                  => 'list',
			'columns'                 => '3',
			'title'                   => 'show',
			'title_tag'               => 'h2',
			'se_num'                  => 'default',
			'title_color'             => '',
			'title_hover_color'       => '',
			'image'                   => 'show',
			'image_size'              => 'large',
			'player'                  => 'above_content',
			'link'                    => 'show',
			'link_text'               => 'Listen to this episode',
			'link_text_color'         => '',
			'link_text_hover_color'   => '',
			'content'                 => 'show',
			'content_length'          => 55,
			'order'                   => 'DESC',
			'items'                   => 10,
			'pagination'              => 'numbers',
			'exclude'                 => 'no',
			'load_more_text'          => 'Load More',
			'load_more_class'         => '',
		);

		$a = shortcode_atts( $defaults, $atts, 'episodes_list' );

		// Sanitize IDs.
		$a['show_id'] = sanitize_text_field( $a['show_id'] );
		$a['episode_id'] = sanitize_text_field( $a['episode_id'] );

		// Sanitize text attributes.
		$text_attributes = array(
			'layout',
			'title',
			'title_tag',
			'se_num',
			'image',
			'image_size',
			'player',
			'link',
			'content',
			'pagination',
			'exclude',
			'order',
		);

		foreach ( $text_attributes as $attribute ) {
			$a[ $attribute ] = sanitize_key( $a[ $attribute ] );
		}

		$a['link_text'] = sanitize_text_field( $a['link_text'] );
		$a['load_more_text'] = sanitize_text_field( $a['load_more_text'] );
		$a['load_more_class'] = sanitize_html_class( $a['load_more_class'] );

		// Sanitize colors.
		$color_attributes = array(
			'title_color',
			'title_hover_color',
			'link_text_color',
			'link_text_hover_color',
		);

		foreach ( $color_attributes as $attribute ) {
			$a[ $attribute ] = sanitize_hex_color( $a[ $attribute ] ) ?: '';
		}

		// Numeric attributes.
		$a['columns'] = min( 6, max( 1, absint( $a['columns'] ) ) );
		$a['items'] = max( 1, absint( $a['items'] ) );
		$a['content_length'] = max( 1, absint( $a['content_length'] ) );

		// Validate allowed values.
		$allowed = array(
			'layout' => array( 'list', 'grid' ),
			'title_tag' => array( 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'div', 'p' ),
			'image' => array( 'show', 'hide', 'left', 'right', 'above_title', 'below_title' ),
			'player' => array( 'above_content', 'below_content', 'hide' ),
			'content' => array( 'show', 'hide', 'excerpt', 'fulltext' ),
			'pagination' => array( 'numbers', 'show', 'load_more', 'hide' ),
			'order' => array( 'asc', 'desc', 'episodes' ),
		);

		foreach ( $allowed as $attribute => $values ) {

			if ( ! in_array( $a[ $attribute ], $values, true ) ) {

				$a[ $attribute ] = $defaults[ $attribute ];
			}
		}

		return $a;
	}


	/**
	 * Get episode IDs from shortcode attributes.
	 * @since 3.3.4
	 */
	private static function get_episodes_ids( $a ) {

		$show_ids = array_values(
			array_unique(
				array_filter(
					array_map(
						'sanitize_text_field',
						explode( ',', $a['show_id'] )
					)
				)
			)
		);

		$episode_ids = array_values(
			array_unique(
				array_filter(
					array_map( 'absint', explode( ',', $a['episode_id'] ) )
				)
			)
		);

		$podcasts = ! empty( $episode_ids )
			? cfm_get_show_ids()
			: $show_ids;

		$podcasts = array_values(
			array_unique(
				array_filter(
					array_map(
						'sanitize_text_field',
						(array) $podcasts
					)
				)
			)
		);

		return array(
			'shows'    => $podcasts,
			'episodes' => $episode_ids,
		);
	}


	/**
	 * Build the shared episodes query.
	 *
	 * Used by both the shortcode and AJAX Load More.
	 *
	 * @since 3.3.4
	 */
	private static function get_episodes_query( $a, $paged = 1 ) {

		$ids = self::get_episodes_ids( $a );

		if ( empty( $ids['shows'] ) ) {
			return new WP_Query(
				array(
					'post__in' => array( 0 ),
				)
			);
		}

		$orderby = (
			'episodes' === $a['order'] &&
			! empty( $ids['episodes'] )
		)
			? 'post__in'
			: 'date';

		$query_args = array(
			'post_type'              => 'captivate_podcast',
			'post_status'            => 'publish',
			'posts_per_page'         => $a['items'],
			'orderby'                => $orderby,
			'order'                  => ( 'episodes' === $a['order'] ) ? 'asc' : $a['order'],
			'paged'                  => max( 1, absint( $paged ) ),
			'ignore_sticky_posts'    => true,
			'update_post_meta_cache' => true,
			'update_post_term_cache' => false,
			'no_found_rows'          => ( 'hide' === $a['pagination'] ),
			'meta_query'             => array(
				'relation' => 'AND',

				array(
					'key'     => 'cfm_show_id',
					'value'   => $ids['shows'],
					'compare' => 'IN',
				),

				array(
					'relation' => 'OR',

					array(
						'key'     => 'cfm_episode_website_active',
						'value'   => '1',
						'compare' => '=',
					),

					array(
						'key'     => 'cfm_episode_website_active',
						'compare' => 'NOT EXISTS',
					),
				),

				array(
					'key'     => 'cfm_episode_status',
					'value'   => array( 'Exclusive', 'Early Access', 'Expired' ),
					'compare' => 'NOT IN',
				),
			),
		);

		// Selected episode IDs.
		if ( ! empty( $ids['episodes'] ) ) {
			$query_args['post__in'] = $ids['episodes'];
		}

		/*
		* Exclude the first matching episode.
		*
		* Using post__not_in instead of offset keeps
		* WordPress pagination counts accurate.
		*/
		if ( 'yes' === $a['exclude'] ) {

			$first_args = $query_args;

			$first_args['posts_per_page'] = 1;
			$first_args['paged'] = 1;
			$first_args['no_found_rows'] = true;
			$first_args['fields'] = 'ids';

			$first_episode = new WP_Query( $first_args );

			if ( ! empty( $first_episode->posts ) ) {

				$query_args['post__not_in'] = array(
					absint( $first_episode->posts[0] ),
				);
			}

			unset( $first_episode );
		}

		return new WP_Query( $query_args );
	}


	/**
	 * Render an individual episode.
	 *
	 * Shared by initial shortcode and AJAX Load More.
	 * @since 3.3.4
	 */
	private static function render_episode_item( $post_id, $a ) {

		$output = '';

		$post_id = absint( $post_id );

		$has_thumbnail = has_post_thumbnail( $post_id );
		$permalink = get_permalink( $post_id );
		$episode_title = get_the_title( $post_id );

		// Season and episode numbers.
		$season_episode_number_enable = CFMH_Hosting_Settings::get_settings(
			'season_episode_number_enable',
			''
		);

		$cfm_show_id = get_post_meta(
			$post_id,
			'cfm_show_id',
			true
		);

		$show_se_number_enable = cfm_get_show_info(
			$cfm_show_id,
			'season_episode_number_enable'
		);

		if (
			'show' === $a['se_num'] &&
			'1' !== $season_episode_number_enable &&
			'1' !== $show_se_number_enable
		) {
			$episode_title = cfm_get_se_num_format( $post_id ) . $episode_title;
		}

		// Image positioning class.
		$featured_image_class = (
			$has_thumbnail &&
			in_array( $a['image'], array( 'left', 'right' ), true ) &&
			'list' === $a['layout']
		)
			? ' cfm-has-image-beside'
			: '';

		// Player.
		$player = '';

		if ( in_array( $a['player'], array( 'above_content', 'below_content' ), true ) ) {

			$player = '<div class="cfm-episode-player">';
			$player .= cfm_captivate_player( $post_id );
			$player .= '</div>';
		}

		$output .= '<div class="cfm-episode-wrap' . esc_attr( $featured_image_class ) . '">';

		// Image left.
		if (
			$has_thumbnail &&
			'left' === $a['image'] &&
			'list' === $a['layout']
		) {

			$output .= '<div class="cfm-episode-image-left">';
			$output .= '<div class="cfm-episode-image">';
			$output .= '<a href="' . esc_url( $permalink ) . '">';
			$output .= get_the_post_thumbnail( $post_id, $a['image_size'] );
			$output .= '</a></div>';
			$output .= '</div><div class="cfm-episode-content-right">';
		}

		// Image right: content left.
		if (
			$has_thumbnail &&
			'right' === $a['image'] &&
			'list' === $a['layout']
		) {
			$output .= '<div class="cfm-episode-content-left">';
		}

		// Image above title.
		if ( $has_thumbnail && 'above_title' === $a['image'] ) {

			$output .= '<div class="cfm-episode-image">';
			$output .= '<a href="' . esc_url( $permalink ) . '">';
			$output .= get_the_post_thumbnail( $post_id, $a['image_size'] );
			$output .= '</a></div>';
		}

		// Title.
		if ( 'show' === $a['title'] ) {

			$output .= '<div class="cfm-episode-title">';
			$output .= '<' . $a['title_tag'] . '>';
			$output .= '<a href="' . esc_url( $permalink ) . '">';
			$output .= esc_html( $episode_title );
			$output .= '</a></' . $a['title_tag'] . '>';
			$output .= '</div>';
		}

		// Image below title.
		if ( $has_thumbnail && 'below_title' === $a['image'] ) {

			$output .= '<div class="cfm-episode-image">';
			$output .= '<a href="' . esc_url( $permalink ) . '">';
			$output .= get_the_post_thumbnail( $post_id, $a['image_size'] );
			$output .= '</a></div>';
		}

		// Player above content.
		if ( 'above_content' === $a['player'] ) {
			$output .= $player;
		}

		// Excerpt.
		if ( 'excerpt' === $a['content'] ) {

			$output .= '<div class="cfm-episode-content">';
			$output .= esc_html(
				wp_trim_words(
					get_the_excerpt( $post_id ),
					$a['content_length'],
					'...'
				)
			);
			$output .= '</div>';
		}

		// Full content.
		if ( 'fulltext' === $a['content'] ) {

			$content = get_post_field( 'post_content', $post_id );

			$output .= '<div class="cfm-episode-content">';
			$output .= apply_filters( 'the_content', $content );
			$output .= '</div>';
		}

		// Player below content.
		if ( 'below_content' === $a['player'] ) {
			$output .= $player;
		}

		// Permalink.
		if ( 'show' === $a['link'] ) {

			$output .= '<div class="cfm-episode-link">';
			$output .= '<a href="' . esc_url( $permalink ) . '">';
			$output .= esc_html( $a['link_text'] );
			$output .= '</a></div>';
		}

		// Close image right layout.
		if (
			$has_thumbnail &&
			'right' === $a['image'] &&
			'list' === $a['layout']
		) {

			$output .= '</div>';
			$output .= '<div class="cfm-episode-image-right">';
			$output .= '<div class="cfm-episode-image">';
			$output .= '<a href="' . esc_url( $permalink ) . '">';
			$output .= get_the_post_thumbnail( $post_id, $a['image_size'] );
			$output .= '</a></div></div>';
		}

		// Close image left layout.
		if (
			$has_thumbnail &&
			'left' === $a['image'] &&
			'list' === $a['layout']
		) {
			$output .= '</div>';
		}

		$output .= '</div>';

		return $output;
	}


	/**
	 * Shortcode - episodes list
	 *
	 * @since 2.0.1
	 */
	public static function episodes_list( $atts ) {

		static $i = 0;
		$i++;

		$a = self::normalize_episodes_atts( $atts );

		$ids = self::get_episodes_ids( $a );

		if ( empty( $ids['shows'] ) || ( empty( $a['show_id'] ) && empty( $ids['episodes'] ) ) ) {
			return '<div><p>Show doesn\'t exist. Please check your show/episode ID.</p></div>';
		}

		$paged = max(
			1,
			absint( get_query_var( 'paged' ) ),
			absint( get_query_var( 'page' ) )
		);

		$episodes = self::get_episodes_query( $a, $paged );

		if ( ! $episodes->have_posts() ) {

			wp_reset_postdata();

			return '<div><p>Nothing found. Please check your show/episode id.</p></div>';
		}

		// Hide season and episode numbers when requested.
		if ( 'hide' === $a['se_num'] ) {
			remove_action( 'the_title', 'CFMH_Hosting_Front::title_filter' );
		}

		$output = '';

		// Layout classes.
		$layout_class = ( 'grid' === $a['layout'] )
			? 'cfm-episodes-grid'
			: 'cfm-episodes-list';

		$column_class = ( 'grid' === $a['layout'] )
			? ' cfm-episodes-cols-' . $a['columns']
			: '';

		$output .= '<div id="cfm-shortcode-wrap-' . esc_attr( $i ) . '" class="cfm-shortcode-wrap">';

		// Custom colors.
		$custom_css = '';

		$colors = array(
			'title_color'           => ' .cfm-episode-title a',
			'title_hover_color'     => ' .cfm-episode-title a:hover',
			'link_text_color'       => ' .cfm-episode-link a',
			'link_text_hover_color' => ' .cfm-episode-link a:hover',
		);

		foreach ( $colors as $attribute => $selector ) {

			if ( ! empty( $a[ $attribute ] ) ) {

				$custom_css .= '#cfm-episodes-' . $i . $selector . '{color:' . $a[ $attribute ] . ';}';
			}
		}

		if ( ! empty( $custom_css ) ) {
			$output .= '<style>' . $custom_css . '</style>';
		}

		$output .= '<div id="cfm-episodes-' . esc_attr( $i ) . '" class="' . esc_attr( $layout_class . $column_class ) . '">';

		// Render episodes.
		while ( $episodes->have_posts() ) {

			$episodes->the_post();
			$post_id = get_the_ID();

			// Skip this episode if it is marked as private (exclude from feed).
			$episode_private = get_post_meta( $post_id, 'cfm_episode_private', true );
			if ( $episode_private == '1' ) {
				continue;
			}

			$output .= self::render_episode_item(
				$post_id,
				$a
			);
		}

		$output .= '</div>';

		// Pagination.
		if ( $episodes->max_num_pages > 1 ) {

			if ( in_array( $a['pagination'], array( 'numbers', 'show' ), true ) ) {

				if ( isset( $episodes ) && $episodes instanceof WP_Query && $episodes->max_num_pages > 1 ) {
					$current_paged = max(
						1,
						(int) get_query_var( 'paged' ),
						(int) get_query_var( 'page' ),
						isset( $paged ) ? (int) $paged : 0
					);

					$prev_paged         = get_query_var( 'paged' );
					$prev_max_num_pages = isset( $GLOBALS['wp_query']->max_num_pages ) ? $GLOBALS['wp_query']->max_num_pages : 0;

					set_query_var( 'paged', $current_paged );
					$GLOBALS['wp_query']->max_num_pages = (int) $episodes->max_num_pages;

					$pagination = get_the_posts_pagination(
						array(
							'mid_size'           => 1,
							'prev_text'          => __( 'Previous', 'captivate' ),
							'next_text'          => __( 'Next', 'captivate' ),
							'screen_reader_text' => __( 'Episodes navigation', 'captivate' ),
						)
					);

					$GLOBALS['wp_query']->max_num_pages = $prev_max_num_pages;
					set_query_var( 'paged', $prev_paged );

					if ( $pagination ) {
						$output .= '<div id="cfm-pagination-' . esc_attr( $i ) . '" class="cfm-episodes-pagination">';
						$output .= $pagination;
						$output .= '</div>';
					}
				}
			}

			// Load More button.
			if ( 'load_more' === $a['pagination'] ) {

				$load_more_text = ! empty( $a['load_more_text'] )
					? $a['load_more_text']
					: 'Load More';

				$load_more_class = ! empty( $a['load_more_class'] )
					? ' class="' . esc_attr( $a['load_more_class'] ) . '"'
					: '';

				$output .= '<div id="cfm-loadmore-' . esc_attr( $i ) . '" class="cfm-episodes-loadmore">';

				$output .= '<button
					type="button"
					data-shortcode-id="' . esc_attr( $i ) . '"
					data-shortcode-atts="' . esc_attr( wp_json_encode( $atts ) ) . '"
					data-max-page="' . esc_attr( $episodes->max_num_pages ) . '"
					data-current-page="' . esc_attr( $paged ) . '"
					' . $load_more_class . '
				>';

				$output .= esc_html( $load_more_text );

				$output .= '</button>';

				$output .= '</div>';

				wp_enqueue_script( 'cfmsync-shortcode-loadmore' );
			}
		}

		$output .= '</div>';

		wp_reset_postdata();

		return $output;
	}

	/**
	 * Shortcode - Load more
	 *
	 * @since 3.0
	 * @return string
	 */
	public static function shortcode_loadmore() {

		// Validate nonce.
		$nonce = isset( $_POST['_nonce'] ) && is_string( $_POST['_nonce'] )
			? sanitize_text_field( wp_unslash( $_POST['_nonce'] ) )
			: '';

		if ( ! wp_verify_nonce( $nonce, '_cfm_front_nonce' ) ) {

			echo '<p><strong>ERROR:</strong> Something went wrong! Please refresh the page and try again.</p>';
			wp_die();
		}

		// Validate shortcode attributes.
		if (
			! isset( $_POST['shortcode_atts'] ) ||
			! is_array( $_POST['shortcode_atts'] )
		) {
			echo 'nothing_found';
			wp_die();
		}

		// Normalize attributes.
		$posted_atts = wp_unslash( $_POST['shortcode_atts'] );

		$a = self::normalize_episodes_atts( $posted_atts );

		$ids = self::get_episodes_ids( $a );

		if ( empty( $ids['shows'] ) || ( empty( $a['show_id'] ) && empty( $ids['episodes'] ) ) ) {

			echo 'nothing_found';
			wp_die();
		}

		// Current page.
		$paged = isset( $_POST['current_page'] ) && is_scalar( $_POST['current_page'] )
			? max( 1, absint( wp_unslash( $_POST['current_page'] ) ) )
			: 1;

		// Hide season and episode numbers when requested.
		if ( 'hide' === $a['se_num'] ) {
			remove_action( 'the_title', 'CFMH_Hosting_Front::title_filter' );
		}

		// Get episodes using the shared query.
		$episodes = self::get_episodes_query( $a, $paged );

		if ( ! $episodes->have_posts() ) {

			wp_reset_postdata();

			echo 'no_more';
			wp_die();
		}

		$output = '';

		// Render episodes using the shared renderer.
		while ( $episodes->have_posts() ) {

			$episodes->the_post();
			$post_id = get_the_ID();

			// Skip this episode if it is marked as private (exclude from feed).
			$episode_private = get_post_meta( $post_id, 'cfm_episode_private', true );
			if ( $episode_private == '1' ) {
				continue;
			}

			$output .= self::render_episode_item(
				$post_id,
				$a
			);
		}

		wp_reset_postdata();

		echo $output;

		wp_die();
	}


	/**
	 * Load episodes for shortcode builder specific episodes selection.
	 *
	 * @since 3.0
	 * @return void
	 */
	public static function shortcode_load_episodes() {

		// Validate nonce.
		$nonce = isset( $_POST['_nonce'] ) && is_string( $_POST['_nonce'] )
			? sanitize_text_field( wp_unslash( $_POST['_nonce'] ) )
			: '';

		if ( ! wp_verify_nonce( $nonce, '_cfm_nonce' ) ) {
			echo '<span>Something went wrong! Please refresh the page.</span>';
			wp_die();
		}

		// Get shows available to the current user.
		$shows = self::shortcode_get_shows_by_user();

		if ( empty( $shows ) ) {
			echo '<span>No episodes found.</span>';
			wp_die();
		}

		// Optional selected show IDs.
		$selected_ids = array();

		if ( isset( $_POST['show_ids'] ) && is_array( $_POST['show_ids'] ) ) {

			foreach ( wp_unslash( $_POST['show_ids'] ) as $show_id ) {

				if ( ! is_string( $show_id ) ) {
					continue;
				}

				$show_id = sanitize_text_field( $show_id );

				if ( '' !== $show_id ) {
					$selected_ids[] = $show_id;
				}
			}

			$selected_ids = array_unique( $selected_ids );

			// Only include shows the current user can access.
			$shows = array_values(
				array_filter(
					$shows,
					function ( $show ) use ( $selected_ids ) {
						return in_array( $show['id'], $selected_ids, true );
					}
				)
			);
		}

		if ( empty( $shows ) ) {
			echo '<span>No episodes found.</span>';
			wp_die();
		}

		// Get all show UUIDs.
		$show_ids = wp_list_pluck( $shows, 'id' );

		// Retrieve episodes using one query.
		$episodes_by_show = self::shortcode_get_episodes_by_show( $show_ids );

		$shows_count = count( $shows );
		$output = '';

		foreach ( $shows as $show ) {

			$show_id = $show['id'];

			// Group header when multiple shows are displayed.
			if ( $shows_count > 1 ) {

				$loaded_class = empty( $selected_ids ) ? ' loded' : '';

				$output .= '<div class="dropdown-row-group' . esc_attr( $loaded_class ) . '">';
				$output .= '<div class="dropdown-header">';
				$output .= esc_html( $show['title'] );
				$output .= '</div>';
			}

			// Render episodes.
			$output .= self::shortcode_render_episode_selection(
				$episodes_by_show[ $show_id ] ?? array(),
				$show_id
			);

			if ( $shows_count > 1 ) {
				$output .= '</div>';
			}
		}

		echo $output;

		wp_die();
	}

	/**
	 * Get shows available to the current user for shortcode builder specific shows selection
	 *
	 * @since 3.0
	 * @return array
	 */
	private static function shortcode_get_shows_by_user() {

		$shows = cfm_get_shows();

		if ( empty( $shows ) || ! is_array( $shows ) ) {
			return array();
		}

		// Administrators can access all shows.
		if ( current_user_can( 'manage_options' ) ) {
			return $shows;
		}

		// Get shows assigned to the current user.
		$user_shows = get_user_meta(
			get_current_user_id(),
			'cfm_user_shows',
			true
		);

		if ( empty( $user_shows ) || ! is_array( $user_shows ) ) {
			return array();
		}

		$user_shows = array_map(
			'sanitize_text_field',
			$user_shows
		);

		// Filter shows based on user permissions.
		return array_values(
			array_filter(
				$shows,
				function ( $show ) use ( $user_shows ) {
					return isset( $show['id'], $show['title'] ) &&
						in_array( $show['id'], $user_shows, true );
				}
			)
		);
	}

	/**
	 * Get episodes grouped by show for shortcode builder specific episodes selection
	 *
	 * Retrieves all episodes using one WP_Query.
	 *
	 * @since 3.0
	 * @param array $show_ids Captivate show UUIDs.
	 * @return array
	 */
	private static function shortcode_get_episodes_by_show( $show_ids ) {

		$episodes_by_show = array_fill_keys( $show_ids, array() );

		if ( empty( $show_ids ) ) {
			return $episodes_by_show;
		}

		$episodes = new WP_Query(
			array(
				'post_type'              => 'captivate_podcast',
				'post_status'            => array(
					'publish',
					'future',
					'draft',
					'pending',
					'private',
				),
				'posts_per_page'         => -1,
				'orderby'                => 'date',
				'order'                  => 'DESC',
				'no_found_rows'          => true,
				'ignore_sticky_posts'    => true,
				'update_post_meta_cache' => true,
				'update_post_term_cache' => false,
				'meta_query'             => array(
					array(
						'key'     => 'cfm_show_id',
						'value'   => $show_ids,
						'compare' => 'IN',
					),
				),
			)
		);

		foreach ( $episodes->posts as $episode ) {

			$show_id = get_post_meta(
				$episode->ID,
				'cfm_show_id',
				true
			);

			if ( isset( $episodes_by_show[ $show_id ] ) ) {
				$episodes_by_show[ $show_id ][] = $episode;
			}
		}

		return $episodes_by_show;
	}

	/**
	 * Render episode items for shortcode builder specific episodes selection.
	 *
	 * @since 3.0
	 * @param array  $episodes Episodes belonging to a show.
	 * @param string $show_id Captivate show UUID.
	 * @return string
	 */
	private static function shortcode_render_episode_selection( $episodes, $show_id ) {

		if ( empty( $episodes ) ) {
			return '<span>No episodes found from this podcast.</span>';
		}

		$output = '';

		foreach ( $episodes as $episode ) {

			$post_id = $episode->ID;

			$post_status = $episode->post_status;

			// Format episode status.
			$episode_status = 'future' === $post_status
				? 'scheduled'
				: ( 'publish' === $post_status ? 'published' : $post_status );

			$output .= '<a class="dropdown-item"';
			$output .= ' data-show-id="' . esc_attr( $show_id ) . '"';
			$output .= ' data-id="' . esc_attr( $post_id ) . '">';

			$output .= esc_html( get_the_title( $post_id ) );

			$output .= '<small class="status ' . esc_attr( sanitize_html_class( $episode_status ) ) . '">';
			$output .= esc_html( $episode_status );
			$output .= '</small>';

			$output .= '</a>';
		}

		return $output;
	}


    /**
	 * Save shortcode
	 *
	 * @since 1.1.4
	 * @return string
	 */
	public static function save_shortcode() {

		$output = '<strong>ERROR:</strong> Something went wrong! Please refresh the page and try again.';

		if ( isset( $_POST['_nonce'] ) && wp_verify_nonce( $_POST['_nonce'], '_cfm_nonce' ) ) {

			if ( isset( $_POST['shortcode'] ) ) {

				$shortcode = sanitize_text_field( wp_unslash( $_POST['shortcode'] ) );
				$shortcode_preview = sanitize_text_field( wp_unslash( $_POST['shortcode_preview'] ) );

				update_option( 'cfm_shortcode_latest', $shortcode );
				update_option( 'cfm_shortcode_preview', $shortcode_preview );

				$output = do_shortcode( $shortcode_preview );

			}

		}

		echo $output;

		wp_die();

	}

}

endif;