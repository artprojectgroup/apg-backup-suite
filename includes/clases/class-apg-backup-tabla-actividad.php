<?php
/**
 * Table of the Activity screen.
 *
 * @package APG_Backup_Suite
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * The activity of the backups and restores, a page at a time, with the filters of the screen.
 * The filters travel in the address (GET), so a filtered view can be shared or reloaded and
 * the export takes exactly what is on screen.
 */
final class APG_Backup_Tabla_Actividad extends WP_List_Table {

	/**
	 * Rows per page.
	 */
	const POR_PAGINA = 50;

	/**
	 * Choices of entries per page.
	 */
	const POR_PAGINA_OPCIONES = array( 10, 25, 50, 100, 200 );

	/**
	 * Kind of each run on the page.
	 *
	 * @var array
	 */
	private $kinds = array();

	/**
	 * Constructor.
	 */
	public function __construct() {
		parent::__construct(
			array(
				'singular' => 'apg-backup-event',
				'plural'   => 'apg-backup-events',
				'ajax'     => false,
				'screen'   => get_current_screen(),
			)
		);
	}

	/**
	 * Entries per page: the selector of the filters, as in the lists of WPOptimizing.
	 *
	 * @return int
	 */
	public static function per_page() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only setting of a list.
		$pp = isset( $_GET['pp'] ) ? absint( $_GET['pp'] ) : self::POR_PAGINA;
		return in_array( $pp, self::POR_PAGINA_OPCIONES, true ) ? $pp : self::POR_PAGINA;
	}

	/**
	 * The table, as WP_List_Table draws it, with only the table itself in a box that scrolls
	 * sideways: the filters and the pages stay in view (the lists of WPOptimizing).
	 *
	 * @return void
	 */
	public function display() {
		$this->display_tablenav( 'top' );
		$this->screen->render_screen_reader_content( 'heading_list' );
		echo '<div class="apg-backup-table-scroll"><table class="wp-list-table ' . esc_attr( implode( ' ', $this->get_table_classes() ) ) . '">';
		$this->print_table_description();
		echo '<thead><tr>';
		$this->print_column_headers();
		echo '</tr></thead><tbody id="the-list">';
		$this->display_rows_or_placeholder();
		echo '</tbody><tfoot><tr>';
		$this->print_column_headers( false );
		echo '</tr></tfoot></table></div>';
		$this->display_tablenav( 'bottom' );
	}

	/**
	 * Search box of WPOptimizing: the field and its button on one line, the button only a
	 * magnifier on a phone.
	 *
	 * @param string $text     Text of the button.
	 * @param string $input_id ID of the field.
	 * @return void
	 */
	public function search_box( $text, $input_id ) {
		$input_id .= '-search-input';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only search of a list.
		$search = isset( $_REQUEST['s'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['s'] ) ) : '';
		echo '<div class="apg-backup-search"><p class="search-box">';
		echo '<label class="screen-reader-text" for="' . esc_attr( $input_id ) . '">' . esc_html( $text ) . ':</label>';
		echo '<input type="search" id="' . esc_attr( $input_id ) . '" name="s" value="' . esc_attr( $search ) . '">';
		echo '<button type="submit" id="search-submit" class="button"><span class="dashicons dashicons-search" aria-hidden="true"></span><span class="apg-backup-search-label">' . esc_html( $text ) . '</span></button>';
		echo '</p></div>';
	}

	/**
	 * Filters of the request, sanitized.
	 *
	 * @return array
	 */
	public static function filters() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only filters of a list.
		$get   = function ( $key ) {
			return isset( $_GET[ $key ] ) ? sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) : '';
		};
		$level = $get( 'level' );
		$kind  = $get( 'kind' );
		$out   = array(
			'level'  => in_array( $level, array_merge( APG_Backup_Log::NIVELES, array( 'all' ) ), true ) ? $level : '',
			'kind'   => in_array( $kind, array( 'backup', 'restore', 'other' ), true ) ? $kind : '',
			'run'    => preg_replace( '/[^A-Za-z0-9\-]/', '', $get( 'run' ) ),
			'from'   => preg_match( '/^\d{4}-\d{2}-\d{2}$/', $get( 'from' ) ) ? $get( 'from' ) : '',
			'to'     => preg_match( '/^\d{4}-\d{2}-\d{2}$/', $get( 's_to' ) ) ? $get( 's_to' ) : '',
			'search' => $get( 's' ),
		);
		// phpcs:enable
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
			'level'   => __( 'Level', 'apg-backup-suite' ),
			'kind'    => __( 'Job', 'apg-backup-suite' ),
			'message' => __( 'What happened', 'apg-backup-suite' ),
			'context' => __( 'Details', 'apg-backup-suite' ),
		);
	}

	/**
	 * Loads the page of rows.
	 *
	 * @return void
	 */
	public function prepare_items() {
		$this->_column_headers = array( $this->get_columns(), array(), array(), 'message' );

		$args             = self::filters();
		$args['per_page'] = self::per_page();
		$args['page']     = $this->get_pagenum();
		$result           = APG_Backup_Log::query( $args );

		$this->items = $result['rows'];
		$this->kinds = APG_Backup_Log::kinds( $this->items );
		$this->set_pagination_args(
			array(
				'total_items' => $result['total'],
				'per_page'    => $args['per_page'],
				'total_pages' => (int) ceil( $result['total'] / $args['per_page'] ),
			)
		);
	}

	/**
	 * Message when nothing matches.
	 *
	 * @return void
	 */
	public function no_items() {
		$filters = self::filters();
		if ( array_filter( $filters ) ) {
			esc_html_e( 'Nothing matches these filters.', 'apg-backup-suite' );
		} else {
			esc_html_e( 'Nothing yet: the backups and restores will show here what they do.', 'apg-backup-suite' );
		}
	}

	/**
	 * Date, in the time zone of the website.
	 *
	 * @param object $item Row.
	 * @return string
	 */
	public function column_created( $item ) {
		$time = strtotime( $item->created . ' UTC' );
		return '<time datetime="' . esc_attr( gmdate( 'c', $time ) ) . '">' . esc_html( wp_date( get_option( 'date_format' ), $time ) ) . '<br><span class="apg-backup-time">' . esc_html( wp_date( 'H:i:s', $time ) ) . '</span></time>';
	}

	/**
	 * Level, as a badge with its word (the colour is never the only sign).
	 *
	 * @param object $item Row.
	 * @return string
	 */
	public function column_level( $item ) {
		$names = array(
			'debug'   => __( 'Detail', 'apg-backup-suite' ),
			'info'    => __( 'Information', 'apg-backup-suite' ),
			'warning' => __( 'Warning', 'apg-backup-suite' ),
			'error'   => __( 'Error', 'apg-backup-suite' ),
		);
		$level = isset( $names[ $item->level ] ) ? $item->level : 'info';
		return '<span class="apg-backup-badge apg-backup-badge-' . esc_attr( $level ) . '">' . esc_html( $names[ $level ] ) . '</span>';
	}

	/**
	 * Job the row belongs to, as a link that shows only that job.
	 *
	 * @param object $item Row.
	 * @return string
	 */
	public function column_kind( $item ) {
		if ( '' === (string) $item->run ) {
			return '<span class="description">' . esc_html__( 'None', 'apg-backup-suite' ) . '</span>';
		}
		$kind   = isset( $this->kinds[ $item->run ] ) ? $this->kinds[ $item->run ] : '';
		$labels = array(
			'backup'  => __( 'Backup', 'apg-backup-suite' ),
			'restore' => __( 'Restore', 'apg-backup-suite' ),
		);
		$label  = isset( $labels[ $kind ] ) ? $labels[ $kind ] : __( 'Job', 'apg-backup-suite' );
		$url    = APG_Backup_Admin::url(
			'activity',
			array(
				'run'   => $item->run,
				'level' => 'all',
			)
		);
		/* translators: %s: ID of the job */
		return '<a href="' . esc_url( $url ) . '" title="' . esc_attr( sprintf( __( 'Show only the job %s', 'apg-backup-suite' ), $item->run ) ) . '">' . esc_html( $label ) . '</a><br><code class="apg-backup-run">' . esc_html( $item->run ) . '</code>';
	}

	/**
	 * Message.
	 *
	 * @param object $item Row.
	 * @return string
	 */
	public function column_message( $item ) {
		$context = json_decode( (string) $item->context, true );
		return esc_html( APG_Backup_Textos::log_message( (string) $item->message, is_array( $context ) ? $context : array() ) );
	}

	/**
	 * Data of the row, as a list of terms.
	 *
	 * @param object $item Row.
	 * @return string
	 */
	public function column_context( $item ) {
		$context = json_decode( (string) $item->context, true );
		if ( ! is_array( $context ) || ! $context ) {
			return '';
		}
		$out = '<dl class="apg-backup-details">';
		// The message is the text of the code: what was logged says which file or table, and why.
		if ( ! empty( $context['code'] ) && APG_Backup_Textos::log_message( (string) $item->message, $context ) !== (string) $item->message ) {
			$out .= '<dt>' . esc_html__( 'Technical detail', 'apg-backup-suite' ) . '</dt><dd>' . esc_html( (string) $item->message ) . '</dd>';
		}
		foreach ( APG_Backup_Textos::log_details( $context ) as $label => $value ) {
			$out .= '<dt>' . esc_html( $label ) . '</dt><dd>' . esc_html( $value ) . '</dd>';
		}
		return $out . '</dl>';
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
		$f      = self::filters();
		$levels = array(
			''        => __( 'All but details', 'apg-backup-suite' ),
			'all'     => __( 'Everything, with details', 'apg-backup-suite' ),
			'info'    => __( 'Information', 'apg-backup-suite' ),
			'warning' => __( 'Warnings', 'apg-backup-suite' ),
			'error'   => __( 'Errors', 'apg-backup-suite' ),
		);
		$kinds  = array(
			''        => __( 'All the jobs', 'apg-backup-suite' ),
			'backup'  => __( 'Backups', 'apg-backup-suite' ),
			'restore' => __( 'Restores', 'apg-backup-suite' ),
			'other'   => __( 'Outside a job', 'apg-backup-suite' ),
		);
		// The filters of the lists of WPOptimizing: compact selectors with a search, side by side
		// and as tall as the Filter button, which goes after them.
		echo '<div class="alignleft actions apg-backup-filters">';
		echo '<label for="apg-backup-level" class="screen-reader-text">' . esc_html__( 'Level', 'apg-backup-suite' ) . '</label><select id="apg-backup-level" name="level" class="apg-backup-select apg-backup-filter-select" data-width="auto">';
		foreach ( $levels as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '"' . selected( $f['level'], $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select>';
		echo '<label for="apg-backup-kind" class="screen-reader-text">' . esc_html__( 'Job', 'apg-backup-suite' ) . '</label><select id="apg-backup-kind" name="kind" class="apg-backup-select apg-backup-filter-select" data-width="auto">';
		foreach ( $kinds as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '"' . selected( $f['kind'], $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select>';
		echo '<span class="apg-backup-dates"><label for="apg-backup-from">' . esc_html__( 'From', 'apg-backup-suite' ) . '</label><input type="date" id="apg-backup-from" name="from" value="' . esc_attr( $f['from'] ) . '">';
		echo '<label for="apg-backup-to">' . esc_html__( 'to', 'apg-backup-suite' ) . '</label><input type="date" id="apg-backup-to" name="s_to" value="' . esc_attr( $f['to'] ) . '"></span>';
		echo '<label for="apg-backup-pp" class="screen-reader-text">' . esc_html__( 'Entries per page', 'apg-backup-suite' ) . '</label><select id="apg-backup-pp" name="pp" class="apg-backup-select apg-backup-filter-select" data-width="auto">';
		foreach ( self::POR_PAGINA_OPCIONES as $pp ) {
			echo '<option value="' . esc_attr( (string) $pp ) . '"' . selected( self::per_page(), $pp, false ) . '>' . esc_html( (string) $pp ) . '</option>';
		}
		echo '</select>';
		if ( '' !== $f['run'] ) {
			echo '<input type="hidden" name="run" value="' . esc_attr( $f['run'] ) . '">';
		}
		submit_button( __( 'Filter', 'apg-backup-suite' ), 'secondary', 'filter_action', false );
		if ( array_filter( $f ) ) {
			echo ' <a class="button-link apg-backup-clear" href="' . esc_url( APG_Backup_Admin::url( 'activity' ) ) . '">' . esc_html__( 'Clear the filters', 'apg-backup-suite' ) . '</a>';
		}
		echo '</div>';
	}
}
