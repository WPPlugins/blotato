<?php
/**
 * Helpers shared by the Blotato admin pages (Posts, Posting times, Account).
 *
 * @package Blotato
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Notices, redirects, times and account labels for the admin pages.
 *
 * Every page reads from the Blotato API when it's shown. Every change is a form
 * posted to admin-post.php that checks a nonce and the capability, then redirects back.
 */
class Blotato_AS_Pages {

	const CAPABILITY = 'manage_options';

	/**
	 * Register the pages below the Blotato menu.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'add_pages' ), 20 );
		Blotato_AS_Posts_Page::init();
		Blotato_AS_Slots_Page::init();
		Blotato_AS_Inbox_Page::init();
		Blotato_AS_Automations_Page::init();
		Blotato_AS_Analytics_Page::init();
		Blotato_AS_Create_Page::init();
		Blotato_AS_Account_Page::init();
	}

	/**
	 * Add the submenu pages, after Settings.
	 */
	public static function add_pages() {
		add_submenu_page( Blotato_AS_Admin::PAGE, __( 'Blotato posts', 'blotato' ), __( 'Posts', 'blotato' ), self::CAPABILITY, Blotato_AS_Posts_Page::PAGE, array( 'Blotato_AS_Posts_Page', 'render' ) );
		add_submenu_page( Blotato_AS_Admin::PAGE, __( 'Blotato posting times', 'blotato' ), __( 'Posting times', 'blotato' ), self::CAPABILITY, Blotato_AS_Slots_Page::PAGE, array( 'Blotato_AS_Slots_Page', 'render' ) );
		add_submenu_page( Blotato_AS_Admin::PAGE, __( 'Blotato inbox', 'blotato' ), __( 'Inbox', 'blotato' ), self::CAPABILITY, Blotato_AS_Inbox_Page::PAGE, array( 'Blotato_AS_Inbox_Page', 'render' ) );
		add_submenu_page( Blotato_AS_Admin::PAGE, __( 'Blotato DM automations', 'blotato' ), __( 'DM automations', 'blotato' ), self::CAPABILITY, Blotato_AS_Automations_Page::PAGE, array( 'Blotato_AS_Automations_Page', 'render' ) );
		add_submenu_page( Blotato_AS_Admin::PAGE, __( 'Blotato analytics', 'blotato' ), __( 'Analytics', 'blotato' ), self::CAPABILITY, Blotato_AS_Analytics_Page::PAGE, array( 'Blotato_AS_Analytics_Page', 'render' ) );
		add_submenu_page( Blotato_AS_Admin::PAGE, __( 'Create with Blotato', 'blotato' ), __( 'Create', 'blotato' ), self::CAPABILITY, Blotato_AS_Create_Page::PAGE, array( 'Blotato_AS_Create_Page', 'render' ) );
		add_submenu_page( Blotato_AS_Admin::PAGE, __( 'Blotato account', 'blotato' ), __( 'Account', 'blotato' ), self::CAPABILITY, Blotato_AS_Account_Page::PAGE, array( 'Blotato_AS_Account_Page', 'render' ) );
	}

	/**
	 * URL of an admin page.
	 *
	 * @param string $page Page slug.
	 * @param array  $args Extra query arguments.
	 * @return string
	 */
	public static function url( $page, $args = array() ) {
		// add_query_arg() doesn't encode values, and cursors can contain "+" and "/".
		return add_query_arg( array_map( 'rawurlencode', array_merge( array( 'page' => $page ), array_map( 'strval', $args ) ) ), admin_url( 'admin.php' ) );
	}

	/**
	 * HTTP status of an API error.
	 *
	 * @param WP_Error $error Error.
	 * @return int
	 */
	public static function status( $error ) {
		$data = $error->get_error_data();
		return is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 0;
	}

	/**
	 * Stop unless the user may use the Blotato pages. Each handler checks its nonce first.
	 */
	public static function check_capability() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'blotato' ), 403 );
		}
	}

	/**
	 * Store a notice for the current user and go to a page.
	 *
	 * @param string $url     Where to go.
	 * @param string $type    success, warning or error.
	 * @param string $message Message.
	 * @param string $link    Optional link shown after the message.
	 * @param string $label   Text of the link.
	 */
	public static function redirect( $url, $type, $message, $link = '', $label = '' ) {
		set_transient(
			'blotato_as_notice_' . get_current_user_id(),
			array(
				'type'    => $type,
				'message' => $message,
				'link'    => $link,
				'label'   => $label,
			),
			MINUTE_IN_SECONDS
		);
		wp_safe_redirect( $url );
		exit;
	}

	/**
	 * Show and clear the current user's notice.
	 */
	public static function render_notice() {
		$key    = 'blotato_as_notice_' . get_current_user_id();
		$notice = get_transient( $key );
		if ( ! is_array( $notice ) || empty( $notice['message'] ) ) {
			return;
		}
		delete_transient( $key );

		$type = in_array( $notice['type'], array( 'success', 'warning', 'error' ), true ) ? $notice['type'] : 'info';
		echo '<div class="notice notice-' . esc_attr( $type ) . ' is-dismissible"><p>' . esc_html( $notice['message'] );
		if ( ! empty( $notice['link'] ) ) {
			echo ' <a href="' . esc_url( $notice['link'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $notice['label'] ) . '</a>';
		}
		echo '</p></div>';
	}

	/**
	 * Show an inline error.
	 *
	 * @param string $message Message.
	 */
	public static function error( $message ) {
		echo '<div class="notice notice-error inline"><p>' . esc_html( $message ) . '</p></div>';
	}

	/**
	 * Show the "connect first" message if there's no key.
	 *
	 * @return bool True if a key is saved.
	 */
	public static function require_key() {
		if ( Blotato_AS_Settings::has_api_key() ) {
			return true;
		}
		echo '<p>';
		printf(
			/* translators: %s: link to the Blotato settings page. */
			esc_html__( 'Connect your Blotato account in %s first.', 'blotato' ),
			'<a href="' . esc_url( Blotato_AS_Admin::page_url() ) . '">' . esc_html__( 'Blotato > Settings', 'blotato' ) . '</a>'
		);
		echo '</p>';
		return false;
	}

	/**
	 * A text field from the request, unslashed and sanitized.
	 *
	 * @param string $name    Field name.
	 * @param string $default Value when missing.
	 * @return string
	 */
	public static function field( $name, $default = '' ) {
		// phpcs:ignore WordPress.Security.NonceVerification -- Read-only page arguments; forms check their nonce before calling this.
		return isset( $_REQUEST[ $name ] ) && is_scalar( $_REQUEST[ $name ] ) ? sanitize_text_field( wp_unslash( $_REQUEST[ $name ] ) ) : $default;
	}

	/**
	 * Format an ISO 8601 time in the site's time zone.
	 *
	 * @param string $iso ISO 8601 time.
	 * @return string
	 */
	public static function time( $iso ) {
		$timestamp = strtotime( (string) $iso );
		if ( ! $timestamp ) {
			return '';
		}
		return wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $timestamp );
	}

	/**
	 * Value for a datetime-local field, in the site's time zone.
	 *
	 * @param string $iso ISO 8601 time.
	 * @return string
	 */
	public static function input_time( $iso ) {
		$timestamp = strtotime( (string) $iso );
		return $timestamp ? wp_date( 'Y-m-d\TH:i', $timestamp ) : '';
	}

	/**
	 * Turn a datetime-local value in the site's time zone into an ISO 8601 UTC time.
	 *
	 * @param string $value Value such as 2026-12-20T09:30.
	 * @return string Empty if it isn't a valid time.
	 */
	public static function iso_from_input( $value ) {
		$date = DateTimeImmutable::createFromFormat( 'Y-m-d\TH:i', (string) $value, wp_timezone() );
		if ( ! $date ) {
			return '';
		}
		return $date->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d\TH:i:s\Z' );
	}

	/**
	 * Label for an account object from the API (schedules and posts).
	 *
	 * @param array|null $account  Account with name, username and subaccountName.
	 * @param string     $platform Platform.
	 * @return string
	 */
	public static function account_label( $account, $platform ) {
		$label = Blotato_AS_Settings::platform_label( $platform );
		if ( ! is_array( $account ) ) {
			return $label . ' ' . __( '(disconnected)', 'blotato' );
		}
		$name = ! empty( $account['name'] ) ? $account['name'] : ( ! empty( $account['username'] ) ? $account['username'] : '' );
		if ( '' !== $name ) {
			$label .= ': ' . $name;
		}
		$sub = ! empty( $account['subaccountName'] ) ? $account['subaccountName'] : ( isset( $account['subaccount'] ) && is_string( $account['subaccount'] ) ? $account['subaccount'] : '' );
		if ( '' !== $sub ) {
			$label .= ' › ' . $sub;
		}
		return $label;
	}

	/**
	 * Shorten text for a table cell.
	 *
	 * @param string $text  Text.
	 * @param int    $words Words to keep.
	 * @return string
	 */
	public static function snippet( $text, $words = 25 ) {
		return wp_trim_words( wp_strip_all_tags( (string) $text ), $words, '…' );
	}

	/**
	 * Show a metrics snapshot as "Views 1,200 · Likes 40".
	 *
	 * @param array|null $snapshot Snapshot with a metrics object.
	 * @return string
	 */
	public static function metrics( $snapshot ) {
		if ( ! is_array( $snapshot ) || empty( $snapshot['metrics'] ) || ! is_array( $snapshot['metrics'] ) ) {
			return '';
		}
		$parts = array();
		foreach ( $snapshot['metrics'] as $name => $value ) {
			if ( ! is_scalar( $value ) || '' === (string) $value ) {
				continue;
			}
			$label   = ucfirst( strtolower( trim( preg_replace( '/([A-Z])/', ' $1', preg_replace( '/Count$/', '', (string) $name ) ) ) ) );
			$parts[] = $label . ' ' . ( is_numeric( $value ) ? number_format_i18n( (float) $value ) : $value );
		}
		return implode( ' · ', $parts );
	}

	/**
	 * Platforms the API can filter by, with display names.
	 *
	 * @return array<string,string>
	 */
	public static function filter_platforms() {
		$platforms = array();
		foreach ( array( 'twitter', 'instagram', 'linkedin', 'facebook', 'tiktok', 'pinterest', 'threads', 'bluesky', 'youtube', 'slack', 'discord', 'googlebusiness' ) as $platform ) {
			$platforms[ $platform ] = Blotato_AS_Settings::platform_label( $platform );
		}
		return $platforms;
	}

	/**
	 * A <select> of platforms, with "All platforms" first.
	 *
	 * @param string $name     Field name.
	 * @param string $selected Selected platform.
	 */
	public static function platform_select( $name, $selected ) {
		echo '<select name="' . esc_attr( $name ) . '"><option value="">' . esc_html__( 'All platforms', 'blotato' ) . '</option>';
		foreach ( self::filter_platforms() as $platform => $label ) {
			echo '<option value="' . esc_attr( $platform ) . '" ' . selected( $selected, $platform, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select>';
	}
}
