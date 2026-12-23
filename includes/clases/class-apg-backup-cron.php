<?php
/**
 * Schedules written as cron expressions.
 *
 * @package APG_Backup_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reads the five fields of cron (minute, hour, day of the month, month, day of the week) with
 * numbers, *, lists (1,15), ranges (1-5) and steps (*\/6, 8-18/2), and finds the next minute
 * that matches, in the time zone of the website. As in cron, when both the day of the month and
 * the day of the week are given, either of them is enough.
 */
final class APG_Backup_Cron {

	/**
	 * Lowest and highest value of each field.
	 */
	const LIMITES = array( array( 0, 59 ), array( 0, 23 ), array( 1, 31 ), array( 1, 12 ), array( 0, 7 ) );

	/**
	 * An expression written by a user, tidied up, or '' when it is not valid.
	 *
	 * @param string $expr Expression.
	 * @return string
	 */
	public static function clean( $expr ) {
		$expr = trim( preg_replace( '/\s+/', ' ', (string) $expr ) );
		return null === self::parse( $expr ) ? '' : $expr;
	}

	/**
	 * The values each field allows.
	 *
	 * @param string $expr Expression.
	 * @return array|null Five lists of values, and whether the days of the month and of the week
	 *                    were given, or null when the expression is not valid.
	 */
	public static function parse( $expr ) {
		$fields = explode( ' ', trim( (string) $expr ) );
		if ( 5 !== count( $fields ) ) {
			return null;
		}
		$sets = array();
		foreach ( $fields as $i => $field ) {
			$set = self::field( $field, self::LIMITES[ $i ][0], self::LIMITES[ $i ][1] );
			if ( null === $set ) {
				return null;
			}
			$sets[] = $set;
		}
		// Sunday is 0 and 7.
		if ( isset( $sets[4][7] ) ) {
			$sets[4][0] = true;
		}
		$sets[] = '*' !== $fields[2] && '*' !== $fields[4];
		return $sets;
	}

	/**
	 * The values of a field.
	 *
	 * @param string $field Field.
	 * @param int    $min   Lowest value.
	 * @param int    $max   Highest value.
	 * @return array|null Value => true, or null when the field is not valid.
	 */
	private static function field( $field, $min, $max ) {
		$set = array();
		foreach ( explode( ',', $field ) as $part ) {
			if ( ! preg_match( '#^(\*|(\d{1,2})(?:-(\d{1,2}))?)(?:/(\d{1,2}))?$#', $part, $m ) ) {
				return null;
			}
			$step = isset( $m[4] ) && '' !== $m[4] ? (int) $m[4] : 1;
			if ( '*' === $m[1] ) {
				$from = $min;
				$to   = $max;
			} else {
				$from = (int) $m[2];
				$to   = isset( $m[3] ) && '' !== $m[3] ? (int) $m[3] : ( isset( $m[4] ) && '' !== $m[4] ? $max : $from );
			}
			if ( $step < 1 || $from < $min || $to > $max || $from > $to ) {
				return null;
			}
			for ( $v = $from; $v <= $to; $v += $step ) {
				$set[ $v ] = true;
			}
		}
		return $set;
	}

	/**
	 * The first minute after a moment that matches the expression.
	 *
	 * @param string $expr  Expression.
	 * @param int    $after Moment (timestamp); the answer is always later.
	 * @return int|null Timestamp, or null when the expression is not valid or never matches.
	 */
	public static function next( $expr, $after ) {
		$sets = self::parse( $expr );
		if ( null === $sets ) {
			return null;
		}
		list( $minutes, $hours, $days, $months, $weekdays, $either ) = $sets;

		$t = ( new DateTimeImmutable( '@' . ( (int) $after - ( (int) $after % 60 ) + 60 ) ) )->setTimezone( wp_timezone() );
		// Four years cover any 29 February; each loop jumps a whole month, day or hour when it can.
		for ( $i = 0; $i < 100000; $i++ ) {
			if ( (int) $t->format( 'Y' ) > (int) gmdate( 'Y', (int) $after ) + 4 ) {
				return null;
			}
			if ( ! isset( $months[ (int) $t->format( 'n' ) ] ) ) {
				$t = $t->modify( 'first day of next month' )->setTime( 0, 0 );
				continue;
			}
			$in_month = isset( $days[ (int) $t->format( 'j' ) ] );
			$in_week  = isset( $weekdays[ (int) $t->format( 'w' ) ] );
			if ( ! ( $either ? ( $in_month || $in_week ) : ( $in_month && $in_week ) ) ) {
				$t = $t->modify( '+1 day' )->setTime( 0, 0 );
				continue;
			}
			if ( ! isset( $hours[ (int) $t->format( 'G' ) ] ) ) {
				$t = $t->setTime( (int) $t->format( 'G' ), 0 )->modify( '+1 hour' );
				continue;
			}
			if ( ! isset( $minutes[ (int) $t->format( 'i' ) ] ) ) {
				// Advance by elapsed time so the repeated hour at the end of DST is not skipped.
				$next = (int) $t->format( 'U' ) + 60;
				$t    = ( new DateTimeImmutable( '@' . $next ) )->setTimezone( $t->getTimezone() );
				continue;
			}
			// PHP 7.4 can resolve getTimestamp() to the first occurrence of a repeated minute.
			return (int) $t->format( 'U' );
		}
		return null;
	}
}
