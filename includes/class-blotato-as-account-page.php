<?php
/**
 * Blotato > Account: plan, usage and credits.
 *
 * @package Blotato
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Shows the Blotato plan, what's used of it and the credit balance, and links to buying credits.
 */
class Blotato_AS_Account_Page {

	const PAGE = 'blotato-account';

	/**
	 * Register form handlers.
	 */
	public static function init() {
		add_action( 'admin_post_blotato_as_buy_credits', array( __CLASS__, 'handle_buy_credits' ) );
	}

	/**
	 * Display name of a plan.
	 *
	 * @param string $plan Plan from the API.
	 * @return string
	 */
	private static function plan_name( $plan ) {
		$names = array(
			'starter' => __( 'Solo', 'blotato' ),
			'creator' => __( 'Team', 'blotato' ),
			'agency'  => __( 'Agency', 'blotato' ),
		);
		return isset( $names[ $plan ] ) ? $names[ $plan ] : ucfirst( (string) $plan );
	}

	/**
	 * "3 of 20" when there's a limit, else just the number.
	 *
	 * @param mixed $used  Used.
	 * @param mixed $limit Limit, 0, "unlimited" or null.
	 * @return string
	 */
	private static function of( $used, $limit ) {
		$used = number_format_i18n( (int) $used );
		if ( is_numeric( $limit ) && (int) $limit > 0 ) {
			/* translators: 1: number used, 2: number available. */
			return sprintf( __( '%1$s of %2$s', 'blotato' ), $used, number_format_i18n( (int) $limit ) );
		}
		return $used;
	}

	/**
	 * Render the page.
	 */
	public static function render() {
		if ( ! current_user_can( Blotato_AS_Pages::CAPABILITY ) ) {
			return;
		}
		?>
		<div class="wrap blotato-as-page">
			<h1><?php esc_html_e( 'Blotato account', 'blotato' ); ?></h1>
			<?php Blotato_AS_Pages::render_notice(); ?>
			<?php if ( Blotato_AS_Pages::require_key() ) : ?>
				<?php
				$api     = Blotato_AS_API::from_settings();
				$user    = $api->get_user();
				$usage   = $api->get_usage();
				$credits = $api->get_credits();
				?>
				<h2><?php esc_html_e( 'Plan', 'blotato' ); ?></h2>
				<?php if ( is_wp_error( $user ) ) : ?>
					<?php Blotato_AS_Pages::error( $user->get_error_message() ); ?>
				<?php else : ?>
					<?php
					$account_slots = isset( $user['numAccountSlots'] ) ? (int) $user['numAccountSlots'] : 0;
					$dm_slots      = isset( $user['numDmSlots'] ) ? (int) $user['numDmSlots'] : 0;
					?>
					<table class="form-table blotato-as-facts" role="presentation">
						<tr>
							<th scope="row"><?php esc_html_e( 'Plan', 'blotato' ); ?></th>
							<td><?php echo esc_html( self::plan_name( isset( $user['subscriptionPlan'] ) ? (string) $user['subscriptionPlan'] : '' ) ); ?></td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Subscription', 'blotato' ); ?></th>
							<td><?php echo esc_html( ucfirst( isset( $user['subscriptionStatus'] ) ? (string) $user['subscriptionStatus'] : '' ) ); ?></td>
						</tr>
						<?php if ( ! is_wp_error( $usage ) ) : ?>
							<tr>
								<th scope="row"><?php esc_html_e( 'Connected accounts', 'blotato' ); ?></th>
								<td><?php echo esc_html( self::of( isset( $usage['accounts'] ) ? $usage['accounts'] : 0, $account_slots ) ); ?></td>
							</tr>
							<tr>
								<th scope="row"><?php esc_html_e( 'Accounts with DM automations', 'blotato' ); ?></th>
								<td><?php echo esc_html( self::of( isset( $usage['dmAccounts'] ) ? $usage['dmAccounts'] : 0, $dm_slots ) ); ?></td>
							</tr>
							<tr>
								<th scope="row"><?php esc_html_e( 'Contacts messaged this month', 'blotato' ); ?></th>
								<td><?php echo esc_html( self::of( isset( $usage['contacts'] ) ? $usage['contacts'] : 0, isset( $usage['contactsLimit'] ) ? $usage['contactsLimit'] : null ) ); ?></td>
							</tr>
						<?php endif; ?>
					</table>
					<?php if ( is_wp_error( $usage ) ) : ?>
						<?php Blotato_AS_Pages::error( $usage->get_error_message() ); ?>
					<?php elseif ( $account_slots > 0 ) : ?>
						<p class="description"><?php esc_html_e( 'Past the slots in your plan, Blotato adds paid slots.', 'blotato' ); ?></p>
					<?php endif; ?>
					<p><a href="https://my.blotato.com/settings/billing" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Manage your plan in Blotato', 'blotato' ); ?></a></p>
				<?php endif; ?>

				<h2><?php esc_html_e( 'Credits', 'blotato' ); ?></h2>
				<p><?php esc_html_e( 'Credits pay for AI work in Blotato, such as creating images and videos. Sharing and scheduling posts doesn\'t use credits.', 'blotato' ); ?></p>
				<?php if ( is_wp_error( $credits ) ) : ?>
					<?php Blotato_AS_Pages::error( $credits->get_error_message() ); ?>
				<?php else : ?>
					<?php self::render_credits( $credits ); ?>
				<?php endif; ?>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Balance and the buy form.
	 *
	 * @param array $credits Response of GET /v2/credits.
	 */
	private static function render_credits( $credits ) {
		$price = isset( $credits['pricePer1000CreditsUsd'] ) ? (float) $credits['pricePer1000CreditsUsd'] : 0;
		$min   = isset( $credits['purchaseQuantityRange']['min'] ) ? (int) $credits['purchaseQuantityRange']['min'] : 1000;
		$max   = isset( $credits['purchaseQuantityRange']['max'] ) ? (int) $credits['purchaseQuantityRange']['max'] : 10000;
		?>
		<table class="form-table blotato-as-facts" role="presentation">
			<tr>
				<th scope="row"><?php esc_html_e( 'Credits left', 'blotato' ); ?></th>
				<td><strong><?php echo esc_html( number_format_i18n( isset( $credits['creditsRemaining'] ) ? (int) $credits['creditsRemaining'] : 0 ) ); ?></strong></td>
			</tr>
			<?php if ( ! empty( $credits['accountEmail'] ) ) : ?>
				<tr>
					<th scope="row"><?php esc_html_e( 'Blotato account', 'blotato' ); ?></th>
					<td><?php echo esc_html( $credits['accountEmail'] ); ?></td>
				</tr>
			<?php endif; ?>
		</table>

		<?php
		/**
		 * Filters whether to show the form to buy credits.
		 *
		 * @param bool $show Default true.
		 */
		if ( ! apply_filters( 'blotato_as_show_buy_credits', true ) ) {
			return;
		}
		?>
		<h3><?php esc_html_e( 'Buy credits', 'blotato' ); ?></h3>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="blotato_as_buy_credits" />
			<?php wp_nonce_field( 'blotato_as_buy_credits' ); ?>
			<p>
				<label for="blotato-as-credits-quantity"><?php esc_html_e( 'Credits', 'blotato' ); ?></label>
				<input type="number" id="blotato-as-credits-quantity" name="quantity" min="<?php echo esc_attr( $min ); ?>" max="<?php echo esc_attr( $max ); ?>" step="1000" value="<?php echo esc_attr( $min ); ?>" data-price="<?php echo esc_attr( $price ); ?>" />
				<?php if ( $price > 0 ) : ?>
					<span class="description">
						<?php
						echo esc_html(
							sprintf(
								/* translators: %s: price in US dollars. */
								__( '$%s per 1,000 credits. Total:', 'blotato' ),
								number_format_i18n( $price, 2 )
							)
						);
						?>
						<strong id="blotato-as-credits-total"></strong>
					</span>
				<?php endif; ?>
			</p>
			<p class="description">
				<?php
				echo esc_html(
					sprintf(
						/* translators: 1: smallest number of credits, 2: largest number of credits. */
						__( 'Between %1$s and %2$s credits. This makes a secure Stripe checkout link for your Blotato account. Nothing is charged until you pay on that page. Credits can\'t be moved to another account.', 'blotato' ),
						number_format_i18n( $min ),
						number_format_i18n( $max )
					)
				);
				?>
			</p>
			<?php submit_button( __( 'Continue to checkout', 'blotato' ), 'secondary' ); ?>
		</form>
		<?php
	}

	/**
	 * Create a checkout link and show it.
	 */
	public static function handle_buy_credits() {
		check_admin_referer( 'blotato_as_buy_credits' );
		Blotato_AS_Pages::check_capability();

		$page     = Blotato_AS_Pages::url( self::PAGE );
		$quantity = (int) Blotato_AS_Pages::field( 'quantity', '0' );
		if ( $quantity < 1000 || $quantity > 10000 ) {
			Blotato_AS_Pages::redirect( $page, 'error', __( 'Choose between 1,000 and 10,000 credits.', 'blotato' ) );
		}
		$result = Blotato_AS_API::from_settings()->buy_credits( $quantity );
		if ( is_wp_error( $result ) ) {
			Blotato_AS_Pages::redirect( $page, 'error', $result->get_error_message() );
		}
		if ( empty( $result['checkoutUrl'] ) ) {
			Blotato_AS_Pages::redirect( $page, 'error', __( 'Blotato didn\'t return a checkout link. Try again later.', 'blotato' ) );
		}
		Blotato_AS_Pages::redirect(
			$page,
			'success',
			/* translators: %s: number of credits. */
			sprintf( __( 'Your checkout link for %s credits is ready. Nothing is charged until you pay there.', 'blotato' ), number_format_i18n( $quantity ) ),
			esc_url_raw( $result['checkoutUrl'] ),
			__( 'Open checkout', 'blotato' )
		);
	}
}
