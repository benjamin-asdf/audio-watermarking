<?php
/**
 * Stand-ins for two PHP functions inside the plugin's namespace, to test a full disk. Loaded before
 * the plugin calls them for the first time.
 */

namespace Earmark_Store;

function disk_free_space( $folder ) {
	return isset( $GLOBALS['earmark_free_space'] ) ? $GLOBALS['earmark_free_space'] : \disk_free_space( $folder );
}

function stream_copy_to_stream( $in, $out ) {
	return empty( $GLOBALS['earmark_disk_full'] ) ? \stream_copy_to_stream( $in, $out ) : \stream_copy_to_stream( $in, $out, 100 );
}
