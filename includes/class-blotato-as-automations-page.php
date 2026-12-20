<?php
/**
 * Blotato > DM automations: automatic Instagram and Facebook DMs on comments and messages.
 *
 * @package Blotato
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Lists, creates, edits, turns on and off, and archives DM automations, and shows their runs and logs.
 *
 * New automations are always saved as drafts. Turning one on is a separate step
 * with a warning, because it can add a paid DM slot to the Blotato plan.
 */
class Blotato_AS_Automations_Page {

	const PAGE = 'blotato-automations';

	const MATCH_MODES = array( 'starts_or_ends_with', 'exact', 'contains' );

	/**
	 * Blotato's default public replies, sent when "Blotato's default replies" is chosen on an existing automation.
	 */
	const DEFAULT_REPLIES = array(
		'Sent to your DMs! Check Message Requests (top right) and tap Accept 📬',
		'Sent! 📩 Two spots to check: your inbox, and Message Requests (sometimes Hidden Requests too)',
		'Sent! 🙂 Not in your inbox? Check Message Requests and tap Accept',
	);

	/**
	 * Register form handlers.
	 */
	public static function init() {
		add_action( 'admin_post_blotato_as_save_automation', array( __CLASS__, 'handle_save' ) );
		add_action( 'admin_post_blotato_as_automation_state', array( __CLASS__, 'handle_state' ) );
		add_action( 'admin_post_blotato_as_automation_trigger', array( __CLASS__, 'handle_trigger' ) );
		add_action( 'admin_post_blotato_as_archive_automation', array( __CLASS__, 'handle_archive' ) );
	}

	/**
	 * Accounts an automation can run on: Instagram accounts and Facebook Pages,
	 * keyed "platform|accountId|pageId".
	 *
	 * @return array<string,array{platform:string,account_id:string,page_id:string,label:string}>
	 */
	public static function accounts() {
		$accounts = array();
		foreach ( Blotato_AS_Settings::get_destinations() as $destination ) {
			if ( 'instagram' === $destination['platform'] ) {
				$key = 'instagram|' . $destination['account_id'] . '|';
			} elseif ( 'facebook' === $destination['platform'] && '' !== $destination['sub_id'] ) {
				$key = 'facebook|' . $destination['account_id'] . '|' . $destination['sub_id'];
			} else {
				continue;
			}
			$accounts[ $key ] = array(
				'platform'   => $destination['platform'],
				'account_id' => $destination['account_id'],
				'page_id'    => 'facebook' === $destination['platform'] ? $destination['sub_id'] : '',
				'label'      => $destination['label'],
			);
		}
		return $accounts;
	}

	/**
	 * Key of an automation's account.
	 *
	 * @param array $flow Automation.
	 * @return string
	 */
	private static function account_key( $flow ) {
		$platform = isset( $flow['platform'] ) ? (string) $flow['platform'] : '';
		$page     = 'facebook' === $platform && ! empty( $flow['target']['pageId'] ) ? (string) $flow['target']['pageId'] : '';
		return $platform . '|' . ( isset( $flow['accountId'] ) ? (string) $flow['accountId'] : '' ) . '|' . $page;
	}

	/**
	 * Label of an automation's account.
	 *
	 * @param array $flow Automation.
	 * @return string
	 */
	private static function account_label( $flow ) {
		$accounts = self::accounts();
		$key      = self::account_key( $flow );
		return isset( $accounts[ $key ] ) ? $accounts[ $key ]['label'] : Blotato_AS_Settings::platform_label( isset( $flow['platform'] ) ? (string) $flow['platform'] : '' );
	}

	/**
	 * Find a trigger of a type.
	 *
	 * @param array  $flow Automation.
	 * @param string $type comment-received or message-received.
	 * @return array|null
	 */
	private static function trigger( $flow, $type ) {
		foreach ( isset( $flow['triggers'] ) && is_array( $flow['triggers'] ) ? $flow['triggers'] : array() as $trigger ) {
			if ( isset( $trigger['type'] ) && $type === $trigger['type'] ) {
				return $trigger;
			}
		}
		return null;
	}

	/**
	 * "Comments: link, price (all posts)" style summary of the triggers.
	 *
	 * @param array $flow Automation.
	 * @return string[]
	 */
	private static function trigger_lines( $flow ) {
		$lines = array();
		foreach ( array(
			'comment-received' => __( 'Comments', 'blotato' ),
			'message-received' => __( 'Messages', 'blotato' ),
		) as $type => $label ) {
			$trigger = self::trigger( $flow, $type );
			if ( null === $trigger ) {
				continue;
			}
			$words = ! empty( $trigger['keywords'] ) ? implode( ', ', array_map( 'strval', (array) $trigger['keywords'] ) ) : __( 'any text', 'blotato' );
			$line  = $label . ': ' . $words;
			if ( 'comment-received' === $type ) {
				$line .= ' ' . ( empty( $trigger['postId'] ) ? __( '(all posts)', 'blotato' ) : __( '(one post)', 'blotato' ) );
			}
			if ( isset( $trigger['isActive'] ) && ! $trigger['isActive'] ) {
				$line .= ' ' . __( '(off)', 'blotato' );
			}
			$lines[] = $line;
		}
		return $lines;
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
			<h1 class="wp-heading-inline"><?php esc_html_e( 'DM automations', 'blotato' ); ?></h1>
			<?php if ( Blotato_AS_Settings::has_api_key() && '' === Blotato_AS_Pages::field( 'edit' ) && '' === Blotato_AS_Pages::field( 'new' ) ) : ?>
				<a href="<?php echo esc_url( Blotato_AS_Pages::url( self::PAGE, array( 'new' => '1' ) ) ); ?>" class="page-title-action"><?php esc_html_e( 'Add new', 'blotato' ); ?></a>
			<?php endif; ?>
			<hr class="wp-header-end" />
			<?php Blotato_AS_Pages::render_notice(); ?>
			<?php if ( Blotato_AS_Pages::require_key() ) : ?>
				<?php
				$api  = Blotato_AS_API::from_settings();
				$view = Blotato_AS_Pages::field( 'view' );
				$edit = Blotato_AS_Pages::field( 'edit' );
				if ( '' !== Blotato_AS_Pages::field( 'new' ) ) {
					self::render_form( null );
				} elseif ( '' !== $edit ) {
					$flow = $api->get_automation( $edit );
					if ( is_wp_error( $flow ) || empty( $flow['flow'] ) ) {
						Blotato_AS_Pages::error( is_wp_error( $flow ) ? $flow->get_error_message() : __( 'That automation wasn\'t found.', 'blotato' ) );
					} else {
						self::render_form( $flow['flow'] );
					}
				} elseif ( '' !== $view ) {
					self::render_view( $api, $view );
				} else {
					self::render_list( $api );
				}
				?>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * The list of automations.
	 *
	 * @param Blotato_AS_API $api Client.
	 */
	private static function render_list( $api ) {
		echo '<p>' . esc_html__( 'Send a DM automatically when someone comments on your Instagram or Facebook posts, or messages you. New automations are saved as drafts until you turn them on.', 'blotato' ) . '</p>';
		$cursor   = Blotato_AS_Pages::field( 'cursor' );
		$response = $api->list_automations( 50, $cursor );
		if ( is_wp_error( $response ) ) {
			Blotato_AS_Pages::error( $response->get_error_message() );
			return;
		}
		$items = isset( $response['items'] ) && is_array( $response['items'] ) ? $response['items'] : array();
		if ( empty( $items ) ) {
			echo '<p><em>' . esc_html__( 'No automations yet.', 'blotato' ) . '</em></p>';
			return;
		}
		?>
		<table class="widefat striped blotato-as-table">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Name', 'blotato' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Account', 'blotato' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Triggers', 'blotato' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Status', 'blotato' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Last 24 hours', 'blotato' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $items as $flow ) : ?>
					<?php
					if ( empty( $flow['id'] ) ) {
						continue;
					}
					$stats = isset( $flow['stats'] ) && is_array( $flow['stats'] ) ? $flow['stats'] : array();
					?>
					<tr>
						<td><strong><a href="<?php echo esc_url( Blotato_AS_Pages::url( self::PAGE, array( 'view' => (string) $flow['id'] ) ) ); ?>"><?php echo esc_html( isset( $flow['name'] ) ? (string) $flow['name'] : (string) $flow['id'] ); ?></a></strong></td>
						<td><?php echo esc_html( self::account_label( $flow ) ); ?></td>
						<td><?php echo esc_html( implode( ' · ', self::trigger_lines( $flow ) ) ); ?></td>
						<td><?php self::render_status( $flow ); ?></td>
						<td>
							<?php
							echo esc_html(
								sprintf(
									/* translators: 1: runs started, 2: runs completed, 3: runs failed. */
									__( '%1$d started, %2$d done, %3$d failed', 'blotato' ),
									isset( $stats['triggered'] ) ? (int) $stats['triggered'] : 0,
									isset( $stats['completed'] ) ? (int) $stats['completed'] : 0,
									isset( $stats['failed'] ) ? (int) $stats['failed'] : 0
								)
							);
							?>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
		if ( ! empty( $response['cursor'] ) ) {
			echo '<p class="blotato-as-pages"><a class="button" href="' . esc_url( Blotato_AS_Pages::url( self::PAGE, array( 'cursor' => (string) $response['cursor'] ) ) ) . '">' . esc_html__( 'Next page', 'blotato' ) . '</a></p>';
		}
	}

	/**
	 * "Live" or "Draft".
	 *
	 * @param array $flow Automation.
	 */
	private static function render_status( $flow ) {
		if ( ! empty( $flow['isActive'] ) ) {
			echo '<span class="blotato-as-status blotato-as-status-published">' . esc_html__( 'Live', 'blotato' ) . '</span>';
		} else {
			echo '<span class="blotato-as-status">' . esc_html__( 'Draft', 'blotato' ) . '</span>';
		}
	}

	/**
	 * A one-button form.
	 *
	 * @param string $action  admin-post action.
	 * @param array  $fields  Hidden fields.
	 * @param string $nonce   Nonce action.
	 * @param string $label   Button text.
	 * @param string $confirm Question to confirm, or empty.
	 * @param string $class   Button class.
	 */
	private static function button( $action, $fields, $nonce, $label, $confirm = '', $class = 'button' ) {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="blotato-as-inline-form" <?php echo '' !== $confirm ? 'data-blotato-confirm="' . esc_attr( $confirm ) . '"' : ''; ?>>
			<input type="hidden" name="action" value="<?php echo esc_attr( $action ); ?>" />
			<?php foreach ( $fields as $name => $value ) : ?>
				<input type="hidden" name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( $value ); ?>" />
			<?php endforeach; ?>
			<?php wp_nonce_field( $nonce ); ?>
			<button type="submit" class="<?php echo esc_attr( $class ); ?>"><?php echo esc_html( $label ); ?></button>
		</form>
		<?php
	}

	/**
	 * The warning shown before turning an automation on, with the DM slots in use.
	 *
	 * @param Blotato_AS_API $api Client.
	 * @return string
	 */
	private static function activation_warning( $api ) {
		$warning = __( 'Turn this automation on? It starts answering comments and messages right away. If all the DM slots in your Blotato plan are in use, Blotato adds a paid DM slot and charges for it now.', 'blotato' );
		$user    = $api->get_user();
		$usage   = $api->get_usage();
		if ( ! is_wp_error( $user ) && ! is_wp_error( $usage ) && ! empty( $user['numDmSlots'] ) && isset( $usage['dmAccounts'] ) ) {
			/* translators: 1: accounts with automations, 2: DM slots in the plan. */
			$warning .= ' ' . sprintf( __( 'You use %1$d of %2$d DM slots.', 'blotato' ), (int) $usage['dmAccounts'], (int) $user['numDmSlots'] );
		}
		return $warning;
	}

	/**
	 * One automation: settings, numbers, triggers, runs and logs.
	 *
	 * @param Blotato_AS_API $api Client.
	 * @param string         $id  Automation ID.
	 */
	private static function render_view( $api, $id ) {
		echo '<p><a href="' . esc_url( Blotato_AS_Pages::url( self::PAGE ) ) . '">&larr; ' . esc_html__( 'Back to automations', 'blotato' ) . '</a></p>';
		$response = $api->get_automation( $id );
		if ( is_wp_error( $response ) || empty( $response['flow'] ) ) {
			Blotato_AS_Pages::error( is_wp_error( $response ) ? $response->get_error_message() : __( 'That automation wasn\'t found.', 'blotato' ) );
			return;
		}
		$flow   = $response['flow'];
		$active = ! empty( $flow['isActive'] );
		?>
		<h2><?php echo esc_html( isset( $flow['name'] ) ? (string) $flow['name'] : $id ); ?> <?php self::render_status( $flow ); ?></h2>
		<p><?php echo esc_html( self::account_label( $flow ) ); ?></p>
		<div class="blotato-as-button-row">
			<a class="button" href="<?php echo esc_url( Blotato_AS_Pages::url( self::PAGE, array( 'edit' => $id ) ) ); ?>"><?php esc_html_e( 'Edit', 'blotato' ); ?></a>
			<?php
			if ( $active ) {
				self::button( 'blotato_as_automation_state', array( 'id' => $id, 'state' => 'off' ), 'blotato_as_automation_state_' . $id, __( 'Turn off (move to draft)', 'blotato' ) );
			} else {
				self::button( 'blotato_as_automation_state', array( 'id' => $id, 'state' => 'on' ), 'blotato_as_automation_state_' . $id, __( 'Turn on', 'blotato' ), self::activation_warning( $api ), 'button button-primary' );
			}
			self::button( 'blotato_as_archive_automation', array( 'id' => $id ), 'blotato_as_archive_automation_' . $id, __( 'Archive', 'blotato' ), __( 'Archive this automation? It stops answering new comments and messages. Runs already waiting on someone can still finish.', 'blotato' ) );
			?>
		</div>
		<?php
		$analytics = $api->get_automation_analytics( $id );
		if ( ! is_wp_error( $analytics ) && ! empty( $analytics['analytics'] ) ) {
			$a = $analytics['analytics'];
			echo '<p>' . esc_html(
				sprintf(
					/* translators: 1: runs started, 2: completed, 3: failed, 4: failed in the last 7 days. */
					__( 'All time: %1$s started, %2$s completed, %3$s failed (%4$s in the last 7 days).', 'blotato' ),
					number_format_i18n( isset( $a['triggered'] ) ? (int) $a['triggered'] : 0 ),
					number_format_i18n( isset( $a['completed'] ) ? (int) $a['completed'] : 0 ),
					number_format_i18n( isset( $a['failed'] ) ? (int) $a['failed'] : 0 ),
					number_format_i18n( isset( $a['issues'] ) ? (int) $a['issues'] : 0 )
				)
			) . '</p>';
		}
		?>
		<h3><?php esc_html_e( 'Triggers', 'blotato' ); ?></h3>
		<?php $triggers = isset( $flow['triggers'] ) && is_array( $flow['triggers'] ) ? $flow['triggers'] : array(); ?>
		<?php if ( empty( $triggers ) ) : ?>
			<p><em><?php esc_html_e( 'No triggers.', 'blotato' ); ?></em></p>
		<?php else : ?>
			<ul class="blotato-as-list">
				<?php foreach ( $triggers as $trigger ) : ?>
					<?php
					$single  = array( 'triggers' => array( $trigger ) );
					$is_on   = ! isset( $trigger['isActive'] ) || $trigger['isActive'];
					$summary = implode( '', self::trigger_lines( $single ) );
					?>
					<li>
						<?php echo esc_html( $summary ); ?>
						<?php if ( ! empty( $trigger['matchMode'] ) ) : ?>
							<span class="description">(<?php echo esc_html( self::match_label( (string) $trigger['matchMode'] ) ); ?>)</span>
						<?php endif; ?>
						<?php if ( ! empty( $trigger['id'] ) ) : ?>
							<?php self::button( 'blotato_as_automation_trigger', array( 'id' => $id, 'trigger' => (string) $trigger['id'], 'state' => $is_on ? 'off' : 'on' ), 'blotato_as_automation_trigger_' . $id, $is_on ? __( 'Turn off', 'blotato' ) : __( 'Turn on', 'blotato' ), '', 'button button-small' ); ?>
						<?php endif; ?>
					</li>
				<?php endforeach; ?>
			</ul>
		<?php endif; ?>

		<h3><?php esc_html_e( 'What it sends', 'blotato' ); ?></h3>
		<table class="form-table blotato-as-facts" role="presentation">
			<?php
			$rows = array();
			if ( ! empty( $flow['openingDm']['message'] ) ) {
				$rows[ __( 'Opening DM', 'blotato' ) ] = $flow['openingDm']['message'] . ' [' . ( ! empty( $flow['openingDm']['buttonTitle'] ) ? $flow['openingDm']['buttonTitle'] : 'SEND' ) . ']';
			}
			if ( ! empty( $flow['followGate']['message'] ) ) {
				$rows[ __( 'Follow check', 'blotato' ) ] = $flow['followGate']['message'];
			}
			if ( ! empty( $flow['emailGate']['message'] ) ) {
				$rows[ __( 'Email request', 'blotato' ) ] = $flow['emailGate']['message'];
			}
			$rows[ __( 'Message', 'blotato' ) ] = isset( $flow['dmMessage'] ) ? (string) $flow['dmMessage'] : '';
			foreach ( isset( $flow['buttons'] ) && is_array( $flow['buttons'] ) ? $flow['buttons'] : array() as $i => $button ) {
				/* translators: %d: button number. */
				$rows[ sprintf( __( 'Button %d', 'blotato' ), $i + 1 ) ] = ( isset( $button['title'] ) ? $button['title'] : '' ) . ' → ' . ( isset( $button['url'] ) ? $button['url'] : '' );
			}
			if ( ! empty( $flow['followUp']['message'] ) ) {
				/* translators: %d: minutes. */
				$rows[ sprintf( __( 'Follow-up after %d minutes', 'blotato' ), isset( $flow['followUp']['delayMinutes'] ) ? (int) $flow['followUp']['delayMinutes'] : 0 ) ] = $flow['followUp']['message'];
			}
			$replies = array();
			foreach ( isset( $flow['commentReply']['variants'] ) && is_array( $flow['commentReply']['variants'] ) ? $flow['commentReply']['variants'] : array() as $variant ) {
				$replies[] = isset( $variant['text'] ) ? (string) $variant['text'] : '';
			}
			$rows[ __( 'Public reply under the comment', 'blotato' ) ] = empty( $replies ) ? __( 'Off', 'blotato' ) : implode( "\n", $replies );
			if ( ! empty( $flow['webhook']['url'] ) ) {
				$rows[ __( 'Webhook', 'blotato' ) ] = ( isset( $flow['webhook']['method'] ) ? $flow['webhook']['method'] : 'POST' ) . ' ' . $flow['webhook']['url'];
			}
			?>
			<?php foreach ( $rows as $label => $value ) : ?>
				<tr>
					<th scope="row"><?php echo esc_html( $label ); ?></th>
					<td><?php echo nl2br( esc_html( $value ) ); ?></td>
				</tr>
			<?php endforeach; ?>
		</table>
		<?php
		self::render_runs( $api, $id );
	}

	/**
	 * Display name of a match mode.
	 *
	 * @param string $mode Mode.
	 * @return string
	 */
	private static function match_label( $mode ) {
		$labels = array(
			'starts_or_ends_with' => __( 'starts or ends with a keyword', 'blotato' ),
			'exact'               => __( 'is exactly a keyword', 'blotato' ),
			'contains'            => __( 'contains a keyword', 'blotato' ),
		);
		return isset( $labels[ $mode ] ) ? $labels[ $mode ] : $mode;
	}

	/**
	 * Runs, and the logs of a chosen run.
	 *
	 * @param Blotato_AS_API $api Client.
	 * @param string         $id  Automation ID.
	 */
	private static function render_runs( $api, $id ) {
		$statuses = array(
			''           => __( 'All runs', 'blotato' ),
			'failed'     => __( 'Failed', 'blotato' ),
			'waiting'    => __( 'Waiting on the person', 'blotato' ),
			'completed'  => __( 'Completed', 'blotato' ),
			'expired'    => __( 'Expired', 'blotato' ),
			'superseded' => __( 'Replaced by a newer run', 'blotato' ),
			'running'    => __( 'Running', 'blotato' ),
		);
		$status   = Blotato_AS_Pages::field( 'status' );
		$status   = isset( $statuses[ $status ] ) ? $status : '';
		$run      = Blotato_AS_Pages::field( 'run' );
		?>
		<h3 id="runs"><?php esc_html_e( 'Runs', 'blotato' ); ?></h3>
		<form method="get" class="blotato-as-filters">
			<input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE ); ?>" />
			<input type="hidden" name="view" value="<?php echo esc_attr( $id ); ?>" />
			<select name="status">
				<?php foreach ( $statuses as $value => $label ) : ?>
					<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $status, $value ); ?>><?php echo esc_html( $label ); ?></option>
				<?php endforeach; ?>
			</select>
			<?php submit_button( __( 'Filter', 'blotato' ), 'secondary', '', false ); ?>
		</form>
		<?php
		$response = $api->list_automation_runs(
			$id,
			array(
				'limit'  => 50,
				'status' => '' !== $status ? array( $status ) : array(),
			)
		);
		if ( is_wp_error( $response ) ) {
			Blotato_AS_Pages::error( $response->get_error_message() );
			return;
		}
		$runs = isset( $response['items'] ) && is_array( $response['items'] ) ? $response['items'] : array();
		if ( empty( $runs ) ) {
			echo '<p><em>' . esc_html__( 'No runs yet.', 'blotato' ) . '</em></p>';
			return;
		}
		?>
		<table class="widefat striped blotato-as-table">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Started', 'blotato' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Person', 'blotato' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Status', 'blotato' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Details', 'blotato' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $runs as $item ) : ?>
					<?php
					if ( empty( $item['id'] ) ) {
						continue;
					}
					$item_status = isset( $item['status'] ) ? (string) $item['status'] : '';
					?>
					<tr>
						<td><?php echo esc_html( Blotato_AS_Pages::time( isset( $item['createdAt'] ) ? $item['createdAt'] : '' ) ); ?></td>
						<td><?php echo esc_html( isset( $item['contactId'] ) ? (string) $item['contactId'] : '' ); ?></td>
						<td>
							<span class="blotato-as-status <?php echo 'failed' === $item_status ? 'blotato-as-status-failed' : ''; ?>"><?php echo esc_html( isset( $statuses[ $item_status ] ) && '' !== $item_status ? $statuses[ $item_status ] : ucfirst( $item_status ) ); ?></span>
							<?php if ( ! empty( $item['error']['message'] ) ) : ?>
								<br /><span class="description"><?php echo esc_html( rtrim( (string) $item['error']['message'], '. ' ) . '.' . ( ! empty( $item['error']['action'] ) ? ' ' . $item['error']['action'] : '' ) ); ?></span>
							<?php endif; ?>
						</td>
						<td>
							<a href="<?php echo esc_url( Blotato_AS_Pages::url( self::PAGE, array( 'view' => $id, 'status' => $status, 'run' => (string) $item['id'] ) ) . '#runs' ); ?>"><?php esc_html_e( 'Log', 'blotato' ); ?></a>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
		if ( '' === $run ) {
			return;
		}
		$logs = $api->list_automation_logs(
			$id,
			array(
				'flowRunId' => $run,
				'limit'     => 100,
			)
		);
		/* translators: %s: run ID. */
		echo '<h4>' . esc_html( sprintf( __( 'Log of run %s', 'blotato' ), $run ) ) . '</h4>';
		if ( is_wp_error( $logs ) ) {
			Blotato_AS_Pages::error( $logs->get_error_message() );
			return;
		}
		echo '<ul class="blotato-as-list">';
		foreach ( isset( $logs['items'] ) && is_array( $logs['items'] ) ? array_reverse( $logs['items'] ) : array() as $log ) {
			$level = isset( $log['level'] ) ? (string) $log['level'] : 'info';
			echo '<li class="blotato-as-log-' . esc_attr( $level ) . '">' . esc_html( Blotato_AS_Pages::time( isset( $log['createdAt'] ) ? $log['createdAt'] : '' ) . ' · ' . strtoupper( $level ) . ' · ' . ( isset( $log['message'] ) ? $log['message'] : '' ) ) . '</li>';
		}
		echo '</ul>';
	}

	/**
	 * Form values from an automation (or the defaults for a new one).
	 *
	 * @param array|null $flow Automation, or null.
	 * @return array
	 */
	public static function form_values( $flow ) {
		$comment = $flow ? self::trigger( $flow, 'comment-received' ) : null;
		$message = $flow ? self::trigger( $flow, 'message-received' ) : null;
		$replies = array();
		foreach ( $flow && isset( $flow['commentReply']['variants'] ) ? (array) $flow['commentReply']['variants'] : array() as $variant ) {
			$replies[] = isset( $variant['text'] ) ? (string) $variant['text'] : '';
		}
		if ( ! $flow ) {
			$reply_mode = 'default';
		} elseif ( empty( $replies ) ) {
			$reply_mode = 'off';
		} elseif ( self::DEFAULT_REPLIES === $replies ) {
			$reply_mode = 'default';
		} else {
			$reply_mode = 'custom';
		}
		$buttons = array();
		foreach ( $flow && isset( $flow['buttons'] ) ? (array) $flow['buttons'] : array() as $button ) {
			$buttons[] = array(
				'title' => isset( $button['title'] ) ? (string) $button['title'] : '',
				'url'   => isset( $button['url'] ) ? (string) $button['url'] : '',
			);
		}
		return array(
			'account'          => $flow ? self::account_key( $flow ) : '',
			'name'             => $flow && isset( $flow['name'] ) ? (string) $flow['name'] : '',
			'comment_on'       => ! $flow || null !== $comment,
			'comment_keywords' => $comment && ! empty( $comment['keywords'] ) ? implode( ', ', (array) $comment['keywords'] ) : '',
			'comment_mode'     => $comment && ! empty( $comment['matchMode'] ) ? (string) $comment['matchMode'] : 'starts_or_ends_with',
			'comment_post'     => $comment && ! empty( $comment['postId'] ) ? (string) $comment['postId'] : '',
			'message_on'       => null !== $message,
			'message_keywords' => $message && ! empty( $message['keywords'] ) ? implode( ', ', (array) $message['keywords'] ) : '',
			'message_mode'     => $message && ! empty( $message['matchMode'] ) ? (string) $message['matchMode'] : 'starts_or_ends_with',
			'dm_message'       => $flow && isset( $flow['dmMessage'] ) ? (string) $flow['dmMessage'] : '',
			'buttons'          => $buttons,
			'reply_mode'       => $reply_mode,
			'replies'          => implode( "\n", $replies ),
			'opening_on'       => $flow && ! empty( $flow['openingDm'] ),
			'opening_message'  => $flow && isset( $flow['openingDm']['message'] ) ? (string) $flow['openingDm']['message'] : '',
			'opening_button'   => $flow && isset( $flow['openingDm']['buttonTitle'] ) ? (string) $flow['openingDm']['buttonTitle'] : 'SEND',
			'follow_on'        => $flow && ! empty( $flow['followGate'] ),
			'follow_message'   => $flow && isset( $flow['followGate']['message'] ) ? (string) $flow['followGate']['message'] : '',
			'follow_button'    => $flow && isset( $flow['followGate']['buttonTitle'] ) ? (string) $flow['followGate']['buttonTitle'] : "I'm following",
			'email_on'         => $flow && ! empty( $flow['emailGate'] ),
			'email_message'    => $flow && isset( $flow['emailGate']['message'] ) ? (string) $flow['emailGate']['message'] : '',
			'followup_on'      => $flow && ! empty( $flow['followUp'] ),
			'followup_delay'   => $flow && isset( $flow['followUp']['delayMinutes'] ) ? (int) $flow['followUp']['delayMinutes'] : 60,
			'followup_message' => $flow && isset( $flow['followUp']['message'] ) ? (string) $flow['followUp']['message'] : '',
			'webhook_on'       => $flow && ! empty( $flow['webhook'] ),
			'webhook_method'   => $flow && isset( $flow['webhook']['method'] ) ? (string) $flow['webhook']['method'] : 'POST',
			'webhook_url'      => $flow && isset( $flow['webhook']['url'] ) ? (string) $flow['webhook']['url'] : '',
		);
	}

	/**
	 * The create/edit form.
	 *
	 * @param array|null $flow Automation to edit, or null for a new one.
	 */
	private static function render_form( $flow ) {
		$v  = self::form_values( $flow );
		$id = $flow && ! empty( $flow['id'] ) ? (string) $flow['id'] : '';
		// After an error, show what was typed instead of the saved values.
		$typed = get_transient( 'blotato_as_automation_form_' . get_current_user_id() );
		if ( is_array( $typed ) && isset( $typed['id'], $typed['in'] ) && $typed['id'] === $id ) {
			delete_transient( 'blotato_as_automation_form_' . get_current_user_id() );
			$v = array_merge( $v, $typed['in'] );
		}
		$accounts = self::accounts();
		$back     = '' !== $id ? Blotato_AS_Pages::url( self::PAGE, array( 'view' => $id ) ) : Blotato_AS_Pages::url( self::PAGE );
		echo '<p><a href="' . esc_url( $back ) . '">&larr; ' . esc_html__( 'Back', 'blotato' ) . '</a></p>';
		if ( empty( $accounts ) && '' === $id ) {
			Blotato_AS_Pages::error( __( 'Connect an Instagram account or a Facebook Page in Blotato, then refresh your accounts under Blotato > Settings.', 'blotato' ) );
			return;
		}
		?>
		<h2><?php echo '' !== $id ? esc_html__( 'Edit automation', 'blotato' ) : esc_html__( 'New automation', 'blotato' ); ?></h2>
		<?php if ( $flow && ! empty( $flow['isActive'] ) ) : ?>
			<div class="notice notice-warning inline"><p><?php esc_html_e( 'This automation is live. Your changes take effect as soon as you save.', 'blotato' ); ?></p></div>
		<?php elseif ( '' === $id ) : ?>
			<p><?php esc_html_e( 'It\'s saved as a draft. Turn it on from its page when you\'re ready.', 'blotato' ); ?></p>
		<?php endif; ?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="blotato-as-automation-form">
			<input type="hidden" name="action" value="blotato_as_save_automation" />
			<input type="hidden" name="id" value="<?php echo esc_attr( $id ); ?>" />
			<?php wp_nonce_field( 'blotato_as_save_automation_' . $id ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="blotato-as-account"><?php esc_html_e( 'Account', 'blotato' ); ?></label></th>
					<td>
						<?php if ( '' !== $id ) : ?>
							<?php echo esc_html( self::account_label( $flow ) ); ?>
							<p class="description"><?php esc_html_e( 'The account can\'t be changed. Create a new automation for another account.', 'blotato' ); ?></p>
						<?php else : ?>
							<select id="blotato-as-account" name="account" required>
								<?php foreach ( $accounts as $key => $account ) : ?>
									<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $v['account'], $key ); ?>><?php echo esc_html( $account['label'] ); ?></option>
								<?php endforeach; ?>
							</select>
						<?php endif; ?>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="blotato-as-name"><?php esc_html_e( 'Name', 'blotato' ); ?></label></th>
					<td><input type="text" id="blotato-as-name" name="name" class="regular-text" maxlength="60" required value="<?php echo esc_attr( $v['name'] ); ?>" /></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'When someone comments', 'blotato' ); ?></th>
					<td>
						<label><input type="checkbox" name="comment_on" value="1" <?php checked( $v['comment_on'] ); ?> /> <?php esc_html_e( 'Answer comments on my posts', 'blotato' ); ?></label>
						<p><?php self::keyword_fields( 'comment', $v['comment_keywords'], $v['comment_mode'] ); ?></p>
						<p>
							<label for="blotato-as-comment-post"><?php esc_html_e( 'Only on post (Blotato post ID, empty for all posts and reels):', 'blotato' ); ?></label>
							<input type="text" id="blotato-as-comment-post" name="comment_post" class="regular-text" value="<?php echo esc_attr( $v['comment_post'] ); ?>" />
						</p>
						<p class="description"><?php esc_html_e( 'The reply to a comment is sent as a private reply. Test it from a different account: your own comments are ignored.', 'blotato' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'When someone messages you', 'blotato' ); ?></th>
					<td>
						<label><input type="checkbox" name="message_on" value="1" <?php checked( $v['message_on'] ); ?> /> <?php esc_html_e( 'Answer direct messages', 'blotato' ); ?></label>
						<p><?php self::keyword_fields( 'message', $v['message_keywords'], $v['message_mode'] ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="blotato-as-dm"><?php esc_html_e( 'Message to send', 'blotato' ); ?></label></th>
					<td>
						<textarea id="blotato-as-dm" name="dm_message" rows="4" class="large-text" maxlength="640" required><?php echo esc_textarea( $v['dm_message'] ); ?></textarea>
						<p class="description"><?php esc_html_e( 'Up to 640 characters. Instagram shows buttons only in its mobile app, so for people on a computer, put a link in the text instead of a button.', 'blotato' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Link buttons', 'blotato' ); ?></th>
					<td>
						<?php for ( $i = 0; $i < 3; $i++ ) : ?>
							<?php $button = isset( $v['buttons'][ $i ] ) ? $v['buttons'][ $i ] : array( 'title' => '', 'url' => '' ); ?>
							<p>
								<input type="text" name="button_title[]" maxlength="20" placeholder="<?php esc_attr_e( 'Label', 'blotato' ); ?>" aria-label="<?php esc_attr_e( 'Button label', 'blotato' ); ?>" value="<?php echo esc_attr( $button['title'] ); ?>" />
								<input type="url" name="button_url[]" class="regular-text" placeholder="https://" aria-label="<?php esc_attr_e( 'Button link', 'blotato' ); ?>" value="<?php echo esc_attr( $button['url'] ); ?>" />
							</p>
						<?php endfor; ?>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Public reply under the comment', 'blotato' ); ?></th>
					<td>
						<label><input type="radio" name="reply_mode" value="default" <?php checked( $v['reply_mode'], 'default' ); ?> /> <?php esc_html_e( 'Blotato\'s default replies, such as "Sent! Check your DMs"', 'blotato' ); ?></label><br />
						<label><input type="radio" name="reply_mode" value="custom" <?php checked( $v['reply_mode'], 'custom' ); ?> /> <?php esc_html_e( 'My own replies, one per line (3 to 6). {{mention}} tags the person.', 'blotato' ); ?></label><br />
						<textarea name="replies" rows="4" class="large-text" aria-label="<?php esc_attr_e( 'Public replies', 'blotato' ); ?>"><?php echo esc_textarea( $v['replies'] ); ?></textarea>
						<label><input type="radio" name="reply_mode" value="off" <?php checked( $v['reply_mode'], 'off' ); ?> /> <?php esc_html_e( 'No public reply', 'blotato' ); ?></label>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Opening DM', 'blotato' ); ?></th>
					<td>
						<label><input type="checkbox" name="opening_on" value="1" <?php checked( $v['opening_on'] ); ?> /> <?php esc_html_e( 'For comments, first send a message with one button, and continue when they tap it', 'blotato' ); ?></label>
						<p><textarea name="opening_message" rows="2" class="large-text" maxlength="640" aria-label="<?php esc_attr_e( 'Opening DM text', 'blotato' ); ?>"><?php echo esc_textarea( $v['opening_message'] ); ?></textarea></p>
						<p><label><?php esc_html_e( 'Button label:', 'blotato' ); ?> <input type="text" name="opening_button" maxlength="20" value="<?php echo esc_attr( $v['opening_button'] ); ?>" /></label></p>
						<p class="description"><?php esc_html_e( 'Instagram and Facebook allow only one private reply to a comment. The tap lets the rest of the automation, and a follow-up, reach the person.', 'blotato' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Ask them to follow first', 'blotato' ); ?></th>
					<td>
						<label><input type="checkbox" name="follow_on" value="1" <?php checked( $v['follow_on'] ); ?> /> <?php esc_html_e( 'Instagram only: send the message only to people who follow the account', 'blotato' ); ?></label>
						<p><textarea name="follow_message" rows="2" class="large-text" maxlength="640" aria-label="<?php esc_attr_e( 'Follow request text', 'blotato' ); ?>"><?php echo esc_textarea( $v['follow_message'] ); ?></textarea></p>
						<p><label><?php esc_html_e( 'Button label:', 'blotato' ); ?> <input type="text" name="follow_button" maxlength="20" value="<?php echo esc_attr( $v['follow_button'] ); ?>" /></label></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Ask for their email first', 'blotato' ); ?></th>
					<td>
						<label><input type="checkbox" name="email_on" value="1" <?php checked( $v['email_on'] ); ?> /> <?php esc_html_e( 'Send the message after they reply with an email address', 'blotato' ); ?></label>
						<p><textarea name="email_message" rows="2" class="large-text" maxlength="640" aria-label="<?php esc_attr_e( 'Email request text', 'blotato' ); ?>"><?php echo esc_textarea( $v['email_message'] ); ?></textarea></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Follow-up', 'blotato' ); ?></th>
					<td>
						<label><input type="checkbox" name="followup_on" value="1" <?php checked( $v['followup_on'] ); ?> /> <?php esc_html_e( 'If they don\'t answer, send one more message after', 'blotato' ); ?></label>
						<input type="number" name="followup_delay" min="1" max="1380" class="small-text" value="<?php echo esc_attr( $v['followup_delay'] ); ?>" aria-label="<?php esc_attr_e( 'Minutes', 'blotato' ); ?>" /> <?php esc_html_e( 'minutes (up to 1,380)', 'blotato' ); ?>
						<p><textarea name="followup_message" rows="2" class="large-text" maxlength="640" aria-label="<?php esc_attr_e( 'Follow-up text', 'blotato' ); ?>"><?php echo esc_textarea( $v['followup_message'] ); ?></textarea></p>
						<p class="description"><?php esc_html_e( 'With comment triggers, a follow-up needs the opening DM.', 'blotato' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Webhook', 'blotato' ); ?></th>
					<td>
						<label><input type="checkbox" name="webhook_on" value="1" <?php checked( $v['webhook_on'] ); ?> /> <?php esc_html_e( 'After the message is sent, call this address', 'blotato' ); ?></label>
						<p>
							<select name="webhook_method" aria-label="<?php esc_attr_e( 'Method', 'blotato' ); ?>">
								<?php foreach ( array( 'POST', 'GET', 'PUT', 'PATCH', 'DELETE' ) as $method ) : ?>
									<option value="<?php echo esc_attr( $method ); ?>" <?php selected( $v['webhook_method'], $method ); ?>><?php echo esc_html( $method ); ?></option>
								<?php endforeach; ?>
							</select>
							<input type="url" name="webhook_url" class="regular-text" placeholder="https://" aria-label="<?php esc_attr_e( 'Webhook address', 'blotato' ); ?>" value="<?php echo esc_attr( $v['webhook_url'] ); ?>" />
						</p>
						<p class="description"><?php esc_html_e( 'Blotato sends the email and follower status it knows for the person. Headers set elsewhere are kept.', 'blotato' ); ?></p>
					</td>
				</tr>
			</table>
			<?php submit_button( '' !== $id ? __( 'Save changes', 'blotato' ) : __( 'Save draft', 'blotato' ) ); ?>
		</form>
		<?php
	}

	/**
	 * Keyword and match mode fields of a trigger.
	 *
	 * @param string $prefix   comment or message.
	 * @param string $keywords Keywords, comma separated.
	 * @param string $mode     Match mode.
	 */
	private static function keyword_fields( $prefix, $keywords, $mode ) {
		?>
		<input type="text" name="<?php echo esc_attr( $prefix ); ?>_keywords" class="regular-text" placeholder="<?php esc_attr_e( 'Keywords, separated by commas. Empty for any text.', 'blotato' ); ?>" aria-label="<?php esc_attr_e( 'Keywords', 'blotato' ); ?>" value="<?php echo esc_attr( $keywords ); ?>" />
		<select name="<?php echo esc_attr( $prefix ); ?>_mode" aria-label="<?php esc_attr_e( 'How keywords match', 'blotato' ); ?>">
			<?php foreach ( self::MATCH_MODES as $value ) : ?>
				<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $mode, $value ); ?>><?php echo esc_html( self::match_label( $value ) ); ?></option>
			<?php endforeach; ?>
		</select>
		<?php
	}

	/**
	 * Keywords from a comma-separated field.
	 *
	 * @param string $value Field value.
	 * @return string[]
	 */
	private static function keywords( $value ) {
		return array_values( array_unique( array_filter( array_map( 'trim', explode( ',', (string) $value ) ), 'strlen' ) ) );
	}

	/**
	 * Build the API body from form input, and check it.
	 *
	 * @param array      $in       Sanitized input (see form_values() for the names).
	 * @param array|null $existing Automation being edited, or null to create one.
	 * @return array|WP_Error Body for create, or patch for update.
	 */
	public static function build( $in, $existing ) {
		$in  = array_merge( self::form_values( null ), array( 'comment_on' => false ), $in );
		$len = static function ( $text ) {
			return function_exists( 'mb_strlen' ) ? mb_strlen( $text ) : strlen( $text );
		};

		if ( $existing ) {
			$platform = isset( $existing['platform'] ) ? (string) $existing['platform'] : '';
		} else {
			$accounts = self::accounts();
			if ( ! isset( $accounts[ $in['account'] ] ) ) {
				return new WP_Error( 'blotato_as_account', __( 'Choose an Instagram account or Facebook Page.', 'blotato' ) );
			}
			$account  = $accounts[ $in['account'] ];
			$platform = $account['platform'];
		}

		$name = trim( (string) $in['name'] );
		if ( '' === $name || $len( $name ) > 60 ) {
			return new WP_Error( 'blotato_as_name', __( 'Give the automation a name of up to 60 characters.', 'blotato' ) );
		}
		$dm = trim( (string) $in['dm_message'] );
		if ( '' === $dm || $len( $dm ) > 640 ) {
			return new WP_Error( 'blotato_as_message', __( 'Write the message to send, up to 640 characters.', 'blotato' ) );
		}

		// Keep each existing trigger's on/off state.
		$triggers = array();
		foreach ( array(
			'comment' => 'comment-received',
			'message' => 'message-received',
		) as $prefix => $type ) {
			if ( empty( $in[ $prefix . '_on' ] ) ) {
				continue;
			}
			$mode    = in_array( $in[ $prefix . '_mode' ], self::MATCH_MODES, true ) ? $in[ $prefix . '_mode' ] : 'starts_or_ends_with';
			$trigger = array(
				'type'      => $type,
				'keywords'  => self::keywords( $in[ $prefix . '_keywords' ] ),
				'matchMode' => $mode,
			);
			if ( 'comment' === $prefix ) {
				$trigger['postId'] = '' !== trim( (string) $in['comment_post'] ) ? trim( (string) $in['comment_post'] ) : null;
			}
			$old = $existing ? self::trigger( $existing, $type ) : null;
			if ( $old && isset( $old['isActive'] ) ) {
				$trigger['isActive'] = (bool) $old['isActive'];
			}
			$triggers[] = $trigger;
		}
		if ( empty( $triggers ) ) {
			return new WP_Error( 'blotato_as_triggers', __( 'Choose when the automation runs: on comments, on messages, or both.', 'blotato' ) );
		}
		$has_comment = ! empty( $in['comment_on'] );

		$buttons = array();
		foreach ( (array) $in['buttons'] as $button ) {
			$title = trim( isset( $button['title'] ) ? (string) $button['title'] : '' );
			$url   = trim( isset( $button['url'] ) ? (string) $button['url'] : '' );
			if ( '' === $title && '' === $url ) {
				continue;
			}
			if ( '' === $title || $len( $title ) > 20 || ! preg_match( '#^https?://#i', $url ) ) {
				return new WP_Error( 'blotato_as_button', __( 'Each button needs a label of up to 20 characters and a link starting with https://.', 'blotato' ) );
			}
			$buttons[] = array(
				'type'  => 'url',
				'title' => $title,
				'url'   => $url,
			);
		}
		if ( count( $buttons ) > 3 ) {
			return new WP_Error( 'blotato_as_button', __( 'Up to 3 buttons.', 'blotato' ) );
		}

		$body = array(
			'name'      => $name,
			'triggers'  => $triggers,
			'dmMessage' => $dm,
			'buttons'   => $buttons,
		);

		// Public reply. Creating with no commentReply turns on Blotato's defaults.
		if ( 'off' === $in['reply_mode'] ) {
			$body['commentReply'] = null;
		} elseif ( 'custom' === $in['reply_mode'] ) {
			$variants = array_values( array_filter( array_map( 'trim', preg_split( '/\R/', (string) $in['replies'] ) ), 'strlen' ) );
			if ( count( $variants ) < 3 || count( $variants ) > 6 ) {
				return new WP_Error( 'blotato_as_replies', __( 'Write 3 to 6 public replies, one per line.', 'blotato' ) );
			}
			foreach ( $variants as $variant ) {
				if ( '' === trim( str_replace( '{{mention}}', '', $variant ) ) ) {
					return new WP_Error( 'blotato_as_replies', __( 'Each public reply needs some words besides {{mention}}.', 'blotato' ) );
				}
			}
			$body['commentReply'] = array(
				'variants' => array_map(
					static function ( $text ) {
						return array( 'text' => $text );
					},
					$variants
				),
			);
		} elseif ( $existing ) {
			$body['commentReply'] = array(
				'variants' => array_map(
					static function ( $text ) {
						return array( 'text' => $text );
					},
					self::DEFAULT_REPLIES
				),
			);
		}

		$steps = array(
			'opening' => array( 'openingDm', __( 'Write the opening DM.', 'blotato' ) ),
			'follow'  => array( 'followGate', __( 'Write the message asking them to follow.', 'blotato' ) ),
			'email'   => array( 'emailGate', __( 'Write the message asking for their email.', 'blotato' ) ),
		);
		foreach ( $steps as $prefix => $step ) {
			if ( empty( $in[ $prefix . '_on' ] ) ) {
				if ( $existing ) {
					$body[ $step[0] ] = null;
				}
				continue;
			}
			$text = trim( (string) $in[ $prefix . '_message' ] );
			if ( '' === $text || $len( $text ) > 640 ) {
				return new WP_Error( 'blotato_as_step', $step[1] . ' ' . __( 'Up to 640 characters.', 'blotato' ) );
			}
			$value = array( 'message' => $text );
			if ( 'email' !== $prefix ) {
				$label = trim( (string) $in[ $prefix . '_button' ] );
				if ( $len( $label ) > 20 ) {
					return new WP_Error( 'blotato_as_step', __( 'Button labels can be up to 20 characters.', 'blotato' ) );
				}
				if ( '' !== $label ) {
					$value['buttonTitle'] = $label;
				}
			}
			$body[ $step[0] ] = $value;
		}
		if ( ! empty( $in['follow_on'] ) && 'instagram' !== $platform ) {
			return new WP_Error( 'blotato_as_follow', __( 'Asking people to follow first works only on Instagram.', 'blotato' ) );
		}

		if ( ! empty( $in['followup_on'] ) ) {
			$delay = (int) $in['followup_delay'];
			$text  = trim( (string) $in['followup_message'] );
			if ( $delay < 1 || $delay > 1380 || '' === $text || $len( $text ) > 640 ) {
				return new WP_Error( 'blotato_as_followup', __( 'A follow-up needs a wait of 1 to 1,380 minutes and a message of up to 640 characters.', 'blotato' ) );
			}
			if ( $has_comment && empty( $in['opening_on'] ) ) {
				return new WP_Error( 'blotato_as_followup', __( 'With comment triggers, a follow-up needs the opening DM. Turn on the opening DM, or remove the follow-up.', 'blotato' ) );
			}
			$body['followUp'] = array(
				'delayMinutes' => $delay,
				'message'      => $text,
			);
		} elseif ( $existing ) {
			$body['followUp'] = null;
		}

		if ( ! empty( $in['webhook_on'] ) ) {
			$url    = trim( (string) $in['webhook_url'] );
			$method = in_array( $in['webhook_method'], array( 'GET', 'POST', 'PUT', 'PATCH', 'DELETE' ), true ) ? $in['webhook_method'] : 'POST';
			if ( ! preg_match( '#^https?://#i', $url ) || strlen( $url ) > 2048 ) {
				return new WP_Error( 'blotato_as_webhook', __( 'The webhook address must start with https:// or http://.', 'blotato' ) );
			}
			$webhook = array(
				'method' => $method,
				'url'    => $url,
			);
			// Headers (such as an API key) aren't edited here; keep the ones already set.
			if ( $existing && ! empty( $existing['webhook']['headers'] ) ) {
				$webhook['headers'] = $existing['webhook']['headers'];
			}
			$body['webhook'] = $webhook;
		} elseif ( $existing ) {
			$body['webhook'] = null;
		}

		if ( ! $existing ) {
			$target = array( 'targetType' => $platform );
			if ( 'facebook' === $platform ) {
				$target['pageId'] = $account['page_id'];
			}
			$body = array_merge(
				array(
					'accountId' => $account['account_id'],
					'platform'  => $platform,
					'target'    => $target,
				),
				$body,
				array( 'isActive' => false )
			);
		}
		return $body;
	}

	/**
	 * Form input, sanitized.
	 *
	 * @return array
	 */
	private static function posted() {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Called after check_admin_referer().
		$text = static function ( $name ) {
			return isset( $_POST[ $name ] ) ? sanitize_text_field( wp_unslash( $_POST[ $name ] ) ) : '';
		};
		$area = static function ( $name ) {
			return isset( $_POST[ $name ] ) ? sanitize_textarea_field( wp_unslash( $_POST[ $name ] ) ) : '';
		};
		$buttons = array();
		$titles  = isset( $_POST['button_title'] ) ? array_map( 'sanitize_text_field', wp_unslash( (array) $_POST['button_title'] ) ) : array();
		$urls    = isset( $_POST['button_url'] ) ? array_map( 'esc_url_raw', wp_unslash( (array) $_POST['button_url'] ) ) : array();
		foreach ( $titles as $i => $title ) {
			$buttons[] = array(
				'title' => $title,
				'url'   => isset( $urls[ $i ] ) ? $urls[ $i ] : '',
			);
		}
		$in = array(
			'account'          => $text( 'account' ),
			'name'             => $text( 'name' ),
			'comment_on'       => isset( $_POST['comment_on'] ),
			'comment_keywords' => $text( 'comment_keywords' ),
			'comment_mode'     => $text( 'comment_mode' ),
			'comment_post'     => $text( 'comment_post' ),
			'message_on'       => isset( $_POST['message_on'] ),
			'message_keywords' => $text( 'message_keywords' ),
			'message_mode'     => $text( 'message_mode' ),
			'dm_message'       => $area( 'dm_message' ),
			'buttons'          => $buttons,
			'reply_mode'       => $text( 'reply_mode' ),
			'replies'          => $area( 'replies' ),
			'opening_on'       => isset( $_POST['opening_on'] ),
			'opening_message'  => $area( 'opening_message' ),
			'opening_button'   => $text( 'opening_button' ),
			'follow_on'        => isset( $_POST['follow_on'] ),
			'follow_message'   => $area( 'follow_message' ),
			'follow_button'    => $text( 'follow_button' ),
			'email_on'         => isset( $_POST['email_on'] ),
			'email_message'    => $area( 'email_message' ),
			'followup_on'      => isset( $_POST['followup_on'] ),
			'followup_delay'   => $text( 'followup_delay' ),
			'followup_message' => $area( 'followup_message' ),
			'webhook_on'       => isset( $_POST['webhook_on'] ),
			'webhook_method'   => $text( 'webhook_method' ),
			'webhook_url'      => isset( $_POST['webhook_url'] ) ? esc_url_raw( wp_unslash( $_POST['webhook_url'] ) ) : '',
		);
		// phpcs:enable
		return $in;
	}

	/**
	 * Save a new or edited automation.
	 */
	public static function handle_save() {
		$id = Blotato_AS_Pages::field( 'id' );
		check_admin_referer( 'blotato_as_save_automation_' . $id );
		Blotato_AS_Pages::check_capability();

		$api  = Blotato_AS_API::from_settings();
		$form = '' !== $id ? Blotato_AS_Pages::url( self::PAGE, array( 'edit' => $id ) ) : Blotato_AS_Pages::url( self::PAGE, array( 'new' => '1' ) );

		$existing = null;
		if ( '' !== $id ) {
			$response = $api->get_automation( $id );
			if ( is_wp_error( $response ) || empty( $response['flow'] ) ) {
				Blotato_AS_Pages::redirect( Blotato_AS_Pages::url( self::PAGE ), 'error', is_wp_error( $response ) ? $response->get_error_message() : __( 'That automation wasn\'t found.', 'blotato' ) );
			}
			$existing = $response['flow'];
		}

		$in   = self::posted();
		$body = self::build( $in, $existing );
		if ( ! is_wp_error( $body ) ) {
			$result = $existing ? $api->update_automation( $id, $body ) : $api->create_automation( $body );
			$body   = is_wp_error( $result ) ? $result : $body;
		}
		if ( is_wp_error( $body ) ) {
			// Show the form again with what was typed.
			set_transient(
				'blotato_as_automation_form_' . get_current_user_id(),
				array(
					'id' => $id,
					'in' => $in,
				),
				10 * MINUTE_IN_SECONDS
			);
			Blotato_AS_Pages::redirect( $form, 'error', $body->get_error_message() );
		}
		$new_id = ! empty( $result['flow']['id'] ) ? (string) $result['flow']['id'] : $id;
		Blotato_AS_Pages::redirect(
			Blotato_AS_Pages::url( self::PAGE, array( 'view' => $new_id ) ),
			'success',
			$existing ? __( 'Automation saved.', 'blotato' ) : __( 'Draft saved. Check it, then turn it on.', 'blotato' )
		);
	}

	/**
	 * Turn an automation on or move it to draft.
	 */
	public static function handle_state() {
		$id = Blotato_AS_Pages::field( 'id' );
		check_admin_referer( 'blotato_as_automation_state_' . $id );
		Blotato_AS_Pages::check_capability();

		$on     = 'on' === Blotato_AS_Pages::field( 'state' );
		$back   = Blotato_AS_Pages::url( self::PAGE, array( 'view' => $id ) );
		$result = Blotato_AS_API::from_settings()->update_automation( $id, array( 'isActive' => $on ) );
		if ( is_wp_error( $result ) ) {
			Blotato_AS_Pages::redirect( $back, 'error', $result->get_error_message() );
		}
		Blotato_AS_Pages::redirect( $back, 'success', $on ? __( 'The automation is live.', 'blotato' ) : __( 'The automation is now a draft and stopped answering.', 'blotato' ) );
	}

	/**
	 * Turn one trigger on or off.
	 */
	public static function handle_trigger() {
		$id = Blotato_AS_Pages::field( 'id' );
		check_admin_referer( 'blotato_as_automation_trigger_' . $id );
		Blotato_AS_Pages::check_capability();

		$back   = Blotato_AS_Pages::url( self::PAGE, array( 'view' => $id ) );
		$result = Blotato_AS_API::from_settings()->set_trigger_active( $id, Blotato_AS_Pages::field( 'trigger' ), 'on' === Blotato_AS_Pages::field( 'state' ) );
		if ( is_wp_error( $result ) ) {
			$message = 422 === Blotato_AS_Pages::status( $result )
				? __( 'A live automation needs at least one trigger on. To stop it, turn the automation off instead.', 'blotato' )
				: $result->get_error_message();
			Blotato_AS_Pages::redirect( $back, 'error', $message );
		}
		Blotato_AS_Pages::redirect( $back, 'success', __( 'Trigger updated.', 'blotato' ) );
	}

	/**
	 * Archive an automation.
	 */
	public static function handle_archive() {
		$id = Blotato_AS_Pages::field( 'id' );
		check_admin_referer( 'blotato_as_archive_automation_' . $id );
		Blotato_AS_Pages::check_capability();

		$result = Blotato_AS_API::from_settings()->archive_automation( $id );
		if ( is_wp_error( $result ) ) {
			Blotato_AS_Pages::redirect( Blotato_AS_Pages::url( self::PAGE, array( 'view' => $id ) ), 'error', $result->get_error_message() );
		}
		Blotato_AS_Pages::redirect( Blotato_AS_Pages::url( self::PAGE ), 'success', __( 'Automation archived.', 'blotato' ) );
	}
}
