<?php
/**
 * Retention: which backups are kept.
 *
 * @package APG_Backup_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * The rules of the settings, applied to the list of snapshots:
 *
 * - the latest "keep_last", whatever their age;
 * - every one of the last "keep_hours" hours (a shop makes one a few minutes after each change);
 * - then the newest of each day for "keep_daily" days, of each week for "keep_weekly" weeks and
 *   of each month for "keep_monthly" months;
 * - and every snapshot marked to keep forever.
 *
 * Everything else is deleted. Days, weeks and months are those of the time zone of the site.
 */
final class APG_Backup_Retencion {

	/**
	 * Snapshots to delete.
	 *
	 * @param array $snapshots List of array( id, created timestamp, kept forever ).
	 * @param array $rules     keep_last, keep_hours, keep_daily, keep_weekly, keep_monthly, max_age_days.
	 * @param int   $now       Now.
	 * @return array IDs to delete.
	 */
	public static function to_delete( array $snapshots, array $rules, $now ) {
		usort(
			$snapshots,
			function ( $a, $b ) {
				// Two of the same second: the ID, which grows with the time, tells the newest.
				return $b[1] !== $a[1] ? $b[1] - $a[1] : strcmp( (string) $b[0], (string) $a[0] );
			}
		);

		$keep = array();
		foreach ( array_slice( $snapshots, 0, max( 1, (int) $rules['keep_last'] ) ) as $s ) {
			$keep[ $s[0] ] = true;
		}

		$hours = isset( $rules['keep_hours'] ) ? (int) $rules['keep_hours'] : 0;
		if ( $hours > 0 ) {
			foreach ( $snapshots as $s ) {
				if ( $s[1] < $now - $hours * HOUR_IN_SECONDS ) {
					break;
				}
				$keep[ $s[0] ] = true;
			}
		}

		$zone    = wp_timezone();
		$buckets = array(
			'Y-m-d' => array( (int) $rules['keep_daily'], DAY_IN_SECONDS ),
			'o-W'   => array( (int) $rules['keep_weekly'], WEEK_IN_SECONDS ),
			'Y-m'   => array( (int) $rules['keep_monthly'], 31 * DAY_IN_SECONDS ),
		);
		foreach ( $buckets as $format => $rule ) {
			list( $count, $span ) = $rule;
			if ( $count <= 0 ) {
				continue;
			}
			$seen = array();
			foreach ( $snapshots as $s ) {
				if ( $s[1] < $now - $count * $span ) {
					break;
				}
				$bucket = ( new DateTimeImmutable( '@' . $s[1] ) )->setTimezone( $zone )->format( $format );
				if ( ! isset( $seen[ $bucket ] ) && count( $seen ) < $count ) {
					$seen[ $bucket ] = true;
					$keep[ $s[0] ]   = true;
				}
			}
		}

		$delete = array();
		foreach ( $snapshots as $s ) {
			if ( ! isset( $keep[ $s[0] ] ) && empty( $s[2] ) ) {
				$delete[] = $s[0];
			}
		}
		// GDPR (storage limitation): nothing older than the maximum age, not even a backup marked
		// to keep forever; only the newest one always stays, so there is never none.
		$max = isset( $rules['max_age_days'] ) ? (int) $rules['max_age_days'] : 0;
		if ( $max > 0 ) {
			foreach ( array_slice( $snapshots, 1 ) as $s ) {
				if ( $s[1] < $now - $max * DAY_IN_SECONDS && ! in_array( $s[0], $delete, true ) ) {
					$delete[] = $s[0];
				}
			}
		}
		return $delete;
	}

	/**
	 * Backups to delete so the destination keeps under the space limit.
	 *
	 * The oldest go first, after the rules above, until the space left fits: the newest backup and
	 * those kept forever never. What deleting a backup frees is what only it needs: the versions
	 * of the histories that no other backup kept still reaches (a version moved by run R and
	 * uploaded by S is needed by every backup from S to the one before R). The mirror is the
	 * website as it is now and is never freed: when it alone is over the limit, nothing can be.
	 *
	 * @param array $kept    IDs of the backups left after the rules, in any order.
	 * @param array $forever IDs never deleted.
	 * @param array $groups  Versions of the histories: list of array( since, run, bytes ).
	 * @param int   $mirror  Bytes of the mirror.
	 * @param int   $limit   Bytes allowed.
	 * @return array array( IDs to delete, bytes left afterwards ).
	 */
	public static function by_space( array $kept, array $forever, array $groups, $mirror, $limit ) {
		sort( $kept, SORT_STRING );
		$users = array();
		$total = (int) $mirror;
		foreach ( $groups as $i => $g ) {
			$users[ $i ] = 0;
			foreach ( $kept as $id ) {
				if ( strcmp( $id, (string) $g[0] ) >= 0 && strcmp( $id, (string) $g[1] ) < 0 ) {
					++$users[ $i ];
				}
			}
			if ( $users[ $i ] ) {
				$total += (int) $g[2];
			}
		}

		$delete = array();
		$last   = count( $kept ) - 1;
		foreach ( $kept as $n => $id ) {
			if ( $total <= $limit || $n === $last ) {
				break;
			}
			if ( in_array( $id, $forever, true ) ) {
				continue;
			}
			$delete[] = $id;
			foreach ( $groups as $i => $g ) {
				if ( $users[ $i ] && strcmp( $id, (string) $g[0] ) >= 0 && strcmp( $id, (string) $g[1] ) < 0 && 0 === --$users[ $i ] ) {
					$total -= (int) $g[2];
				}
			}
		}
		return array( $delete, $total );
	}
}
