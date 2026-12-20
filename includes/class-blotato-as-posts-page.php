<?php
/**
 * Blotato > Posts: scheduled posts, recent activity and published posts.
 *
 * @package Blotato
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Lists posts from Blotato, and lets the user reschedule, edit or cancel scheduled ones.
 */
class Blotato_AS_Posts_Page {

	const PAGE = 'blotato-posts';

	/**
	 * Register form handlers.
	 */
	public static function init() {
		add_action( 'admin_post_blotato_as_update_schedule', array( __CLASS__, 'handle_update' ) );
		add_action( 'admin_post_blotato_as_next_slot', array( __CLASS__, 'handle_next_slot' ) );
		add_action( 'admin_post_blotato_as_delete_schedule', array( __CLASS__, 'handle_delete' ) );
	}

	/**
	 * Tabs, by slug.
	 *
	 * @return array<string,string>
	 */
	private static function tabs() {
		return array(
			'scheduled' => __( 'Scheduled', 'blotato' ),
			'activity'  => __( 'Activity', 'blotato' ),
			'published' => __( 'Published', 'blotato' ),
		);
	}

	/**
	 * Render the page.
	 */
	public static function render() {
		if ( ! current_user_can( Blotato_AS_Pages::CAPABILITY ) ) {
			return;
		}
		$tab = Blotato_AS_Pages::field( 'tab', 'scheduled' );
		if ( ! isset( self::tabs()[ $tab ] ) ) {
			$tab = 'scheduled';
		}
		?>
		<div class="wrap blotato-as-page">
			<h1><?php esc_html_e( 'Blotato posts', 'blotato' ); ?></h1>
			<?php Blotato_AS_Pages::render_notice(); ?>
			<?php if ( Blotato_AS_Pages::require_key() ) : ?>
				<nav class="nav-tab-wrapper">
					<?php foreach ( self::tabs() as $slug => $label ) : ?>
						<a href="<?php echo esc_url( Blotato_AS_Pages::url( self::PAGE, array( 'tab' => $slug ) ) ); ?>" class="nav-tab <?php echo $slug === $tab ? 'nav-tab-active' : ''; ?>"><?php echo esc_html( $label ); ?></a>
					<?php endforeach; ?>
				</nav>
				<?php
				$api = Blotato_AS_API::from_settings();
				if ( 'scheduled' === $tab ) {
					$edit = Blotato_AS_Pages::field( 'edit' );
					if ( '' !== $edit ) {
						self::render_edit( $api, $edit );
					} else {
						self::render_scheduled( $api );
					}
				} elseif ( 'activity' === $tab ) {
					self::render_activity( $api );
				} else {
					$view = Blotato_AS_Pages::field( 'view' );
					if ( '' !== $view ) {
						self::render_published_post( $api, $view );
					} else {
						self::render_published( $api );
					}
				}
				?>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Scheduled tab: GET /v2/schedules.
	 *
	 * @param Blotato_AS_API $api Client.
	 */
	private static function render_scheduled( $api ) {
		$cursor   = Blotato_AS_Pages::field( 'cursor' );
		$response = $api->list_schedules( 20, $cursor );
		echo '<p>' . esc_html__( 'Posts waiting in Blotato to be published, soonest first. Times are in your site\'s time zone.', 'blotato' ) . '</p>';
		if ( is_wp_error( $response ) ) {
			Blotato_AS_Pages::error( $response->get_error_message() );
			return;
		}
		$items = isset( $response['items'] ) && is_array( $response['items'] ) ? $response['items'] : array();
		if ( empty( $items ) ) {
			echo '<p><em>' . esc_html__( 'Nothing is scheduled.', 'blotato' ) . '</em></p>';
			return;
		}
		if ( isset( $response['count'] ) ) {
			/* translators: %s: number of scheduled posts. */
			echo '<p>' . esc_html( sprintf( _n( '%s post scheduled.', '%s posts scheduled.', (int) $response['count'], 'blotato' ), number_format_i18n( (int) $response['count'] ) ) ) . '</p>';
		}
		?>
		<table class="widefat striped blotato-as-table">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Publishes', 'blotato' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Account', 'blotato' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Text', 'blotato' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Actions', 'blotato' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $items as $item ) : ?>
					<?php
					if ( empty( $item['id'] ) ) {
						continue;
					}
					$id       = (string) $item['id'];
					$platform = self::platform_of( $item );
					$content  = isset( $item['draft']['content'] ) ? $item['draft']['content'] : array();
					$media    = isset( $content['mediaUrls'] ) && is_array( $content['mediaUrls'] ) ? count( $content['mediaUrls'] ) : 0;
					?>
					<tr>
						<td><?php echo esc_html( Blotato_AS_Pages::time( isset( $item['scheduledAt'] ) ? $item['scheduledAt'] : '' ) ); ?></td>
						<td><?php echo esc_html( Blotato_AS_Pages::account_label( isset( $item['account'] ) ? $item['account'] : null, $platform ) ); ?></td>
						<td>
							<?php echo esc_html( Blotato_AS_Pages::snippet( isset( $content['text'] ) ? $content['text'] : '' ) ); ?>
							<?php if ( $media ) : ?>
								<br /><span class="description">
									<?php
									/* translators: %d: number of media files. */
									echo esc_html( sprintf( _n( '%d media file', '%d media files', $media, 'blotato' ), $media ) );
									?>
								</span>
							<?php endif; ?>
						</td>
						<td class="blotato-as-actions">
							<a class="button button-small" href="<?php echo esc_url( Blotato_AS_Pages::url( self::PAGE, array( 'tab' => 'scheduled', 'edit' => $id ) ) ); ?>"><?php esc_html_e( 'Edit', 'blotato' ); ?></a>
							<?php self::action_form( 'blotato_as_next_slot', $id, __( 'Next free time', 'blotato' ), '' ); ?>
							<?php self::action_form( 'blotato_as_delete_schedule', $id, __( 'Delete', 'blotato' ), __( 'Delete this scheduled post? It won\'t be published. This can\'t be undone.', 'blotato' ) ); ?>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
		self::cursor_links( 'scheduled', $cursor, isset( $response['cursor'] ) ? (string) $response['cursor'] : '', array() );
	}

	/**
	 * Edit form for one scheduled post.
	 *
	 * @param Blotato_AS_API $api Client.
	 * @param string         $id  Schedule ID.
	 */
	private static function render_edit( $api, $id ) {
		$response = $api->get_schedule( $id );
		$back     = Blotato_AS_Pages::url( self::PAGE, array( 'tab' => 'scheduled' ) );
		echo '<p><a href="' . esc_url( $back ) . '">&larr; ' . esc_html__( 'Back to scheduled posts', 'blotato' ) . '</a></p>';
		if ( is_wp_error( $response ) || empty( $response['schedule'] ) ) {
			Blotato_AS_Pages::error( is_wp_error( $response ) ? $response->get_error_message() : __( 'That scheduled post wasn\'t found.', 'blotato' ) );
			return;
		}
		$schedule = $response['schedule'];
		$platform = self::platform_of( $schedule );
		$text     = isset( $schedule['draft']['content']['text'] ) ? (string) $schedule['draft']['content']['text'] : '';
		?>
		<h2><?php esc_html_e( 'Edit scheduled post', 'blotato' ); ?></h2>
		<p><?php echo esc_html( Blotato_AS_Pages::account_label( isset( $schedule['account'] ) ? $schedule['account'] : null, $platform ) ); ?></p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="blotato_as_update_schedule" />
			<input type="hidden" name="id" value="<?php echo esc_attr( $id ); ?>" />
			<?php wp_nonce_field( 'blotato_as_update_schedule_' . $id ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="blotato-as-time"><?php esc_html_e( 'Publish at', 'blotato' ); ?></label></th>
					<td>
						<input type="datetime-local" id="blotato-as-time" name="time" value="<?php echo esc_attr( Blotato_AS_Pages::input_time( isset( $schedule['scheduledAt'] ) ? $schedule['scheduledAt'] : '' ) ); ?>" required />
						<p class="description">
							<?php
							/* translators: %s: time zone name. */
							echo esc_html( sprintf( __( 'In your site\'s time zone (%s). It must be in the future.', 'blotato' ), wp_timezone_string() ) );
							?>
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="blotato-as-text"><?php esc_html_e( 'Text', 'blotato' ); ?></label></th>
					<td><textarea id="blotato-as-text" name="text" rows="8" class="large-text"><?php echo esc_textarea( $text ); ?></textarea></td>
				</tr>
			</table>
			<?php submit_button( __( 'Save changes', 'blotato' ) ); ?>
		</form>
		<?php
	}

	/**
	 * Activity tab: GET /v2/posts, with status, platform and date filters.
	 *
	 * @param Blotato_AS_API $api Client.
	 */
	private static function render_activity( $api ) {
		$status   = Blotato_AS_Pages::field( 'status' );
		$platform = Blotato_AS_Pages::field( 'platform' );
		$range    = Blotato_AS_Pages::field( 'range', 'week' );
		$cursor   = Blotato_AS_Pages::field( 'cursor' );
		$ranges   = array(
			'week'    => array( __( 'Last 7 days and next 7 days', 'blotato' ), 7, 7 ),
			'month'   => array( __( 'Last 30 days and next 30 days', 'blotato' ), 30, 30 ),
			'quarter' => array( __( 'Last 90 days and next 30 days', 'blotato' ), 90, 30 ),
		);
		if ( ! isset( $ranges[ $range ] ) ) {
			$range = 'week';
		}
		$statuses = array(
			''          => __( 'All statuses', 'blotato' ),
			'scheduled' => __( 'Scheduled', 'blotato' ),
			'published' => __( 'Published', 'blotato' ),
			'failed'    => __( 'Failed', 'blotato' ),
		);
		if ( ! isset( $statuses[ $status ] ) ) {
			$status = '';
		}
		if ( ! isset( Blotato_AS_Pages::filter_platforms()[ $platform ] ) ) {
			$platform = '';
		}
		?>
		<p><?php esc_html_e( 'Everything Blotato posted, will post or couldn\'t post, from any app connected to your Blotato account, newest first.', 'blotato' ); ?></p>
		<form method="get" class="blotato-as-filters">
			<input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE ); ?>" />
			<input type="hidden" name="tab" value="activity" />
			<select name="status">
				<?php foreach ( $statuses as $value => $label ) : ?>
					<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $status, $value ); ?>><?php echo esc_html( $label ); ?></option>
				<?php endforeach; ?>
			</select>
			<?php Blotato_AS_Pages::platform_select( 'platform', $platform ); ?>
			<select name="range">
				<?php foreach ( $ranges as $value => $info ) : ?>
					<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $range, $value ); ?>><?php echo esc_html( $info[0] ); ?></option>
				<?php endforeach; ?>
			</select>
			<?php submit_button( __( 'Filter', 'blotato' ), 'secondary', '', false ); ?>
		</form>
		<?php
		$args = array(
			'since'  => gmdate( 'Y-m-d\TH:i:s\Z', time() - $ranges[ $range ][1] * DAY_IN_SECONDS ),
			'until'  => gmdate( 'Y-m-d\TH:i:s\Z', time() + $ranges[ $range ][2] * DAY_IN_SECONDS ),
			'limit'  => 50,
			'cursor' => $cursor,
		);
		if ( '' !== $status ) {
			$args['status'] = array( $status );
		}
		if ( '' !== $platform ) {
			$args['platform'] = array( $platform );
		}
		$response = $api->list_posts( $args );
		if ( is_wp_error( $response ) ) {
			Blotato_AS_Pages::error( $response->get_error_message() );
			return;
		}
		$items = isset( $response['items'] ) && is_array( $response['items'] ) ? $response['items'] : array();
		if ( empty( $items ) ) {
			echo '<p><em>' . esc_html__( 'No posts in this period.', 'blotato' ) . '</em></p>';
			return;
		}
		?>
		<table class="widefat striped blotato-as-table">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Time', 'blotato' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Account', 'blotato' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Text', 'blotato' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Status', 'blotato' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $items as $item ) : ?>
					<?php
					$state = isset( $item['state'] ) && is_array( $item['state'] ) ? $item['state'] : array();
					$type  = isset( $state['type'] ) ? (string) $state['type'] : '';
					?>
					<tr>
						<td><?php echo esc_html( Blotato_AS_Pages::time( isset( $item['postTime'] ) ? $item['postTime'] : '' ) ); ?></td>
						<td><?php echo esc_html( Blotato_AS_Pages::account_label( isset( $item['account'] ) ? $item['account'] : null, isset( $item['platform'] ) ? (string) $item['platform'] : '' ) ); ?></td>
						<td><?php echo esc_html( Blotato_AS_Pages::snippet( isset( $item['text'] ) ? $item['text'] : '' ) ); ?></td>
						<td>
							<?php if ( 'published' === $type ) : ?>
								<span class="blotato-as-status blotato-as-status-published"><?php esc_html_e( 'Published', 'blotato' ); ?></span>
								<?php if ( ! empty( $state['postUrl'] ) ) : ?>
									<a href="<?php echo esc_url( $state['postUrl'] ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'View', 'blotato' ); ?></a>
								<?php endif; ?>
								<?php $metrics = Blotato_AS_Pages::metrics( isset( $state['analytics']['latest'] ) ? $state['analytics']['latest'] : null ); ?>
								<?php if ( '' !== $metrics ) : ?>
									<br /><span class="description"><?php echo esc_html( $metrics ); ?></span>
								<?php endif; ?>
							<?php elseif ( 'failed' === $type ) : ?>
								<span class="blotato-as-status blotato-as-status-failed"><?php esc_html_e( 'Failed', 'blotato' ); ?></span>
								<?php if ( ! empty( $state['errorMessage'] ) ) : ?>
									<br /><span class="description"><?php echo esc_html( $state['errorMessage'] ); ?></span>
								<?php endif; ?>
							<?php else : ?>
								<span class="blotato-as-status"><?php esc_html_e( 'Scheduled', 'blotato' ); ?></span>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
		self::cursor_links(
			'activity',
			$cursor,
			isset( $response['cursor'] ) ? (string) $response['cursor'] : '',
			array(
				'status'   => $status,
				'platform' => $platform,
				'range'    => $range,
			)
		);
	}

	/**
	 * Published tab: GET /v2/published-posts, with search.
	 *
	 * @param Blotato_AS_API $api Client.
	 */
	private static function render_published( $api ) {
		$query    = Blotato_AS_Pages::field( 'q' );
		$platform = Blotato_AS_Pages::field( 'platform' );
		$sort     = 'oldest' === Blotato_AS_Pages::field( 'sort' ) ? 'oldest' : 'newest';
		$offset   = max( 0, (int) Blotato_AS_Pages::field( 'offset', '0' ) );
		$limit    = 20;
		if ( ! isset( Blotato_AS_Pages::filter_platforms()[ $platform ] ) ) {
			$platform = '';
		}
		?>
		<p><?php esc_html_e( 'Posts that are live on your social accounts, with their latest numbers.', 'blotato' ); ?></p>
		<form method="get" class="blotato-as-filters">
			<input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE ); ?>" />
			<input type="hidden" name="tab" value="published" />
			<label class="screen-reader-text" for="blotato-as-search"><?php esc_html_e( 'Search posts', 'blotato' ); ?></label>
			<input type="search" id="blotato-as-search" name="q" value="<?php echo esc_attr( $query ); ?>" placeholder="<?php esc_attr_e( 'Search text', 'blotato' ); ?>" />
			<?php Blotato_AS_Pages::platform_select( 'platform', $platform ); ?>
			<select name="sort">
				<option value="newest" <?php selected( $sort, 'newest' ); ?>><?php esc_html_e( 'Newest first', 'blotato' ); ?></option>
				<option value="oldest" <?php selected( $sort, 'oldest' ); ?>><?php esc_html_e( 'Oldest first', 'blotato' ); ?></option>
			</select>
			<?php submit_button( __( 'Search', 'blotato' ), 'secondary', '', false ); ?>
		</form>
		<?php
		$response = $api->list_published_posts(
			array(
				'query'    => $query,
				'platform' => $platform,
				'sortBy'   => $sort,
				'offset'   => $offset,
				'limit'    => $limit,
			)
		);
		if ( is_wp_error( $response ) ) {
			Blotato_AS_Pages::error( $response->get_error_message() );
			return;
		}
		$items = isset( $response['items'] ) && is_array( $response['items'] ) ? $response['items'] : array();
		$count = isset( $response['count'] ) ? (int) $response['count'] : count( $items );
		if ( empty( $items ) ) {
			echo '<p><em>' . esc_html__( 'No published posts found.', 'blotato' ) . '</em></p>';
			return;
		}
		/* translators: %s: number of posts. */
		echo '<p>' . esc_html( sprintf( _n( '%s post', '%s posts', $count, 'blotato' ), number_format_i18n( $count ) ) ) . '</p>';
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
						self::PAGE,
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
		$base = array(
			'tab'      => 'published',
			'q'        => $query,
			'platform' => $platform,
			'sort'     => $sort,
		);
		echo '<p class="blotato-as-pages">';
		if ( $offset > 0 ) {
			echo '<a class="button" href="' . esc_url( Blotato_AS_Pages::url( self::PAGE, array_merge( $base, array( 'offset' => max( 0, $offset - $limit ) ) ) ) ) . '">' . esc_html__( 'Previous page', 'blotato' ) . '</a> ';
		}
		if ( $offset + $limit < $count ) {
			echo '<a class="button" href="' . esc_url( Blotato_AS_Pages::url( self::PAGE, array_merge( $base, array( 'offset' => $offset + $limit ) ) ) ) . '">' . esc_html__( 'Next page', 'blotato' ) . '</a>';
		}
		echo '</p>';
	}

	/**
	 * One published post: GET /v2/published-posts/{id}.
	 *
	 * @param Blotato_AS_API $api Client.
	 * @param string         $id  Published post ID.
	 */
	private static function render_published_post( $api, $id ) {
		$back = Blotato_AS_Pages::url( self::PAGE, array( 'tab' => 'published' ) );
		echo '<p><a href="' . esc_url( $back ) . '">&larr; ' . esc_html__( 'Back to published posts', 'blotato' ) . '</a></p>';
		$response = $api->get_published_post( $id );
		if ( is_wp_error( $response ) || empty( $response['publishedPost'] ) ) {
			Blotato_AS_Pages::error( is_wp_error( $response ) ? $response->get_error_message() : __( 'That post wasn\'t found.', 'blotato' ) );
			return;
		}
		$post  = $response['publishedPost'];
		$media = isset( $post['mediaUrls'] ) && is_array( $post['mediaUrls'] ) ? $post['mediaUrls'] : array();
		?>
		<h2>
			<?php
			echo esc_html(
				sprintf(
					/* translators: 1: platform, 2: date. */
					__( '%1$s post, %2$s', 'blotato' ),
					Blotato_AS_Settings::platform_label( isset( $post['platform'] ) ? (string) $post['platform'] : '' ),
					Blotato_AS_Pages::time( isset( $post['createdAt'] ) ? $post['createdAt'] : '' )
				)
			);
			?>
		</h2>
		<div class="blotato-as-post-text"><?php echo nl2br( esc_html( isset( $post['content'] ) ? (string) $post['content'] : '' ) ); ?></div>
		<?php if ( ! empty( $media ) ) : ?>
			<h3><?php esc_html_e( 'Media', 'blotato' ); ?></h3>
			<ul>
				<?php foreach ( $media as $url ) : ?>
					<li><a href="<?php echo esc_url( $url ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( wp_basename( (string) wp_parse_url( $url, PHP_URL_PATH ) ) ); ?></a></li>
				<?php endforeach; ?>
			</ul>
		<?php endif; ?>
		<?php if ( ! empty( $post['postUrl'] ) ) : ?>
			<p><a class="button" href="<?php echo esc_url( $post['postUrl'] ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'View on the platform', 'blotato' ); ?></a></p>
		<?php endif; ?>
		<?php
		/**
		 * Fires below a published post, for more details such as analytics.
		 *
		 * @param array          $post Published post from the API.
		 * @param Blotato_AS_API $api  Client.
		 */
		do_action( 'blotato_as_published_post_details', $post, $api );
	}

	/**
	 * Previous/next links for cursor-paged lists. The API only gives a cursor forward, so "back" goes to the first page.
	 *
	 * @param string $tab    Tab.
	 * @param string $cursor Current cursor.
	 * @param string $next   Next cursor, or empty.
	 * @param array  $args   Filter arguments to keep.
	 */
	private static function cursor_links( $tab, $cursor, $next, $args ) {
		$base = array_merge( array( 'tab' => $tab ), array_filter( $args, 'strlen' ) );
		echo '<p class="blotato-as-pages">';
		if ( '' !== $cursor ) {
			echo '<a class="button" href="' . esc_url( Blotato_AS_Pages::url( self::PAGE, $base ) ) . '">' . esc_html__( 'First page', 'blotato' ) . '</a> ';
		}
		if ( '' !== $next ) {
			echo '<a class="button" href="' . esc_url( Blotato_AS_Pages::url( self::PAGE, array_merge( $base, array( 'cursor' => $next ) ) ) ) . '">' . esc_html__( 'Next page', 'blotato' ) . '</a>';
		}
		echo '</p>';
	}

	/**
	 * A one-button form for a scheduled post.
	 *
	 * @param string $action  admin-post action.
	 * @param string $id      Schedule ID.
	 * @param string $label   Button text.
	 * @param string $confirm Question to confirm, or empty.
	 */
	private static function action_form( $action, $id, $label, $confirm ) {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="blotato-as-inline-form" <?php echo '' !== $confirm ? 'data-blotato-confirm="' . esc_attr( $confirm ) . '"' : ''; ?>>
			<input type="hidden" name="action" value="<?php echo esc_attr( $action ); ?>" />
			<input type="hidden" name="id" value="<?php echo esc_attr( $id ); ?>" />
			<?php wp_nonce_field( $action . '_' . $id ); ?>
			<button type="submit" class="button button-small"><?php echo esc_html( $label ); ?></button>
		</form>
		<?php
	}

	/**
	 * Platform of a scheduled post.
	 *
	 * @param array $schedule Schedule from the API.
	 * @return string
	 */
	private static function platform_of( $schedule ) {
		if ( ! empty( $schedule['draft']['content']['platform'] ) ) {
			return sanitize_key( $schedule['draft']['content']['platform'] );
		}
		return ! empty( $schedule['draft']['target']['targetType'] ) ? sanitize_key( $schedule['draft']['target']['targetType'] ) : '';
	}

	/**
	 * Change a scheduled post's time and/or text. Only what changed is sent.
	 *
	 * @param Blotato_AS_API $api  Client.
	 * @param string         $id   Schedule ID.
	 * @param string         $time New time, ISO 8601 UTC, or empty to keep it.
	 * @param string|null    $text New text, or null to keep it.
	 * @return string|WP_Error "updated" or "unchanged".
	 */
	public static function update( $api, $id, $time, $text ) {
		$response = $api->get_schedule( $id );
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		if ( empty( $response['schedule'] ) || ! is_array( $response['schedule'] ) ) {
			return new WP_Error( 'blotato_as_not_found', __( 'That scheduled post wasn\'t found.', 'blotato' ) );
		}
		$schedule = $response['schedule'];
		$patch    = array();

		if ( '' !== $time && strtotime( $time ) !== strtotime( isset( $schedule['scheduledAt'] ) ? (string) $schedule['scheduledAt'] : '' ) ) {
			if ( strtotime( $time ) <= time() ) {
				return new WP_Error( 'blotato_as_past', __( 'Choose a time in the future.', 'blotato' ) );
			}
			$patch['scheduledTime'] = $time;
		}

		$old_text = isset( $schedule['draft']['content']['text'] ) ? (string) $schedule['draft']['content']['text'] : '';
		if ( null !== $text && self::normalize( $text ) !== self::normalize( $old_text ) ) {
			if ( empty( $schedule['draft'] ) || ! is_array( $schedule['draft'] ) ) {
				return new WP_Error( 'blotato_as_no_draft', __( 'This post\'s text can\'t be changed here.', 'blotato' ) );
			}
			// Blotato replaces the whole draft, so send it back with only the text changed.
			$draft                    = $schedule['draft'];
			$draft['content']['text'] = self::normalize( $text );
			$patch['draft']           = $draft;
		}

		if ( empty( $patch ) ) {
			return 'unchanged';
		}
		$result = $api->update_schedule( $id, $patch );
		return is_wp_error( $result ) ? $result : 'updated';
	}

	/**
	 * Move a scheduled post to its account's next free posting time.
	 *
	 * @param Blotato_AS_API $api Client.
	 * @param string         $id  Schedule ID.
	 * @return string|WP_Error The new time (ISO 8601).
	 */
	public static function move_to_next_slot( $api, $id ) {
		$response = $api->get_schedule( $id );
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$schedule = isset( $response['schedule'] ) && is_array( $response['schedule'] ) ? $response['schedule'] : array();
		$platform = self::platform_of( $schedule );
		if ( '' === $platform ) {
			return new WP_Error( 'blotato_as_not_found', __( 'That scheduled post wasn\'t found.', 'blotato' ) );
		}
		$account_id = ! empty( $schedule['account']['id'] ) ? (string) $schedule['account']['id'] : ( ! empty( $schedule['draft']['accountId'] ) ? (string) $schedule['draft']['accountId'] : null );
		$sub_id     = ! empty( $schedule['account']['subaccountId'] ) ? (string) $schedule['account']['subaccountId'] : null;

		$slot = $api->next_slot( $platform, $account_id, $sub_id );
		if ( is_wp_error( $slot ) ) {
			// Blotato answers 422 when it finds no free time in the next 9 months, usually because the account has no posting times.
			if ( in_array( Blotato_AS_Pages::status( $slot ), array( 400, 422 ), true ) ) {
				return new WP_Error( 'blotato_as_no_slot', __( 'Blotato found no free posting time for this account. Add posting times under Blotato > Posting times.', 'blotato' ) );
			}
			return $slot;
		}
		if ( empty( $slot['slot']['slotTime'] ) ) {
			return new WP_Error( 'blotato_as_no_slot', __( 'Blotato didn\'t find a free posting time.', 'blotato' ) );
		}
		$time   = (string) $slot['slot']['slotTime'];
		$result = $api->update_schedule( $id, array( 'scheduledTime' => $time ) );
		return is_wp_error( $result ) ? $result : $time;
	}

	/**
	 * Save the edit form.
	 */
	public static function handle_update() {
		$id = Blotato_AS_Pages::field( 'id' );
		check_admin_referer( 'blotato_as_update_schedule_' . $id );
		Blotato_AS_Pages::check_capability();

		$edit_url = Blotato_AS_Pages::url(
			self::PAGE,
			array(
				'tab'  => 'scheduled',
				'edit' => $id,
			)
		);
		$time     = Blotato_AS_Pages::iso_from_input( Blotato_AS_Pages::field( 'time' ) );
		if ( '' === $time ) {
			Blotato_AS_Pages::redirect( $edit_url, 'error', __( 'Enter a valid date and time.', 'blotato' ) );
		}
		$text = isset( $_POST['text'] ) ? sanitize_textarea_field( wp_unslash( $_POST['text'] ) ) : null;
		if ( null !== $text && '' === trim( $text ) ) {
			Blotato_AS_Pages::redirect( $edit_url, 'error', __( 'The text can\'t be empty.', 'blotato' ) );
		}

		$result = self::update( Blotato_AS_API::from_settings(), $id, $time, $text );
		if ( is_wp_error( $result ) ) {
			Blotato_AS_Pages::redirect( $edit_url, 'error', $result->get_error_message() );
		}
		$list = Blotato_AS_Pages::url( self::PAGE, array( 'tab' => 'scheduled' ) );
		Blotato_AS_Pages::redirect( $list, 'success', 'unchanged' === $result ? __( 'Nothing changed.', 'blotato' ) : __( 'Scheduled post updated.', 'blotato' ) );
	}

	/**
	 * Move a post to the next free posting time.
	 */
	public static function handle_next_slot() {
		$id = Blotato_AS_Pages::field( 'id' );
		check_admin_referer( 'blotato_as_next_slot_' . $id );
		Blotato_AS_Pages::check_capability();

		$list   = Blotato_AS_Pages::url( self::PAGE, array( 'tab' => 'scheduled' ) );
		$result = self::move_to_next_slot( Blotato_AS_API::from_settings(), $id );
		if ( is_wp_error( $result ) ) {
			Blotato_AS_Pages::redirect( $list, 'error', $result->get_error_message() );
		}
		/* translators: %s: date and time. */
		Blotato_AS_Pages::redirect( $list, 'success', sprintf( __( 'Moved to %s.', 'blotato' ), Blotato_AS_Pages::time( $result ) ) );
	}

	/**
	 * Delete a scheduled post.
	 */
	public static function handle_delete() {
		$id = Blotato_AS_Pages::field( 'id' );
		check_admin_referer( 'blotato_as_delete_schedule_' . $id );
		Blotato_AS_Pages::check_capability();

		$list   = Blotato_AS_Pages::url( self::PAGE, array( 'tab' => 'scheduled' ) );
		$result = Blotato_AS_API::from_settings()->delete_schedule( $id );
		if ( is_wp_error( $result ) ) {
			Blotato_AS_Pages::redirect( $list, 'error', $result->get_error_message() );
		}
		Blotato_AS_Pages::redirect( $list, 'success', __( 'Scheduled post deleted.', 'blotato' ) );
	}

	/**
	 * Same line breaks and no outer spaces, to compare and send text.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function normalize( $text ) {
		return trim( str_replace( "\r\n", "\n", (string) $text ) );
	}
}
