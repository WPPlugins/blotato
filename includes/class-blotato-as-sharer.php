<?php
/**
 * Shares posts to Blotato when they're first published.
 *
 * @package Blotato
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * How sharing works:
 *
 * 1. When a post moves into "publish" from any other status, a background job
 *    (WP-Cron single event) is scheduled a few seconds later. The delay matters
 *    in the block editor, which saves meta boxes in a second request after the
 *    post itself is published.
 * 2. The job claims the post with a unique meta field (_blotato_as_shared), so
 *    a post is shared at most once, even if it is unpublished and published
 *    again, or if the job runs twice.
 * 3. It uploads the featured image to Blotato once, then sends one post per
 *    destination. Rate limits, server errors and network errors are retried.
 * 4. A follow-up job checks each submission's status and records the public
 *    link, or the error, in the post's log.
 *
 * WordPress keeps every scheduled job in one option. A long background run that
 * started before the post was published can save its older copy over it, which
 * drops the share job. So step 1 also marks the post as waiting
 * (_blotato_as_pending), and recover_pending() schedules the job again if the
 * mark is still there but the job is gone.
 */
class Blotato_AS_Sharer {

	const META_ENABLED      = '_blotato_as_share';
	const META_DESTINATIONS = '_blotato_as_destinations';
	const META_MESSAGE      = '_blotato_as_message';
	const META_SHARED       = '_blotato_as_shared';
	const META_MEDIA        = '_blotato_as_media';
	const META_PENDING      = '_blotato_as_pending';

	const HOOK_SHARE  = 'blotato_as_share_post';
	const HOOK_RETRY  = 'blotato_as_retry';
	const HOOK_STATUS = 'blotato_as_check_status';

	const SHARE_DELAY  = 10;
	const MAX_ATTEMPTS = 3;
	const MAX_CHECKS   = 10;

	const RECOVER_AFTER  = MINUTE_IN_SECONDS;
	const RECOVER_WITHIN = DAY_IN_SECONDS;

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'transition_post_status', array( __CLASS__, 'on_transition' ), 10, 3 );
		add_action( self::HOOK_SHARE, array( __CLASS__, 'share_post' ) );
		add_action( self::HOOK_RETRY, array( __CLASS__, 'retry' ), 10, 4 );
		add_action( self::HOOK_STATUS, array( __CLASS__, 'check_status' ), 10, 3 );

		// Look for lost share jobs on admin requests and background runs, never on visitors' page views.
		add_action( 'admin_init', array( __CLASS__, 'recover_pending' ) );
		if ( wp_doing_cron() ) {
			add_action( 'wp_loaded', array( __CLASS__, 'recover_pending' ) );
		}
	}

	/**
	 * Remove all scheduled jobs. Runs on deactivation.
	 */
	public static function unschedule_all() {
		wp_unschedule_hook( self::HOOK_SHARE );
		wp_unschedule_hook( self::HOOK_RETRY );
		wp_unschedule_hook( self::HOOK_STATUS );
		wp_unschedule_hook( 'blotato_as_woo_share' );
		wp_unschedule_hook( 'blotato_as_woo_queue' );
		foreach ( array( 'sale', 'back_in_stock', 'low_stock', 'review', 'coupon', 'milestone' ) as $event ) {
			delete_post_meta_by_key( '_blotato_as_woo_pending_' . $event );
		}
		delete_option( 'blotato_as_woo_queue' );
		delete_post_meta_by_key( self::META_PENDING );
	}

	/**
	 * Schedule a share when a post is published for the first time.
	 *
	 * Covers posts published right away and scheduled posts going live. Edits and
	 * updates to a published post don't change its status, so they never get here.
	 *
	 * @param string  $new_status New status.
	 * @param string  $old_status Old status.
	 * @param WP_Post $post       Post.
	 */
	public static function on_transition( $new_status, $old_status, $post ) {
		if ( 'publish' !== $new_status || 'publish' === $old_status ) {
			return;
		}
		if ( wp_is_post_revision( $post ) || wp_is_post_autosave( $post ) ) {
			return;
		}
		// Never share posts created by an import.
		if ( defined( 'WP_IMPORTING' ) && WP_IMPORTING ) {
			return;
		}
		if ( ! Blotato_AS_Settings::is_enabled_for( $post->post_type ) || ! Blotato_AS_Settings::has_api_key() ) {
			return;
		}
		if ( metadata_exists( 'post', $post->ID, self::META_SHARED ) ) {
			return;
		}
		/**
		 * Filters whether to leave a newly published post unshared.
		 *
		 * @param bool    $skip Default false.
		 * @param WP_Post $post Post.
		 */
		if ( apply_filters( 'blotato_as_skip_share', false, $post ) ) {
			return;
		}

		/**
		 * Filters the maximum age, in seconds, of a post's date for it to be shared.
		 *
		 * A post dated further in the past (a backdated or migrated post) isn't shared.
		 *
		 * @param int     $max_age Maximum age in seconds. Default 7 days.
		 * @param WP_Post $post    Post.
		 */
		$max_age = (int) apply_filters( 'blotato_as_max_post_age', 7 * DAY_IN_SECONDS, $post );
		$age     = time() - (int) get_post_time( 'U', true, $post );
		if ( $max_age > 0 && $age > $max_age ) {
			Blotato_AS_Log::note( $post->ID, 'skipped', __( 'Not shared: the post is dated too far in the past, so it looks like an older post rather than a new one.', 'blotato' ) );
			return;
		}

		update_post_meta( $post->ID, self::META_PENDING, time() );
		wp_schedule_single_event( time() + self::SHARE_DELAY, self::HOOK_SHARE, array( (int) $post->ID ) );
	}

	/**
	 * Schedule share jobs again for posts that are waiting but lost their job.
	 *
	 * Sharing twice isn't possible: share_post() claims the post before sending.
	 */
	public static function recover_pending() {
		$types = Blotato_AS_Settings::enabled_post_types();
		if ( empty( $types ) ) {
			return;
		}

		$post_ids = get_posts(
			array(
				'post_type'        => $types,
				'post_status'      => 'publish',
				'meta_key'         => self::META_PENDING, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Indexed key that exists only on posts waiting to be shared.
				'fields'           => 'ids',
				'posts_per_page'   => 50,
				'suppress_filters' => false,
			)
		);

		foreach ( $post_ids as $post_id ) {
			$post_id = (int) $post_id;
			$waiting = time() - (int) get_post_meta( $post_id, self::META_PENDING, true );

			if ( $waiting < self::RECOVER_AFTER || false !== wp_next_scheduled( self::HOOK_SHARE, array( $post_id ) ) ) {
				continue;
			}
			if ( metadata_exists( 'post', $post_id, self::META_SHARED ) ) {
				delete_post_meta( $post_id, self::META_PENDING );
				continue;
			}
			if ( $waiting > self::RECOVER_WITHIN ) {
				delete_post_meta( $post_id, self::META_PENDING );
				Blotato_AS_Log::note( $post_id, 'failed', __( 'Not shared: WordPress did not run the sharing job within a day of publishing.', 'blotato' ) );
				continue;
			}

			wp_schedule_single_event( time(), self::HOOK_SHARE, array( $post_id ) );
		}
	}

	/**
	 * Background job: share a post to its destinations.
	 *
	 * @param int $post_id Post ID.
	 */
	public static function share_post( $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post || 'publish' !== $post->post_status ) {
			delete_post_meta( $post_id, self::META_PENDING );
			return;
		}

		// Claim the post. add_post_meta() with $unique fails if it's already claimed.
		$claimed = add_post_meta( $post->ID, self::META_SHARED, time(), true );
		delete_post_meta( $post->ID, self::META_PENDING );
		if ( ! $claimed ) {
			return;
		}

		if ( '0' === get_post_meta( $post->ID, self::META_ENABLED, true ) ) {
			Blotato_AS_Log::note( $post->ID, 'skipped', __( 'Not shared: sharing was turned off for this post.', 'blotato' ) );
			return;
		}
		if ( '' !== $post->post_password ) {
			Blotato_AS_Log::note( $post->ID, 'skipped', __( 'Not shared: the post is password protected.', 'blotato' ) );
			return;
		}
		if ( apply_filters( 'blotato_as_skip_share', false, $post ) ) {
			Blotato_AS_Log::note( $post->ID, 'skipped', __( 'Not shared: the product is hidden from the shop.', 'blotato' ) );
			return;
		}
		if ( ! Blotato_AS_Settings::has_api_key() ) {
			Blotato_AS_Log::note( $post->ID, 'failed', __( 'Not shared: no Blotato API key is saved.', 'blotato' ) );
			return;
		}

		$destinations = self::destinations_for( $post );
		if ( empty( $destinations ) ) {
			Blotato_AS_Log::note( $post->ID, 'skipped', __( 'Not shared: no social accounts were selected.', 'blotato' ) );
			return;
		}

		/**
		 * Filters a last reason not to share a new post, such as a daily limit.
		 *
		 * @param string  $reason Empty to share.
		 * @param WP_Post $post   Post.
		 */
		$reason = (string) apply_filters( 'blotato_as_skip_reason', '', $post );
		if ( '' !== $reason ) {
			Blotato_AS_Log::note( $post->ID, 'skipped', $reason );
			return;
		}

		self::send( $post, $destinations );
	}

	/**
	 * Send a post to destinations now.
	 *
	 * @param WP_Post $post         Post.
	 * @param array[] $destinations Destinations.
	 * @param string  $event        Event, such as "sale", or empty for a first publication.
	 */
	public static function send( $post, $destinations, $event = '' ) {
		$api       = Blotato_AS_API::from_settings();
		$media_url = self::prepare_media( $post, $api, $destinations );

		foreach ( $destinations as $destination ) {
			self::submit( $api, $post, $destination, $media_url, 1, $event );
		}
	}

	/**
	 * Background job: try a destination again after a temporary error.
	 *
	 * @param int    $post_id         Post ID.
	 * @param string $destination_key Destination key.
	 * @param int    $attempt         Attempt number.
	 * @param string $event           Event, or empty.
	 */
	public static function retry( $post_id, $destination_key, $attempt, $event = '' ) {
		$post = get_post( $post_id );
		if ( ! $post || 'publish' !== $post->post_status ) {
			return;
		}

		$destinations = Blotato_AS_Settings::get_destinations();
		if ( ! isset( $destinations[ $destination_key ] ) ) {
			return;
		}

		$media_url = (string) get_post_meta( $post->ID, self::META_MEDIA, true );
		self::submit( Blotato_AS_API::from_settings(), $post, $destinations[ $destination_key ], $media_url, (int) $attempt, (string) $event );
	}

	/**
	 * Background job: check a submission's status and record the result.
	 *
	 * @param int    $post_id       Post ID.
	 * @param string $submission_id Blotato post submission ID.
	 * @param int    $check         Check number.
	 */
	public static function check_status( $post_id, $submission_id, $check ) {
		$check  = (int) $check;
		$result = Blotato_AS_API::from_settings()->get_post_status( $submission_id );

		$status = is_wp_error( $result ) ? '' : ( isset( $result['status'] ) ? (string) $result['status'] : '' );

		if ( 'published' === $status ) {
			Blotato_AS_Log::set_by_submission( $post_id, $submission_id, array(
				'status'  => 'published',
				'url'     => isset( $result['publicUrl'] ) ? esc_url_raw( $result['publicUrl'] ) : '',
				'message' => '',
			) );
			return;
		}

		if ( 'failed' === $status ) {
			Blotato_AS_Log::set_by_submission( $post_id, $submission_id, array(
				'status'  => 'failed',
				'message' => ! empty( $result['errorMessage'] ) ? sanitize_text_field( $result['errorMessage'] ) : __( 'Blotato could not publish this post.', 'blotato' ),
			) );
			return;
		}

		// Still processing, or the check itself failed: look again later.
		if ( $check < self::MAX_CHECKS ) {
			wp_schedule_single_event( time() + 2 * MINUTE_IN_SECONDS, self::HOOK_STATUS, array( (int) $post_id, $submission_id, $check + 1 ) );
			return;
		}

		Blotato_AS_Log::set_by_submission( $post_id, $submission_id, array(
			'message' => __( 'Blotato is still processing this post. Check its status at my.blotato.com.', 'blotato' ),
		) );
	}

	/**
	 * Destinations for a post: the ones picked in its meta box if saved, else the post type defaults.
	 *
	 * @param WP_Post $post Post.
	 * @return array[]
	 */
	public static function destinations_for( $post ) {
		if ( metadata_exists( 'post', $post->ID, self::META_DESTINATIONS ) ) {
			$keys = get_post_meta( $post->ID, self::META_DESTINATIONS, true );
		} else {
			$type_settings = Blotato_AS_Settings::for_post_type( $post->post_type );
			$keys          = $type_settings ? $type_settings['destinations'] : array();
		}

		$all = Blotato_AS_Settings::get_destinations();
		$out = array();
		foreach ( Blotato_AS_Settings::filter_destination_keys( $keys ) as $key ) {
			$out[] = $all[ $key ];
		}
		return $out;
	}

	/**
	 * Upload the featured image to Blotato, if one is needed and set.
	 *
	 * @param WP_Post        $post         Post.
	 * @param Blotato_AS_API $api          Client.
	 * @param array[]        $destinations Destinations.
	 * @return string Blotato media URL, or empty.
	 */
	private static function prepare_media( $post, $api, $destinations ) {
		$needs_image = Blotato_AS_Settings::get()['attach_image'];
		foreach ( $destinations as $destination ) {
			if ( in_array( $destination['platform'], Blotato_AS_Settings::platforms_requiring_image(), true ) ) {
				$needs_image = true;
			}
		}

		$thumbnail_id = get_post_thumbnail_id( $post );
		if ( ! $needs_image || ! $thumbnail_id ) {
			return '';
		}

		// Send the file itself first, so images also work on sites Blotato can't reach (local, staging, private).
		$uploaded = self::upload_file( $api, $thumbnail_id );
		if ( '' !== $uploaded ) {
			update_post_meta( $post->ID, self::META_MEDIA, $uploaded );
			return $uploaded;
		}

		$image_url = wp_get_attachment_image_url( $thumbnail_id, 'full' );
		if ( ! $image_url ) {
			return '';
		}

		$result = $api->upload_media( $image_url );
		if ( is_wp_error( $result ) || empty( $result['url'] ) ) {
			Blotato_AS_Log::note(
				$post->ID,
				'notice',
				sprintf(
					/* translators: %s: error message. */
					__( 'The featured image could not be sent to Blotato, so posts go out without it. %s', 'blotato' ),
					is_wp_error( $result ) ? $result->get_error_message() : ''
				)
			);
			return '';
		}

		$media_url = esc_url_raw( $result['url'] );
		update_post_meta( $post->ID, self::META_MEDIA, $media_url );
		return $media_url;
	}

	/**
	 * Upload an attachment's file to Blotato (POST /v2/media/uploads, then PUT the file).
	 *
	 * @param Blotato_AS_API $api           Client.
	 * @param int            $attachment_id Attachment ID.
	 * @return string Public URL, or empty if the file isn't on this server or the upload failed.
	 */
	private static function upload_file( $api, $attachment_id ) {
		$file = get_attached_file( $attachment_id );
		if ( ! $file || ! is_readable( $file ) ) {
			return ''; // Media offloaded to a CDN, for example. The URL is used instead.
		}

		/**
		 * Filters the largest file, in bytes, sent as an upload. Larger files are sent by URL.
		 *
		 * @param int $max_bytes Default 20 MB.
		 */
		$max_bytes = (int) apply_filters( 'blotato_as_max_upload_bytes', 20 * MB_IN_BYTES );
		$size      = (int) filesize( $file );
		if ( $size <= 0 || $size > $max_bytes ) {
			return '';
		}

		$type = wp_check_filetype( $file );
		if ( empty( $type['type'] ) || 0 !== strpos( $type['type'], 'image/' ) ) {
			return '';
		}

		$upload = $api->create_upload( wp_basename( $file ) );
		if ( is_wp_error( $upload ) || empty( $upload['presignedUrl'] ) || empty( $upload['publicUrl'] ) ) {
			return '';
		}

		$contents = file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file from the media library.
		if ( false === $contents ) {
			return '';
		}

		$sent = $api->put_file( esc_url_raw( $upload['presignedUrl'] ), $contents, $type['type'] );
		return true === $sent ? esc_url_raw( $upload['publicUrl'] ) : '';
	}

	/**
	 * Send one post to one destination, and record the result.
	 *
	 * @param Blotato_AS_API $api         Client.
	 * @param WP_Post        $post        Post.
	 * @param array          $destination Destination.
	 * @param string         $media_url   Blotato media URL, or empty.
	 * @param int            $attempt     Attempt number, from 1.
	 * @param string         $event       Event, or empty.
	 */
	private static function submit( $api, $post, $destination, $media_url, $attempt, $event = '' ) {
		$payload = self::build_payload( $post, $destination, $media_url, $event );

		// Each event keeps its own log line for a destination.
		$key = $destination['key'];
		if ( '' !== $event ) {
			$destination['key']  .= '|' . $event;
			$destination['label'] = self::event_label( $event ) . ' › ' . $destination['label'];
		}

		if ( is_wp_error( $payload ) ) {
			Blotato_AS_Log::set( $post->ID, $destination, array(
				'status'   => 'failed',
				'message'  => $payload->get_error_message(),
				'attempts' => $attempt,
			) );
			return;
		}

		$result = $api->create_post( $payload );

		if ( is_wp_error( $result ) ) {
			$data      = $result->get_error_data();
			$retryable = is_array( $data ) && ! empty( $data['retryable'] );

			if ( $retryable && $attempt < self::MAX_ATTEMPTS ) {
				$minutes = 2 === $attempt ? 10 : 2;
				$args = array( (int) $post->ID, $key, $attempt + 1 );
				if ( '' !== $event ) {
					$args[] = $event;
				}
				wp_schedule_single_event( time() + $minutes * MINUTE_IN_SECONDS, self::HOOK_RETRY, $args );
				Blotato_AS_Log::set( $post->ID, $destination, array(
					'status'   => 'retrying',
					'message'  => sprintf(
						/* translators: 1: error message, 2: number of minutes. */
						__( '%1$s Trying again in %2$d minutes.', 'blotato' ),
						$result->get_error_message(),
						$minutes
					),
					'attempts' => $attempt,
				) );
				return;
			}

			Blotato_AS_Log::set( $post->ID, $destination, array(
				'status'   => 'failed',
				'message'  => $result->get_error_message(),
				'attempts' => $attempt,
			) );
			return;
		}

		$submission_id = isset( $result['postSubmissionId'] ) ? sanitize_text_field( $result['postSubmissionId'] ) : '';

		Blotato_AS_Log::set( $post->ID, $destination, array(
			'status'        => 'submitted',
			'submission_id' => $submission_id,
			'message'       => '',
			'attempts'      => $attempt,
		) );

		if ( '' !== $submission_id ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::HOOK_STATUS, array( (int) $post->ID, $submission_id, 1 ) );
		}
	}

	/**
	 * Display name of an event.
	 *
	 * @param string $event Event.
	 * @return string
	 */
	private static function event_label( $event ) {
		$label = 'manual' === $event ? __( 'Shared by hand', 'blotato' ) : $event;
		return (string) apply_filters( 'blotato_as_event_label', $label, $event );
	}

	/**
	 * The link to share for a post.
	 *
	 * @param WP_Post $post Post.
	 * @return string
	 */
	private static function url( $post ) {
		return (string) apply_filters( 'blotato_as_share_url', (string) get_permalink( $post ), $post );
	}

	/**
	 * Build the POST /v2/posts request body for one destination.
	 *
	 * @param WP_Post $post        Post.
	 * @param array   $destination Destination.
	 * @param string  $media_url   Blotato media URL, or empty.
	 * @param string  $event       Event, or empty.
	 * @return array|WP_Error
	 */
	public static function build_payload( $post, $destination, $media_url, $event = '' ) {
		$platform  = $destination['platform'];
		$permalink = self::url( $post );
		$names     = Blotato_AS_Settings::platform_names();

		if ( '' === $media_url && in_array( $platform, Blotato_AS_Settings::platforms_requiring_image(), true ) ) {
			return new WP_Error(
				'blotato_as_needs_image',
				sprintf(
					/* translators: %s: platform name, such as Instagram. */
					__( '%s needs an image. Set a featured image on the post to share it there.', 'blotato' ),
					isset( $names[ $platform ] ) ? $names[ $platform ] : $platform
				)
			);
		}

		$target = array( 'targetType' => $platform );

		switch ( $platform ) {
			case 'facebook':
				$target['pageId'] = $destination['sub_id'];
				if ( '' === $media_url ) {
					$target['link'] = $permalink;
				}
				break;
			case 'linkedin':
				if ( '' !== $destination['sub_id'] ) {
					$target['pageId'] = $destination['sub_id'];
				}
				break;
			case 'pinterest':
				$target['boardId'] = $destination['sub_id'];
				$target['title']   = mb_substr( self::plain( get_the_title( $post ) ), 0, 100 );
				$target['link']    = $permalink;
				break;
			case 'slack':
			case 'discord':
				$target['channelId'] = $destination['sub_id'];
				break;
			case 'googlebusiness':
				$target['locationId']   = $destination['sub_id'];
				$target['callToAction'] = array(
					'actionType' => 'LEARN_MORE',
					'url'        => $permalink,
				);
				break;
		}

		$payload = array(
			'post' => array(
				'accountId' => $destination['account_id'],
				'content'   => array(
					'text'      => self::render_text( $post, $platform, $event ),
					'mediaUrls' => '' !== $media_url ? array( $media_url ) : array(),
					'platform'  => $platform,
				),
				'target'    => $target,
			),
		);

		/**
		 * Filters the request body sent to Blotato for one destination.
		 *
		 * @param array   $payload     Body for POST /v2/posts.
		 * @param WP_Post $post        Post being shared.
		 * @param array   $destination Destination (platform, account_id, sub_id, label).
		 */
		return apply_filters( 'blotato_as_post_payload', $payload, $post, $destination );
	}

	/**
	 * The post text for a platform: the post's own message or the post type template, filled in and shortened to fit.
	 *
	 * @param WP_Post $post     Post.
	 * @param string  $platform Platform.
	 * @param string  $event    Event, or empty.
	 * @return string
	 */
	public static function render_text( $post, $platform, $event = '' ) {
		// The post's own message is for its first publication only.
		$template = '' === $event || 'manual' === $event ? trim( (string) get_post_meta( $post->ID, self::META_MESSAGE, true ) ) : '';
		if ( '' === $template && '' !== $event ) {
			$template = (string) apply_filters( 'blotato_as_event_template', '', $event );
		}
		if ( '' === $template ) {
			$type_settings = Blotato_AS_Settings::for_post_type( $post->post_type );
			$template      = $type_settings ? $type_settings['template'] : Blotato_AS_Settings::DEFAULT_TEMPLATE;
		}

		$url  = self::url( $post );
		$tags = array(
			'{title}'     => self::plain( get_the_title( $post ) ),
			'{excerpt}'   => self::excerpt( $post ),
			'{url}'       => $url,
			'{site_name}' => self::plain( get_bloginfo( 'name' ) ),
			'{author}'    => self::plain( get_the_author_meta( 'display_name', $post->post_author ) ),
			'{hashtags}'  => self::hashtags( $post ),
		);

		/**
		 * Filters the message template tags and their values.
		 *
		 * @param array   $tags  Tag => value.
		 * @param WP_Post $post  Post being shared.
		 * @param string  $event Event, or empty.
		 */
		$text = strtr( $template, apply_filters( 'blotato_as_template_tags', $tags, $post, $event ) );

		$text = str_replace( "\r\n", "\n", $text ); // Saved templates have Windows line breaks.
		$text = preg_replace( "/[ \t]+\n/", "\n", $text );
		$text = trim( preg_replace( "/\n{3,}/", "\n\n", $text ) );

		return self::fit( $text, $url, self::text_limit( $platform ) );
	}

	/**
	 * Maximum text length for a platform.
	 *
	 * @param string $platform Platform.
	 * @return int 0 for no limit.
	 */
	public static function text_limit( $platform ) {
		$limits = array(
			'twitter'        => 280,
			'bluesky'        => 300,
			'threads'        => 500,
			'pinterest'      => 500,
			'googlebusiness' => 1500,
			'discord'        => 2000,
			'instagram'      => 2200,
			'linkedin'       => 3000,
		);

		/**
		 * Filters the maximum text length for a platform.
		 *
		 * @param int    $limit    Maximum number of characters. 0 means no limit.
		 * @param string $platform Platform.
		 */
		return (int) apply_filters( 'blotato_as_text_limit', isset( $limits[ $platform ] ) ? $limits[ $platform ] : 0, $platform );
	}

	/**
	 * Shorten text to a limit, keeping the post link whole and at the end.
	 *
	 * @param string $text  Text.
	 * @param string $url   Post link.
	 * @param int    $limit Maximum length. 0 for none.
	 * @return string
	 */
	public static function fit( $text, $url, $limit ) {
		if ( $limit <= 0 || mb_strlen( $text ) <= $limit ) {
			return $text;
		}

		if ( '' !== $url && false !== mb_strpos( $text, $url ) && mb_strlen( $url ) + 10 < $limit ) {
			$rest = trim( preg_replace( "/\n{3,}/", "\n\n", str_replace( $url, '', $text ) ) );
			$room = $limit - mb_strlen( $url ) - 3; // Two line breaks and the ellipsis.
			return rtrim( mb_substr( $rest, 0, $room ) ) . "…\n\n" . $url;
		}

		return rtrim( mb_substr( $text, 0, $limit - 1 ) ) . '…';
	}

	/**
	 * The post's excerpt, or the start of its content, as plain text.
	 *
	 * @param WP_Post $post Post.
	 * @return string
	 */
	private static function excerpt( $post ) {
		if ( '' !== trim( $post->post_excerpt ) ) {
			return self::plain( $post->post_excerpt );
		}
		$content = strip_shortcodes( excerpt_remove_blocks( $post->post_content ) );
		return wp_trim_words( self::plain( $content ), 40, '…' );
	}

	/**
	 * Up to five of the post's tags as hashtags.
	 *
	 * @param WP_Post $post Post.
	 * @return string
	 */
	private static function hashtags( $post ) {
		$terms = get_the_terms( $post, 'post_tag' );
		if ( ! is_array( $terms ) ) {
			return '';
		}

		$tags = array();
		foreach ( $terms as $term ) {
			$tag = preg_replace( '/[^\p{L}\p{N}_]+/u', '', self::plain( $term->name ) );
			if ( '' !== $tag ) {
				$tags[] = '#' . $tag;
			}
		}
		return implode( ' ', array_slice( array_unique( $tags ), 0, 5 ) );
	}

	/**
	 * Strip tags and decode HTML entities.
	 *
	 * @param string $value Value.
	 * @return string
	 */
	private static function plain( $value ) {
		return trim( html_entity_decode( wp_strip_all_tags( (string) $value ), ENT_QUOTES, 'UTF-8' ) );
	}
}
