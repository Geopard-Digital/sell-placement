<?php
/**
 * The wall list: which images are on the public wall, written to a file so that wall-image.php can serve
 * them without loading WordPress or opening a database connection.
 *
 * Every wall tile is its own request. When each one booted WordPress, a page of tiles opened dozens of
 * database connections at once and, on shared hosting, the ones over the limit failed ("Error establishing a
 * database connection"), so random tiles stayed empty. wall-image.php only reads this file.
 *
 * The file is uploads/sell-placement/wall-list.php: an exit line, then JSON. Requested over HTTP it shows
 * nothing, and the folder's .htaccess refuses it anyway. It is rebuilt:
 *   - at the end of any request that changed a placement (spl_update_placement, deleting a placement or a
 *     placement image), so declining, suspending or refunding takes an image off the wall at once;
 *   - every five minutes by WP-Cron, as a safety net;
 *   - when the wall is shown and the file is missing.
 * The rule for "on the wall" is spl_wall_is_visible(), the same one the wall and images.php use.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'SPL_WALL_LIST_FILE', 'wall-list.php' );
define( 'SPL_WALL_LIST_HEADER', "<?php exit; ?>\n" );

/** Absolute path of the list file. */
function spl_wall_list_path() {
	$up = wp_upload_dir( null, false );
	return trailingslashit( $up['basedir'] ) . 'sell-placement/' . SPL_WALL_LIST_FILE;
}

/**
 * wall-image.php finds the list at wp-content/uploads/sell-placement/, relative to the plugin. On a site whose
 * uploads folder is somewhere else the wall keeps the old ?spl_image= links, which work everywhere.
 */
function spl_wall_list_reachable() {
	static $ok = null;
	if ( $ok === null ) {
		$expected = realpath( SPL_DIR . '../../uploads/sell-placement' );
		$actual   = realpath( dirname( spl_wall_list_path() ) );
		$ok       = $expected && $actual && $expected === $actual;
	}
	return $ok;
}

/** Writes the list from the database. One query, then the files of each attachment. */
function spl_wall_list_rebuild() {
	global $wpdb;
	spl_ensure_upload_dir();
	$rows   = $wpdb->get_results( 'SELECT id, attachment_id FROM ' . spl_table() . " WHERE status = 'approved' AND consent = 1 AND gallery_consent = 1 AND attachment_id > 0" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	$images = array();
	foreach ( (array) $rows as $row ) {
		$att  = (int) $row->attachment_id;
		$path = get_attached_file( $att );
		// The attachment must belong to this placement, as in spl_wall_is_public_attachment().
		if ( ! $path || (int) get_post_meta( $att, SPL_ATTACHMENT_META, true ) !== (int) $row->id ) {
			continue;
		}
		$files = array();
		foreach ( spl_image_files( $att ) as $file ) {
			$type = wp_check_filetype( $file );
			if ( strpos( (string) $type['type'], 'image/' ) === 0 ) {
				$files[ $file ] = $type['type'];
			}
		}
		if ( $files ) {
			$images[ $att ] = array(
				'dir'   => dirname( (string) ( realpath( $path ) ?: $path ) ),
				'files' => $files,
			);
		}
	}

	$target = spl_wall_list_path();
	$tmp    = $target . '.' . wp_generate_password( 8, false ) . '.tmp';
	$json   = wp_json_encode( array( 'built' => time(), 'images' => (object) $images ), JSON_UNESCAPED_SLASHES );
	// Written beside the target and renamed over it, so a request never reads half a file.
	if ( $json === false || file_put_contents( $tmp, SPL_WALL_LIST_HEADER . $json, LOCK_EX ) === false ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		@unlink( $tmp ); // phpcs:ignore
		return false;
	}
	@chmod( $tmp, 0644 ); // phpcs:ignore
	if ( ! @rename( $tmp, $target ) ) { // phpcs:ignore
		@unlink( $tmp ); // phpcs:ignore
		return false;
	}
	return count( $images );
}

/** Asks for one rebuild at the end of this request, however many placements it changed. */
function spl_wall_list_changed() {
	static $queued = false;
	if ( ! $queued ) {
		$queued = true;
		add_action( 'shutdown', 'spl_wall_list_rebuild', 1 );
	}
}

/** Builds the list when it does not exist yet (fresh install, update, deleted by hand). */
function spl_wall_list_ensure() {
	if ( ! file_exists( spl_wall_list_path() ) ) {
		spl_wall_list_rebuild();
	}
}

/* A placement image deleted by any route. */
add_action( 'delete_attachment', function ( $att_id ) {
	if ( spl_is_placement_attachment( $att_id ) ) {
		spl_wall_list_changed();
	}
} );

/* ------------------------------------------------------------------------
 * Every five minutes, as a safety net.
 * ---------------------------------------------------------------------- */

add_filter( 'cron_schedules', function ( $schedules ) {
	if ( ! isset( $schedules['spl_five_minutes'] ) ) {
		$schedules['spl_five_minutes'] = array(
			'interval' => 5 * MINUTE_IN_SECONDS,
			'display'  => 'Every five minutes (Sell Placement wall list)',
		);
	}
	return $schedules;
} );

add_action( 'spl_wall_list_cron', 'spl_wall_list_rebuild' );

add_action( 'init', function () {
	if ( ! wp_next_scheduled( 'spl_wall_list_cron' ) ) {
		wp_schedule_event( time() + MINUTE_IN_SECONDS, 'spl_five_minutes', 'spl_wall_list_cron' );
	}
} );
