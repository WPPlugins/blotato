<?php
/**
 * Stored settings and the list of share destinations.
 *
 * @package Blotato
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads and writes the plugin's options.
 *
 * Options:
 * - blotato_as_api_key       The API key (not autoloaded). Overridden by the BLOTATO_API_KEY constant.
 * - blotato_as_settings      Per post type sharing settings and the image option.
 * - blotato_as_destinations  Destinations fetched from Blotato, keyed by destination key.
 * - blotato_as_account       Plan and status from the last key check, and when destinations were last fetched.
 */
class Blotato_AS_Settings {

	const DEFAULT_TEMPLATE = "{title}\n\n{excerpt}\n\n{url}";

	/**
	 * Platforms a blog post can be shared to, with their display names.
	 *
	 * TikTok and YouTube are left out: they only accept video.
	 *
	 * @return array<string,string>
	 */
	public static function platform_names() {
		return array(
			'twitter'        => 'X',
			'facebook'       => 'Facebook',
			'linkedin'       => 'LinkedIn',
			'instagram'      => 'Instagram',
			'threads'        => 'Threads',
			'bluesky'        => 'Bluesky',
			'pinterest'      => 'Pinterest',
			'slack'          => 'Slack',
			'discord'        => 'Discord',
			'googlebusiness' => 'Google Business Profile',
		);
	}

	/**
	 * Display name of any platform, including the video-only ones.
	 *
	 * @param string $platform Platform.
	 * @return string
	 */
	public static function platform_label( $platform ) {
		$names = self::platform_names() + array(
			'tiktok'   => 'TikTok',
			'youtube'  => 'YouTube',
			'telegram' => 'Telegram',
		);
		return isset( $names[ $platform ] ) ? $names[ $platform ] : ucfirst( (string) $platform );
	}

	/**
	 * Platforms where a post needs an image.
	 *
	 * @return string[]
	 */
	public static function platforms_requiring_image() {
		return array( 'instagram', 'pinterest' );
	}

	/**
	 * The API key, from the BLOTATO_API_KEY constant if defined, else from the database.
	 *
	 * @return string
	 */
	public static function get_api_key() {
		if ( self::key_is_constant() ) {
			return (string) constant( 'BLOTATO_API_KEY' );
		}
		return (string) get_option( 'blotato_as_api_key', '' );
	}

	/**
	 * Whether the key comes from wp-config.php.
	 *
	 * @return bool
	 */
	public static function key_is_constant() {
		return defined( 'BLOTATO_API_KEY' ) && '' !== (string) constant( 'BLOTATO_API_KEY' );
	}

	/**
	 * Whether a key is available.
	 *
	 * @return bool
	 */
	public static function has_api_key() {
		return '' !== self::get_api_key();
	}

	/**
	 * Save the API key.
	 *
	 * @param string $key API key.
	 */
	public static function save_api_key( $key ) {
		update_option( 'blotato_as_api_key', $key, false );
	}

	/**
	 * Remove the saved API key, the destinations and the account details.
	 */
	public static function delete_api_key() {
		delete_option( 'blotato_as_api_key' );
		delete_option( 'blotato_as_destinations' );
		delete_option( 'blotato_as_account' );
	}

	/**
	 * Post types that can be shared: public ones, minus attachments.
	 *
	 * @return WP_Post_Type[]
	 */
	public static function shareable_post_types() {
		$types = get_post_types( array( 'public' => true ), 'objects' );
		unset( $types['attachment'] );
		return $types;
	}

	/**
	 * Default message for a post type.
	 *
	 * @param string $post_type Post type.
	 * @return string
	 */
	public static function default_template( $post_type ) {
		return (string) apply_filters( 'blotato_as_default_template', self::DEFAULT_TEMPLATE, $post_type );
	}

	/**
	 * All settings, merged with the defaults.
	 *
	 * @return array{attach_image:bool,post_types:array}
	 */
	public static function get() {
		$saved    = get_option( 'blotato_as_settings', array() );
		$saved    = is_array( $saved ) ? $saved : array();
		$settings = array(
			'attach_image' => isset( $saved['attach_image'] ) ? (bool) $saved['attach_image'] : true,
			'post_types'   => array(),
		);

		foreach ( array_keys( self::shareable_post_types() ) as $type ) {
			$type_saved = isset( $saved['post_types'][ $type ] ) && is_array( $saved['post_types'][ $type ] ) ? $saved['post_types'][ $type ] : array();

			$settings['post_types'][ $type ] = array(
				'enabled'      => isset( $type_saved['enabled'] ) ? (bool) $type_saved['enabled'] : ( 'post' === $type ),
				'destinations' => isset( $type_saved['destinations'] ) ? array_values( (array) $type_saved['destinations'] ) : array(),
				'template'     => isset( $type_saved['template'] ) && '' !== trim( $type_saved['template'] ) ? $type_saved['template'] : self::default_template( $type ),
			);
		}

		return $settings;
	}

	/**
	 * Save settings. Values must already be sanitized.
	 *
	 * @param array $settings Settings in the shape returned by get().
	 */
	public static function save( $settings ) {
		update_option( 'blotato_as_settings', $settings );
	}

	/**
	 * Settings for one post type, or null if the type isn't shareable.
	 *
	 * @param string $post_type Post type.
	 * @return array|null
	 */
	public static function for_post_type( $post_type ) {
		$settings = self::get();
		return isset( $settings['post_types'][ $post_type ] ) ? $settings['post_types'][ $post_type ] : null;
	}

	/**
	 * Whether automatic sharing is on for a post type.
	 *
	 * @param string $post_type Post type.
	 * @return bool
	 */
	public static function is_enabled_for( $post_type ) {
		$type_settings = self::for_post_type( $post_type );
		return $type_settings && $type_settings['enabled'];
	}

	/**
	 * Post types with automatic sharing on.
	 *
	 * @return string[]
	 */
	public static function enabled_post_types() {
		$enabled = array();
		foreach ( self::get()['post_types'] as $type => $type_settings ) {
			if ( $type_settings['enabled'] ) {
				$enabled[] = $type;
			}
		}
		return $enabled;
	}

	/**
	 * Destinations fetched from Blotato, keyed by destination key.
	 *
	 * Each destination has: key, platform, account_id, sub_id (page, channel, board
	 * or location ID; empty if none) and label.
	 *
	 * @return array<string,array>
	 */
	public static function get_destinations() {
		$destinations = get_option( 'blotato_as_destinations', array() );
		return is_array( $destinations ) ? $destinations : array();
	}

	/**
	 * Keep only keys of destinations that still exist.
	 *
	 * @param mixed $keys Destination keys.
	 * @return string[]
	 */
	public static function filter_destination_keys( $keys ) {
		$known = self::get_destinations();
		$keys  = array_map( 'strval', (array) $keys );
		return array_values( array_unique( array_filter( $keys, static function ( $key ) use ( $known ) {
			return isset( $known[ $key ] );
		} ) ) );
	}

	/**
	 * Account details from the last check.
	 *
	 * @return array
	 */
	public static function get_account() {
		$account = get_option( 'blotato_as_account', array() );
		return is_array( $account ) ? $account : array();
	}

	/**
	 * Check the key with Blotato and store the plan details.
	 *
	 * @param Blotato_AS_API $api Client.
	 * @return true|WP_Error
	 */
	public static function verify_key( Blotato_AS_API $api ) {
		$user = $api->get_user();
		if ( is_wp_error( $user ) ) {
			return $user;
		}

		// Only keep what the settings page shows. The response also contains the API key itself.
		$account                        = self::get_account();
		$account['plan']                = isset( $user['subscriptionPlan'] ) ? sanitize_key( $user['subscriptionPlan'] ) : '';
		$account['subscription_status'] = isset( $user['subscriptionStatus'] ) ? sanitize_key( (string) $user['subscriptionStatus'] ) : '';
		$account['checked_at']          = time();
		update_option( 'blotato_as_account', $account, false );

		return true;
	}

	/**
	 * Fetch accounts from Blotato and rebuild the destination list.
	 *
	 * @param Blotato_AS_API $api Client.
	 * @return array{count:int,unsupported:string[],errors:string[]}|WP_Error
	 */
	public static function refresh_destinations( Blotato_AS_API $api ) {
		$response = $api->get_accounts();
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$names        = self::platform_names();
		$destinations = array();
		$unsupported  = array();
		$other        = array();
		$errors       = array();
		$accounts     = isset( $response['items'] ) && is_array( $response['items'] ) ? $response['items'] : array();

		foreach ( $accounts as $account ) {
			if ( empty( $account['id'] ) || empty( $account['platform'] ) ) {
				continue;
			}

			$platform   = sanitize_key( $account['platform'] );
			$account_id = (string) $account['id'];
			$name       = '';
			if ( ! empty( $account['fullname'] ) ) {
				$name = (string) $account['fullname'];
			} elseif ( ! empty( $account['username'] ) ) {
				$name = (string) $account['username'];
			}

			if ( ! isset( $names[ $platform ] ) ) {
				$unsupported[] = trim( ucfirst( $platform ) . ' ' . $name );
				// Not for sharing, but still usable for posting times.
				$other[] = array(
					'platform'   => $platform,
					'account_id' => sanitize_text_field( $account_id ),
					'label'      => sanitize_text_field( self::platform_label( $platform ) . ( '' !== $name ? ': ' . $name : '' ) ),
				);
				continue;
			}

			$base_label = $names[ $platform ] . ( '' !== $name ? ': ' . $name : '' );

			switch ( $platform ) {
				case 'facebook':
				case 'linkedin':
				case 'slack':
				case 'discord':
				case 'googlebusiness':
					if ( 'linkedin' === $platform ) {
						// A LinkedIn account can post as the person, and to the pages they manage.
						self::add_destination( $destinations, $platform, $account_id, '', $base_label );
					}
					$subs = $api->get_subaccounts( $account_id );
					if ( is_wp_error( $subs ) ) {
						$errors[] = $base_label . ': ' . $subs->get_error_message();
						break;
					}
					foreach ( self::items( $subs ) as $sub ) {
						self::add_destination( $destinations, $platform, $account_id, (string) $sub['id'], $base_label . ' › ' . ( isset( $sub['name'] ) ? $sub['name'] : $sub['id'] ) );
					}
					break;

				case 'pinterest':
					$boards = $api->get_pinterest_boards( $account_id );
					if ( is_wp_error( $boards ) ) {
						$errors[] = $base_label . ': ' . $boards->get_error_message();
						break;
					}
					foreach ( self::items( $boards ) as $board ) {
						self::add_destination( $destinations, $platform, $account_id, (string) $board['id'], $base_label . ' › ' . ( isset( $board['name'] ) ? $board['name'] : $board['id'] ) );
					}
					break;

				default:
					self::add_destination( $destinations, $platform, $account_id, '', $base_label );
			}
		}

		update_option( 'blotato_as_destinations', $destinations, false );

		$account                   = self::get_account();
		$account['refreshed_at']   = time();
		$account['unsupported']    = array_map( 'sanitize_text_field', $unsupported );
		$account['other_accounts'] = $other;
		update_option( 'blotato_as_account', $account, false );

		return array(
			'count'       => count( $destinations ),
			'unsupported' => $unsupported,
			'errors'      => $errors,
		);
	}

	/**
	 * Items with an ID from a list response.
	 *
	 * @param array $response Decoded response.
	 * @return array[]
	 */
	private static function items( $response ) {
		$items = isset( $response['items'] ) && is_array( $response['items'] ) ? $response['items'] : array();
		return array_filter( $items, static function ( $item ) {
			return is_array( $item ) && ! empty( $item['id'] );
		} );
	}

	/**
	 * Add one destination to the list.
	 *
	 * @param array  $destinations List to add to.
	 * @param string $platform     Platform.
	 * @param string $account_id   Blotato account ID.
	 * @param string $sub_id       Page, channel, board or location ID, or empty.
	 * @param string $label        Display label.
	 */
	private static function add_destination( &$destinations, $platform, $account_id, $sub_id, $label ) {
		$key = $platform . ':' . $account_id . ( '' !== $sub_id ? ':' . $sub_id : '' );
		$key = preg_replace( '/[^A-Za-z0-9_:.\-]/', '', $key );

		$destinations[ $key ] = array(
			'key'        => $key,
			'platform'   => $platform,
			'account_id' => sanitize_text_field( $account_id ),
			'sub_id'     => sanitize_text_field( $sub_id ),
			'label'      => sanitize_text_field( $label ),
		);
	}
}
