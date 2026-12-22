<?php
/**
 * Table of the backups made.
 *
 * @package APG_Backup_Suite
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * The backups of every destination, a page at a time, with filters: with 200 latest backups
 * kept and a backup a few minutes after each change, a website has hundreds. The filters travel
 * in the address (GET), as in Activity, so a filtered view can be reloaded or shared.
 *
 * The rows hold their own forms (note, test, keep forever), so the filters and the table are
 * not one form: the filters and the search go in a form of their own above the table.
 */
final class APG_Backup_Tabla_Copias extends WP_List_Table {

	/**
	 * Rows per page.
	 */
	const POR_PAGINA = 25;

	/**
	 * Choices of entries per page.
	 */
	const POR_PAGINA_OPCIONES = array( 10, 25, 50, 100, 200 );

	/**
	 * Names of the destinations, by ID.
	 *
	 * @var array
	 */
	private $labels = array();

	/**
	 * Names of the parts of a destination.
	 *
	 * @var array
	 */
	private $parts = array();

	/**
	 * Constructor.
	 */
	public function __construct() {
		parent::__construct(
			array(
				'singular' => 'apg-backup-point',
				'plural'   => 'apg-backup-points',
				'ajax'     => false,
				'screen'   => get_current_screen(),
			)
		);
	}

	/**
	 * Kinds of content.
	 *
	 * @return array
	 */
	public static function types() {
		return array(
			'full'  => __( 'Files and database', 'apg-backup-suite' ),
			'files' => __( 'Files', 'apg-backup-suite' ),
			'db'    => __( 'Database', 'apg-backup-suite' ),
		);
	}

	/**
	 * Why a backup was made.
	 *
	 * @return array
	 */
	public static function reasons() {
		return array(
			'manual'         => __( 'Manual', 'apg-backup-suite' ),
			'scheduled'      => __( 'Scheduled', 'apg-backup-suite' ),
			'changes'        => __( 'After changes', 'apg-backup-suite' ),
			'before-update'  => __( 'Before an update', 'apg-backup-suite' ),
			'before-restore' => __( 'Before a restore', 'apg-backup-suite' ),
			'before-replace' => __( 'Before a search and replace', 'apg-backup-suite' ),
			'staging-push'   => __( 'Before a push to production', 'apg-backup-suite' ),
			'migration'      => __( 'Sent to another website', 'apg-backup-suite' ),
			'switch'         => __( 'First backup after the switch', 'apg-backup-suite' ),
			'converted'      => __( 'Old backup of the plugin replaced, converted', 'apg-backup-suite' ),
		);
	}

	/**
	 * Entries per page.
	 *
	 * @return int
	 */
	public static function per_page() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only setting of a list.
		$pp = isset( $_GET['pp'] ) ? absint( $_GET['pp'] ) : self::POR_PAGINA;
		return in_array( $pp, self::POR_PAGINA_OPCIONES, true ) ? $pp : self::POR_PAGINA;
	}

	/**
	 * Filters of the request, sanitized.
	 *
	 * @return array
	 */
	public static function filters() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only filters of a list.
		$get    = function ( $key ) {
			return isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ? sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) : '';
		};
		$reason = $get( 'why' );
		$type   = $get( 'content' );
		$dest   = $get( 'dest' );
		$dests  = wp_list_pluck( APG_Backup_Destinos::all(), 'id' );
		$out    = array(
			'why'     => isset( self::reasons()[ $reason ] ) ? $reason : '',
			'content' => isset( self::types()[ $type ] ) ? $type : '',
			'dest'    => in_array( $dest, $dests, true ) ? $dest : '',
			'kept'    => '1' === $get( 'kept' ) ? '1' : '',
			'from'    => preg_match( '/^\d{4}-\d{2}-\d{2}$/', $get( 'from' ) ) ? $get( 'from' ) : '',
			'to'      => preg_match( '/^\d{4}-\d{2}-\d{2}$/', $get( 's_to' ) ) ? $get( 's_to' ) : '',
			'search'  => $get( 's' ),
		);
		// phpcs:enable
		return $out;
	}

	/**
	 * Content of a backup: files and database, files or database.
	 *
	 * @param array $item Backup.
	 * @return string full, files or db.
	 */
	private static function type_of( array $item ) {
		$db    = in_array( 'database', $item['parts'], true );
		$files = (bool) array_diff( $item['parts'], array( 'database' ) );
		return $db && $files ? 'full' : ( $db ? 'db' : 'files' );
	}

	/**
	 * Why, in words, with its note.
	 *
	 * @param array $item Backup.
	 * @return string
	 */
	private static function why( array $item ) {
		$reasons = self::reasons();
		$why     = isset( $reasons[ $item['reason'] ] ) ? $reasons[ $item['reason'] ] : (string) $item['reason'];
		return $why . ( $item['note'] && ( 'before-restore' !== $item['reason'] || ! empty( $item['edited'] ) ) ? ' — ' . $item['note'] : '' );
	}

	/**
	 * A backup in a line: what it holds and why it was made.
	 *
	 * @param array $item Backup.
	 * @return string
	 */
	public static function summary( array $item ) {
		return self::types()[ self::type_of( $item ) ] . ' · ' . self::why( $item );
	}

	/**
	 * The backups that pass the filters, newest first.
	 *
	 * @param array $points  Backups (APG_Backup_Copias::points()).
	 * @param array $filters Filters (filters()).
	 * @return array
	 */
	public static function filter( array $points, array $filters ) {
		$out = array();
		foreach ( $points as $item ) {
			if ( '' !== $filters['why'] && $filters['why'] !== $item['reason'] ) {
				continue;
			}
			if ( '' !== $filters['content'] && self::type_of( $item ) !== $filters['content'] ) {
				continue;
			}
			if ( '' !== $filters['dest'] && ! isset( $item['dests'][ $filters['dest'] ] ) ) {
				continue;
			}
			if ( '' !== $filters['kept'] && empty( $item['kept'] ) ) {
				continue;
			}
			$day = wp_date( 'Y-m-d', strtotime( $item['created'] ) );
			if ( ( '' !== $filters['from'] && $day < $filters['from'] ) || ( '' !== $filters['to'] && $day > $filters['to'] ) ) {
				continue;
			}
			if ( '' !== $filters['search'] && false === stripos( self::why( $item ) . ' ' . $item['id'], $filters['search'] ) ) {
				continue;
			}
			$out[] = $item;
		}
		return $out;
	}

	/**
	 * Columns.
	 *
	 * @return array
	 */
	public function get_columns() {
		return array(
			'created' => __( 'Date', 'apg-backup-suite' ),
			'content' => __( 'Content', 'apg-backup-suite' ),
			'where'   => __( 'Where', 'apg-backup-suite' ),
			'why'     => __( 'Why', 'apg-backup-suite' ),
			'size'    => __( 'New data', 'apg-backup-suite' ),
			'actions' => '<span class="screen-reader-text">' . esc_html__( 'Actions', 'apg-backup-suite' ) . '</span>',
		);
	}

	/**
	 * Loads the page of rows.
	 *
	 * @return void
	 */
	public function prepare_items() {
		$this->_column_headers = array( $this->get_columns(), array(), array(), 'created' );
		foreach ( APG_Backup_Destinos::all() as $d ) {
			$this->labels[ $d['id'] ] = $d['label'];
		}
		$this->parts         = APG_Backup_Destinos::part_labels();
		$this->parts['rest'] = __( 'The rest', 'apg-backup-suite' );

		$rows     = self::filter( APG_Backup_Copias::points(), self::filters() );
		$per_page = self::per_page();
		$pages    = (int) ceil( count( $rows ) / $per_page );
		// A page past the end (the filters left fewer rows): the last one.
		$page        = max( 1, min( $this->get_pagenum(), $pages ) );
		$this->items = array_slice( $rows, ( $page - 1 ) * $per_page, $per_page );
		$this->set_pagination_args(
			array(
				'total_items' => count( $rows ),
				'per_page'    => $per_page,
				'total_pages' => $pages,
			)
		);
	}

	/**
	 * Message when nothing matches.
	 *
	 * @return void
	 */
	public function no_items() {
		if ( array_filter( self::filters() ) ) {
			esc_html_e( 'No backup matches these filters.', 'apg-backup-suite' );
		} else {
			esc_html_e( 'No backups yet.', 'apg-backup-suite' );
		}
	}

	/**
	 * The filters and the search in a form of their own, then the table: its rows hold forms.
	 *
	 * @return void
	 */
	public function display() {
		$base = is_multisite() ? network_admin_url( 'settings.php' ) : admin_url( 'options-general.php' );
		echo '<form method="get" action="' . esc_url( $base ) . '" role="search">';
		echo '<input type="hidden" name="page" value="' . esc_attr( APG_Backup_Admin::PAGE ) . '"><input type="hidden" name="tab" value="backups">';
		$this->search_box( __( 'Search the backups', 'apg-backup-suite' ), 'apg-backup-points' );
		$this->display_tablenav( 'top' );
		echo '</form>';
		echo '<div class="apg-backup-table-scroll"><table class="wp-list-table ' . esc_attr( implode( ' ', $this->get_table_classes() ) ) . '"><caption class="screen-reader-text">' . esc_html__( 'Backups made', 'apg-backup-suite' ) . '</caption>';
		echo '<thead><tr>';
		$this->print_column_headers();
		echo '</tr></thead><tbody id="the-list">';
		$this->display_rows_or_placeholder();
		echo '</tbody></table></div>';
		$this->display_tablenav( 'bottom' );
	}

	/**
	 * Search box, as in Activity.
	 *
	 * @param string $text     Text of the button.
	 * @param string $input_id ID of the field.
	 * @return void
	 */
	public function search_box( $text, $input_id ) {
		$input_id .= '-search-input';
		$search    = self::filters()['search'];
		echo '<div class="apg-backup-search"><p class="search-box">';
		echo '<label class="screen-reader-text" for="' . esc_attr( $input_id ) . '">' . esc_html( $text ) . ':</label>';
		echo '<input type="search" id="' . esc_attr( $input_id ) . '" name="s" value="' . esc_attr( $search ) . '" placeholder="' . esc_attr__( 'A note, a plugin…', 'apg-backup-suite' ) . '">';
		echo '<button type="submit" id="search-submit" class="button"><span class="dashicons dashicons-search" aria-hidden="true"></span><span class="apg-backup-search-label">' . esc_html( $text ) . '</span></button>';
		echo '</p></div>';
	}

	/**
	 * Date, and the lock of a backup kept forever.
	 *
	 * @param array $item Backup.
	 * @return string
	 */
	public function column_created( $item ) {
		$time = strtotime( $item['created'] );
		$out  = '<time datetime="' . esc_attr( gmdate( 'c', $time ) ) . '">' . esc_html( wp_date( get_option( 'date_format' ), $time ) ) . '<br><span class="apg-backup-time">' . esc_html( wp_date( get_option( 'time_format' ), $time ) ) . '</span></time>';
		if ( ! empty( $item['kept'] ) ) {
			$out .= ' <span class="dashicons dashicons-lock" aria-hidden="true" title="' . esc_attr__( 'Kept forever', 'apg-backup-suite' ) . '"></span><span class="screen-reader-text">' . esc_html__( 'Kept forever', 'apg-backup-suite' ) . '</span>';
		}
		return $out;
	}

	/**
	 * What it holds.
	 *
	 * @param array $item Backup.
	 * @return string
	 */
	public function column_content( $item ) {
		/* translators: 1: files, 2: tables */
		return esc_html( self::types()[ self::type_of( $item ) ] ) . '<br><small>' . esc_html( sprintf( __( '%1$d files, %2$d tables', 'apg-backup-suite' ), $item['files'], $item['tables'] ) ) . '</small>';
	}

	/**
	 * Destinations, with the parts each one holds when not all.
	 *
	 * @param array $item Backup.
	 * @return string
	 */
	public function column_where( $item ) {
		$where = array();
		foreach ( $item['dests'] as $dest_id => $parts ) {
			$names   = array_intersect_key( $this->parts, array_flip( $parts ) );
			$where[] = '<strong>' . esc_html( isset( $this->labels[ $dest_id ] ) ? $this->labels[ $dest_id ] : $dest_id ) . '</strong>' . ( count( $parts ) < count( APG_Backup_Destinos::PARTES ) ? '<br><small>' . esc_html( implode( ', ', $names ) ) . '</small>' : '' );
		}
		return implode( '<br>', $where );
	}

	/**
	 * Why, and the note that can be edited.
	 *
	 * @param array $item Backup.
	 * @return string
	 */
	public function column_why( $item ) {
		$out = esc_html( self::why( $item ) );
		return $out;
	}

	/**
	 * New data the backup sent.
	 *
	 * @param array $item Backup.
	 * @return string
	 */
	public function column_size( $item ) {
		return esc_html( size_format( (int) $item['stats']['bytes_new'] ) );
	}

	/**
	 * Restore, download, test, keep forever.
	 *
	 * @param array $item Backup.
	 * @return string
	 */
	public function column_actions( $item ) {
		$out = '';
		if ( apg_backup_puede( 'restore' ) ) {
			$out .= '<a class="button button-small" href="' . esc_url( APG_Backup_Admin::url( 'backups', array( 'restore' => $item['id'] ) ) ) . '">' . esc_html__( 'Restore…', 'apg-backup-suite' ) . '</a> ';
		}
		if ( apg_backup_puede( 'download' ) ) {
			$out .= '<a class="button button-small" href="' . esc_url( APG_Backup_Admin::url( 'backups', array( 'export' => $item['id'] ) ) ) . '">' . esc_html__( 'Download…', 'apg-backup-suite' ) . '</a> ';
		}
		return $out;
	}

	/**
	 * One row: the cells the columns build, escaped there.
	 *
	 * @param array $item Backup.
	 * @return void
	 */
	public function single_row( $item ) {
		echo '<tr>';
		$this->single_row_columns( $item );
		echo '</tr>';
	}

	/**
	 * Cells of a row. The markup of each comes from its column_*() method, which escapes every
	 * value it puts in it; the forms carry the nonce field of WordPress.
	 *
	 * @param array $item Backup.
	 * @return void
	 */
	protected function single_row_columns( $item ) {
		list( $columns, $hidden, , $primary ) = $this->get_column_info();
		$allowed                              = self::allowed_html();
		foreach ( array_keys( $columns ) as $name ) {
			$classes = 'column-' . $name . ( $primary === $name ? ' has-row-actions column-primary' : '' ) . ( in_array( $name, $hidden, true ) ? ' hidden' : '' );
			$method  = 'column_' . $name;
			echo '<td class="' . esc_attr( $classes ) . '" data-colname="' . esc_attr( wp_strip_all_tags( $columns[ $name ] ) ) . '">';
			echo wp_kses( $this->$method( $item ), $allowed );
			if ( $primary === $name ) {
				echo '<button type="button" class="toggle-row"><span class="screen-reader-text">' . esc_html__( 'Show more details', 'apg-backup-suite' ) . '</span></button>';
			}
			echo '</td>';
		}
	}

	/**
	 * Markup the cells may hold.
	 *
	 * @return array
	 */
	private static function allowed_html() {
		$attrs = array(
			'class' => true,
			'id'    => true,
			'title' => true,
		);
		return array(
			'time'    => array( 'datetime' => true ),
			'br'      => array(),
			'small'   => array(),
			'strong'  => array(),
			'span'    => array_merge( $attrs, array( 'aria-hidden' => true ) ),
			'a'       => array_merge( $attrs, array( 'href' => true ) ),
			'details' => $attrs,
			'summary' => array(),
			'form'    => array_merge(
				$attrs,
				array(
					'method' => true,
					'action' => true,
				)
			),
			'input'   => array_merge(
				$attrs,
				array(
					'type'        => true,
					'name'        => true,
					'value'       => true,
					'maxlength'   => true,
					'placeholder' => true,
				)
			),
			'label'   => array_merge( $attrs, array( 'for' => true ) ),
			'button'  => array_merge( $attrs, array( 'type' => true ) ),
		);
	}

	/**
	 * Filters above the table.
	 *
	 * @param string $which top or bottom.
	 * @return void
	 */
	protected function extra_tablenav( $which ) {
		if ( 'top' !== $which ) {
			return;
		}
		$f       = self::filters();
		$reasons = array( '' => __( 'Every reason', 'apg-backup-suite' ) ) + self::reasons();
		$types   = array( '' => __( 'Any content', 'apg-backup-suite' ) ) + self::types();
		$dests   = array( '' => __( 'Every destination', 'apg-backup-suite' ) );
		foreach ( APG_Backup_Destinos::all() as $d ) {
			$dests[ $d['id'] ] = $d['label'];
		}
		$select = function ( $id, $name, $label, array $options, $current ) {
			echo '<label for="' . esc_attr( $id ) . '" class="screen-reader-text">' . esc_html( $label ) . '</label><select id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" class="apg-backup-select apg-backup-filter-select" data-width="auto">';
			foreach ( $options as $value => $text ) {
				echo '<option value="' . esc_attr( (string) $value ) . '"' . selected( (string) $current, (string) $value, false ) . '>' . esc_html( $text ) . '</option>';
			}
			echo '</select>';
		};
		echo '<div class="alignleft actions apg-backup-filters">';
		$select( 'apg-backup-why', 'why', __( 'Why', 'apg-backup-suite' ), $reasons, $f['why'] );
		$select( 'apg-backup-content', 'content', __( 'Content', 'apg-backup-suite' ), $types, $f['content'] );
		if ( count( $dests ) > 2 ) {
			$select( 'apg-backup-dest', 'dest', __( 'Destination', 'apg-backup-suite' ), $dests, $f['dest'] );
		}
		echo '<span class="apg-backup-dates"><label for="apg-backup-from">' . esc_html__( 'From', 'apg-backup-suite' ) . '</label><input type="date" id="apg-backup-from" name="from" value="' . esc_attr( $f['from'] ) . '">';
		echo '<label for="apg-backup-to">' . esc_html__( 'to', 'apg-backup-suite' ) . '</label><input type="date" id="apg-backup-to" name="s_to" value="' . esc_attr( $f['to'] ) . '"></span>';
		echo '<label class="apg-backup-kept-filter"><input type="checkbox" name="kept" value="1"' . checked( $f['kept'], '1', false ) . '> ' . esc_html__( 'Only those kept forever', 'apg-backup-suite' ) . '</label>';
		$select( 'apg-backup-pp', 'pp', __( 'Entries per page', 'apg-backup-suite' ), array_combine( self::POR_PAGINA_OPCIONES, self::POR_PAGINA_OPCIONES ), self::per_page() );
		submit_button( __( 'Filter', 'apg-backup-suite' ), 'secondary', 'filter_action', false );
		if ( array_filter( $f ) ) {
			echo ' <a class="button-link apg-backup-clear" href="' . esc_url( APG_Backup_Admin::url( 'backups' ) ) . '">' . esc_html__( 'Clear the filters', 'apg-backup-suite' ) . '</a>';
		}
		echo '</div>';
	}
}
