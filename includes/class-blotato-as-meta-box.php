<?php
/**
 * The Blotato box on the post edit screen.
 *
 * @package Blotato
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Lets authors choose, per post, whether and where it's shared, and shows the post's sharing log.
 */
class Blotato_AS_Meta_Box {

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'add_meta_boxes', array( __CLASS__, 'register' ) );
		add_action( 'save_post', array( __CLASS__, 'save' ), 10, 2 );
	}

	/**
	 * Add the box to post types with sharing turned on.
	 */
	public static function register() {
		$types = Blotato_AS_Settings::enabled_post_types();
		if ( self::has_product_events() ) {
			$types = array_unique( array_merge( $types, array( 'product' ) ) );
		}
		if ( empty( $types ) ) {
			return;
		}
		add_meta_box( 'blotato', __( 'Blotato', 'blotato' ), array( __CLASS__, 'render' ), $types, 'side', 'default' );
	}

	/**
	 * Whether WooCommerce sales or restocks are being shared.
	 *
	 * @return bool
	 */
	private static function has_product_events() {
		return class_exists( 'WooCommerce' ) && array_filter( wp_list_pluck( array_diff_key( Blotato_AS_Woo::settings()['events'], array( 'coupon' => 1 ) ), 'enabled' ) );
	}

	/**
	 * Render the box.
	 *
	 * @param WP_Post $post Post.
	 */
	public static function render( $post ) {
		wp_nonce_field( 'blotato_as_meta_box', 'blotato_as_meta_nonce' );

		$shared_at = get_post_meta( $post->ID, Blotato_AS_Sharer::META_SHARED, true );

		if ( ! Blotato_AS_Settings::has_api_key() ) {
			echo '<p>' . esc_html__( 'Add your Blotato API key to share posts to social media.', 'blotato' ) . '</p>';
			if ( current_user_can( 'manage_options' ) ) {
				echo '<p><a href="' . esc_url( Blotato_AS_Admin::page_url() ) . '">' . esc_html__( 'Go to Blotato > Settings', 'blotato' ) . '</a></p>';
			}
		} elseif ( '' !== $shared_at ) {
			echo '<p>' . esc_html(
				sprintf(
					/* translators: %s: date and time. */
					__( 'Processed for sharing on %s. Each post is shared only once.', 'blotato' ),
					wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $shared_at )
				)
			) . '</p>';
		} elseif ( 'publish' === $post->post_status && metadata_exists( 'post', $post->ID, Blotato_AS_Sharer::META_PENDING ) ) {
			echo '<p>' . esc_html__( 'Waiting to be shared. This usually takes less than a minute.', 'blotato' ) . '</p>';
		} elseif ( 'publish' === $post->post_status ) {
			echo '<p>' . esc_html__( 'This post was already published, so it won\'t be shared. Blotato shares posts when they\'re first published.', 'blotato' ) . '</p>';
		} else {
			self::render_controls( $post );
		}

		// The publish controls above are only shown before publishing, so there's one checkbox.
		// A published product can still be opted out of sale and restock shares.
		if ( 'product' === $post->post_type && 'publish' === $post->post_status && self::has_product_events() ) {
			printf(
				'<input type="hidden" name="blotato_as_events_shown" value="1" /><p><label><input type="checkbox" name="blotato_as_share" value="1" %1$s /> %2$s</label></p>',
				checked( '0' !== get_post_meta( $post->ID, Blotato_AS_Sharer::META_ENABLED, true ), true, false ),
				esc_html__( 'Share this product\'s price drops, stock changes, reviews and sales milestones', 'blotato' )
			);
		}

		self::render_log( $post->ID );
	}

	/**
	 * Share toggle, destination choice and custom message.
	 *
	 * @param WP_Post $post Post.
	 */
	private static function render_controls( $post ) {
		$enabled      = '0' !== get_post_meta( $post->ID, Blotato_AS_Sharer::META_ENABLED, true );
		$destinations = Blotato_AS_Settings::get_destinations();
		$selected     = wp_list_pluck( Blotato_AS_Sharer::destinations_for( $post ), 'key' );
		$message      = (string) get_post_meta( $post->ID, Blotato_AS_Sharer::META_MESSAGE, true );
		$type         = Blotato_AS_Settings::for_post_type( $post->post_type );
		$template     = $type ? $type['template'] : Blotato_AS_Settings::DEFAULT_TEMPLATE;
		?>
		<input type="hidden" name="blotato_as_destinations_shown" value="1" />
		<p>
			<label>
				<input type="checkbox" name="blotato_as_share" value="1" <?php checked( $enabled ); ?> />
				<?php
				if ( 'product' === $post->post_type && class_exists( 'WooCommerce' ) ) {
					esc_html_e( 'Share to social media when published, and on later updates such as price drops', 'blotato' );
				} else {
					esc_html_e( 'Share to social media when published', 'blotato' );
				}
				?>
			</label>
		</p>

		<fieldset class="blotato-as-destinations">
			<legend><strong><?php esc_html_e( 'Accounts', 'blotato' ); ?></strong></legend>
			<?php if ( empty( $destinations ) ) : ?>
				<p class="description"><?php esc_html_e( 'No social accounts found. Connect accounts in Blotato, then refresh them in Blotato > Settings.', 'blotato' ); ?></p>
			<?php else : ?>
				<?php foreach ( $destinations as $key => $destination ) : ?>
					<label>
						<input type="checkbox" name="blotato_as_destinations[]" value="<?php echo esc_attr( $key ); ?>" <?php checked( in_array( $key, $selected, true ) ); ?> />
						<?php echo esc_html( $destination['label'] ); ?>
					</label><br />
				<?php endforeach; ?>
			<?php endif; ?>
		</fieldset>

		<p>
			<label for="blotato-as-message"><strong><?php esc_html_e( 'Message', 'blotato' ); ?></strong></label>
			<textarea id="blotato-as-message" name="blotato_as_message" rows="4" class="widefat" placeholder="<?php echo esc_attr( $template ); ?>"><?php echo esc_textarea( $message ); ?></textarea>
			<span class="description"><?php esc_html_e( 'Leave empty to use the default message. Tags: {title} {excerpt} {url} {site_name} {author} {hashtags}', 'blotato' ); ?></span>
		</p>
		<?php
	}

	/**
	 * Sharing log.
	 *
	 * @param int $post_id Post ID.
	 */
	private static function render_log( $post_id ) {
		$log = Blotato_AS_Log::get( $post_id );
		if ( empty( $log ) ) {
			return;
		}
		?>
		<div class="blotato-as-log">
			<strong><?php esc_html_e( 'Sharing log', 'blotato' ); ?></strong>
			<ul>
				<?php foreach ( array_reverse( $log ) as $entry ) : ?>
					<?php $status = isset( $entry['status'] ) ? sanitize_html_class( $entry['status'] ) : ''; ?>
					<li>
						<span class="blotato-as-status blotato-as-status--<?php echo esc_attr( $status ); ?>"><?php echo esc_html( Blotato_AS_Log::status_label( $status ) ); ?></span>
						<?php if ( ! empty( $entry['label'] ) ) : ?>
							<strong><?php echo esc_html( $entry['label'] ); ?></strong>
						<?php endif; ?>
						<?php if ( ! empty( $entry['message'] ) ) : ?>
							<br /><?php echo esc_html( $entry['message'] ); ?>
						<?php endif; ?>
						<?php if ( ! empty( $entry['url'] ) ) : ?>
							<br /><a href="<?php echo esc_url( $entry['url'] ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'View on social media', 'blotato' ); ?></a>
						<?php endif; ?>
						<?php if ( ! empty( $entry['time'] ) ) : ?>
							<br /><span class="blotato-as-time">
							<?php
							echo esc_html(
								sprintf(
									/* translators: %s: time difference, such as "5 mins". */
									__( '%s ago', 'blotato' ),
									human_time_diff( (int) $entry['time'] )
								)
							);
							?>
							</span>
						<?php endif; ?>
					</li>
				<?php endforeach; ?>
			</ul>
		</div>
		<?php
	}

	/**
	 * Save the box's fields.
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $post    Post.
	 */
	public static function save( $post_id, $post ) {
		if ( ! isset( $_POST['blotato_as_meta_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['blotato_as_meta_nonce'] ) ), 'blotato_as_meta_box' ) ) {
			return;
		}
		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || wp_is_post_revision( $post_id ) ) {
			return;
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		if ( isset( $_POST['blotato_as_events_shown'] ) ) {
			update_post_meta( $post_id, Blotato_AS_Sharer::META_ENABLED, isset( $_POST['blotato_as_share'] ) ? '1' : '0' );
			return;
		}
		if ( ! Blotato_AS_Settings::is_enabled_for( $post->post_type ) ) {
			return;
		}
		// The choices are locked once the post has been processed, and the controls aren't shown for published posts.
		if ( metadata_exists( 'post', $post_id, Blotato_AS_Sharer::META_SHARED ) || ! isset( $_POST['blotato_as_destinations_shown'] ) ) {
			return;
		}

		update_post_meta( $post_id, Blotato_AS_Sharer::META_ENABLED, isset( $_POST['blotato_as_share'] ) ? '1' : '0' );

		$keys = isset( $_POST['blotato_as_destinations'] ) ? array_map( 'sanitize_text_field', wp_unslash( (array) $_POST['blotato_as_destinations'] ) ) : array();
		update_post_meta( $post_id, Blotato_AS_Sharer::META_DESTINATIONS, Blotato_AS_Settings::filter_destination_keys( $keys ) );

		$message = isset( $_POST['blotato_as_message'] ) ? sanitize_textarea_field( wp_unslash( $_POST['blotato_as_message'] ) ) : '';
		if ( '' === trim( $message ) ) {
			delete_post_meta( $post_id, Blotato_AS_Sharer::META_MESSAGE );
		} else {
			update_post_meta( $post_id, Blotato_AS_Sharer::META_MESSAGE, $message );
		}
	}
}
