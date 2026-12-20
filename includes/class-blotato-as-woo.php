<?php
/**
 * WooCommerce: product tags, and sharing on price, stock, review, coupon and sales events.
 *
 * @package Blotato
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Loaded only when WooCommerce is active.
 *
 * New products are shared by the normal publish flow (the "product" post type);
 * this class only gives them product tags.
 *
 * Low stock is found the same way. 5-star reviews, new coupons and sales
 * milestones have their own hooks. Every event goes through schedule() and
 * share_event().
 *
 * Price drops and restocks are found by noting a product's price and stock
 * status before it's saved, and comparing them at the end of the request. The
 * comparison waits because WooCommerce writes some values after save(), such as
 * the price of a scheduled sale. Changes to variations count towards the parent
 * product, so a variable product gets one share, not one per variation.
 *
 * Options and meta:
 * - blotato_as_woo                    Per event settings and the cooldown.
 * - _blotato_as_woo_pending_{event}   A change waiting to be shared: item, old price and time.
 * - _blotato_as_woo_change_{event}    The change that was last shared, for its message and retries.
 * - _blotato_as_woo_shared_{event}    When the event was last shared, for the cooldown.
 * - _blotato_as_woo_milestone         Highest sales milestone already noted.
 * - blotato_as_woo_recent             Times of recent automatic shares, for the daily limit.
 * - blotato_as_woo_queue              Products waiting to be shared by hand.
 *
 * Shares chosen by hand ("Share to social") go through a queue that one job
 * empties a minute at a time, to stay under Blotato's limit of 30 posts a minute.
 */
class Blotato_AS_Woo {

	const OPTION     = 'blotato_as_woo';
	const HOOK_EVENT = 'blotato_as_woo_share';
	const DELAY      = 60;

	const DEFAULT_PRODUCT_TEMPLATE = "{name}\n\n{price}\n\n{url}";
	const DEFAULT_COOLDOWN_HOURS   = 24;
	const DEFAULT_DAILY_LIMIT      = 10;

	const HOOK_QUEUE       = 'blotato_as_woo_queue';
	const QUEUE            = 'blotato_as_woo_queue';
	const QUEUE_NEXT       = 'blotato_as_woo_queue_next';
	const RECENT           = 'blotato_as_woo_recent';
	const POSTS_PER_MINUTE = 25;
	const BULK             = 'blotato_as_share';

	const DEFAULT_MILESTONES = array( 10, 50, 100, 500, 1000 );

	/**
	 * Units sold before this request's order was counted, keyed by product ID.
	 *
	 * @var array<int,int>
	 */
	private static $sales_before = array();

	/**
	 * State of each saved item before this request changed it, keyed by ID.
	 *
	 * @var array<int,array>
	 */
	private static $before = array();

	/**
	 * Whether a product CSV import is running.
	 *
	 * @var bool
	 */
	private static $importing = false;

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'woocommerce_before_product_object_save', array( __CLASS__, 'remember' ) );
		// Orders change the stock in the database before saving the product.
		add_action( 'woocommerce_product_before_set_stock', array( __CLASS__, 'remember' ) );
		add_action( 'woocommerce_variation_before_set_stock', array( __CLASS__, 'remember' ) );

		add_action( 'comment_post', array( __CLASS__, 'on_review' ), 20 );
		add_action( 'comment_unapproved_to_approved', array( __CLASS__, 'on_review_approved' ) );
		add_action( 'comment_spam_to_approved', array( __CLASS__, 'on_review_approved' ) );
		add_action( 'transition_post_status', array( __CLASS__, 'on_coupon' ), 10, 3 );
		// Before WooCommerce counts an order's sales, and after it writes the new total.
		foreach ( array( 'completed', 'processing', 'on-hold' ) as $status ) {
			add_action( 'woocommerce_order_status_' . $status, array( __CLASS__, 'remember_sales' ), 1 );
		}
		add_action( 'woocommerce_updated_product_sales', array( __CLASS__, 'on_sales' ) );

		add_filter( 'blotato_as_skip_reason', array( __CLASS__, 'limit_new_product' ), 10, 2 );
		add_filter( 'blotato_as_share_url', array( __CLASS__, 'share_url' ), 10, 2 );
		add_filter( 'blotato_as_event_label', array( __CLASS__, 'event_label' ), 10, 2 );
		add_action( 'shutdown', array( __CLASS__, 'detect' ) );
		add_action( self::HOOK_EVENT, array( __CLASS__, 'share_event' ), 10, 2 );
		add_action( 'woocommerce_product_import_before_process_item', array( __CLASS__, 'mark_importing' ) );

		add_filter( 'blotato_as_skip_share', array( __CLASS__, 'skip_share' ), 10, 2 );
		add_filter( 'blotato_as_default_template', array( __CLASS__, 'default_template' ), 10, 2 );
		add_filter( 'blotato_as_template_tags', array( __CLASS__, 'template_tags' ), 10, 3 );
		add_filter( 'blotato_as_event_template', array( __CLASS__, 'event_template' ), 10, 2 );

		add_action( self::HOOK_QUEUE, array( __CLASS__, 'run_queue' ) );
		add_action( 'admin_init', array( __CLASS__, 'recover' ) );
		if ( wp_doing_cron() ) {
			add_action( 'wp_loaded', array( __CLASS__, 'recover' ) );
		}

		add_filter( 'bulk_actions-edit-product', array( __CLASS__, 'bulk_actions' ) );
		add_filter( 'handle_bulk_actions-edit-product', array( __CLASS__, 'handle_bulk' ), 10, 3 );
		add_filter( 'post_row_actions', array( __CLASS__, 'row_actions' ), 10, 2 );
		add_action( 'admin_post_blotato_as_woo_share_one', array( __CLASS__, 'handle_one' ) );
		add_action( 'admin_notices', array( __CLASS__, 'render_share_notice' ) );

		add_action( 'blotato_as_sharing_fields', array( __CLASS__, 'render_settings' ) );
		add_action( 'blotato_as_save_sharing', array( __CLASS__, 'save_settings' ) );
	}

	/**
	 * The events handled here. All are off until the store owner turns them on.
	 *
	 * "cooldown" events aren't shared again for the same product for a while.
	 *
	 * @return array<string,array{name:string,label:string,template:string,help:string,cooldown:bool}>
	 */
	public static function events() {
		$product_tags = __( 'Tags: {name} {price} {sale_price} {url} {site_name} {hashtags}.', 'blotato' );
		$current      = $product_tags . ' ' . __( '{price} is the current price. {sale_price} is filled only while the product is on sale.', 'blotato' );

		return array(
			'sale'          => array(
				'name'     => __( 'Sales and price drops', 'blotato' ),
				'label'    => __( 'Price drop', 'blotato' ),
				'template' => __( "{name} is now {sale_price} (was {price})\n\n{url}", 'blotato' ),
				'help'     => $product_tags . ' ' . __( '{price} is the old price and {sale_price} is the new one.', 'blotato' ),
				'cooldown' => true,
			),
			'back_in_stock' => array(
				'name'     => __( 'Back in stock', 'blotato' ),
				'label'    => __( 'Back in stock', 'blotato' ),
				'template' => __( "Back in stock: {name}\n\n{price}\n\n{url}", 'blotato' ),
				'help'     => $current,
				'cooldown' => true,
			),
			'low_stock'     => array(
				'name'     => __( 'Low stock', 'blotato' ),
				'label'    => __( 'Low stock', 'blotato' ),
				'template' => __( "Only a few left: {name}\n\n{price}\n\n{url}", 'blotato' ),
				'help'     => $current . ' ' . __( 'Uses the low stock threshold set in WooCommerce.', 'blotato' ),
				'cooldown' => true,
			),
			'review'        => array(
				'name'     => __( '5-star reviews', 'blotato' ),
				'label'    => __( '5-star review', 'blotato' ),
				'template' => __( "★★★★★ {name}\n\n“{review}” {reviewer}\n\n{url}", 'blotato' ),
				'help'     => __( 'Tags: {name} {review} {reviewer} {url} {site_name} {hashtags}. The reviewer is shown as initials.', 'blotato' ),
				'cooldown' => true,
			),
			'coupon'        => array(
				'name'     => __( 'New coupons', 'blotato' ),
				'label'    => __( 'New coupon', 'blotato' ),
				'template' => __( "{discount} with code {code}\n\n{url}", 'blotato' ),
				'help'     => __( 'Tags: {code} {discount} {expires} {url} {site_name}. {url} is your shop page. Coupons limited to certain emails, single-use, expired or used up are never shared.', 'blotato' ),
				'cooldown' => false,
			),
			'milestone'     => array(
				'name'     => __( 'Bestseller milestones', 'blotato' ),
				'label'    => __( 'Bestseller', 'blotato' ),
				'template' => __( "{milestone}+ sold: {name}\n\n{url}", 'blotato' ),
				'help'     => __( 'Tags: {milestone} {name} {price} {url} {site_name} {hashtags}. This shows your sales figures publicly.', 'blotato' ),
				'cooldown' => false,
			),
		);
	}

	/**
	 * Display name of an event, for the log.
	 *
	 * @param string $label Label so far.
	 * @param string $event Event.
	 * @return string
	 */
	public static function event_label( $label, $event ) {
		$events = self::events();
		return isset( $events[ $event ] ) ? $events[ $event ]['label'] : $label;
	}

	/**
	 * Settings, merged with the defaults.
	 *
	 * @return array{cooldown_hours:int,daily_limit:int,milestones:int[],events:array}
	 */
	public static function settings() {
		$saved    = get_option( self::OPTION, array() );
		$saved    = is_array( $saved ) ? $saved : array();
		$settings = array(
			'cooldown_hours' => isset( $saved['cooldown_hours'] ) ? max( 0, (int) $saved['cooldown_hours'] ) : self::DEFAULT_COOLDOWN_HOURS,
			'daily_limit'    => isset( $saved['daily_limit'] ) ? max( 0, (int) $saved['daily_limit'] ) : self::DEFAULT_DAILY_LIMIT,
			'milestones'     => ! empty( $saved['milestones'] ) ? array_values( (array) $saved['milestones'] ) : self::DEFAULT_MILESTONES,
			'events'         => array(),
		);

		foreach ( self::events() as $event => $info ) {
			$event_saved = isset( $saved['events'][ $event ] ) && is_array( $saved['events'][ $event ] ) ? $saved['events'][ $event ] : array();

			$settings['events'][ $event ] = array(
				'enabled'      => ! empty( $event_saved['enabled'] ),
				'destinations' => isset( $event_saved['destinations'] ) ? array_values( (array) $event_saved['destinations'] ) : array(),
				'template'     => isset( $event_saved['template'] ) && '' !== trim( $event_saved['template'] ) ? $event_saved['template'] : $info['template'],
			);
		}

		return $settings;
	}

	/**
	 * Stop sharing while a product CSV import runs, so an import doesn't flood the accounts.
	 */
	public static function mark_importing() {
		self::$importing = true;
	}

	/**
	 * Don't share imported products or products hidden from the shop.
	 *
	 * @param bool    $skip Whether to skip.
	 * @param WP_Post $post Post.
	 * @return bool
	 */
	public static function skip_share( $skip, $post ) {
		if ( $skip || 'product' !== $post->post_type ) {
			return $skip;
		}
		$product = wc_get_product( $post->ID );
		return self::$importing || ( $product && 'hidden' === $product->get_catalog_visibility() );
	}

	/**
	 * Note a published product's price and stock status before it changes.
	 *
	 * @param WC_Product $product Product or variation about to be saved.
	 */
	public static function remember( $product ) {
		$id = $product->get_id();
		if ( ! $id || isset( self::$before[ $id ] ) || self::$importing ) {
			return;
		}

		if ( 'publish' !== get_post_status( $id ) ) {
			return;
		}
		$parent_id = (int) wp_get_post_parent_id( $id );
		if ( $parent_id && 'publish' !== get_post_status( $parent_id ) ) {
			return;
		}

		self::$before[ $id ] = array(
			// A variable product's price is a range; its variations are compared instead.
			'price'     => $product->is_type( 'variable' ) ? 0.0 : self::stored_price( $id ),
			// For a variation, the product is back in stock only if all of it was out.
			'out'       => self::is_out( $parent_id ? $parent_id : $id ),
			// Low stock is about this item alone.
			'low'       => self::is_out( $id ) || self::is_low( $id ),
			'parent_id' => $parent_id,
		);
	}

	/**
	 * Compare saved products with how they were, and schedule shares for what changed.
	 */
	public static function detect() {
		$before       = self::$before;
		self::$before = array();

		foreach ( $before as $id => $was ) {
			if ( 'publish' !== get_post_status( $id ) ) {
				continue;
			}

			$product_id = $was['parent_id'] ? $was['parent_id'] : $id;
			$price      = self::stored_price( $id );

			if ( $price > 0 && $price < $was['price'] ) {
				self::schedule( $product_id, 'sale', array( 'item_id' => $id, 'old_price' => $was['price'] ) );
			}
			if ( $was['out'] && ! self::is_out( $id ) ) {
				self::schedule( $product_id, 'back_in_stock', array( 'item_id' => $id ) );
			}
			if ( ! $was['low'] && self::is_low( $id ) ) {
				self::schedule( $product_id, 'low_stock', array( 'item_id' => $id ) );
			}
		}
	}

	/**
	 * The price in the database. Product objects can't be used here: during a save,
	 * WooCommerce's object cache can already hold the new values.
	 *
	 * @param int $id Product or variation ID.
	 * @return float
	 */
	private static function stored_price( $id ) {
		return (float) get_post_meta( $id, '_price', true );
	}

	/**
	 * Whether the database says a product or variation is out of stock.
	 *
	 * @param int $id Product or variation ID.
	 * @return bool
	 */
	private static function is_out( $id ) {
		return 'outofstock' === get_post_meta( $id, '_stock_status', true );
	}

	/**
	 * Whether the database says a product's stock is at or under its low stock threshold, but not gone.
	 *
	 * @param int $id Product or variation ID.
	 * @return bool
	 */
	private static function is_low( $id ) {
		if ( 'yes' !== get_post_meta( $id, '_manage_stock', true ) || self::is_out( $id ) ) {
			return false;
		}
		$threshold = get_post_meta( $id, '_low_stock_amount', true );
		$parent_id = (int) wp_get_post_parent_id( $id );
		if ( '' === $threshold && $parent_id ) {
			$threshold = get_post_meta( $parent_id, '_low_stock_amount', true );
		}
		if ( '' === $threshold ) {
			$threshold = get_option( 'woocommerce_notify_low_stock_amount', 2 );
		}
		$stock = (float) get_post_meta( $id, '_stock', true );
		return $stock > 0 && $stock <= (float) $threshold;
	}

	/**
	 * A review was posted.
	 *
	 * @param int $comment_id Comment ID.
	 */
	public static function on_review( $comment_id ) {
		$comment = get_comment( $comment_id );
		if ( $comment && self::is_five_star( $comment ) ) {
			self::schedule( (int) $comment->comment_post_ID, 'review', array( 'comment_id' => (int) $comment->comment_ID ) );
		}
	}

	/**
	 * A held review was approved.
	 *
	 * @param WP_Comment $comment Comment.
	 */
	public static function on_review_approved( $comment ) {
		self::on_review( $comment->comment_ID );
	}

	/**
	 * Whether a comment is an approved 5-star product review that hasn't been shared.
	 *
	 * @param WP_Comment $comment Comment.
	 * @return bool
	 */
	private static function is_five_star( $comment ) {
		return '1' === (string) $comment->comment_approved
			&& 'product' === get_post_type( $comment->comment_post_ID )
			&& 5 === (int) get_comment_meta( $comment->comment_ID, 'rating', true )
			&& ! get_comment_meta( $comment->comment_ID, '_blotato_as_shared', true );
	}

	/**
	 * A reviewer's name as initials, such as "J. D.".
	 *
	 * @param string $name Name.
	 * @return string
	 */
	public static function initials( $name ) {
		$name     = preg_replace( '/@.*/', '', (string) $name ); // Never show an email address.
		$initials = array();
		foreach ( preg_split( '/[\s._-]+/u', $name, -1, PREG_SPLIT_NO_EMPTY ) as $word ) {
			$initials[] = mb_strtoupper( mb_substr( $word, 0, 1 ) ) . '.';
		}
		return implode( ' ', array_slice( $initials, 0, 3 ) );
	}

	/**
	 * A coupon was published for the first time.
	 *
	 * @param string  $new_status New status.
	 * @param string  $old_status Old status.
	 * @param WP_Post $post       Post.
	 */
	public static function on_coupon( $new_status, $old_status, $post ) {
		if ( 'shop_coupon' !== $post->post_type || 'publish' !== $new_status || 'publish' === $old_status
			|| ( defined( 'WP_IMPORTING' ) && WP_IMPORTING ) ) {
			return;
		}
		// The coupon's limits are saved after it's published, so they're checked when the job runs.
		self::schedule( (int) $post->ID, 'coupon', array() );
	}

	/**
	 * Whether anyone can use a coupon, so its code can be posted publicly.
	 *
	 * @param int $id Coupon ID.
	 * @return bool
	 */
	private static function is_public_coupon( $id ) {
		$coupon  = new WC_Coupon( $id );
		$expires = $coupon->get_date_expires();
		$limit   = (int) $coupon->get_usage_limit();

		return 'publish' === get_post_status( $id )
			&& '' === get_post( $id )->post_password
			&& ! $coupon->get_email_restrictions()
			&& ( ! $expires || $expires->getTimestamp() > time() )
			// A single-use code is meant for one person.
			&& 1 !== $limit
			&& ( ! $limit || $coupon->get_usage_count() < $limit )
			&& ( (float) $coupon->get_amount() > 0 || $coupon->get_free_shipping() );
	}

	/**
	 * Note units sold before an order is counted.
	 *
	 * @param int $order_id Order ID.
	 */
	public static function remember_sales( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}
		foreach ( $order->get_items() as $item ) {
			$id = $item->get_product_id();
			if ( $id && ! isset( self::$sales_before[ $id ] ) ) {
				self::$sales_before[ $id ] = (int) get_post_meta( $id, 'total_sales', true );
			}
		}
	}

	/**
	 * A product's sales total changed: share if it passed a milestone.
	 *
	 * @param int $product_id Product ID.
	 */
	public static function on_sales( $product_id ) {
		if ( ! isset( self::$sales_before[ $product_id ] ) ) {
			return;
		}
		$before = self::$sales_before[ $product_id ];
		$after  = (int) get_post_meta( $product_id, 'total_sales', true );

		$passed = 0;
		foreach ( self::settings()['milestones'] as $milestone ) {
			if ( $before < $milestone && $after >= $milestone ) {
				$passed = max( $passed, (int) $milestone );
			}
		}
		// Cancelled and repeated orders can cross a milestone twice.
		if ( $passed > (int) get_post_meta( $product_id, '_blotato_as_woo_milestone', true ) ) {
			update_post_meta( $product_id, '_blotato_as_woo_milestone', $passed );
			self::schedule( (int) $product_id, 'milestone', array( 'milestone' => $passed ) );
		}
	}

	/**
	 * Schedule an event's share, if the event is set up.
	 *
	 * Changes made within the delay, such as to several variations, make one share.
	 *
	 * @param int    $id    Product or coupon ID.
	 * @param string $event Event.
	 * @param array  $data  What changed.
	 */
	private static function schedule( $id, $event, $data ) {
		$settings = self::settings()['events'][ $event ];
		if ( ! $settings['enabled'] || empty( $settings['destinations'] ) || ! Blotato_AS_Settings::has_api_key() || self::opted_out( $id ) ) {
			return;
		}

		$args = array( (int) $id, $event );
		if ( wp_next_scheduled( self::HOOK_EVENT, $args ) ) {
			return;
		}

		$data['time'] = time();
		update_post_meta( $id, '_blotato_as_woo_pending_' . $event, $data );
		wp_schedule_single_event( time() + self::DELAY, self::HOOK_EVENT, $args );
	}

	/**
	 * Whether sharing was unticked in the product's Blotato box.
	 *
	 * @param int $product_id Product ID.
	 * @return bool
	 */
	private static function opted_out( $product_id ) {
		return '0' === get_post_meta( $product_id, Blotato_AS_Sharer::META_ENABLED, true );
	}

	/**
	 * Whether what happened is still true when the job runs.
	 *
	 * @param int    $id    Product or coupon ID.
	 * @param string $event Event.
	 * @param array  $data  What changed.
	 * @return bool
	 */
	private static function still_holds( $id, $event, $data ) {
		if ( 'coupon' === $event ) {
			// A coupon is announced once.
			return ! get_post_meta( $id, '_blotato_as_woo_shared_coupon', true ) && self::is_public_coupon( $id );
		}

		$product = wc_get_product( $id );
		if ( ! $product || 'hidden' === $product->get_catalog_visibility() || self::opted_out( $id ) ) {
			return false;
		}

		switch ( $event ) {
			case 'sale':
				$price = self::stored_price( $data['item_id'] );
				return $price > 0 && $price < $data['old_price'];
			case 'back_in_stock':
				return 'publish' === get_post_status( $data['item_id'] ) && ! self::is_out( $data['item_id'] );
			case 'low_stock':
				return self::is_low( $data['item_id'] );
			case 'review':
				$comment = get_comment( $data['comment_id'] );
				return $comment && self::is_five_star( $comment );
		}
		return true;
	}

	/**
	 * Count an automatic share against the daily limit.
	 *
	 * @return bool False if the limit is used up.
	 */
	private static function take_daily_slot() {
		$limit  = self::settings()['daily_limit'];
		$recent = array_filter(
			(array) get_option( self::RECENT, array() ),
			static function ( $time ) {
				return $time > time() - DAY_IN_SECONDS;
			}
		);
		if ( $limit && count( $recent ) >= $limit ) {
			return false;
		}
		$recent[] = time();
		update_option( self::RECENT, array_values( $recent ), false );
		return true;
	}

	/**
	 * The log message for a share stopped by the daily limit.
	 *
	 * @param string $label What would have been shared.
	 * @return string
	 */
	private static function limit_message( $label ) {
		/* translators: 1: event name, 2: number of shares. */
		return sprintf( __( '%1$s: not shared, because the daily limit of %2$d automatic shares was reached.', 'blotato' ), $label, self::settings()['daily_limit'] );
	}

	/**
	 * New products count against the daily limit too.
	 *
	 * @param string  $reason Why not to share, or empty.
	 * @param WP_Post $post   Post.
	 * @return string
	 */
	public static function limit_new_product( $reason, $post ) {
		if ( '' !== $reason || 'product' !== $post->post_type || self::take_daily_slot() ) {
			return $reason;
		}
		return self::limit_message( __( 'New product', 'blotato' ) );
	}

	/**
	 * Background job: share an event, if it still holds and isn't limited.
	 *
	 * @param int    $id    Product or coupon ID.
	 * @param string $event Event.
	 */
	public static function share_event( $id, $event ) {
		$events = self::events();
		$key    = '_blotato_as_woo_pending_' . $event;
		$data   = get_post_meta( $id, $key, true );

		// Deleting the pending mark claims the change, so it's handled once.
		if ( ! isset( $events[ $event ] ) || ! is_array( $data ) || ! delete_post_meta( $id, $key ) ) {
			return;
		}

		$post     = get_post( $id );
		$settings = self::settings();
		if ( ! $post || 'publish' !== $post->post_status || '' !== $post->post_password
			|| ! $settings['events'][ $event ]['enabled'] || ! self::still_holds( $id, $event, $data ) ) {
			return;
		}

		$destinations = array();
		$all          = Blotato_AS_Settings::get_destinations();
		foreach ( Blotato_AS_Settings::filter_destination_keys( $settings['events'][ $event ]['destinations'] ) as $destination_key ) {
			$destinations[] = $all[ $destination_key ];
		}
		if ( empty( $destinations ) ) {
			return;
		}

		$last = (int) get_post_meta( $id, '_blotato_as_woo_shared_' . $event, true );
		if ( $events[ $event ]['cooldown'] && $last && time() - $last < $settings['cooldown_hours'] * HOUR_IN_SECONDS ) {
			/* translators: %s: event name, such as "Back in stock". */
			Blotato_AS_Log::note( $id, 'skipped', sprintf( __( '%s: not shared again, because it was shared recently.', 'blotato' ), $events[ $event ]['label'] ) );
			return;
		}
		if ( ! self::take_daily_slot() ) {
			Blotato_AS_Log::note( $id, 'skipped', self::limit_message( $events[ $event ]['label'] ) );
			return;
		}

		update_post_meta( $id, '_blotato_as_woo_shared_' . $event, time() );
		update_post_meta( $id, '_blotato_as_woo_change_' . $event, $data );
		if ( 'review' === $event ) {
			update_comment_meta( $data['comment_id'], '_blotato_as_shared', time() );
		}
		Blotato_AS_Sharer::send( $post, $destinations, $event );
	}

	/**
	 * Schedule jobs again for changes and queued shares whose job WordPress lost.
	 */
	public static function recover() {
		foreach ( array_keys( self::events() ) as $event ) {
			$key = '_blotato_as_woo_pending_' . $event;
			$ids = get_posts(
				array(
					'post_type'      => array( 'product', 'shop_coupon' ),
					'post_status'    => 'any',
					'meta_key'       => $key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Exists only on products waiting to be shared.
					'fields'         => 'ids',
					'posts_per_page' => 50,
				)
			);
			foreach ( $ids as $id ) {
				$args   = array( (int) $id, $event );
				$change = get_post_meta( $id, $key, true );
				$age    = time() - ( is_array( $change ) && isset( $change['time'] ) ? (int) $change['time'] : 0 );
				if ( $age < self::DELAY + MINUTE_IN_SECONDS || wp_next_scheduled( self::HOOK_EVENT, $args ) ) {
					continue;
				}
				if ( $age > DAY_IN_SECONDS ) {
					delete_post_meta( $id, $key );
					Blotato_AS_Log::note( $id, 'failed', __( 'Not shared: WordPress did not run the sharing job within a day.', 'blotato' ) );
					continue;
				}
				wp_schedule_single_event( time(), self::HOOK_EVENT, $args );
			}
		}

		if ( get_option( self::QUEUE ) ) {
			self::schedule_queue();
		}
	}

	/**
	 * Add products to the queue of shares chosen by hand.
	 *
	 * @param int[] $ids Product IDs.
	 * @return array{queued:int,skipped:int} Counts. Unpublished, protected, hidden and uneditable products are skipped.
	 */
	public static function queue( $ids ) {
		$queue  = array_map( 'intval', (array) get_option( self::QUEUE, array() ) );
		$queued = 0;

		foreach ( array_map( 'intval', (array) $ids ) as $id ) {
			$post    = get_post( $id );
			$product = $post && 'product' === $post->post_type ? wc_get_product( $id ) : null;
			if ( ! $product || 'publish' !== $post->post_status || '' !== $post->post_password
				|| 'hidden' === $product->get_catalog_visibility() || ! current_user_can( 'edit_post', $id ) ) {
				continue;
			}
			$queue[] = $id;
			++$queued;
		}

		if ( $queued ) {
			update_option( self::QUEUE, array_values( array_unique( $queue ) ), false );
			self::schedule_queue();
		}
		return array(
			'queued'  => $queued,
			'skipped' => count( (array) $ids ) - $queued,
		);
	}

	/**
	 * Schedule the queue job, no sooner than a minute after its last run.
	 */
	private static function schedule_queue() {
		if ( ! wp_next_scheduled( self::HOOK_QUEUE ) ) {
			wp_schedule_single_event( max( time(), (int) get_option( self::QUEUE_NEXT, 0 ) ), self::HOOK_QUEUE );
		}
	}

	/**
	 * Background job: share queued products until this minute's posts are used up.
	 */
	public static function run_queue() {
		if ( time() < (int) get_option( self::QUEUE_NEXT, 0 ) ) {
			self::schedule_queue();
			return;
		}
		update_option( self::QUEUE_NEXT, time() + MINUTE_IN_SECONDS, false );

		$queue = (array) get_option( self::QUEUE, array() );
		$used  = 0;
		while ( $queue ) {
			$post         = get_post( $queue[0] );
			$destinations = $post && 'publish' === $post->post_status ? Blotato_AS_Sharer::destinations_for( $post ) : array();
			if ( $used && $used + count( $destinations ) > self::POSTS_PER_MINUTE ) {
				break;
			}

			// Take it off the queue before sending, so it can't be sent twice.
			array_shift( $queue );
			update_option( self::QUEUE, $queue, false );

			if ( $destinations ) {
				$used += count( $destinations );
				Blotato_AS_Sharer::send( $post, $destinations, 'manual' );
			}
		}

		if ( $queue ) {
			self::schedule_queue();
		}
	}

	/**
	 * Whether the current user may share products by hand.
	 *
	 * @return bool
	 */
	private static function can_share() {
		return current_user_can( 'manage_woocommerce' ) && Blotato_AS_Settings::has_api_key();
	}

	/**
	 * Add "Share to social" to the products list's bulk actions.
	 *
	 * @param array $actions Actions.
	 * @return array
	 */
	public static function bulk_actions( $actions ) {
		if ( self::can_share() ) {
			$actions[ self::BULK ] = __( 'Share to social', 'blotato' );
		}
		return $actions;
	}

	/**
	 * Run the bulk action. WordPress has checked the bulk action nonce.
	 *
	 * @param string $redirect URL to return to.
	 * @param string $action   Chosen action.
	 * @param int[]  $ids      Product IDs.
	 * @return string
	 */
	public static function handle_bulk( $redirect, $action, $ids ) {
		if ( self::BULK !== $action || ! self::can_share() ) {
			return $redirect;
		}
		return self::queue_and_report( $ids, $redirect );
	}

	/**
	 * Add "Share to social" under each published product in the list.
	 *
	 * @param array   $actions Links.
	 * @param WP_Post $post    Post.
	 * @return array
	 */
	public static function row_actions( $actions, $post ) {
		if ( 'product' === $post->post_type && 'publish' === $post->post_status && self::can_share() && current_user_can( 'edit_post', $post->ID ) ) {
			$url = wp_nonce_url( admin_url( 'admin-post.php?action=blotato_as_woo_share_one&product=' . $post->ID ), 'blotato_as_woo_share_' . $post->ID );

			$actions['blotato_share'] = '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Share to social', 'blotato' ) . '</a>';
		}
		return $actions;
	}

	/**
	 * Share one product from its row link.
	 */
	public static function handle_one() {
		$id = isset( $_GET['product'] ) ? absint( $_GET['product'] ) : 0;
		check_admin_referer( 'blotato_as_woo_share_' . $id );
		if ( ! self::can_share() ) {
			wp_die( esc_html__( 'You are not allowed to share products.', 'blotato' ), 403 );
		}
		$back = wp_get_referer();
		wp_safe_redirect( self::queue_and_report( array( $id ), $back ? $back : admin_url( 'edit.php?post_type=product' ) ) );
		exit;
	}

	/**
	 * Queue products and keep a notice for the next screen.
	 *
	 * @param int[]  $ids      Product IDs.
	 * @param string $redirect URL to return to.
	 * @return string The URL.
	 */
	private static function queue_and_report( $ids, $redirect ) {
		$type = Blotato_AS_Settings::for_post_type( 'product' );
		if ( empty( $type['destinations'] ) ) {
			$notice = array( 'warning', __( 'Nothing was shared. Choose accounts for Products in Blotato > Settings first.', 'blotato' ) );
		} else {
			$result = self::queue( $ids );
			/* translators: %d: number of products. */
			$message = sprintf( _n( '%d product queued for sharing.', '%d products queued for sharing.', $result['queued'], 'blotato' ), $result['queued'] );
			if ( $result['skipped'] ) {
				/* translators: %d: number of products. */
				$message .= ' ' . sprintf( __( 'Skipped %d that are unpublished, password protected or hidden.', 'blotato' ), $result['skipped'] );
			}
			$notice = array( $result['queued'] ? 'success' : 'warning', $message );
		}
		set_transient( 'blotato_as_woo_notice_' . get_current_user_id(), $notice, MINUTE_IN_SECONDS );
		return $redirect;
	}

	/**
	 * Show the result of a share chosen by hand.
	 */
	public static function render_share_notice() {
		$key    = 'blotato_as_woo_notice_' . get_current_user_id();
		$notice = get_transient( $key );
		if ( ! is_array( $notice ) ) {
			return;
		}
		delete_transient( $key );
		printf( '<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>', esc_attr( $notice[0] ), esc_html( $notice[1] ) );
	}

	/**
	 * Default message for new products.
	 *
	 * @param string $template  Default template.
	 * @param string $post_type Post type.
	 * @return string
	 */
	public static function default_template( $template, $post_type ) {
		return 'product' === $post_type ? self::DEFAULT_PRODUCT_TEMPLATE : $template;
	}

	/**
	 * Message template for an event.
	 *
	 * @param string $template Template.
	 * @param string $event    Event.
	 * @return string
	 */
	public static function event_template( $template, $event ) {
		if ( 'manual' === $event ) {
			$type = Blotato_AS_Settings::for_post_type( 'product' );
			return $type ? $type['template'] : self::DEFAULT_PRODUCT_TEMPLATE;
		}
		$settings = self::settings()['events'];
		return isset( $settings[ $event ] ) ? $settings[ $event ]['template'] : $template;
	}

	/**
	 * Add the product and coupon tags, and use product tags for {hashtags}.
	 *
	 * @param array   $tags  Tag => value.
	 * @param WP_Post $post  Post.
	 * @param string  $event Event, or empty for a new product.
	 * @return array
	 */
	public static function template_tags( $tags, $post, $event ) {
		if ( 'shop_coupon' === $post->post_type ) {
			return self::coupon_tags( $tags, $post );
		}
		$product = 'product' === $post->post_type ? wc_get_product( $post->ID ) : null;
		if ( ! $product ) {
			return $tags;
		}

		$item       = $product;
		$price      = '';
		$sale_price = '';

		if ( 'sale' === $event ) {
			$change = get_post_meta( $post->ID, '_blotato_as_woo_change_sale', true );
			$item   = is_array( $change ) ? wc_get_product( $change['item_id'] ) : null;
			if ( $item ) {
				$old        = $item->is_on_sale() ? $item->get_regular_price() : $change['old_price'];
				$price      = self::money( $item, $old );
				$sale_price = self::money( $item, $item->get_price() );
			}
		} elseif ( $product->is_type( 'variable' ) ) {
			$min = $product->get_variation_price( 'min' );
			$max = $product->get_variation_price( 'max' );
			if ( '' !== (string) $min ) {
				$price = self::money( $product, $min );
				if ( $min !== $max ) {
					/* translators: %s: lowest price of a product with several prices. */
					$price = sprintf( __( 'From %s', 'blotato' ), $price );
				}
				$sale_price = $product->is_on_sale() ? $price : '';
			}
		} elseif ( '' !== (string) $product->get_price() ) {
			$price      = self::money( $product, $product->get_price() );
			$sale_price = $product->is_on_sale() ? $price : '';
		}

		$tags['{name}']       = $tags['{title}'];
		$tags['{price}']      = $price;
		$tags['{sale_price}'] = $sale_price;

		$hashtags = array();
		$terms    = get_the_terms( $post, 'product_tag' );
		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			$tag = preg_replace( '/[^\p{L}\p{N}_]+/u', '', html_entity_decode( $term->name, ENT_QUOTES, 'UTF-8' ) );
			if ( '' !== $tag ) {
				$hashtags[] = '#' . $tag;
			}
		}
		$tags['{hashtags}'] = implode( ' ', array_slice( array_unique( $hashtags ), 0, 5 ) );

		$change = $event ? get_post_meta( $post->ID, '_blotato_as_woo_change_' . $event, true ) : null;
		if ( 'milestone' === $event && is_array( $change ) ) {
			$tags['{milestone}'] = number_format_i18n( $change['milestone'] );
		}
		if ( 'review' === $event && is_array( $change ) ) {
			$comment  = get_comment( $change['comment_id'] );
			$author   = $comment ? trim( $comment->comment_author ) : '';
			$initials = self::initials( $author );
			$text     = $comment ? html_entity_decode( wp_strip_all_tags( $comment->comment_content ), ENT_QUOTES, 'UTF-8' ) : '';
			// The reviewer may have signed the review with their name.
			if ( '' !== $author ) {
				$text = str_ireplace( $author, $initials, $text );
			}
			$tags['{review}']   = wp_trim_words( $text, 30, '…' );
			$tags['{reviewer}'] = $initials;
			$tags['{author}']   = '';
		}

		return $tags;
	}

	/**
	 * Tags for a coupon. Its description is a private note, so it's never used.
	 *
	 * @param array   $tags Tag => value.
	 * @param WP_Post $post Coupon.
	 * @return array
	 */
	private static function coupon_tags( $tags, $post ) {
		$coupon  = new WC_Coupon( $post->ID );
		$amount  = (float) $coupon->get_amount();
		$expires = $coupon->get_date_expires();

		if ( $amount <= 0 ) {
			$discount = __( 'Free shipping', 'blotato' );
		} else {
			$off = 'percent' === $coupon->get_discount_type()
				? wc_format_localized_decimal( $amount ) . '%'
				: trim( html_entity_decode( wp_strip_all_tags( wc_price( $amount ) ), ENT_QUOTES, 'UTF-8' ) );
			/* translators: %s: discount, such as 10% or $5.00. */
			$discount = sprintf( __( '%s off', 'blotato' ), $off );
		}

		$tags['{code}']     = mb_strtoupper( $coupon->get_code() );
		$tags['{discount}'] = $discount;
		$tags['{expires}']  = $expires ? wp_date( get_option( 'date_format' ), $expires->getTimestamp() ) : '';
		$tags['{title}']    = $tags['{code}'];
		$tags['{excerpt}']  = '';
		$tags['{author}']   = '';
		$tags['{url}']      = self::share_url( $tags['{url}'], $post );
		return $tags;
	}

	/**
	 * Coupons have no page of their own, so link to the shop.
	 *
	 * @param string  $url  Link so far.
	 * @param WP_Post $post Post.
	 * @return string
	 */
	public static function share_url( $url, $post ) {
		if ( 'shop_coupon' !== $post->post_type ) {
			return $url;
		}
		$shop = (int) wc_get_page_id( 'shop' );
		return $shop > 0 ? (string) get_permalink( $shop ) : home_url( '/' );
	}

	/**
	 * A price as shoppers see it, in plain text.
	 *
	 * @param WC_Product   $product Product.
	 * @param string|float $amount  Stored price.
	 * @return string
	 */
	private static function money( $product, $amount ) {
		if ( '' === (string) $amount ) {
			return '';
		}
		$shown = wc_get_price_to_display( $product, array( 'price' => (float) $amount ) );
		return trim( str_replace( "\xc2\xa0", ' ', html_entity_decode( wp_strip_all_tags( wc_price( $shown ) ), ENT_QUOTES, 'UTF-8' ) ) );
	}

	/**
	 * The event settings, inside the "What to share" form.
	 *
	 * @param array[] $destinations Destinations.
	 */
	public static function render_settings( $destinations ) {
		$settings = self::settings();
		foreach ( self::events() as $event => $info ) {
			$values = $settings['events'][ $event ];
			?>
			<div class="blotato-as-post-type">
				<h3><?php echo esc_html( $info['name'] ); ?></h3>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Automatic sharing', 'blotato' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="blotato_as_woo[<?php echo esc_attr( $event ); ?>][enabled]" value="1" <?php checked( $values['enabled'] ); ?> />
								<?php echo esc_html( $info['name'] ); ?>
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
											<input type="checkbox" name="blotato_as_woo[<?php echo esc_attr( $event ); ?>][destinations][]" value="<?php echo esc_attr( $key ); ?>" <?php checked( in_array( $key, $values['destinations'], true ) ); ?> />
											<?php echo esc_html( $destination['label'] ); ?>
										</label><br />
									<?php endforeach; ?>
								</fieldset>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="blotato-as-woo-<?php echo esc_attr( $event ); ?>"><?php esc_html_e( 'Message', 'blotato' ); ?></label></th>
						<td>
							<textarea id="blotato-as-woo-<?php echo esc_attr( $event ); ?>" name="blotato_as_woo[<?php echo esc_attr( $event ); ?>][template]" rows="5" class="large-text"><?php echo esc_textarea( $values['template'] ); ?></textarea>
							<p class="description"><?php echo esc_html( $info['help'] ); ?></p>
						</td>
					</tr>
				</table>
			</div>
			<?php
		}
		?>
		<p>
			<label for="blotato-as-woo-milestones"><?php esc_html_e( 'Bestseller milestones (units sold, separated by commas):', 'blotato' ); ?></label>
			<input type="text" id="blotato-as-woo-milestones" name="blotato_as_woo_milestones" class="regular-text" value="<?php echo esc_attr( implode( ', ', $settings['milestones'] ) ); ?>" />
		</p>
		<p>
			<label for="blotato-as-woo-cooldown"><?php esc_html_e( 'Wait before sharing the same product again for the same reason (hours):', 'blotato' ); ?></label>
			<input type="number" min="0" id="blotato-as-woo-cooldown" name="blotato_as_woo_cooldown" class="small-text" value="<?php echo esc_attr( $settings['cooldown_hours'] ); ?>" />
		</p>
		<p>
			<label for="blotato-as-woo-limit"><?php esc_html_e( 'Most automatic shares of new products and store events in 24 hours (0 for no limit):', 'blotato' ); ?></label>
			<input type="number" min="0" id="blotato-as-woo-limit" name="blotato_as_woo_limit" class="small-text" value="<?php echo esc_attr( $settings['daily_limit'] ); ?>" />
		</p>
		<?php
	}

	/**
	 * Save the event settings. The caller has checked the nonce and capability.
	 */
	public static function save_settings() {
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		$settings = array(
			'cooldown_hours' => isset( $_POST['blotato_as_woo_cooldown'] ) ? absint( wp_unslash( $_POST['blotato_as_woo_cooldown'] ) ) : self::DEFAULT_COOLDOWN_HOURS,
			'daily_limit'    => isset( $_POST['blotato_as_woo_limit'] ) ? absint( wp_unslash( $_POST['blotato_as_woo_limit'] ) ) : self::DEFAULT_DAILY_LIMIT,
			'milestones'     => isset( $_POST['blotato_as_woo_milestones'] ) ? array_values( array_unique( array_filter( array_map( 'absint', explode( ',', sanitize_text_field( wp_unslash( $_POST['blotato_as_woo_milestones'] ) ) ) ) ) ) ) : array(),
			'events'         => array(),
		);

		foreach ( array_keys( self::events() ) as $event ) {
			$keys     = isset( $_POST['blotato_as_woo'][ $event ]['destinations'] ) ? array_map( 'sanitize_text_field', wp_unslash( (array) $_POST['blotato_as_woo'][ $event ]['destinations'] ) ) : array();
			$template = isset( $_POST['blotato_as_woo'][ $event ]['template'] ) ? sanitize_textarea_field( wp_unslash( $_POST['blotato_as_woo'][ $event ]['template'] ) ) : '';

			$settings['events'][ $event ] = array(
				'enabled'      => isset( $_POST['blotato_as_woo'][ $event ]['enabled'] ),
				'destinations' => Blotato_AS_Settings::filter_destination_keys( $keys ),
				'template'     => $template,
			);
		}
		// phpcs:enable

		update_option( self::OPTION, $settings );
	}
}
