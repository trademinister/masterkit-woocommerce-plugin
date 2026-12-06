<?php
/**
 * Receipt tape as on a thermal printer: the width follows the Kasa separator line, long lines are wrapped by
 * words (the header centered, the body with the line's indent); SVG drawing of the tape.
 *
 * Drawing parameters: character width 7.2, line height 16, padding 16, QR size 132, jagged edges.
 *
 * @package MasterKasa
 */

namespace MasterKasa\Receipts;

defined( 'ABSPATH' ) || exit;

/**
 * Tape.
 */
final class Tape {

	/** Kasa separator. */
	const SEPARATOR = '/^\s*[-=_*]{8,}\s*$/u';
	/** Tape width without a separator. */
	const DEFAULT_COLS = 42;
	/** Minimum width. */
	const MIN_COLS = 24;
	/** Character width, px. */
	const CHAR_W = 7.2;
	/** Line height, px. */
	const LINE_H = 16;
	/** Padding, px. */
	const PAD = 16;
	/** QR size, px. */
	const QR_SIZE = 132;
	/** Paper. */
	const PAPER = '#FFFBF2';
	/** Paper edge. */
	const PAPER_EDGE = '#E8E1CF';
	/** Ink. */
	const INK = '#1E2235';

	/**
	 * Line length in characters.
	 *
	 * @param string $s Row.
	 * @return int
	 */
	private static function len( $s ) {
		return mb_strlen( $s, 'UTF-8' );
	}

	/**
	 * Wraps by words; a word longer than the line is cut.
	 *
	 * @param string $text  Text.
	 * @param int    $width Width.
	 * @return string[]
	 */
	public static function wrap_words( $text, $width ) {
		$out  = array();
		$line = '';
		foreach ( preg_split( '/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY ) as $word ) {
			while ( self::len( $word ) > $width ) {
				if ( '' !== $line ) {
					$out[] = $line;
					$line  = '';
				}
				$out[] = mb_substr( $word, 0, $width, 'UTF-8' );
				$word  = mb_substr( $word, $width, null, 'UTF-8' );
			}
			if ( '' === $word ) {
				continue;
			}
			if ( '' === $line ) {
				$line = $word;
			} elseif ( self::len( $line ) + 1 + self::len( $word ) <= $width ) {
				$line .= ' ' . $word;
			} else {
				$out[] = $line;
				$line  = $word;
			}
		}
		if ( '' !== $line ) {
			$out[] = $line;
		}
		return $out;
	}

	/**
	 * Layout.
	 *
	 * @param string $text Tape from Kasa.
	 * @return array{lines:string[],cols:int}
	 */
	public static function layout( $text ) {
		$raw     = array_map(
			static function ( $l ) {
				return rtrim( $l );
			},
			explode( "\n", str_replace( "\r", '', (string) $text ) )
		);
		$seps    = array();
		$longest = 0;
		$first   = -1;
		foreach ( $raw as $i => $l ) {
			$longest = max( $longest, self::len( $l ) );
			if ( preg_match( self::SEPARATOR, $l ) ) {
				$seps[] = self::len( $l );
				if ( -1 === $first ) {
					$first = $i;
				}
			}
		}
		$cols  = max( self::MIN_COLS, $seps ? max( $seps ) : min( self::DEFAULT_COLS, $longest ) );
		$lines = array();
		foreach ( $raw as $i => $line ) {
			if ( self::len( $line ) <= $cols ) {
				$lines[] = $line;
				continue;
			}
			$header = -1 !== $first && $i < $first;
			preg_match( '/^\s*/u', $line, $m );
			$lead   = $m[0];
			$indent = $header || self::len( $lead ) > $cols / 2 ? '' : $lead;
			foreach ( self::wrap_words( trim( $line ), $cols - self::len( $indent ) ) as $piece ) {
				$lines[] = $header ? str_repeat( ' ', (int) max( 0, floor( ( $cols - self::len( $piece ) ) / 2 ) ) ) . $piece : $indent . $piece;
			}
		}
		return array(
			'lines' => $lines,
			'cols'  => $cols,
		);
	}

	/**
	 * SVG of the tape: jagged edges, monospace text, QR at the bottom (a place for the image from REST).
	 *
	 * @param string $text     Tape.
	 * @param bool   $with_qr  Leave a place for the QR.
	 * @param string $qr_label Label under the QR.
	 * @return string SVG (escaped).
	 */
	public static function svg( $text, $with_qr, $qr_label ) {
		$t      = self::layout( $text );
		$width  = (int) ceil( $t['cols'] * self::CHAR_W + 2 * self::PAD );
		$body   = count( $t['lines'] ) * self::LINE_H;
		$qr_h   = $with_qr ? self::QR_SIZE + 28 : 0;
		$height = (int) ( self::PAD * 2 + $body + $qr_h + 12 );
		$teeth  = '';
		for ( $x = 0; $x < $width; $x += 10 ) {
			$teeth .= 'L' . ( $x + 5 ) . ' 6 L' . ( $x + 10 ) . ' 0 ';
		}
		$bottom = '';
		for ( $x = $width; $x > 0; $x -= 10 ) {
			$bottom .= 'L' . ( $x - 5 ) . ' ' . ( $height - 6 ) . ' L' . ( $x - 10 ) . ' ' . $height . ' ';
		}
		$path = 'M0 0 ' . $teeth . 'L' . $width . ' ' . $height . ' ' . $bottom . 'Z';
		$out  = '<svg xmlns="http://www.w3.org/2000/svg" class="masterkasa-tape" role="img" aria-label="' . esc_attr( (string) $text ) . '" width="' . $width . '" height="' . $height . '" viewBox="0 0 ' . $width . ' ' . $height . '">';
		$out .= '<path d="' . esc_attr( $path ) . '" fill="' . self::PAPER . '" stroke="' . self::PAPER_EDGE . '"/>';
		$out .= '<text font-family="ui-monospace, SFMono-Regular, Menlo, Consolas, monospace" font-size="12" fill="' . self::INK . '" xml:space="preserve">';
		foreach ( $t['lines'] as $i => $line ) {
			$out .= '<tspan x="' . self::PAD . '" y="' . ( self::PAD + 6 + ( $i + 1 ) * self::LINE_H - 4 ) . '">' . esc_html( $line ) . '</tspan>';
		}
		$out .= '</text>';
		if ( $with_qr ) {
			$qy   = self::PAD + 6 + $body + 8;
			$qx   = (int) ( ( $width - self::QR_SIZE ) / 2 );
			$out .= '<g class="masterkasa-tape-qr" data-x="' . $qx . '" data-y="' . $qy . '"><rect x="' . $qx . '" y="' . $qy . '" width="' . self::QR_SIZE . '" height="' . self::QR_SIZE . '" fill="#fff" stroke="' . self::PAPER_EDGE . '"/></g>';
			$out .= '<text x="' . (int) ( $width / 2 ) . '" y="' . ( $qy + self::QR_SIZE + 16 ) . '" text-anchor="middle" font-size="11" fill="' . self::INK . '" class="masterkasa-tape-qr-label">' . esc_html( $qr_label ) . '</text>';
		}
		return $out . '</svg>';
	}
}
