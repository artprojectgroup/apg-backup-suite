<?php
/**
 * Run with php tests/cron-next.php without loading WordPress.
 *
 * @package APG_Backup_Suite
 */

if ( 'cli' !== PHP_SAPI ) {
	exit;
}

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
require ABSPATH . 'includes/clases/class-apg-backup-cron.php';

function wp_timezone() {
	return new DateTimeZone( 'America/New_York' );
}

// Use explicit offsets to distinguish the two occurrences of the same local hour.
$cases = array(
	array( '*/15 * * * *', '2026-11-01T01:14:00-05:00', '2026-11-01T01:15:00-05:00' ),
	array( '*/15 * * * *', '2026-11-01T01:45:00-04:00', '2026-11-01T01:00:00-05:00' ),
	array( '30 1 * * *', '2026-11-01T01:40:00-04:00', '2026-11-01T01:30:00-05:00' ),
	array( '*/15 * * * *', '2026-03-08T01:45:00-05:00', '2026-03-08T03:00:00-04:00' ),
	array( '30 1 * * *', '2026-11-02T01:30:00-05:00', '2026-11-03T01:30:00-05:00' ),
);
foreach ( $cases as list( $expr, $after, $expected ) ) {
	$actual = APG_Backup_Cron::next( $expr, strtotime( $after ) );
	if ( strtotime( $expected ) !== $actual ) {
		fwrite( STDERR, "After $after expected $expected, got " . gmdate( 'c', $actual ) . "\n" );
		exit( 1 );
	}
}
echo "Cron cases passed.\n";
