<?php
/**
 * Blotato > Inbox: Instagram and Facebook comments and direct messages.
 *
 * @package Blotato
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Lists comments and conversations, and sends replies through Blotato.
 *
 * Only Instagram and Facebook Pages support comments and messages. Blotato keeps
 * them for 45 days and only from the time the account was connected with these permissions.
 */
class Blotato_AS_Inbox_Page {

	const PAGE = 'blotato-inbox';

	const PLATFORMS = array( 'instagram', 'facebook' );

	/**
	 * Register form handlers.
	 */
	public static function init() {
		add_action( 'admin_post_blotato_as_reply_comment', array( __CLASS__, 'handle_reply_comment' ) );
		add_action( 'admin_post_blotato_as_send_message', array( __CLASS__, 'handle_send_message' ) );
	}

	/**
	 * Render the page.
	 */
	public static function render() {
		if ( ! current_user_can( Blotato_AS_Pages::CAPABILITY ) ) {
			return;
		}
		$tab = 'messages' === Blotato_AS_Pages::field( 'tab' ) ? 'messages' : 'comments';
		?>
		<div class="wrap blotato-as-page">
			<h1><?php esc_html_e( 'Inbox', 'blotato' ); ?></h1>
			<?php Blotato_AS_Pages::render_notice(); ?>
			<?php if ( Blotato_AS_Pages::require_key() ) : ?>
				<nav class="nav-tab-wrapper">
					<a href="<?php echo esc_url( Blotato_AS_Pages::url( self::PAGE ) ); ?>" class="nav-tab <?php echo 'comments' === $tab ? 'nav-tab-active' : ''; ?>"><?php esc_html_e( 'Comments', 'blotato' ); ?></a>
					<a href="<?php echo esc_url( Blotato_AS_Pages::url( self::PAGE, array( 'tab' => 'messages' ) ) ); ?>" class="nav-tab <?php echo 'messages' === $tab ? 'nav-tab-active' : ''; ?>"><?php esc_html_e( 'Messages', 'blotato' ); ?></a>
				</nav>
				<p class="description"><?php esc_html_e( 'Instagram and Facebook Page comments and messages from the last 45 days. If they don\'t show up, reconnect the account in Blotato so it has permission to read them.', 'blotato' ); ?></p>
				<?php
				$api = Blotato_AS_API::from_settings();
				if ( 'messages' === $tab ) {
					$conversation = Blotato_AS_Pages::field( 'conversation' );
					if ( '' !== $conversation ) {
						self::render_conversation( $api, $conversation );
					} else {
						self::render_conversations( $api );
					}
				} else {
					$comment = Blotato_AS_Pages::field( 'comment' );
					if ( '' !== $comment ) {
						self::render_thread( $api, $comment );
					} else {
						self::render_comments( $api );
					}
				}
				?>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Instagram and Facebook accounts, keyed by account ID, for filters.
	 *
	 * @return array<string,string>
	 */
	public static function accounts() {
		$accounts = array();
		foreach ( Blotato_AS_Settings::get_destinations() as $destination ) {
			if ( in_array( $destination['platform'], self::PLATFORMS, true ) && ! isset( $accounts[ $destination['account_id'] ] ) ) {
				$parts                                    = explode( ' › ', $destination['label'] );
				$accounts[ $destination['account_id'] ] = $parts[0];
			}
		}
		return $accounts;
	}

	/**
	 * Filter form: platform and account.
	 *
	 * @param string $tab      Tab.
	 * @param string $platform Selected platform.
	 * @param string $account  Selected account ID.
	 */
	private static function render_filters( $tab, $platform, $account ) {
		?>
		<form method="get" class="blotato-as-filters">
			<input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE ); ?>" />
			<input type="hidden" name="tab" value="<?php echo esc_attr( $tab ); ?>" />
			<select name="platform">
				<option value=""><?php esc_html_e( 'Instagram and Facebook', 'blotato' ); ?></option>
				<?php foreach ( self::PLATFORMS as $value ) : ?>
					<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $platform, $value ); ?>><?php echo esc_html( Blotato_AS_Settings::platform_label( $value ) ); ?></option>
				<?php endforeach; ?>
			</select>
			<select name="account">
				<option value=""><?php esc_html_e( 'All accounts', 'blotato' ); ?></option>
				<?php foreach ( self::accounts() as $id => $label ) : ?>
					<option value="<?php echo esc_attr( $id ); ?>" <?php selected( $account, (string) $id ); ?>><?php echo esc_html( $label ); ?></option>
				<?php endforeach; ?>
			</select>
			<?php submit_button( __( 'Filter', 'blotato' ), 'secondary', '', false ); ?>
		</form>
		<?php
	}

	/**
	 * Who wrote a comment.
	 *
	 * @param array $comment Comment.
	 * @return string
	 */
	private static function author( $comment ) {
		if ( ! empty( $comment['isAuthor'] ) ) {
			return __( 'You', 'blotato' );
		}
		if ( ! empty( $comment['author']['username'] ) ) {
			return '@' . $comment['author']['username'];
		}
		return ! empty( $comment['author']['name'] ) ? (string) $comment['author']['name'] : __( 'Unknown', 'blotato' );
	}

	/**
	 * Status of a comment or message, with the error if it failed.
	 *
	 * @param array $item Comment or message.
	 * @return string
	 */
	private static function status( $item ) {
		$labels = array(
			'queued'     => __( 'Queued', 'blotato' ),
			'processing' => __( 'Sending', 'blotato' ),
			'posted'     => __( 'Posted', 'blotato' ),
			'sent'       => __( 'Sent', 'blotato' ),
			'delivered'  => __( 'Delivered', 'blotato' ),
			'failed'     => __( 'Failed', 'blotato' ),
			'deleted'    => __( 'Deleted', 'blotato' ),
		);
		$status = isset( $item['status'] ) ? (string) $item['status'] : '';
		$label  = isset( $labels[ $status ] ) ? $labels[ $status ] : ucfirst( $status );
		if ( 'failed' === $status && ! empty( $item['errorMessage'] ) ) {
			$label .= ': ' . $item['errorMessage'];
		}
		return $label;
	}

	/**
	 * Comments tab.
	 *
	 * @param Blotato_AS_API $api Client.
	 */
	private static function render_comments( $api ) {
		$platform = in_array( Blotato_AS_Pages::field( 'platform' ), self::PLATFORMS, true ) ? Blotato_AS_Pages::field( 'platform' ) : '';
		$account  = Blotato_AS_Pages::field( 'account' );
		$cursor   = Blotato_AS_Pages::field( 'cursor' );
		self::render_filters( 'comments', $platform, $account );

		$response = $api->list_comments(
			array(
				'limit'     => 50,
				'cursor'    => $cursor,
				'platform'  => '' !== $platform ? array( $platform ) : array(),
				'accountId' => $account,
			)
		);
		if ( is_wp_error( $response ) ) {
			Blotato_AS_Pages::error( $response->get_error_message() );
			return;
		}
		$items = isset( $response['items'] ) && is_array( $response['items'] ) ? $response['items'] : array();
		if ( empty( $items ) ) {
			echo '<p><em>' . esc_html__( 'No comments yet.', 'blotato' ) . '</em></p>';
			return;
		}
		$accounts = self::accounts();
		?>
		<table class="widefat striped blotato-as-table">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'When', 'blotato' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Account', 'blotato' ); ?></th>
					<th scope="col"><?php esc_html_e( 'From', 'blotato' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Comment', 'blotato' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Actions', 'blotato' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $items as $comment ) : ?>
					<?php
					if ( empty( $comment['id'] ) ) {
						continue;
					}
					$is_reply   = ! empty( $comment['parentCommentId'] );
					$thread     = $is_reply ? (string) $comment['parentCommentId'] : (string) $comment['id'];
					$account_id = isset( $comment['accountId'] ) ? (string) $comment['accountId'] : '';
					?>
					<tr>
						<td><?php echo esc_html( Blotato_AS_Pages::time( isset( $comment['createdAt'] ) ? $comment['createdAt'] : '' ) ); ?></td>
						<td><?php echo esc_html( isset( $accounts[ $account_id ] ) ? $accounts[ $account_id ] : Blotato_AS_Settings::platform_label( isset( $comment['platform'] ) ? (string) $comment['platform'] : '' ) ); ?></td>
						<td><?php echo esc_html( self::author( $comment ) ); ?></td>
						<td>
							<?php if ( $is_reply ) : ?>
								<span class="description"><?php esc_html_e( 'Reply:', 'blotato' ); ?></span>
							<?php endif; ?>
							<?php echo esc_html( Blotato_AS_Pages::snippet( isset( $comment['text'] ) ? $comment['text'] : '', 40 ) ); ?>
							<?php if ( isset( $comment['status'] ) && 'posted' !== $comment['status'] ) : ?>
								<br /><span class="description"><?php echo esc_html( self::status( $comment ) ); ?></span>
							<?php endif; ?>
						</td>
						<td class="blotato-as-actions">
							<a class="button button-small" href="<?php echo esc_url( Blotato_AS_Pages::url( self::PAGE, array( 'comment' => $thread ) ) ); ?>"><?php echo esc_html( $is_reply || ! empty( $comment['isAuthor'] ) ? __( 'View thread', 'blotato' ) : __( 'Reply', 'blotato' ) ); ?></a>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
		self::next_link(
			isset( $response['cursor'] ) ? (string) $response['cursor'] : '',
			array(
				'platform' => $platform,
				'account'  => $account,
			)
		);
	}

	/**
	 * A top-level comment, its replies and a reply form.
	 *
	 * @param Blotato_AS_API $api Client.
	 * @param string         $id  Comment ID.
	 */
	private static function render_thread( $api, $id ) {
		echo '<p><a href="' . esc_url( Blotato_AS_Pages::url( self::PAGE ) ) . '">&larr; ' . esc_html__( 'Back to comments', 'blotato' ) . '</a></p>';
		$comment = $api->get_comment( $id );
		if ( is_wp_error( $comment ) || empty( $comment['id'] ) ) {
			Blotato_AS_Pages::error( is_wp_error( $comment ) ? $comment->get_error_message() : __( 'That comment wasn\'t found.', 'blotato' ) );
			return;
		}
		if ( ! empty( $comment['parentCommentId'] ) ) {
			// Show the whole thread from the top.
			$parent = $api->get_comment( (string) $comment['parentCommentId'] );
			if ( ! is_wp_error( $parent ) && ! empty( $parent['id'] ) ) {
				$comment = $parent;
			}
		}
		$replies = $api->list_comments(
			array(
				'parentCommentId' => (string) $comment['id'],
				'limit'           => 100,
			)
		);
		$replies = ! is_wp_error( $replies ) && isset( $replies['items'] ) && is_array( $replies['items'] ) ? array_reverse( $replies['items'] ) : array();
		?>
		<div class="blotato-as-thread">
			<div class="blotato-as-message">
				<strong><?php echo esc_html( self::author( $comment ) ); ?></strong>
				<span class="description"><?php echo esc_html( Blotato_AS_Settings::platform_label( (string) $comment['platform'] ) . ' · ' . Blotato_AS_Pages::time( $comment['createdAt'] ) ); ?></span>
				<p><?php echo nl2br( esc_html( (string) $comment['text'] ) ); ?></p>
			</div>
			<?php foreach ( $replies as $reply ) : ?>
				<div class="blotato-as-message blotato-as-reply <?php echo ! empty( $reply['isAuthor'] ) ? 'blotato-as-mine' : ''; ?>">
					<strong><?php echo esc_html( self::author( $reply ) ); ?></strong>
					<span class="description"><?php echo esc_html( Blotato_AS_Pages::time( isset( $reply['createdAt'] ) ? $reply['createdAt'] : '' ) . ' · ' . self::status( $reply ) ); ?></span>
					<p><?php echo nl2br( esc_html( isset( $reply['text'] ) ? (string) $reply['text'] : '' ) ); ?></p>
				</div>
			<?php endforeach; ?>
		</div>
		<?php if ( empty( $comment['postId'] ) ) : ?>
			<p><em><?php esc_html_e( 'Blotato can\'t reply to this comment.', 'blotato' ); ?></em></p>
			<?php return; ?>
		<?php endif; ?>
		<h2><?php esc_html_e( 'Reply in public', 'blotato' ); ?></h2>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="blotato_as_reply_comment" />
			<input type="hidden" name="id" value="<?php echo esc_attr( (string) $comment['id'] ); ?>" />
			<?php wp_nonce_field( 'blotato_as_reply_comment_' . $comment['id'] ); ?>
			<textarea name="text" rows="4" class="large-text" maxlength="<?php echo 'instagram' === $comment['platform'] ? 2200 : 8000; ?>" required></textarea>
			<?php if ( empty( $comment['isAuthor'] ) ) : ?>
				<p class="description"><?php esc_html_e( 'Replying counts this person as an active contact for the month in Blotato.', 'blotato' ); ?></p>
			<?php endif; ?>
			<?php submit_button( __( 'Post reply', 'blotato' ) ); ?>
		</form>
		<?php
	}

	/**
	 * Messages tab: the list of conversations.
	 *
	 * @param Blotato_AS_API $api Client.
	 */
	private static function render_conversations( $api ) {
		$platform = in_array( Blotato_AS_Pages::field( 'platform' ), self::PLATFORMS, true ) ? Blotato_AS_Pages::field( 'platform' ) : '';
		$account  = Blotato_AS_Pages::field( 'account' );
		$cursor   = Blotato_AS_Pages::field( 'cursor' );
		self::render_filters( 'messages', $platform, $account );

		$response = $api->list_conversations(
			array(
				'limit'     => 50,
				'cursor'    => $cursor,
				'platform'  => $platform,
				'accountId' => $account,
			)
		);
		if ( is_wp_error( $response ) ) {
			Blotato_AS_Pages::error( $response->get_error_message() );
			return;
		}
		$items = isset( $response['items'] ) && is_array( $response['items'] ) ? $response['items'] : array();
		if ( empty( $items ) ) {
			echo '<p><em>' . esc_html__( 'No conversations yet.', 'blotato' ) . '</em></p>';
			return;
		}
		$accounts = self::accounts();
		?>
		<table class="widefat striped blotato-as-table">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'With', 'blotato' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Account', 'blotato' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Last activity', 'blotato' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $items as $conversation ) : ?>
					<?php
					if ( empty( $conversation['id'] ) ) {
						continue;
					}
					$account_id = isset( $conversation['accountId'] ) ? (string) $conversation['accountId'] : '';
					?>
					<tr>
						<td><a href="<?php echo esc_url( Blotato_AS_Pages::url( self::PAGE, array( 'tab' => 'messages', 'conversation' => (string) $conversation['id'] ) ) ); ?>"><?php echo esc_html( self::participant( $conversation ) ); ?></a></td>
						<td><?php echo esc_html( isset( $accounts[ $account_id ] ) ? $accounts[ $account_id ] : Blotato_AS_Settings::platform_label( isset( $conversation['platform'] ) ? (string) $conversation['platform'] : '' ) ); ?></td>
						<td><?php echo esc_html( Blotato_AS_Pages::time( isset( $conversation['updatedAt'] ) ? $conversation['updatedAt'] : '' ) ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
		self::next_link(
			isset( $response['cursor'] ) ? (string) $response['cursor'] : '',
			array(
				'tab'      => 'messages',
				'platform' => $platform,
				'account'  => $account,
			)
		);
	}

	/**
	 * Name of the other person in a conversation.
	 *
	 * @param array $conversation Conversation.
	 * @return string
	 */
	private static function participant( $conversation ) {
		$person = isset( $conversation['participants'][0] ) && is_array( $conversation['participants'][0] ) ? $conversation['participants'][0] : array();
		$name   = ! empty( $person['name'] ) ? (string) $person['name'] : '';
		if ( ! empty( $person['username'] ) ) {
			$name = trim( $name . ' (@' . $person['username'] . ')' );
		}
		return '' !== $name ? $name : __( 'Unknown', 'blotato' );
	}

	/**
	 * One conversation and the reply form.
	 *
	 * @param Blotato_AS_API $api Client.
	 * @param string         $id  Conversation ID.
	 */
	private static function render_conversation( $api, $id ) {
		echo '<p><a href="' . esc_url( Blotato_AS_Pages::url( self::PAGE, array( 'tab' => 'messages' ) ) ) . '">&larr; ' . esc_html__( 'Back to messages', 'blotato' ) . '</a></p>';
		$conversation = $api->get_conversation( $id );
		if ( is_wp_error( $conversation ) || empty( $conversation['id'] ) ) {
			Blotato_AS_Pages::error( is_wp_error( $conversation ) ? $conversation->get_error_message() : __( 'That conversation wasn\'t found.', 'blotato' ) );
			return;
		}
		$messages = $api->list_messages(
			array(
				'conversationId' => $id,
				'limit'          => 100,
			)
		);
		if ( is_wp_error( $messages ) ) {
			Blotato_AS_Pages::error( $messages->get_error_message() );
			return;
		}
		$messages = isset( $messages['items'] ) && is_array( $messages['items'] ) ? array_reverse( $messages['items'] ) : array();
		$platform = isset( $conversation['platform'] ) ? (string) $conversation['platform'] : '';
		?>
		<h2>
			<?php
			/* translators: 1: person, 2: platform. */
			echo esc_html( sprintf( __( '%1$s on %2$s', 'blotato' ), self::participant( $conversation ), Blotato_AS_Settings::platform_label( $platform ) ) );
			?>
		</h2>
		<div class="blotato-as-thread">
			<?php foreach ( $messages as $message ) : ?>
				<?php $mine = isset( $message['direction'] ) && 'outgoing' === $message['direction']; ?>
				<div class="blotato-as-message <?php echo $mine ? 'blotato-as-mine' : ''; ?>">
					<strong><?php echo esc_html( $mine ? __( 'You', 'blotato' ) : self::participant( $conversation ) ); ?></strong>
					<span class="description"><?php echo esc_html( Blotato_AS_Pages::time( isset( $message['createdAt'] ) ? $message['createdAt'] : '' ) . ( $mine ? ' · ' . self::status( $message ) : '' ) ); ?></span>
					<p><?php echo nl2br( esc_html( isset( $message['text'] ) ? (string) $message['text'] : '' ) ); ?></p>
				</div>
			<?php endforeach; ?>
		</div>
		<?php
		$last_in = self::last_incoming( $messages );
		if ( null === $last_in || strtotime( (string) $last_in['createdAt'] ) < time() - DAY_IN_SECONDS ) {
			echo '<p class="notice notice-warning inline">' . esc_html__( 'Instagram and Facebook only allow a reply within 24 hours of the person\'s last message. You can reply again after they write to you.', 'blotato' ) . '</p>';
			return;
		}
		?>
		<h2><?php esc_html_e( 'Reply', 'blotato' ); ?></h2>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="blotato_as_send_message" />
			<input type="hidden" name="conversation" value="<?php echo esc_attr( $id ); ?>" />
			<?php wp_nonce_field( 'blotato_as_send_message_' . $id ); ?>
			<textarea name="text" rows="4" class="large-text" maxlength="<?php echo 'instagram' === $platform ? 1000 : 2000; ?>" required></textarea>
			<p class="description">
				<?php
				/* translators: %s: date and time. */
				echo esc_html( sprintf( __( 'You can reply until %s, 24 hours after their last message.', 'blotato' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), strtotime( (string) $last_in['createdAt'] ) + DAY_IN_SECONDS ) ) );
				?>
			</p>
			<?php submit_button( __( 'Send', 'blotato' ) ); ?>
		</form>
		<?php
	}

	/**
	 * The newest incoming message.
	 *
	 * @param array[] $messages Messages, oldest first.
	 * @return array|null
	 */
	private static function last_incoming( $messages ) {
		$last = null;
		foreach ( $messages as $message ) {
			if ( isset( $message['direction'], $message['createdAt'] ) && 'incoming' === $message['direction'] ) {
				$last = $message;
			}
		}
		return $last;
	}

	/**
	 * "Next page" link.
	 *
	 * @param string $next Next cursor, or empty.
	 * @param array  $args Arguments to keep.
	 */
	private static function next_link( $next, $args ) {
		if ( '' === $next ) {
			return;
		}
		$args = array_merge( array_filter( $args, 'strlen' ), array( 'cursor' => $next ) );
		echo '<p class="blotato-as-pages"><a class="button" href="' . esc_url( Blotato_AS_Pages::url( self::PAGE, $args ) ) . '">' . esc_html__( 'Next page', 'blotato' ) . '</a></p>';
	}

	/**
	 * Reply to a top-level comment.
	 *
	 * @param Blotato_AS_API $api  Client.
	 * @param string         $id   Comment ID.
	 * @param string         $text Text.
	 * @return array|WP_Error The queued reply.
	 */
	public static function reply_to_comment( $api, $id, $text ) {
		if ( '' === trim( $text ) ) {
			return new WP_Error( 'blotato_as_empty', __( 'Write a reply first.', 'blotato' ) );
		}
		$comment = $api->get_comment( $id );
		if ( is_wp_error( $comment ) ) {
			return $comment;
		}
		if ( empty( $comment['postId'] ) ) {
			return new WP_Error( 'blotato_as_no_post', __( 'Blotato can\'t reply to this comment.', 'blotato' ) );
		}
		if ( ! empty( $comment['parentCommentId'] ) ) {
			return new WP_Error( 'blotato_as_nested', __( 'Replies to replies aren\'t supported. Reply to the first comment instead.', 'blotato' ) );
		}
		return $api->create_comment( (string) $comment['postId'], $text, (string) $comment['id'] );
	}

	/**
	 * Send a DM in a conversation.
	 *
	 * @param Blotato_AS_API $api  Client.
	 * @param string         $id   Conversation ID.
	 * @param string         $text Text.
	 * @return array|WP_Error The queued message.
	 */
	public static function send_in_conversation( $api, $id, $text ) {
		if ( '' === trim( $text ) ) {
			return new WP_Error( 'blotato_as_empty', __( 'Write a message first.', 'blotato' ) );
		}
		$conversation = $api->get_conversation( $id );
		if ( is_wp_error( $conversation ) ) {
			return $conversation;
		}
		$platform  = isset( $conversation['platform'] ) ? (string) $conversation['platform'] : '';
		$recipient = isset( $conversation['participants'][0]['id'] ) ? (string) $conversation['participants'][0]['id'] : '';
		if ( ! in_array( $platform, self::PLATFORMS, true ) || '' === $recipient || empty( $conversation['accountId'] ) ) {
			return new WP_Error( 'blotato_as_no_recipient', __( 'Blotato can\'t reply in this conversation.', 'blotato' ) );
		}
		$target = array( 'targetType' => $platform );
		if ( 'facebook' === $platform ) {
			$page_id = self::page_for( $api, $id, (string) $conversation['accountId'] );
			if ( '' === $page_id ) {
				return new WP_Error( 'blotato_as_no_page', __( 'The Facebook Page for this conversation wasn\'t found. Refresh your accounts under Blotato > Settings.', 'blotato' ) );
			}
			$target['pageId'] = $page_id;
		}
		return $api->send_message(
			array(
				'accountId'   => (string) $conversation['accountId'],
				'recipientId' => $recipient,
				'text'        => $text,
				'target'      => $target,
			)
		);
	}

	/**
	 * The Facebook Page a conversation belongs to: the recipient of the person's messages,
	 * checked against the account's pages. Falls back to the only page of the account.
	 *
	 * @param Blotato_AS_API $api        Client.
	 * @param string         $id         Conversation ID.
	 * @param string         $account_id Blotato account ID.
	 * @return string Page ID, or empty.
	 */
	private static function page_for( $api, $id, $account_id ) {
		$pages = array();
		foreach ( Blotato_AS_Settings::get_destinations() as $destination ) {
			if ( 'facebook' === $destination['platform'] && $destination['account_id'] === $account_id && '' !== $destination['sub_id'] ) {
				$pages[] = $destination['sub_id'];
			}
		}
		$messages = $api->list_messages(
			array(
				'conversationId' => $id,
				'limit'          => 50,
			)
		);
		if ( ! is_wp_error( $messages ) && ! empty( $messages['items'] ) ) {
			foreach ( $messages['items'] as $message ) {
				if ( isset( $message['direction'], $message['recipientId'] ) && 'incoming' === $message['direction'] && in_array( (string) $message['recipientId'], $pages, true ) ) {
					return (string) $message['recipientId'];
				}
			}
		}
		return 1 === count( $pages ) ? $pages[0] : '';
	}

	/**
	 * Post a reply to a comment.
	 */
	public static function handle_reply_comment() {
		$id = Blotato_AS_Pages::field( 'id' );
		check_admin_referer( 'blotato_as_reply_comment_' . $id );
		Blotato_AS_Pages::check_capability();

		$text   = isset( $_POST['text'] ) ? sanitize_textarea_field( wp_unslash( $_POST['text'] ) ) : '';
		$back   = Blotato_AS_Pages::url( self::PAGE, array( 'comment' => $id ) );
		$result = self::reply_to_comment( Blotato_AS_API::from_settings(), $id, $text );
		if ( is_wp_error( $result ) ) {
			Blotato_AS_Pages::redirect( $back, 'error', $result->get_error_message() );
		}
		Blotato_AS_Pages::redirect( $back, 'success', __( 'Reply sent to Blotato. It shows as Posted once it\'s live.', 'blotato' ) );
	}

	/**
	 * Send a DM.
	 */
	public static function handle_send_message() {
		$id = Blotato_AS_Pages::field( 'conversation' );
		check_admin_referer( 'blotato_as_send_message_' . $id );
		Blotato_AS_Pages::check_capability();

		$text = isset( $_POST['text'] ) ? sanitize_textarea_field( wp_unslash( $_POST['text'] ) ) : '';
		$back = Blotato_AS_Pages::url(
			self::PAGE,
			array(
				'tab'          => 'messages',
				'conversation' => $id,
			)
		);
		$result = self::send_in_conversation( Blotato_AS_API::from_settings(), $id, $text );
		if ( is_wp_error( $result ) ) {
			Blotato_AS_Pages::redirect( $back, 'error', $result->get_error_message() );
		}
		Blotato_AS_Pages::redirect( $back, 'success', __( 'Message sent to Blotato. It shows as Sent once it\'s delivered.', 'blotato' ) );
	}
}
