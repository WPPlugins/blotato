<?php
/**
 * Settings page: Blotato > Settings.
 *
 * @package Blotato
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The settings page and its form handlers.
 *
 * Every form posts to admin-post.php, checks a nonce and the manage_options
 * capability, then redirects back to the page.
 */
class Blotato_AS_Admin {

	const PAGE = 'blotato';

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'add_page' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_action( 'admin_post_blotato_as_save_key', array( __CLASS__, 'handle_save_key' ) );
		add_action( 'admin_post_blotato_as_remove_key', array( __CLASS__, 'handle_remove_key' ) );
		add_action( 'admin_post_blotato_as_refresh', array( __CLASS__, 'handle_refresh' ) );
		add_action( 'admin_post_blotato_as_save_sharing', array( __CLASS__, 'handle_save_sharing' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( BLOTATO_AS_FILE ), array( __CLASS__, 'action_links' ) );
	}

	/**
	 * URL of the settings page.
	 *
	 * @return string
	 */
	public static function page_url() {
		return admin_url( 'admin.php?page=' . self::PAGE );
	}

	/**
	 * Add the Blotato menu, with this page as its Settings item. The other pages add themselves below it.
	 */
	public static function add_page() {
		add_menu_page(
			__( 'Blotato', 'blotato' ),
			__( 'Blotato', 'blotato' ),
			'manage_options',
			self::PAGE,
			array( __CLASS__, 'render' ),
			'dashicons-share',
			81
		);
		add_submenu_page(
			self::PAGE,
			__( 'Blotato settings', 'blotato' ),
			__( 'Settings', 'blotato' ),
			'manage_options',
			self::PAGE,
			array( __CLASS__, 'render' )
		);
	}

	/**
	 * Load the stylesheet on the Blotato pages and on post edit screens, and the script on the Blotato pages.
	 *
	 * @param string $hook_suffix Current admin page.
	 */
	public static function enqueue( $hook_suffix ) {
		$plugin_page = 'toplevel_page_' . self::PAGE === $hook_suffix || false !== strpos( $hook_suffix, '_page_' . self::PAGE . '-' );
		if ( $plugin_page || in_array( $hook_suffix, array( 'post.php', 'post-new.php' ), true ) ) {
			wp_enqueue_style( 'blotato-admin', BLOTATO_AS_URL . 'assets/admin.css', array(), BLOTATO_AS_VERSION );
		}
		if ( $plugin_page ) {
			wp_enqueue_script( 'blotato-admin', BLOTATO_AS_URL . 'assets/admin.js', array(), BLOTATO_AS_VERSION, true );
		}
	}

	/**
	 * Add a Settings link on the Plugins screen.
	 *
	 * @param string[] $links Links.
	 * @return string[]
	 */
	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::page_url() ) . '">' . esc_html__( 'Settings', 'blotato' ) . '</a>' );
		return $links;
	}

	/**
	 * Render the settings page.
	 */
	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$has_key      = Blotato_AS_Settings::has_api_key();
		$account      = Blotato_AS_Settings::get_account();
		$destinations = Blotato_AS_Settings::get_destinations();
		$settings     = Blotato_AS_Settings::get();
		?>
		<div class="wrap blotato-as-settings">
			<h1><?php esc_html_e( 'Blotato', 'blotato' ); ?></h1>
			<p><?php esc_html_e( 'Share each new post to your social media accounts through Blotato as soon as it\'s published.', 'blotato' ); ?></p>

			<?php self::render_notice(); ?>

			<h2><?php esc_html_e( '1. Connect your Blotato account', 'blotato' ); ?></h2>
			<?php if ( $has_key ) : ?>
				<p class="blotato-as-connected">
					<?php
					$details = array();
					if ( ! empty( $account['plan'] ) ) {
						/* translators: %s: Blotato plan name. */
						$details[] = sprintf( __( 'Plan: %s', 'blotato' ), ucfirst( $account['plan'] ) );
					}
					if ( ! empty( $account['checked_at'] ) ) {
						/* translators: %s: date and time. */
						$details[] = sprintf( __( 'Last checked: %s', 'blotato' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $account['checked_at'] ) );
					}
					echo esc_html( trim( __( 'Connected.', 'blotato' ) . ' ' . implode( '. ', $details ) ) );
					?>
				</p>
			<?php endif; ?>

			<?php if ( Blotato_AS_Settings::key_is_constant() ) : ?>
				<p><?php esc_html_e( 'The API key is set by the BLOTATO_API_KEY constant in wp-config.php.', 'blotato' ); ?></p>
			<?php else : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="blotato_as_save_key" />
					<?php wp_nonce_field( 'blotato_as_save_key' ); ?>
					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><label for="blotato-as-api-key"><?php esc_html_e( 'API key', 'blotato' ); ?></label></th>
							<td>
								<input type="password" id="blotato-as-api-key" name="blotato_as_api_key" class="regular-text" autocomplete="new-password" placeholder="<?php echo $has_key ? esc_attr__( 'Saved. Enter a new key to replace it.', 'blotato' ) : ''; ?>" />
								<p class="description">
									<?php
									printf(
										/* translators: %s: link to the Blotato API settings page. */
										esc_html__( 'Copy your key from %s in Blotato. Using the API needs a paid Blotato plan.', 'blotato' ),
										'<a href="https://my.blotato.com/settings/api" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Settings > API', 'blotato' ) . '</a>'
									);
									?>
								</p>
							</td>
						</tr>
					</table>
					<?php submit_button( $has_key ? __( 'Replace key', 'blotato' ) : __( 'Connect', 'blotato' ), 'primary', 'submit', false ); ?>
				</form>
				<?php if ( $has_key ) : ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="blotato-as-inline-form">
						<input type="hidden" name="action" value="blotato_as_remove_key" />
						<?php wp_nonce_field( 'blotato_as_remove_key' ); ?>
						<?php submit_button( __( 'Disconnect', 'blotato' ), 'secondary', 'submit', false ); ?>
					</form>
				<?php endif; ?>
			<?php endif; ?>

			<p class="description blotato-as-privacy">
				<?php
				printf(
					/* translators: 1: link to Blotato's terms, 2: link to Blotato's privacy policy. */
					esc_html__( 'When a post is shared, its title, text, link and featured image are sent to Blotato. See Blotato\'s %1$s and %2$s.', 'blotato' ),
					'<a href="https://www.blotato.com/terms-of-service" target="_blank" rel="noopener noreferrer">' . esc_html__( 'terms of service', 'blotato' ) . '</a>',
					'<a href="https://www.blotato.com/privacy-policy" target="_blank" rel="noopener noreferrer">' . esc_html__( 'privacy policy', 'blotato' ) . '</a>'
				);
				?>
			</p>

			<?php if ( $has_key ) : ?>
				<h2><?php esc_html_e( '2. Social accounts', 'blotato' ); ?></h2>
				<p>
					<?php
					printf(
						/* translators: %s: link to Blotato. */
						esc_html__( 'These are the accounts connected in %s. To add one, connect it in Blotato, then refresh the list.', 'blotato' ),
						'<a href="https://my.blotato.com/" target="_blank" rel="noopener noreferrer">Blotato</a>'
					);
					?>
				</p>
				<?php if ( empty( $destinations ) ) : ?>
					<p><em><?php esc_html_e( 'No accounts found yet.', 'blotato' ); ?></em></p>
				<?php else : ?>
					<ul class="blotato-as-account-list">
						<?php foreach ( $destinations as $destination ) : ?>
							<li><?php echo esc_html( $destination['label'] ); ?></li>
						<?php endforeach; ?>
					</ul>
				<?php endif; ?>
				<?php if ( ! empty( $account['unsupported'] ) ) : ?>
					<p class="description">
						<?php
						echo esc_html(
							sprintf(
								/* translators: %s: list of accounts. */
								__( 'Not listed: %s. These platforms only accept video, so blog posts can\'t be shared there.', 'blotato' ),
								implode( ', ', $account['unsupported'] )
							)
						);
						?>
					</p>
				<?php endif; ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="blotato_as_refresh" />
					<?php wp_nonce_field( 'blotato_as_refresh' ); ?>
					<?php submit_button( __( 'Refresh accounts', 'blotato' ), 'secondary', 'submit', false ); ?>
				</form>

				<h2><?php esc_html_e( '3. What to share', 'blotato' ); ?></h2>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="blotato_as_save_sharing" />
					<?php wp_nonce_field( 'blotato_as_save_sharing' ); ?>

					<p>
						<label>
							<input type="checkbox" name="blotato_as_attach_image" value="1" <?php checked( $settings['attach_image'] ); ?> />
							<?php esc_html_e( 'Attach the post\'s featured image', 'blotato' ); ?>
						</label>
					</p>

					<?php foreach ( Blotato_AS_Settings::shareable_post_types() as $type => $type_object ) : ?>
						<?php $type_settings = $settings['post_types'][ $type ]; ?>
						<div class="blotato-as-post-type">
							<h3><?php echo esc_html( $type_object->labels->name ); ?></h3>
							<table class="form-table" role="presentation">
								<tr>
									<th scope="row"><?php esc_html_e( 'Automatic sharing', 'blotato' ); ?></th>
									<td>
										<label>
											<input type="checkbox" name="blotato_as_enabled[<?php echo esc_attr( $type ); ?>]" value="1" <?php checked( $type_settings['enabled'] ); ?> />
											<?php
											echo esc_html(
												sprintf(
													/* translators: %s: post type name, such as Posts. */
													__( 'Share new %s when they\'re published', 'blotato' ),
													$type_object->labels->name
												)
											);
											?>
										</label>
									</td>
								</tr>
								<tr>
									<th scope="row"><?php esc_html_e( 'Accounts', 'blotato' ); ?></th>
									<td>
										<?php if ( empty( $destinations ) ) : ?>
											<em><?php esc_html_e( 'No accounts found yet.', 'blotato' ); ?></em>
										<?php else : ?>
											<fieldset>
												<?php foreach ( $destinations as $key => $destination ) : ?>
													<label>
														<input type="checkbox" name="blotato_as_destinations[<?php echo esc_attr( $type ); ?>][]" value="<?php echo esc_attr( $key ); ?>" <?php checked( in_array( $key, $type_settings['destinations'], true ) ); ?> />
														<?php echo esc_html( $destination['label'] ); ?>
													</label><br />
												<?php endforeach; ?>
											</fieldset>
											<p class="description"><?php esc_html_e( 'Selected by default on each new post. Authors can change the choice per post.', 'blotato' ); ?></p>
										<?php endif; ?>
									</td>
								</tr>
								<tr>
									<th scope="row"><label for="blotato-as-template-<?php echo esc_attr( $type ); ?>"><?php esc_html_e( 'Message', 'blotato' ); ?></label></th>
									<td>
										<textarea id="blotato-as-template-<?php echo esc_attr( $type ); ?>" name="blotato_as_template[<?php echo esc_attr( $type ); ?>]" rows="5" class="large-text"><?php echo esc_textarea( $type_settings['template'] ); ?></textarea>
										<p class="description"><?php esc_html_e( 'Tags: {title} {excerpt} {url} {site_name} {author} {hashtags} (the post\'s tags). Text that\'s too long for a platform, such as X, is shortened and the link is kept.', 'blotato' ); ?></p>
										<?php if ( 'product' === $type && class_exists( 'WooCommerce' ) ) : ?>
											<p class="description"><?php esc_html_e( 'Products can also use {name} {price} {sale_price}. {hashtags} uses the product\'s tags.', 'blotato' ); ?></p>
										<?php endif; ?>
									</td>
								</tr>
							</table>
						</div>
					<?php endforeach; ?>

					<?php do_action( 'blotato_as_sharing_fields', $destinations ); ?>

					<?php submit_button( __( 'Save settings', 'blotato' ) ); ?>
				</form>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Save and verify the API key, then fetch the accounts.
	 */
	public static function handle_save_key() {
		check_admin_referer( 'blotato_as_save_key' );
		self::check_capability();

		$key = isset( $_POST['blotato_as_api_key'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['blotato_as_api_key'] ) ) ) : '';
		if ( '' === $key ) {
			self::redirect( 'error', __( 'Enter an API key.', 'blotato' ) );
		}

		$api    = new Blotato_AS_API( $key );
		$result = Blotato_AS_Settings::verify_key( $api );
		if ( is_wp_error( $result ) ) {
			/* translators: %s: error message. */
			self::redirect( 'error', sprintf( __( 'That key didn\'t work, so it wasn\'t saved. %s', 'blotato' ), $result->get_error_message() ) );
		}

		Blotato_AS_Settings::save_api_key( $key );
		self::refresh_and_redirect( $api, __( 'Connected to Blotato.', 'blotato' ) );
	}

	/**
	 * Remove the API key.
	 */
	public static function handle_remove_key() {
		check_admin_referer( 'blotato_as_remove_key' );
		self::check_capability();
		Blotato_AS_Settings::delete_api_key();
		self::redirect( 'success', __( 'Disconnected. The API key was removed.', 'blotato' ) );
	}

	/**
	 * Fetch the accounts again.
	 */
	public static function handle_refresh() {
		check_admin_referer( 'blotato_as_refresh' );
		self::check_capability();

		$api    = Blotato_AS_API::from_settings();
		$result = Blotato_AS_Settings::verify_key( $api );
		if ( is_wp_error( $result ) ) {
			self::redirect( 'error', $result->get_error_message() );
		}
		self::refresh_and_redirect( $api, '' );
	}

	/**
	 * Save the sharing settings.
	 */
	public static function handle_save_sharing() {
		check_admin_referer( 'blotato_as_save_sharing' );
		self::check_capability();

		$settings = array(
			'attach_image' => isset( $_POST['blotato_as_attach_image'] ),
			'post_types'   => array(),
		);

		foreach ( array_keys( Blotato_AS_Settings::shareable_post_types() ) as $type ) {
			$keys     = isset( $_POST['blotato_as_destinations'][ $type ] ) ? array_map( 'sanitize_text_field', wp_unslash( (array) $_POST['blotato_as_destinations'][ $type ] ) ) : array();
			$template = isset( $_POST['blotato_as_template'][ $type ] ) ? sanitize_textarea_field( wp_unslash( $_POST['blotato_as_template'][ $type ] ) ) : '';

			$settings['post_types'][ $type ] = array(
				'enabled'      => isset( $_POST['blotato_as_enabled'][ $type ] ),
				'destinations' => Blotato_AS_Settings::filter_destination_keys( $keys ),
				'template'     => '' !== trim( $template ) ? $template : Blotato_AS_Settings::default_template( $type ),
			);
		}

		Blotato_AS_Settings::save( $settings );
		do_action( 'blotato_as_save_sharing' );
		self::redirect( 'success', __( 'Settings saved.', 'blotato' ) );
	}

	/**
	 * Refresh destinations, then redirect with a summary.
	 *
	 * @param Blotato_AS_API $api    Client.
	 * @param string         $prefix Text to put before the summary.
	 */
	private static function refresh_and_redirect( $api, $prefix ) {
		$result = Blotato_AS_Settings::refresh_destinations( $api );
		if ( is_wp_error( $result ) ) {
			/* translators: %s: error message. */
			self::redirect( 'error', trim( $prefix . ' ' . sprintf( __( 'Could not load your social accounts. %s', 'blotato' ), $result->get_error_message() ) ) );
		}

		/* translators: %d: number of accounts. */
		$message = trim( $prefix . ' ' . sprintf( _n( 'Found %d social account.', 'Found %d social accounts.', $result['count'], 'blotato' ), $result['count'] ) );
		if ( ! empty( $result['errors'] ) ) {
			/* translators: %s: list of errors. */
			$message .= ' ' . sprintf( __( 'Some pages or channels could not be loaded: %s', 'blotato' ), implode( '; ', $result['errors'] ) );
			self::redirect( 'warning', $message );
		}
		self::redirect( 'success', $message );
	}

	/**
	 * Stop unless the user can manage options. Each handler checks its nonce first.
	 */
	private static function check_capability() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to change these settings.', 'blotato' ), 403 );
		}
	}

	/**
	 * Store a notice for the current user and go back to the settings page.
	 *
	 * @param string $type    success, warning or error.
	 * @param string $message Message.
	 */
	private static function redirect( $type, $message ) {
		set_transient(
			'blotato_as_notice_' . get_current_user_id(),
			array(
				'type'    => $type,
				'message' => $message,
			),
			MINUTE_IN_SECONDS
		);
		wp_safe_redirect( self::page_url() );
		exit;
	}

	/**
	 * Show and clear the current user's notice.
	 */
	private static function render_notice() {
		$key    = 'blotato_as_notice_' . get_current_user_id();
		$notice = get_transient( $key );
		if ( ! is_array( $notice ) || empty( $notice['message'] ) ) {
			return;
		}
		delete_transient( $key );

		$type = in_array( $notice['type'], array( 'success', 'warning', 'error' ), true ) ? $notice['type'] : 'info';
		printf(
			'<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>',
			esc_attr( $type ),
			esc_html( $notice['message'] )
		);
	}
}
