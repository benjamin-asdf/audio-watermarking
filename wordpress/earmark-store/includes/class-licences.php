<?php
/**
 * Licences from earmark: presets and the producer's own ones.
 *
 * @package Earmark_Store
 */

namespace Earmark_Store;

defined( 'ABSPATH' ) || exit;

/**
 * Reads licences from the API, caches them, and describes them in plain words.
 */
class Licences {
	const OPTION = 'earmark_store_licences';

	/**
	 * Latest version of every licence, id => licence. Falls back to the last known list.
	 *
	 * @param bool $refresh Ask earmark even if the list is fresh.
	 */
	public static function all( $refresh = false ) {
		$cache = get_option( self::OPTION, array() );
		if ( ! $refresh && isset( $cache['at'] ) && $cache['at'] > time() - 12 * HOUR_IN_SECONDS ) {
			return $cache['list'];
		}
		try {
			$found = Api::call( 'GET', '/api/licences/presets', null, false );
			$list  = isset( $found['licences'] ) ? $found['licences'] : array();
			if ( '' !== Settings::key() ) {
				$own  = Api::call( 'GET', '/api/me/licences' );
				$list = array_merge( $list, isset( $own['licences'] ) ? $own['licences'] : array() );
			}
		} catch ( Api_Exception $e ) {
			$old = isset( $cache['list'] ) ? $cache['list'] : array();
			if ( $old ) { // Ask again in ten minutes, not on every page.
				update_option( self::OPTION, array( 'at' => time() - 12 * HOUR_IN_SECONDS + 600, 'list' => $old ), false ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing
			}
			return $old;
		}
		$clean = array();
		foreach ( $list as $licence ) {
			$licence = self::clean( $licence );
			if ( $licence ) {
				$clean[ $licence['id'] ] = $licence;
			}
		}
		update_option( self::OPTION, array( 'at' => time(), 'list' => $clean ), false ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing
		return $clean;
	}

	/**
	 * Validates a licence from the API; null if it is unusable.
	 *
	 * @param mixed $in Decoded JSON.
	 */
	private static function clean( $in ) {
		if ( ! is_array( $in ) || empty( $in['id'] ) || ! preg_match( '/^[A-Za-z0-9-]{1,64}$/D', (string) $in['id'] )
			|| empty( $in['version'] ) || empty( $in['document-sha256'] ) || ! preg_match( '/^[0-9a-f]{64}$/D', (string) $in['document-sha256'] ) ) {
			return null;
		}
		$fields = isset( $in['fields'] ) && is_array( $in['fields'] ) ? $in['fields'] : array();
		return array(
			'id'       => (string) $in['id'],
			'version'  => (int) $in['version'],
			'name'     => sanitize_text_field( isset( $in['name'] ) ? $in['name'] : $in['id'] ),
			'kind'     => isset( $in['kind'] ) && 'custom' === $in['kind'] ? 'custom' : 'preset',
			'reviewed' => ! empty( $in['reviewed'] ),
			'fields'   => array(
				'youtube'      => ! empty( $fields['youtube'] ),
				'monetization' => ! empty( $fields['monetization'] ),
				'advertising'  => ! empty( $fields['advertising'] ),
				'credit'       => ! empty( $fields['credit'] ),
				'credit-text'  => isset( $fields['credit-text'] ) ? sanitize_text_field( $fields['credit-text'] ) : '',
				'exclusive'    => ! empty( $fields['exclusive'] ),
				'term-months'  => isset( $fields['term-months'] ) ? absint( $fields['term-months'] ) : 0,
			),
			'type'     => isset( $in['document-type'] ) && 'pdf' === $in['document-type'] ? 'pdf' : 'text',
			'sha256'   => (string) $in['document-sha256'],
		);
	}

	/**
	 * Local copy of the document of exactly this version; the storage name.
	 *
	 * @param array $licence Licence.
	 * @throws Api_Exception If it cannot be fetched or is not the document the licence names.
	 */
	public static function document( array $licence ) {
		$name = 'licences/' . $licence['sha256'] . '.php';
		if ( Storage::exists( $name ) ) {
			return $name;
		}
		$bytes = Api::raw( '/api/licences/' . $licence['id'] . '/versions/' . $licence['version'] . '/document' );
		if ( hash( 'sha256', $bytes ) !== $licence['sha256'] ) {
			throw new Api_Exception( esc_html__( 'The licence document from earmark does not match its checksum.', 'earmark-store' ) );
		}
		$handle = Storage::create( $name );
		if ( ! $handle || strlen( $bytes ) !== fwrite( $handle, $bytes ) ) {
			Storage::delete( $name );
			throw new Api_Exception( esc_html__( 'The private folder cannot be written to.', 'earmark-store' ) );
		}
		fclose( $handle );
		return $name;
	}

	/**
	 * What the licence allows: list of array( allowed, text ).
	 *
	 * @param array $licence Licence.
	 */
	public static function points( array $licence ) {
		$f      = $licence['fields'];
		$points = array(
			array( $f['youtube'], __( 'Use in YouTube videos', 'earmark-store' ) ),
			array( $f['monetization'], __( 'Earn money with the videos', 'earmark-store' ) ),
			array( $f['advertising'], __( 'Use in advertising', 'earmark-store' ) ),
		);
		if ( ! $f['credit'] ) {
			$points[] = array( true, __( 'No credit needed', 'earmark-store' ) );
		} else {
			$points[] = array( null, __( 'You must credit the artist', 'earmark-store' ) );
		}
		if ( $f['term-months'] ) {
			/* translators: %d: number of months */
			$points[] = array( null, sprintf( _n( 'Valid for %d month', 'Valid for %d months', $f['term-months'], 'earmark-store' ), $f['term-months'] ) );
		} else {
			$points[] = array( true, __( 'No time limit', 'earmark-store' ) );
		}
		if ( $f['exclusive'] ) {
			$points[] = array( true, __( 'Exclusive: sold once, then the track leaves the store', 'earmark-store' ) );
		}
		return $points;
	}

	/**
	 * The points as an HTML list.
	 *
	 * @param array $licence Licence.
	 */
	public static function points_html( array $licence ) {
		$html = '<ul class="earmark-points">';
		foreach ( self::points( $licence ) as list( $allowed, $text ) ) {
			$class = null === $allowed ? 'note' : ( $allowed ? 'yes' : 'no' );
			$html .= '<li class="earmark-' . $class . '">'
				. ( false === $allowed ? '<span class="screen-reader-text">' . esc_html__( 'Not allowed:', 'earmark-store' ) . ' </span>' : '' )
				. '<span class="earmark-point">' . esc_html( $text ) . '</span></li>';
		}
		return $html . '</ul>';
	}

	/**
	 * One line for lists: "YouTube, monetisation, no ads, credit, no time limit".
	 *
	 * @param array $licence Licence.
	 */
	public static function line( array $licence ) {
		$f     = $licence['fields'];
		$parts = array(
			$f['youtube'] ? __( 'YouTube', 'earmark-store' ) : __( 'no YouTube', 'earmark-store' ),
			$f['monetization'] ? __( 'monetised videos', 'earmark-store' ) : __( 'no monetised videos', 'earmark-store' ),
			$f['advertising'] ? __( 'advertising', 'earmark-store' ) : __( 'no advertising', 'earmark-store' ),
			$f['credit'] ? __( 'credit required', 'earmark-store' ) : __( 'no credit needed', 'earmark-store' ),
			/* translators: %d: number of months */
			$f['term-months'] ? sprintf( _n( '%d month', '%d months', $f['term-months'], 'earmark-store' ), $f['term-months'] ) : __( 'no time limit', 'earmark-store' ),
		);
		if ( $f['exclusive'] ) {
			$parts[] = __( 'exclusive, sold once', 'earmark-store' );
		}
		return implode( ' · ', $parts );
	}

	/**
	 * Review state in words, '' once the licence is reviewed.
	 *
	 * @param array $licence Licence.
	 */
	public static function review_note( array $licence ) {
		if ( 'custom' === $licence['kind'] ) {
			return __( 'Custom licence, not reviewed by earmark', 'earmark-store' );
		}
		return $licence['reviewed'] ? '' : __( 'Draft text, not yet checked by a lawyer', 'earmark-store' );
	}

	/**
	 * The credit line a buyer has to use, '' if none is required.
	 *
	 * @param array  $licence Licence.
	 * @param string $artist  Artist.
	 * @param string $title   Track title.
	 */
	public static function credit( array $licence, $artist, $title ) {
		if ( ! $licence['fields']['credit'] ) {
			return '';
		}
		$text = $licence['fields']['credit-text'] ? $licence['fields']['credit-text'] : '{artist} – {title}';
		return strtr( $text, array( '{artist}' => $artist, '{title}' => $title ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing
	}
}
