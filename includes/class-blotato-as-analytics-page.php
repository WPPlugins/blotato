<?php
/**
 * Blotato > Analytics: totals, platforms, top posts, and one post's numbers over time.
 *
 * @package Blotato
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Read-only analytics from Blotato.
 *
 * Blotato collects numbers for posts it published on X, Instagram, Facebook,
 * Threads, Bluesky, TikTok, YouTube and Pinterest.
 */
class Blotato_AS_Analytics_Page {

	const PAGE = 'blotato-analytics';

	const PLATFORMS = array( 'twitter', 'instagram', 'facebook', 'threads', 'bluesky', 'tiktok', 'youtube', 'pinterest' );

	/**
	 * Show a published post's numbers on its page under Blotato > Posts.
	 */
	public static function init() {
		add_action( 'blotato_as_published_post_details', array( __CLASS__, 'render_post_analytics' ), 10, 2 );
	}

	/**
	 * Ranges, by slug: label and days.
	 *
	 * @return array<string,array{0:string,1:int}>
	 */
	private static function ranges() {
		return array(
			'7'  => array( __( 'Last 7 days', 'blotato' ), 7 ),
			'30' => array( __( 'Last 30 days', 'blotato' ), 30 ),
			'90' => array( __( 'Last 90 days', 'blotato' ), 90 ),
		);
	}

	/**
	 * Format a count, which Blotato sends as a string.
	 *
	 * @param mixed $value Count, or null.
	 * @return string
	 */
	private static function count( $value ) {
		return null === $value || '' === $value ? '–' : number_format_i18n( (float) $value );
	}

	/**
	 * Render the page.
	 */
	public static function render() {
		if ( ! current_user_can( Blotato_AS_Pages::CAPABILITY ) ) {
			return;
		}
		$range    = Blotato_AS_Pages::field( 'range', '30' );
		$range    = isset( self::ranges()[ $range ] ) ? $range : '30';
		$platform = in_array( Blotato_AS_Pages::field( 'platform' ), self::PLATFORMS, true ) ? Blotato_AS_Pages::field( 'platform' ) : '';
		$sorts    = array(
			'views_count'    => __( 'Most views', 'blotato' ),
			'likes_count'    => __( 'Most likes', 'blotato' ),
			'comments_count' => __( 'Most comments', 'blotato' ),
			'reach_count'    => __( 'Most reach', 'blotato' ),
		);
		$sort     = isset( $sorts[ Blotato_AS_Pages::field( 'sort' ) ] ) ? Blotato_AS_Pages::field( 'sort' ) : 'views_count';
		?>
		<div class="wrap blotato-as-page">
			<h1><?php esc_html_e( 'Analytics', 'blotato' ); ?></h1>
			<?php if ( Blotato_AS_Pages::require_key() ) : ?>
				<p class="description"><?php esc_html_e( 'Numbers for posts published through Blotato on X, Instagram, Facebook, Threads, Bluesky, TikTok, YouTube and Pinterest. Blotato checks each post at set times after it\'s published, so recent posts may not have numbers yet.', 'blotato' ); ?></p>
				<form method="get" class="blotato-as-filters">
					<input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE ); ?>" />
					<select name="range">
						<?php foreach ( self::ranges() as $value => $info ) : ?>
							<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $range, (string) $value ); ?>><?php echo esc_html( $info[0] ); ?></option>
						<?php endforeach; ?>
					</select>
					<select name="platform">
						<option value=""><?php esc_html_e( 'All platforms', 'blotato' ); ?></option>
						<?php foreach ( self::PLATFORMS as $value ) : ?>
							<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $platform, $value ); ?>><?php echo esc_html( Blotato_AS_Settings::platform_label( $value ) ); ?></option>
						<?php endforeach; ?>
					</select>
					<select name="sort">
						<?php foreach ( $sorts as $value => $label ) : ?>
							<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $sort, $value ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
					<?php submit_button( __( 'Show', 'blotato' ), 'secondary', '', false ); ?>
				</form>
				<?php
				$api    = Blotato_AS_API::from_settings();
				$window = array(
					'since'  => gmdate( 'Y-m-d\TH:i:s\Z', time() - self::ranges()[ $range ][1] * DAY_IN_SECONDS ),
					'until'  => gmdate( 'Y-m-d\TH:i:s\Z' ),
					'bucket' => 'day',
				);
				self::render_summary( $api->get_analytics_summary( $window ) );
				self::render_platforms( $api->get_platform_analytics( $window ) );
				self::render_top(
					$api->list_top_posts(
						array(
							'since'    => $window['since'],
							'until'    => $window['until'],
							'platform' => $platform,
							'sortBy'   => $sort,
							'limit'    => 20,
						)
					),
					$sorts[ $sort ]
				);
				?>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Totals.
	 *
	 * @param array|WP_Error $summary Response of GET /analytics/summary.
	 */
	private static function render_summary( $summary ) {
		echo '<h2>' . esc_html__( 'Summary', 'blotato' ) . '</h2>';
		if ( is_wp_error( $summary ) ) {
			Blotato_AS_Pages::error( $summary->get_error_message() );
			return;
		}
		$metrics = isset( $summary['metrics'] ) && is_array( $summary['metrics'] ) ? $summary['metrics'] : null;
		$tiles   = array(
			__( 'Published', 'blotato' ) => isset( $summary['publishedCount'] ) ? $summary['publishedCount'] : 0,
			__( 'Failed', 'blotato' )    => isset( $summary['failedCount'] ) ? $summary['failedCount'] : 0,
		);
		if ( $metrics ) {
			$tiles[ __( 'Views', 'blotato' ) ]    = isset( $metrics['viewsCount'] ) ? $metrics['viewsCount'] : null;
			$tiles[ __( 'Likes', 'blotato' ) ]    = isset( $metrics['likesCount'] ) ? $metrics['likesCount'] : null;
			$tiles[ __( 'Comments', 'blotato' ) ] = isset( $metrics['commentsCount'] ) ? $metrics['commentsCount'] : null;
		}
		echo '<div class="blotato-as-tiles">';
		foreach ( $tiles as $label => $value ) {
			echo '<div class="blotato-as-tile"><span class="blotato-as-tile-value">' . esc_html( self::count( $value ) ) . '</span><span class="blotato-as-tile-label">' . esc_html( $label ) . '</span></div>';
		}
		echo '</div>';
		if ( ! $metrics ) {
			echo '<p class="description">' . esc_html__( 'No numbers collected yet for this period.', 'blotato' ) . '</p>';
		}
	}

	/**
	 * Totals per platform.
	 *
	 * @param array|WP_Error $response Response of GET /analytics/platforms.
	 */
	private static function render_platforms( $response ) {
		echo '<h2>' . esc_html__( 'By platform', 'blotato' ) . '</h2>';
		if ( is_wp_error( $response ) ) {
			Blotato_AS_Pages::error( $response->get_error_message() );
			return;
		}
		$items = isset( $response['items'] ) && is_array( $response['items'] ) ? $response['items'] : ( wp_is_numeric_array( $response ) ? $response : array() );
		if ( empty( $items ) ) {
			echo '<p><em>' . esc_html__( 'No posts with numbers in this period.', 'blotato' ) . '</em></p>';
			return;
		}
		?>
		<table class="widefat striped blotato-as-table">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Platform', 'blotato' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Posts with numbers', 'blotato' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Engagements', 'blotato' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Likes', 'blotato' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Comments', 'blotato' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Views', 'blotato' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $items as $item ) : ?>
					<?php
					if ( ! is_array( $item ) || empty( $item['platform'] ) ) {
						continue;
					}
					?>
					<tr>
						<td><?php echo esc_html( Blotato_AS_Settings::platform_label( (string) $item['platform'] ) ); ?></td>
						<td><?php echo esc_html( self::count( isset( $item['postsCount'] ) ? $item['postsCount'] : null ) ); ?></td>
						<td><?php echo esc_html( self::count( isset( $item['engagementsCount'] ) ? $item['engagementsCount'] : null ) ); ?></td>
						<td><?php echo esc_html( self::count( isset( $item['likesCount'] ) ? $item['likesCount'] : null ) ); ?></td>
						<td><?php echo esc_html( self::count( isset( $item['commentsCount'] ) ? $item['commentsCount'] : null ) ); ?></td>
						<td><?php echo esc_html( self::count( isset( $item['viewsCount'] ) ? $item['viewsCount'] : null ) ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Top posts.
	 *
	 * @param array|WP_Error $response Response of GET /analytics.
	 * @param string         $label    Sort label.
	 */
	private static function render_top( $response, $label ) {
		/* translators: %s: sort order, such as "Most views". */
		echo '<h2>' . esc_html( sprintf( __( 'Top posts: %s', 'blotato' ), $label ) ) . '</h2>';
		if ( is_wp_error( $response ) ) {
			Blotato_AS_Pages::error( $response->get_error_message() );
			return;
		}
		$items = isset( $response['items'] ) && is_array( $response['items'] ) ? $response['items'] : array();
		if ( empty( $items ) ) {
			echo '<p><em>' . esc_html__( 'No published posts in this period.', 'blotato' ) . '</em></p>';
			return;
		}
		?>
		<table class="widefat striped blotato-as-table">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Published', 'blotato' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Platform', 'blotato' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Text', 'blotato' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Latest numbers', 'blotato' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $items as $item ) : ?>
					<?php
					if ( empty( $item['id'] ) ) {
						continue;
					}
					$view = Blotato_AS_Pages::url(
						Blotato_AS_Posts_Page::PAGE,
						array(
							'tab'  => 'published',
							'view' => (string) $item['id'],
						)
					);
					?>
					<tr>
						<td><a href="<?php echo esc_url( $view ); ?>"><?php echo esc_html( Blotato_AS_Pages::time( isset( $item['createdAt'] ) ? $item['createdAt'] : '' ) ); ?></a></td>
						<td><?php echo esc_html( Blotato_AS_Settings::platform_label( isset( $item['platform'] ) ? (string) $item['platform'] : '' ) ); ?></td>
						<td>
							<?php echo esc_html( Blotato_AS_Pages::snippet( isset( $item['content'] ) ? $item['content'] : '' ) ); ?>
							<?php if ( ! empty( $item['postUrl'] ) ) : ?>
								<br /><a href="<?php echo esc_url( $item['postUrl'] ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'View post', 'blotato' ); ?></a>
							<?php endif; ?>
						</td>
						<td><?php echo esc_html( Blotato_AS_Pages::metrics( isset( $item['latestMetrics'] ) ? $item['latestMetrics'] : null ) ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * A published post's numbers and their history, below the post on Blotato > Posts.
	 *
	 * @param array          $post Published post.
	 * @param Blotato_AS_API $api  Client.
	 */
	public static function render_post_analytics( $post, $api ) {
		if ( empty( $post['id'] ) ) {
			return;
		}
		echo '<h3>' . esc_html__( 'Numbers', 'blotato' ) . '</h3>';
		if ( ! in_array( isset( $post['platform'] ) ? (string) $post['platform'] : '', self::PLATFORMS, true ) ) {
			echo '<p><em>' . esc_html__( 'Blotato doesn\'t collect numbers for this platform.', 'blotato' ) . '</em></p>';
			return;
		}
		$response = $api->get_post_analytics( (string) $post['id'] );
		if ( is_wp_error( $response ) ) {
			$message = 404 === Blotato_AS_Pages::status( $response )
				? __( 'No numbers for this post. Blotato only has numbers for posts it published, and your plan must include analytics.', 'blotato' )
				: $response->get_error_message();
			echo '<p><em>' . esc_html( $message ) . '</em></p>';
			return;
		}
		if ( empty( $response['metrics'] ) ) {
			echo '<p><em>' . esc_html__( 'No numbers collected yet.', 'blotato' ) . '</em></p>';
		} else {
			echo '<p>' . esc_html( Blotato_AS_Pages::metrics( array( 'metrics' => $response['metrics'] ) ) ) . '</p>';
		}
		if ( ! empty( $response['lastFetchedAt'] ) ) {
			/* translators: %s: date and time. */
			echo '<p class="description">' . esc_html( sprintf( __( 'Last checked: %s', 'blotato' ), Blotato_AS_Pages::time( $response['lastFetchedAt'] ) ) ) . '</p>';
		}
		if ( ! empty( $response['lastError'] ) ) {
			/* translators: %s: error message. */
			echo '<p class="description">' . esc_html( sprintf( __( 'The last check failed: %s', 'blotato' ), $response['lastError'] ) ) . '</p>';
		}
		$history = isset( $response['history'] ) && is_array( $response['history'] ) ? $response['history'] : array();
		if ( count( $history ) < 2 ) {
			return;
		}
		?>
		<table class="widefat striped blotato-as-table">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Checked', 'blotato' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Numbers', 'blotato' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( array_reverse( $history ) as $snapshot ) : ?>
					<tr>
						<td><?php echo esc_html( Blotato_AS_Pages::time( isset( $snapshot['fetchedAt'] ) ? $snapshot['fetchedAt'] : '' ) ); ?></td>
						<td><?php echo esc_html( Blotato_AS_Pages::metrics( $snapshot ) ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}
}
