<?php
/**
 * Serves one image of the public wall: wall-image.php?i=ATTACHMENT_ID&f=FILE
 *
 * Runs without WordPress and without the database. It reads the wall list that includes/wall-list.php keeps
 * up to date, and sends the file only when that attachment and file name are on it. The path comes from the
 * list, never from the request. Anything else is a 404. Links for holders, staff and emails still use
 * ?spl_image= (includes/images.php), which needs WordPress to check them.
 */

// phpcs:disable -- standalone file: WordPress functions are not loaded here.

function spl_wall_image_404() {
	http_response_code( 404 );
	header( 'Content-Type: text/plain; charset=utf-8' );
	header( 'Cache-Control: no-store' );
	header( 'X-Robots-Tag: noindex, nofollow' );
	echo 'Image not found.';
	exit;
}

$id   = isset( $_GET['i'] ) ? (string) $_GET['i'] : '';
$file = isset( $_GET['f'] ) ? (string) $_GET['f'] : '';
if ( ! preg_match( '/^[1-9][0-9]{0,19}$/', $id ) || $file === '' || strlen( $file ) > 255 || basename( $file ) !== $file ) {
	spl_wall_image_404();
}

$raw = @file_get_contents( __DIR__ . '/../../uploads/sell-placement/wall-list.php' );
if ( $raw === false ) {
	spl_wall_image_404();
}
$nl   = strpos( $raw, "\n" );
$list = $nl === false ? null : json_decode( substr( $raw, $nl + 1 ), true );
if ( ! isset( $list['images'][ $id ]['files'][ $file ], $list['images'][ $id ]['dir'] ) ) {
	spl_wall_image_404();
}

$type = (string) $list['images'][ $id ]['files'][ $file ];
$path = $list['images'][ $id ]['dir'] . '/' . $file;
if ( strpos( $type, 'image/' ) !== 0 || ! is_file( $path ) ) {
	spl_wall_image_404();
}

while ( ob_get_level() > 0 && @ob_end_clean() ) {
}
// The same headers as the ?spl_image= endpoint.
header( 'Content-Type: ' . $type );
header( 'X-Content-Type-Options: nosniff' );
header( 'Content-Length: ' . filesize( $path ) );
header( 'Cache-Control: private, max-age=3600' );
header( 'X-Robots-Tag: noindex, nofollow' );
header( 'Referrer-Policy: no-referrer' );
readfile( $path );
exit;
