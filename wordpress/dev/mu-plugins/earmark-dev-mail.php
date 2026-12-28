<?php
/**
 * Test shop only: keeps outgoing mail in the database instead of sending it.
 */
add_filter(
	'pre_wp_mail',
	static function ( $short_circuit, $mail ) {
		$box   = get_option( 'earmark_dev_mail', array() );
		$box[] = array(
			'to'      => $mail['to'],
			'subject' => $mail['subject'],
			'message' => $mail['message'],
		);
		update_option( 'earmark_dev_mail', $box, false );
		return true;
	},
	10,
	2
);
