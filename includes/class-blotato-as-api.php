<?php
/**
 * Client for the Blotato REST API (v2).
 *
 * @package Blotato
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Thin wrapper around the WordPress HTTP API for Blotato's endpoints.
 *
 * Every method returns the decoded JSON body as an array, or a WP_Error.
 * Errors carry 'status' (HTTP code, 0 for network errors) and 'retryable'
 * (true for rate limits, server errors and network failures) in their data.
 */
class Blotato_AS_API {

	const BASE_URL = 'https://backend.blotato.com/v2';

	/**
	 * The user's Blotato API key.
	 *
	 * @var string
	 */
	private $api_key;

	/**
	 * Constructor.
	 *
	 * @param string $api_key Blotato API key.
	 */
	public function __construct( $api_key ) {
		$this->api_key = (string) $api_key;
	}

	/**
	 * Client using the key saved in the plugin settings.
	 *
	 * @return self
	 */
	public static function from_settings() {
		return new self( Blotato_AS_Settings::get_api_key() );
	}

	/**
	 * GET /users/me. Used only to check that a key is valid.
	 *
	 * @return array|WP_Error
	 */
	public function get_user() {
		return $this->request( 'GET', '/users/me' );
	}

	/**
	 * GET /users/me/accounts.
	 *
	 * @return array|WP_Error
	 */
	public function get_accounts() {
		return $this->request( 'GET', '/users/me/accounts' );
	}

	/**
	 * GET /users/me/accounts/{id}/subaccounts (Facebook and LinkedIn pages, Slack and Discord channels, Google Business locations).
	 *
	 * @param string $account_id Blotato account ID.
	 * @return array|WP_Error
	 */
	public function get_subaccounts( $account_id ) {
		return $this->request( 'GET', '/users/me/accounts/' . rawurlencode( $account_id ) . '/subaccounts' );
	}

	/**
	 * GET /social/pinterest/boards.
	 *
	 * @param string $account_id Blotato Pinterest account ID.
	 * @return array|WP_Error
	 */
	public function get_pinterest_boards( $account_id ) {
		return $this->request( 'GET', '/social/pinterest/boards', null, array( 'accountId' => $account_id ) );
	}

	/**
	 * POST /media. Blotato fetches the file from the given public URL.
	 *
	 * @param string $url Public URL of the image.
	 * @return array|WP_Error
	 */
	public function upload_media( $url ) {
		return $this->request( 'POST', '/media', array( 'url' => $url ) );
	}

	/**
	 * POST /posts.
	 *
	 * @param array $payload Request body.
	 * @return array|WP_Error
	 */
	public function create_post( $payload ) {
		return $this->request( 'POST', '/posts', $payload );
	}

	/**
	 * GET /posts/{postSubmissionId}.
	 *
	 * @param string $submission_id Post submission ID returned by create_post().
	 * @return array|WP_Error
	 */
	public function get_post_status( $submission_id ) {
		return $this->request( 'GET', '/posts/' . rawurlencode( $submission_id ) );
	}

	/**
	 * GET /users/me/usage: connected accounts, DM accounts and contacts messaged this month.
	 *
	 * @return array|WP_Error
	 */
	public function get_usage() {
		return $this->request( 'GET', '/users/me/usage' );
	}

	/**
	 * POST /media/uploads: a short-lived URL to upload a file to, and the public URL it will have.
	 *
	 * @param string $filename File name with extension.
	 * @return array|WP_Error With presignedUrl and publicUrl.
	 */
	public function create_upload( $filename ) {
		return $this->request( 'POST', '/media/uploads', array( 'filename' => $filename ) );
	}

	/**
	 * Upload a local file to a URL from create_upload().
	 *
	 * @param string $presigned_url Upload URL.
	 * @param string $contents      File contents.
	 * @param string $content_type  MIME type.
	 * @return true|WP_Error
	 */
	public function put_file( $presigned_url, $contents, $content_type ) {
		$response = wp_remote_request(
			$presigned_url,
			array(
				'method'     => 'PUT',
				'timeout'    => 60,
				'user-agent' => 'BlotatoWordPress/' . BLOTATO_AS_VERSION . ' WordPress',
				'headers'    => array( 'Content-Type' => $content_type ),
				'body'       => $contents,
			)
		);
		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'blotato_as_upload', $response->get_error_message() );
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code < 200 || $code >= 300 ) {
			/* translators: %d: HTTP status code. */
			return new WP_Error( 'blotato_as_upload', sprintf( __( 'The upload was refused (HTTP %d).', 'blotato' ), $code ) );
		}
		return true;
	}

	/**
	 * GET /posts: scheduled, published and failed posts in a time window.
	 *
	 * @param array $args since, until, limit, cursor, status (string[]), platform (string[]).
	 * @return array|WP_Error
	 */
	public function list_posts( $args = array() ) {
		return $this->request( 'GET', '/posts', null, self::only( $args, array( 'since', 'until', 'limit', 'cursor', 'status', 'platform' ) ) );
	}

	/**
	 * GET /published-posts: search published posts, with their latest metrics.
	 *
	 * @param array $args query, platform, sortBy, offset, limit.
	 * @return array|WP_Error
	 */
	public function list_published_posts( $args = array() ) {
		return $this->request( 'GET', '/published-posts', null, self::only( $args, array( 'query', 'platform', 'sortBy', 'offset', 'limit' ) ) );
	}

	/**
	 * GET /published-posts/{id}.
	 *
	 * @param string $id Published post ID.
	 * @return array|WP_Error
	 */
	public function get_published_post( $id ) {
		return $this->request( 'GET', '/published-posts/' . rawurlencode( $id ) );
	}

	/**
	 * GET /schedules: future scheduled posts, soonest first.
	 *
	 * @param int    $limit  1 to 50.
	 * @param string $cursor Cursor from the previous page, or empty.
	 * @return array|WP_Error
	 */
	public function list_schedules( $limit = 20, $cursor = '' ) {
		$query = array( 'limit' => (int) $limit );
		if ( '' !== $cursor ) {
			$query['cursor'] = $cursor;
		}
		return $this->request( 'GET', '/schedules', null, $query );
	}

	/**
	 * GET /schedules/{id}.
	 *
	 * @param string $id Schedule ID.
	 * @return array|WP_Error
	 */
	public function get_schedule( $id ) {
		return $this->request( 'GET', '/schedules/' . rawurlencode( $id ) );
	}

	/**
	 * PATCH /schedules/{id}.
	 *
	 * @param string $id    Schedule ID.
	 * @param array  $patch scheduledTime and/or a full draft.
	 * @return array|WP_Error
	 */
	public function update_schedule( $id, $patch ) {
		return $this->request( 'PATCH', '/schedules/' . rawurlencode( $id ), array( 'patch' => $patch ) );
	}

	/**
	 * DELETE /schedules/{id}.
	 *
	 * @param string $id Schedule ID.
	 * @return array|WP_Error
	 */
	public function delete_schedule( $id ) {
		return $this->request( 'DELETE', '/schedules/' . rawurlencode( $id ) );
	}

	/**
	 * GET /schedule/slots: the weekly posting times.
	 *
	 * @return array|WP_Error
	 */
	public function list_slots() {
		return $this->request( 'GET', '/schedule/slots' );
	}

	/**
	 * POST /schedule/slots.
	 *
	 * @param array[] $slots Each with hour, minute, day and selectedTargets.
	 * @return array|WP_Error
	 */
	public function create_slots( $slots ) {
		return $this->request( 'POST', '/schedule/slots', array( 'slots' => array_values( $slots ) ) );
	}

	/**
	 * PATCH /schedule/slots/{id}: replace the slot's accounts.
	 *
	 * @param string  $id      Slot ID.
	 * @param array[] $targets Full list of selectedTargets.
	 * @return array|WP_Error
	 */
	public function update_slot( $id, $targets ) {
		return $this->request( 'PATCH', '/schedule/slots/' . rawurlencode( $id ), array( 'patch' => array( 'selectedTargets' => array_values( $targets ) ) ) );
	}

	/**
	 * DELETE /schedules/slots/{id}. The path really is plural "schedules".
	 *
	 * @param string $id Slot ID.
	 * @return array|WP_Error
	 */
	public function delete_slot( $id ) {
		return $this->request( 'DELETE', '/schedules/slots/' . rawurlencode( $id ) );
	}

	/**
	 * POST /schedule/slots/next-available.
	 *
	 * @param string      $platform      Platform.
	 * @param string|null $account_id    Account ID.
	 * @param string|null $subaccount_id Page, channel or location ID.
	 * @return array|WP_Error
	 */
	public function next_slot( $platform, $account_id, $subaccount_id ) {
		return $this->request(
			'POST',
			'/schedule/slots/next-available',
			array(
				'platform'     => $platform,
				'accountId'    => $account_id,
				'subaccountId' => $subaccount_id,
			)
		);
	}

	/**
	 * GET /credits: balance, account email and price.
	 *
	 * @return array|WP_Error
	 */
	public function get_credits() {
		return $this->request( 'GET', '/credits' );
	}

	/**
	 * POST /credits: a Stripe Checkout link. Nothing is charged until checkout is completed.
	 *
	 * @param int $quantity 1,000 to 10,000 credits.
	 * @return array|WP_Error With checkoutUrl.
	 */
	public function buy_credits( $quantity ) {
		return $this->request( 'POST', '/credits', array( 'quantity' => (int) $quantity ) );
	}

	/**
	 * GET /comments: Instagram and Facebook comments, newest first.
	 *
	 * @param array $args limit, cursor, platform (string[]), accountId, parentCommentId, postId, since, until.
	 * @return array|WP_Error
	 */
	public function list_comments( $args = array() ) {
		return $this->request( 'GET', '/comments', null, self::only( $args, array( 'limit', 'cursor', 'platform', 'accountId', 'parentCommentId', 'postId', 'since', 'until' ) ) );
	}

	/**
	 * GET /comments/{id}.
	 *
	 * @param string $id Comment ID.
	 * @return array|WP_Error
	 */
	public function get_comment( $id ) {
		return $this->request( 'GET', '/comments/' . rawurlencode( $id ) );
	}

	/**
	 * POST /comments: comment on a published post, or reply to a top-level comment.
	 *
	 * @param string $post_id   Blotato post ID.
	 * @param string $text      Text.
	 * @param string $parent_id Comment to reply to, or empty.
	 * @return array|WP_Error Comment, status "queued".
	 */
	public function create_comment( $post_id, $text, $parent_id = '' ) {
		$body = array(
			'postId' => $post_id,
			'text'   => $text,
		);
		if ( '' !== $parent_id ) {
			$body['parentCommentId'] = $parent_id;
		}
		return $this->request( 'POST', '/comments', $body );
	}

	/**
	 * GET /conversations: Instagram and Facebook DM threads, most recent first.
	 *
	 * @param array $args limit, cursor, platform, accountId.
	 * @return array|WP_Error
	 */
	public function list_conversations( $args = array() ) {
		return $this->request( 'GET', '/conversations', null, self::only( $args, array( 'limit', 'cursor', 'platform', 'accountId' ) ) );
	}

	/**
	 * GET /conversations/{id}.
	 *
	 * @param string $id Conversation ID.
	 * @return array|WP_Error
	 */
	public function get_conversation( $id ) {
		return $this->request( 'GET', '/conversations/' . rawurlencode( $id ) );
	}

	/**
	 * GET /messages, newest first.
	 *
	 * @param array $args limit, cursor, conversationId, platform (string[]), accountId.
	 * @return array|WP_Error
	 */
	public function list_messages( $args = array() ) {
		return $this->request( 'GET', '/messages', null, self::only( $args, array( 'limit', 'cursor', 'conversationId', 'platform', 'accountId' ) ) );
	}

	/**
	 * GET /messages/{id}.
	 *
	 * @param string $id Message ID.
	 * @return array|WP_Error
	 */
	public function get_message( $id ) {
		return $this->request( 'GET', '/messages/' . rawurlencode( $id ) );
	}

	/**
	 * POST /messages: send a DM to someone who already has a conversation with the account.
	 *
	 * @param array $body accountId, recipientId, text and target.
	 * @return array|WP_Error Message, status "queued".
	 */
	public function send_message( $body ) {
		return $this->request( 'POST', '/messages', $body );
	}

	/**
	 * GET /dm-automations (archived ones aren't listed).
	 *
	 * @param int    $limit  1 to 250.
	 * @param string $cursor Cursor, or empty.
	 * @return array|WP_Error
	 */
	public function list_automations( $limit = 50, $cursor = '' ) {
		return $this->request( 'GET', '/dm-automations', null, self::only( array( 'limit' => (int) $limit, 'cursor' => $cursor ), array( 'limit', 'cursor' ) ) );
	}

	/**
	 * GET /dm-automations/{id}.
	 *
	 * @param string $id Automation ID.
	 * @return array|WP_Error
	 */
	public function get_automation( $id ) {
		return $this->request( 'GET', '/dm-automations/' . rawurlencode( $id ) );
	}

	/**
	 * POST /dm-automations. A draft unless isActive is true.
	 *
	 * @param array $body Automation.
	 * @return array|WP_Error
	 */
	public function create_automation( $body ) {
		return $this->request( 'POST', '/dm-automations', $body );
	}

	/**
	 * PATCH /dm-automations/{id}.
	 *
	 * @param string $id    Automation ID.
	 * @param array  $patch Fields to replace.
	 * @return array|WP_Error
	 */
	public function update_automation( $id, $patch ) {
		return $this->request( 'PATCH', '/dm-automations/' . rawurlencode( $id ), array( 'patch' => $patch ) );
	}

	/**
	 * PATCH /dm-automations/{flowId}/triggers/{triggerId}: turn one trigger on or off.
	 *
	 * @param string $flow_id    Automation ID.
	 * @param string $trigger_id Trigger ID.
	 * @param bool   $active     On or off.
	 * @return array|WP_Error
	 */
	public function set_trigger_active( $flow_id, $trigger_id, $active ) {
		return $this->request( 'PATCH', '/dm-automations/' . rawurlencode( $flow_id ) . '/triggers/' . rawurlencode( $trigger_id ), array( 'patch' => array( 'isActive' => (bool) $active ) ) );
	}

	/**
	 * DELETE /dm-automations/{id}: archive it.
	 *
	 * @param string $id Automation ID.
	 * @return array|WP_Error
	 */
	public function archive_automation( $id ) {
		return $this->request( 'DELETE', '/dm-automations/' . rawurlencode( $id ) );
	}

	/**
	 * GET /dm-automations/{id}/runs.
	 *
	 * @param string $id   Automation ID.
	 * @param array  $args limit, cursor, status (string[]), since.
	 * @return array|WP_Error
	 */
	public function list_automation_runs( $id, $args = array() ) {
		return $this->request( 'GET', '/dm-automations/' . rawurlencode( $id ) . '/runs', null, self::only( $args, array( 'limit', 'cursor', 'status', 'since' ) ) );
	}

	/**
	 * GET /dm-automations/{id}/logs.
	 *
	 * @param string $id   Automation ID.
	 * @param array  $args flowRunId, limit, cursor.
	 * @return array|WP_Error
	 */
	public function list_automation_logs( $id, $args = array() ) {
		return $this->request( 'GET', '/dm-automations/' . rawurlencode( $id ) . '/logs', null, self::only( $args, array( 'flowRunId', 'limit', 'cursor' ) ) );
	}

	/**
	 * GET /dm-automations/{id}/analytics: all-time totals.
	 *
	 * @param string $id Automation ID.
	 * @return array|WP_Error
	 */
	public function get_automation_analytics( $id ) {
		return $this->request( 'GET', '/dm-automations/' . rawurlencode( $id ) . '/analytics' );
	}

	/**
	 * GET /analytics: top performing published posts.
	 *
	 * @param array $args since, until, platform, sortBy, limit.
	 * @return array|WP_Error
	 */
	public function list_top_posts( $args = array() ) {
		return $this->request( 'GET', '/analytics', null, self::only( $args, array( 'since', 'until', 'platform', 'sortBy', 'limit' ) ) );
	}

	/**
	 * GET /analytics/platforms: totals per platform.
	 *
	 * @param array $args since, until, bucket.
	 * @return array|WP_Error
	 */
	public function get_platform_analytics( $args = array() ) {
		return $this->request( 'GET', '/analytics/platforms', null, self::only( $args, array( 'since', 'until', 'bucket' ) ) );
	}

	/**
	 * GET /analytics/summary: published and failed counts and metric totals.
	 *
	 * @param array $args since, until, bucket.
	 * @return array|WP_Error
	 */
	public function get_analytics_summary( $args = array() ) {
		return $this->request( 'GET', '/analytics/summary', null, self::only( $args, array( 'since', 'until', 'bucket' ) ) );
	}

	/**
	 * GET /posts/{id}/analytics: one published post's metrics and history.
	 *
	 * @param string $id Published post ID (not a postSubmissionId).
	 * @return array|WP_Error
	 */
	public function get_post_analytics( $id ) {
		return $this->request( 'GET', '/posts/' . rawurlencode( $id ) . '/analytics' );
	}

	/**
	 * POST /source-resolutions-v3: extract content from a URL or text.
	 *
	 * @param array  $source       sourceType and url or text.
	 * @param string $instructions Optional AI instructions.
	 * @return array|WP_Error With id.
	 */
	public function create_source( $source, $instructions = '' ) {
		$body = array( 'source' => $source );
		if ( '' !== $instructions ) {
			$body['customInstructions'] = $instructions;
		}
		return $this->request( 'POST', '/source-resolutions-v3', $body );
	}

	/**
	 * GET /source-resolutions-v3/{id}.
	 *
	 * @param string $id Source ID.
	 * @return array|WP_Error
	 */
	public function get_source( $id ) {
		return $this->request( 'GET', '/source-resolutions-v3/' . rawurlencode( $id ) );
	}

	/**
	 * GET /videos/templates: Blotato's visual templates.
	 *
	 * @param string $search Text to search for, or empty.
	 * @param string $id     One template ID, or empty.
	 * @return array|WP_Error
	 */
	public function list_visual_templates( $search = '', $id = '' ) {
		return $this->request(
			'GET',
			'/videos/templates',
			null,
			self::only(
				array(
					'fields' => 'id,name,description,inputs',
					'search' => $search,
					'id'     => $id,
				),
				array( 'fields', 'search', 'id' )
			)
		);
	}

	/**
	 * POST /videos/from-templates: create a visual. Uses credits.
	 *
	 * @param array $body templateId, inputs, prompt, title, useBrandKit.
	 * @return array|WP_Error With item.id.
	 */
	public function create_visual( $body ) {
		return $this->request( 'POST', '/videos/from-templates', $body );
	}

	/**
	 * GET /videos/creations/{id}: a visual's status and files.
	 *
	 * @param string $id Visual ID.
	 * @return array|WP_Error
	 */
	public function get_visual( $id ) {
		return $this->request( 'GET', '/videos/creations/' . rawurlencode( $id ) );
	}

	/**
	 * DELETE /videos/{id}.
	 *
	 * @param string $id Visual ID.
	 * @return array|WP_Error
	 */
	public function delete_visual( $id ) {
		return $this->request( 'DELETE', '/videos/' . rawurlencode( $id ) );
	}

	/**
	 * Keep only the given, non-empty arguments.
	 *
	 * @param array    $args    Arguments.
	 * @param string[] $allowed Allowed names.
	 * @return array
	 */
	private static function only( $args, $allowed ) {
		$query = array();
		foreach ( $allowed as $name ) {
			if ( isset( $args[ $name ] ) && '' !== $args[ $name ] && array() !== $args[ $name ] ) {
				$query[ $name ] = $args[ $name ];
			}
		}
		return $query;
	}

	/**
	 * Build a query string. Array values repeat the name, as in status=a&status=b.
	 *
	 * @param array $query Query arguments.
	 * @return string
	 */
	private static function query_string( $query ) {
		$parts = array();
		foreach ( $query as $name => $value ) {
			foreach ( (array) $value as $one ) {
				$parts[] = rawurlencode( (string) $name ) . '=' . rawurlencode( (string) $one );
			}
		}
		return implode( '&', $parts );
	}

	/**
	 * Send a request to the Blotato API.
	 *
	 * @param string     $method HTTP method.
	 * @param string     $path   Path below the v2 base URL.
	 * @param array|null $body   JSON body.
	 * @param array      $query  Query arguments.
	 * @return array|WP_Error
	 */
	private function request( $method, $path, $body = null, $query = array() ) {
		if ( '' === $this->api_key ) {
			return new WP_Error(
				'blotato_as_no_key',
				__( 'No Blotato API key is saved.', 'blotato' ),
				array(
					'status'    => 0,
					'retryable' => false,
				)
			);
		}

		/**
		 * Filters the Blotato API base URL.
		 *
		 * @param string $base_url Base URL, without a trailing slash.
		 */
		$url = untrailingslashit( apply_filters( 'blotato_as_api_base_url', self::BASE_URL ) ) . $path;
		if ( ! empty( $query ) ) {
			$url .= '?' . self::query_string( $query );
		}

		$args = array(
			'method'     => $method,
			'timeout'    => 20,
			'user-agent' => 'BlotatoWordPress/' . BLOTATO_AS_VERSION . ' WordPress',
			'headers'    => array(
				'blotato-api-key'  => $this->api_key,
				'x-blotato-client' => 'wordpress',
				'Accept'           => 'application/json',
			),
		);
		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $body );
		}

		$response = wp_remote_request( $url, $args );

		if ( is_wp_error( $response ) ) {
			return new WP_Error(
				'blotato_as_http',
				sprintf(
					/* translators: %s: error message from the HTTP request. */
					__( 'Could not reach Blotato: %s', 'blotato' ),
					$response->get_error_message()
				),
				array(
					'status'    => 0,
					'retryable' => true,
				)
			);
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( $code >= 200 && $code < 300 ) {
			return is_array( $data ) ? $data : array();
		}

		return new WP_Error(
			'blotato_as_api_' . $code,
			self::error_message( $code, is_array( $data ) ? $data : array() ),
			array(
				'status'    => $code,
				'retryable' => 429 === $code || $code >= 500,
			)
		);
	}

	/**
	 * Build a readable message from an API error response.
	 *
	 * @param int   $code HTTP status code.
	 * @param array $data Decoded response body.
	 * @return string
	 */
	private static function error_message( $code, $data ) {
		if ( 401 === $code ) {
			$message = __( 'Blotato rejected the API key. Check the key in Blotato > Settings.', 'blotato' );
		} elseif ( ! empty( $data['message'] ) && is_string( $data['message'] ) ) {
			$message = $data['message'];
		} else {
			/* translators: %d: HTTP status code. */
			$message = sprintf( __( 'Blotato returned an error (HTTP %d).', 'blotato' ), $code );
		}

		if ( ! empty( $data['action'] ) && is_string( $data['action'] ) ) {
			$message .= ' ' . $data['action'];
		}

		return $message;
	}
}
