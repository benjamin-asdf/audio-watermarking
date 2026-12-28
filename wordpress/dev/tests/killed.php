<?php
/**
 * One background run that the host kills in the middle of the upload or the download.
 * usage: wp eval-file killed.php track|sale <id> upload|download
 */
list( $kind, $id, $when ) = $args;
add_action(
	'http_api_curl',
	static function ( $curl, $request, $url ) use ( $when ) {
		if ( preg_match( 'upload' === $when ? '#/jobs\?#' : '#/files/marked$#', $url ) ) {
			posix_kill( getmypid(), SIGKILL );
		}
	},
	1,
	3
);
$class = 'sale' === $kind ? 'Earmark_Store\Sale_Marking' : 'Earmark_Store\Track_Marking';
$class::run( (int) $id );
