<?php
/**
 * Per-post sharing log, stored in post meta.
 *
 * @package Blotato
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Each post keeps a list of entries in the _blotato_as_log meta field.
 *
 * Entries with a destination key hold that destination's latest state. Entries
 * without one are general notes, such as a skipped share or an image problem.
 *
 * Entry fields: time, destination, label, status, message, submission_id, url, attempts.
 * Status is one of: queued, submitted, published, failed, retrying, skipped, notice.
 */
class Blotato_AS_Log {

	const META_KEY = '_blotato_as_log';

	/**
	 * All entries for a post, oldest first.
	 *
	 * @param int $post_id Post ID.
	 * @return array[]
	 */
	public static function get( $post_id ) {
		$log = get_post_meta( $post_id, self::META_KEY, true );
		return is_array( $log ) ? $log : array();
	}

	/**
	 * Add a general note.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $status  Status.
	 * @param string $message Message.
	 */
	public static function note( $post_id, $status, $message ) {
		$log   = self::get( $post_id );
		$log[] = array(
			'time'        => time(),
			'destination' => '',
			'label'       => '',
			'status'      => $status,
			'message'     => $message,
		);
		update_post_meta( $post_id, self::META_KEY, $log );
	}

	/**
	 * Create or update the entry for a destination.
	 *
	 * @param int    $post_id     Post ID.
	 * @param array  $destination Destination.
	 * @param array  $fields      Fields to set.
	 */
	public static function set( $post_id, $destination, $fields ) {
		$log   = self::get( $post_id );
		$index = self::find( $log, 'destination', $destination['key'] );
		$entry = null === $index ? array(
			'destination' => $destination['key'],
			'label'       => $destination['label'],
		) : $log[ $index ];

		$entry         = array_merge( $entry, $fields );
		$entry['time'] = time();

		if ( null === $index ) {
			$log[] = $entry;
		} else {
			$log[ $index ] = $entry;
		}
		update_post_meta( $post_id, self::META_KEY, $log );
	}

	/**
	 * Update the entry that holds a submission ID.
	 *
	 * @param int    $post_id       Post ID.
	 * @param string $submission_id Blotato post submission ID.
	 * @param array  $fields        Fields to set.
	 * @return bool Whether an entry was found.
	 */
	public static function set_by_submission( $post_id, $submission_id, $fields ) {
		$log   = self::get( $post_id );
		$index = self::find( $log, 'submission_id', $submission_id );
		if ( null === $index ) {
			return false;
		}
		$log[ $index ]         = array_merge( $log[ $index ], $fields );
		$log[ $index ]['time'] = time();
		update_post_meta( $post_id, self::META_KEY, $log );
		return true;
	}

	/**
	 * Index of the first entry whose field equals a value.
	 *
	 * @param array[] $log   Entries.
	 * @param string  $field Field name.
	 * @param string  $value Value.
	 * @return int|null
	 */
	private static function find( $log, $field, $value ) {
		foreach ( $log as $index => $entry ) {
			if ( isset( $entry[ $field ] ) && '' !== $value && $entry[ $field ] === $value ) {
				return $index;
			}
		}
		return null;
	}

	/**
	 * Display name for a status.
	 *
	 * @param string $status Status.
	 * @return string
	 */
	public static function status_label( $status ) {
		$labels = array(
			'queued'    => __( 'Queued', 'blotato' ),
			'submitted' => __( 'Sent to Blotato', 'blotato' ),
			'scheduled' => __( 'Scheduled in Blotato', 'blotato' ),
			'published' => __( 'Published', 'blotato' ),
			'failed'    => __( 'Failed', 'blotato' ),
			'retrying'  => __( 'Retrying', 'blotato' ),
			'skipped'   => __( 'Skipped', 'blotato' ),
			'notice'    => __( 'Note', 'blotato' ),
		);
		return isset( $labels[ $status ] ) ? $labels[ $status ] : $status;
	}
}
