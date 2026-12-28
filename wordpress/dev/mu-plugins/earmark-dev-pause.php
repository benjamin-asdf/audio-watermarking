<?php
/**
 * Test shop only: while tests/helpers.php drives the background work step by step, WP-Cron must not
 * get there first. Ends by itself after 15 minutes if a test breaks off.
 */
add_filter(
	'action_scheduler_queue_runner_concurrent_batches',
	static function ( $batches ) {
		return get_transient( 'earmark_dev_pause' ) ? 0 : $batches;
	}
);
