<?php
/**
 * Blotato > Posting times: the weekly schedule slots.
 *
 * @package Blotato
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Lists, adds, edits and deletes Blotato's weekly posting times.
 *
 * Blotato stores each time as a weekday, hour and minute in UTC. The page shows
 * and takes them in the site's time zone, converted with its current offset.
 */
class Blotato_AS_Slots_Page {

	const PAGE = 'blotato-slots';

	const DAYS = array( 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday' );

	/**
	 * Register form handlers.
	 */
	public static function init() {
		add_action( 'admin_post_blotato_as_add_slots', array( __CLASS__, 'handle_add' ) );
		add_action( 'admin_post_blotato_as_update_slot', array( __CLASS__, 'handle_update' ) );
		add_action( 'admin_post_blotato_as_delete_slot', array( __CLASS__, 'handle_delete' ) );
	}

	/**
	 * Day names for display.
	 *
	 * @return array<string,string>
	 */
	private static function day_names() {
		return array(
			'monday'    => __( 'Monday', 'blotato' ),
			'tuesday'   => __( 'Tuesday', 'blotato' ),
			'wednesday' => __( 'Wednesday', 'blotato' ),
			'thursday'  => __( 'Thursday', 'blotato' ),
			'friday'    => __( 'Friday', 'blotato' ),
			'saturday'  => __( 'Saturday', 'blotato' ),
			'sunday'    => __( 'Sunday', 'blotato' ),
		);
	}

	/**
	 * The site's current offset from UTC, in minutes.
	 *
	 * @return int
	 */
	private static function offset_minutes() {
		return (int) ( wp_timezone()->getOffset( new DateTime( 'now', new DateTimeZone( 'UTC' ) ) ) / 60 );
	}

	/**
	 * Shift a weekday and time by some minutes, wrapping around the week.
	 *
	 * @param string $day    Weekday.
	 * @param int    $hour   Hour.
	 * @param int    $minute Minute.
	 * @param int    $shift  Minutes to add.
	 * @return array{day:string,hour:int,minute:int}
	 */
	public static function shift( $day, $hour, $minute, $shift ) {
		$index = array_search( $day, self::DAYS, true );
		$total = ( false === $index ? 0 : $index ) * 1440 + (int) $hour * 60 + (int) $minute + (int) $shift;
		$total = ( ( $total % 10080 ) + 10080 ) % 10080;
		return array(
			'day'    => self::DAYS[ intdiv( $total, 1440 ) ],
			'hour'   => intdiv( $total % 1440, 60 ),
			'minute' => $total % 60,
		);
	}

	/**
	 * Convert a site-time weekday and time to Blotato's UTC one.
	 *
	 * @param string $day    Weekday.
	 * @param int    $hour   Hour.
	 * @param int    $minute Minute.
	 * @return array{day:string,hour:int,minute:int}
	 */
	public static function to_utc( $day, $hour, $minute ) {
		return self::shift( $day, $hour, $minute, -self::offset_minutes() );
	}

	/**
	 * Convert a Blotato UTC weekday and time to site time.
	 *
	 * @param string $day    Weekday.
	 * @param int    $hour   Hour.
	 * @param int    $minute Minute.
	 * @return array{day:string,hour:int,minute:int}
	 */
	public static function to_local( $day, $hour, $minute ) {
		return self::shift( $day, $hour, $minute, self::offset_minutes() );
	}

	/**
	 * Accounts a posting time can apply to, keyed "platform|accountId|subaccountId".
	 *
	 * An accountId of "*" means every account on that platform.
	 *
	 * @return array<string,array{platform:string,accountId:?string,subaccountId:?string,label:string}>
	 */
	public static function targets() {
		$targets = array();
		$add     = static function ( $platform, $account_id, $sub_id, $label ) use ( &$targets ) {
			$key = $platform . '|' . ( null === $account_id ? '*' : $account_id ) . '|' . (string) $sub_id;
			if ( ! isset( $targets[ $key ] ) ) {
				$targets[ $key ] = array(
					'platform'     => $platform,
					'accountId'    => $account_id,
					'subaccountId' => '' === (string) $sub_id ? null : (string) $sub_id,
					'label'        => $label,
				);
			}
		};

		$platforms = array();
		foreach ( Blotato_AS_Settings::get_destinations() as $destination ) {
			$platform    = $destination['platform'];
			$platforms[] = $platform;
			if ( 'pinterest' === $platform ) {
				// Pinterest boards aren't subaccounts: a posting time applies to the whole account.
				$parts = explode( ' › ', $destination['label'] );
				$add( $platform, $destination['account_id'], '', $parts[0] );
				continue;
			}
			$add( $platform, $destination['account_id'], $destination['sub_id'], $destination['label'] );
		}
		$account = Blotato_AS_Settings::get_account();
		if ( ! empty( $account['other_accounts'] ) && is_array( $account['other_accounts'] ) ) {
			foreach ( $account['other_accounts'] as $other ) {
				if ( empty( $other['platform'] ) || empty( $other['account_id'] ) ) {
					continue;
				}
				$platforms[] = $other['platform'];
				$add( $other['platform'], (string) $other['account_id'], '', (string) $other['label'] );
			}
		}
		foreach ( array_unique( $platforms ) as $platform ) {
			/* translators: %s: platform name. */
			$add( $platform, null, '', sprintf( __( 'All %s accounts', 'blotato' ), Blotato_AS_Settings::platform_label( $platform ) ) );
		}
		uasort(
			$targets,
			static function ( $a, $b ) {
				return strcasecmp( $a['label'], $b['label'] );
			}
		);
		return $targets;
	}

	/**
	 * Key of a target from the API.
	 *
	 * @param array $target Target with platform, accountId and subaccountId.
	 * @return string
	 */
	private static function target_key( $target ) {
		$platform = isset( $target['platform'] ) ? (string) $target['platform'] : '';
		$account  = isset( $target['accountId'] ) && null !== $target['accountId'] ? (string) $target['accountId'] : '*';
		$sub      = isset( $target['subaccountId'] ) && null !== $target['subaccountId'] ? (string) $target['subaccountId'] : '';
		return $platform . '|' . $account . '|' . $sub;
	}

	/**
	 * Readable label for a slot's target.
	 *
	 * @param array $target  Target from the API.
	 * @param array $targets Known targets.
	 * @return string
	 */
	private static function target_label( $target, $targets ) {
		$key = self::target_key( $target );
		if ( isset( $targets[ $key ] ) ) {
			return $targets[ $key ]['label'];
		}
		$platform = Blotato_AS_Settings::platform_label( isset( $target['platform'] ) ? (string) $target['platform'] : '' );
		if ( empty( $target['accountId'] ) ) {
			/* translators: %s: platform name. */
			return sprintf( __( 'All %s accounts', 'blotato' ), $platform );
		}
		/* translators: 1: platform name, 2: account ID. */
		return sprintf( __( '%1$s account %2$s', 'blotato' ), $platform, $target['accountId'] );
	}

	/**
	 * Turn submitted keys into API targets, keeping only known ones.
	 *
	 * @param string[] $keys Keys.
	 * @return array[]
	 */
	public static function targets_from_keys( $keys ) {
		$known  = self::targets();
		$result = array();
		foreach ( (array) $keys as $key ) {
			$key = (string) $key;
			if ( isset( $known[ $key ] ) ) {
				$result[] = array(
					'platform'     => $known[ $key ]['platform'],
					'accountId'    => $known[ $key ]['accountId'],
					'subaccountId' => $known[ $key ]['subaccountId'],
				);
			}
		}
		return $result;
	}

	/**
	 * Slots from the API, each with its site-time day and time, sorted through the week.
	 *
	 * @param array $response Response of GET /schedule/slots.
	 * @return array[]
	 */
	private static function sorted_slots( $response ) {
		$slots = array();
		$items = isset( $response['items'] ) && is_array( $response['items'] ) ? $response['items'] : array();
		foreach ( $items as $slot ) {
			if ( empty( $slot['id'] ) || ! isset( $slot['day'], $slot['hour'], $slot['minute'] ) ) {
				continue;
			}
			$slot['local'] = self::to_local( strtolower( (string) $slot['day'] ), (int) $slot['hour'], (int) $slot['minute'] );
			$slots[]       = $slot;
		}
		usort(
			$slots,
			static function ( $a, $b ) {
				$position = static function ( $slot ) {
					return array_search( $slot['local']['day'], self::DAYS, true ) * 1440 + $slot['local']['hour'] * 60 + $slot['local']['minute'];
				};
				return $position( $a ) - $position( $b );
			}
		);
		return $slots;
	}

	/**
	 * "09:30" style time.
	 *
	 * @param int $hour   Hour.
	 * @param int $minute Minute.
	 * @return string
	 */
	private static function clock( $hour, $minute ) {
		return sprintf( '%02d:%02d', $hour, $minute );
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
			<h1><?php esc_html_e( 'Posting times', 'blotato' ); ?></h1>
			<?php Blotato_AS_Pages::render_notice(); ?>
			<?php if ( Blotato_AS_Pages::require_key() ) : ?>
				<p><?php esc_html_e( 'Your weekly posting times in Blotato. A post sent to "the next free time" goes out at the next of these times that is still open for its account.', 'blotato' ); ?></p>
				<p class="description">
					<?php
					echo esc_html(
						sprintf(
							/* translators: %s: time zone name. */
							__( 'Times are in your site\'s time zone (%s). Blotato keeps them in UTC, so after a daylight saving change they move by an hour.', 'blotato' ),
							wp_timezone_string()
						)
					);
					?>
				</p>
				<?php
				$edit = Blotato_AS_Pages::field( 'edit' );
				$api  = Blotato_AS_API::from_settings();
				$list = $api->list_slots();
				if ( is_wp_error( $list ) ) {
					Blotato_AS_Pages::error( $list->get_error_message() );
				} elseif ( '' !== $edit ) {
					self::render_edit( self::sorted_slots( $list ), $edit );
				} else {
					self::render_list( self::sorted_slots( $list ) );
					self::render_add();
				}
				?>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Table of posting times.
	 *
	 * @param array[] $slots Sorted slots.
	 */
	private static function render_list( $slots ) {
		if ( empty( $slots ) ) {
			echo '<p><em>' . esc_html__( 'No posting times yet.', 'blotato' ) . '</em></p>';
			return;
		}
		$targets = self::targets();
		$days    = self::day_names();
		?>
		<table class="widefat striped blotato-as-table">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Day', 'blotato' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Time', 'blotato' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Accounts', 'blotato' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Actions', 'blotato' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $slots as $slot ) : ?>
					<?php $id = (string) $slot['id']; ?>
					<tr>
						<td><?php echo esc_html( $days[ $slot['local']['day'] ] ); ?></td>
						<td>
							<?php echo esc_html( self::clock( $slot['local']['hour'], $slot['local']['minute'] ) ); ?>
							<span class="description">(<?php echo esc_html( self::clock( (int) $slot['hour'], (int) $slot['minute'] ) ); ?> UTC)</span>
						</td>
						<td>
							<?php
							$labels = array();
							foreach ( isset( $slot['selectedTargets'] ) && is_array( $slot['selectedTargets'] ) ? $slot['selectedTargets'] : array() as $target ) {
								$labels[] = self::target_label( $target, $targets );
							}
							echo esc_html( empty( $labels ) ? __( 'None', 'blotato' ) : implode( ', ', $labels ) );
							?>
						</td>
						<td class="blotato-as-actions">
							<a class="button button-small" href="<?php echo esc_url( Blotato_AS_Pages::url( self::PAGE, array( 'edit' => $id ) ) ); ?>"><?php esc_html_e( 'Change accounts', 'blotato' ); ?></a>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="blotato-as-inline-form" data-blotato-confirm="<?php esc_attr_e( 'Delete this posting time?', 'blotato' ); ?>">
								<input type="hidden" name="action" value="blotato_as_delete_slot" />
								<input type="hidden" name="id" value="<?php echo esc_attr( $id ); ?>" />
								<?php wp_nonce_field( 'blotato_as_delete_slot_' . $id ); ?>
								<button type="submit" class="button button-small"><?php esc_html_e( 'Delete', 'blotato' ); ?></button>
							</form>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Checkboxes for the accounts a posting time applies to.
	 *
	 * @param string[] $checked Checked keys.
	 */
	private static function render_target_boxes( $checked ) {
		$targets = self::targets();
		if ( empty( $targets ) ) {
			echo '<em>';
			printf(
				/* translators: %s: link to the settings page. */
				esc_html__( 'No accounts found. Refresh the account list in %s.', 'blotato' ),
				'<a href="' . esc_url( Blotato_AS_Admin::page_url() ) . '">' . esc_html__( 'Blotato > Settings', 'blotato' ) . '</a>'
			);
			echo '</em>';
			return;
		}
		echo '<fieldset class="blotato-as-targets">';
		foreach ( $targets as $key => $target ) {
			echo '<label><input type="checkbox" name="targets[]" value="' . esc_attr( $key ) . '" ' . checked( in_array( $key, $checked, true ), true, false ) . ' /> ' . esc_html( $target['label'] ) . '</label><br />';
		}
		echo '</fieldset>';
	}

	/**
	 * Form to add posting times.
	 */
	private static function render_add() {
		?>
		<h2><?php esc_html_e( 'Add posting times', 'blotato' ); ?></h2>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="blotato_as_add_slots" />
			<?php wp_nonce_field( 'blotato_as_add_slots' ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Days', 'blotato' ); ?></th>
					<td>
						<fieldset>
							<?php foreach ( self::day_names() as $day => $label ) : ?>
								<label class="blotato-as-day"><input type="checkbox" name="days[]" value="<?php echo esc_attr( $day ); ?>" /> <?php echo esc_html( $label ); ?></label>
							<?php endforeach; ?>
						</fieldset>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="blotato-as-slot-time"><?php esc_html_e( 'Time', 'blotato' ); ?></label></th>
					<td><input type="time" id="blotato-as-slot-time" name="time" value="09:00" required /></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Accounts', 'blotato' ); ?></th>
					<td><?php self::render_target_boxes( array() ); ?></td>
				</tr>
			</table>
			<?php submit_button( __( 'Add posting times', 'blotato' ) ); ?>
		</form>
		<?php
	}

	/**
	 * Form to change one posting time's accounts.
	 *
	 * @param array[] $slots Sorted slots.
	 * @param string  $id    Slot ID.
	 */
	private static function render_edit( $slots, $id ) {
		echo '<p><a href="' . esc_url( Blotato_AS_Pages::url( self::PAGE ) ) . '">&larr; ' . esc_html__( 'Back to posting times', 'blotato' ) . '</a></p>';
		$slot = null;
		foreach ( $slots as $candidate ) {
			if ( (string) $candidate['id'] === $id ) {
				$slot = $candidate;
			}
		}
		if ( null === $slot ) {
			Blotato_AS_Pages::error( __( 'That posting time wasn\'t found.', 'blotato' ) );
			return;
		}
		$checked = array();
		foreach ( isset( $slot['selectedTargets'] ) && is_array( $slot['selectedTargets'] ) ? $slot['selectedTargets'] : array() as $target ) {
			$checked[] = self::target_key( $target );
		}
		$days = self::day_names();
		?>
		<h2>
			<?php
			/* translators: 1: weekday, 2: time. */
			echo esc_html( sprintf( __( 'Accounts for %1$s at %2$s', 'blotato' ), $days[ $slot['local']['day'] ], self::clock( $slot['local']['hour'], $slot['local']['minute'] ) ) );
			?>
		</h2>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="blotato_as_update_slot" />
			<input type="hidden" name="id" value="<?php echo esc_attr( $id ); ?>" />
			<?php wp_nonce_field( 'blotato_as_update_slot_' . $id ); ?>
			<?php self::render_target_boxes( $checked ); ?>
			<?php submit_button( __( 'Save accounts', 'blotato' ) ); ?>
		</form>
		<?php
	}

	/**
	 * Submitted target keys.
	 *
	 * @return string[]
	 */
	private static function posted_keys() {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Called after check_admin_referer().
		return isset( $_POST['targets'] ) ? array_map( 'sanitize_text_field', wp_unslash( (array) $_POST['targets'] ) ) : array();
	}

	/**
	 * Build the slots to create from site-time days and a time.
	 *
	 * @param string[] $days    Weekdays.
	 * @param string   $time    Time, such as 09:30.
	 * @param array[]  $targets API targets.
	 * @return array[]|WP_Error
	 */
	public static function build_slots( $days, $time, $targets ) {
		$days = array_values( array_intersect( self::DAYS, (array) $days ) );
		if ( empty( $days ) ) {
			return new WP_Error( 'blotato_as_no_days', __( 'Choose at least one day.', 'blotato' ) );
		}
		if ( ! preg_match( '/^([01]\d|2[0-3]):([0-5]\d)$/', (string) $time, $m ) ) {
			return new WP_Error( 'blotato_as_bad_time', __( 'Enter a valid time.', 'blotato' ) );
		}
		if ( empty( $targets ) ) {
			return new WP_Error( 'blotato_as_no_targets', __( 'Choose at least one account.', 'blotato' ) );
		}
		$slots = array();
		foreach ( $days as $day ) {
			$utc     = self::to_utc( $day, (int) $m[1], (int) $m[2] );
			$slots[] = array(
				'hour'            => $utc['hour'],
				'minute'          => $utc['minute'],
				'day'             => $utc['day'],
				'selectedTargets' => $targets,
			);
		}
		return $slots;
	}

	/**
	 * Add posting times.
	 */
	public static function handle_add() {
		check_admin_referer( 'blotato_as_add_slots' );
		Blotato_AS_Pages::check_capability();

		$page = Blotato_AS_Pages::url( self::PAGE );
		$days = isset( $_POST['days'] ) ? array_map( 'sanitize_key', wp_unslash( (array) $_POST['days'] ) ) : array();
		$slots = self::build_slots( $days, Blotato_AS_Pages::field( 'time' ), self::targets_from_keys( self::posted_keys() ) );
		if ( is_wp_error( $slots ) ) {
			Blotato_AS_Pages::redirect( $page, 'error', $slots->get_error_message() );
		}
		$result = Blotato_AS_API::from_settings()->create_slots( $slots );
		if ( is_wp_error( $result ) ) {
			Blotato_AS_Pages::redirect( $page, 'error', $result->get_error_message() );
		}
		/* translators: %d: number of posting times. */
		Blotato_AS_Pages::redirect( $page, 'success', sprintf( _n( 'Added %d posting time.', 'Added %d posting times.', count( $slots ), 'blotato' ), count( $slots ) ) );
	}

	/**
	 * Change a posting time's accounts.
	 */
	public static function handle_update() {
		$id = Blotato_AS_Pages::field( 'id' );
		check_admin_referer( 'blotato_as_update_slot_' . $id );
		Blotato_AS_Pages::check_capability();

		$targets = self::targets_from_keys( self::posted_keys() );
		if ( empty( $targets ) ) {
			Blotato_AS_Pages::redirect( Blotato_AS_Pages::url( self::PAGE, array( 'edit' => $id ) ), 'error', __( 'Choose at least one account, or delete the posting time.', 'blotato' ) );
		}
		$result = Blotato_AS_API::from_settings()->update_slot( $id, $targets );
		if ( is_wp_error( $result ) ) {
			Blotato_AS_Pages::redirect( Blotato_AS_Pages::url( self::PAGE, array( 'edit' => $id ) ), 'error', $result->get_error_message() );
		}
		Blotato_AS_Pages::redirect( Blotato_AS_Pages::url( self::PAGE ), 'success', __( 'Posting time updated.', 'blotato' ) );
	}

	/**
	 * Delete a posting time.
	 */
	public static function handle_delete() {
		$id = Blotato_AS_Pages::field( 'id' );
		check_admin_referer( 'blotato_as_delete_slot_' . $id );
		Blotato_AS_Pages::check_capability();

		$page   = Blotato_AS_Pages::url( self::PAGE );
		$result = Blotato_AS_API::from_settings()->delete_slot( $id );
		if ( is_wp_error( $result ) ) {
			$message = 400 === Blotato_AS_Pages::status( $result )
				? __( 'This posting time still has posts scheduled in it. Move or delete them in Blotato > Posts first.', 'blotato' )
				: $result->get_error_message();
			Blotato_AS_Pages::redirect( $page, 'error', $message );
		}
		Blotato_AS_Pages::redirect( $page, 'success', __( 'Posting time deleted.', 'blotato' ) );
	}
}
