<?php
/**
 * WP-ERP HR — `erp/v2/dashboard` REST controller (read-only Overview widgets).
 *
 * Endpoint:
 *   GET /erp/v2/dashboard — aggregate payload for the HR Overview landing page.
 *
 * Mirrors the legacy HR dashboard (`views/dashboard.php` + the
 * `erp_hr_dashboard_widget_*` widgets): the active-employee / department /
 * designation badges, "who is out" (current-month approved leave), today's +
 * upcoming birthdays, upcoming holidays and the latest announcements — all from
 * the same free data functions. Manager-only figures (pending approvals) are
 * computed only when the current user can moderate leave. No write paths;
 * `erp/v1` stays untouched.
 */

namespace WeDevs\ERP\HRM\API\V2;

use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

\defined( 'ABSPATH' ) || exit;

class DashboardController extends RestController {

	/**
	 * @var string
	 */
	protected $rest_base = 'dashboard';

	/**
	 * @return void
	 */
	public function register_routes() {
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			[
				[
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => [ $this, 'get_dashboard' ],
					'permission_callback' => [ $this, 'permission_view' ],
				],
			]
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/birthday-wish',
			[
				[
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => [ $this, 'birthday_wish' ],
					'permission_callback' => [ $this, 'permission_wish' ],
					'args'                => [
						'employee_user_id' => [
							'type'              => 'integer',
							'required'          => true,
							'sanitize_callback' => 'absint',
						],
					],
				],
			]
		);
	}

	/**
	 * The overview names employees (birthdays, who is out), so it needs the same
	 * capability as the employee list. Every HR role has it; a WordPress user
	 * with no HR role does not.
	 *
	 * @return bool
	 */
	public function permission_view(): bool {
		return $this->permission_cap( 'erp_list_employee' );
	}

	/**
	 * POST /erp/v2/dashboard/birthday-wish
	 *
	 * Sends a birthday wish e-mail to a coworker — mirrors
	 * `AjaxHandler::birthday_wish()` (triggers the `BirthdayWish` emailer).
	 *
	 * @param WP_REST_Request $request Request.
	 *
	 * @return WP_REST_Response|\WP_Error
	 */
	/**
	 * Sending a birthday wish is an admin/HR-manager action (the Wish button is
	 * only shown to managers on the dashboard).
	 *
	 * @return bool
	 */
	public function permission_wish(): bool {
		return current_user_can( erp_hr_get_manager_role() );
	}

	public function birthday_wish( WP_REST_Request $request ) {
		$employee_user_id = (int) $request['employee_user_id'];

		// Only an active employee with an HR record can be wished; any other
		// user id (an administrator, a customer) gets no mail.
		$employee = $employee_user_id ? new \WeDevs\ERP\HRM\Employee( $employee_user_id ) : null;
		if ( ! $employee
			|| ! $employee->get_erp_user()
			|| 'active' !== $employee->get_status() ) {
			return new \WP_Error( 'rest_invalid_employee', __( 'Invalid employee.', 'erp' ), [ 'status' => 400 ] );
		}

		// One wish per recipient per wisher per year, recorded on the wisher, so
		// a repeated request does not send the mail again.
		$key  = $this->birthday_wish_meta_key();
		$sent = array_map( 'intval', (array) get_user_meta( get_current_user_id(), $key, true ) );

		if ( in_array( $employee_user_id, $sent, true ) ) {
			return rest_ensure_response( [ 'sent' => true, 'employee_user_id' => $employee_user_id ] );
		}

		$emailer = wperp()->emailer->get_email( 'BirthdayWish' );

		if ( is_a( $emailer, '\WeDevs\ERP\Email' ) ) {
			$emailer->trigger( $employee_user_id );
		}

		$sent[] = $employee_user_id;
		update_user_meta( get_current_user_id(), $key, $sent );

		return rest_ensure_response( [ 'sent' => true, 'employee_user_id' => $employee_user_id ] );
	}

	/**
	 * GET /dashboard.
	 *
	 * @param WP_REST_Request $request Request.
	 *
	 * @return WP_REST_Response
	 */
	public function get_dashboard( WP_REST_Request $request ): WP_REST_Response {
		unset( $request );

		$is_manager = current_user_can( erp_hr_get_manager_role() );

		// --- Summary badges ---------------------------------------------
		$total_employees = (int) \WeDevs\ERP\HRM\Models\Employee::where( 'status', 'active' )->count();
		$departments     = erp_hr_get_departments( [ 'number' => '-1' ] );
		$designations    = erp_hr_get_designations( [ 'number' => '-1' ] );

		// --- Pending leave approvals + status split (manager-only) ------
		$pending_requests = 0;
		$leave_status     = [
			'approved' => 0,
			'pending'  => 0,
			'rejected' => 0,
		];
		if ( $is_manager ) {
			$f_year = erp_hr_get_financial_year_from_date();
			$fy_id  = ! empty( $f_year ) ? (int) $f_year->id : 0;
			$counts = erp_hr_leave_get_requests_count( $fy_id );
			$pending_requests     = (int) ( $counts['2']['count'] ?? 0 );
			$leave_status['approved'] = (int) ( $counts['1']['count'] ?? 0 );
			$leave_status['pending']  = (int) ( $counts['2']['count'] ?? 0 );
			$leave_status['rejected'] = (int) ( $counts['3']['count'] ?? 0 );
		}

		// --- Who is out (approved leave: this month + next month) -------
		// Mirrors the legacy "Who is out" widget, which lists both This Month
		// and Next Month approved leave, each row optionally flagged half-day
		// (day_status_id 2 = Morning, 3 = Afternoon).
		$this_month_leaves = (array) erp_hr_get_current_month_leave_list();
		$next_month_leaves = (array) erp_hr_get_next_month_leave_list();
		$todays_birthdays  = (array) erp_hr_get_todays_birthday();
		$coming_birthdays  = (array) erp_hr_get_next_seven_days_birthday();

		// Resolve every row's designation in one batch rather than one
		// `Employee` object per row.
		$this->prime_designations(
			array_merge(
				wp_list_pluck( $this_month_leaves, 'user_id' ),
				wp_list_pluck( $next_month_leaves, 'user_id' ),
				wp_list_pluck( $todays_birthdays, 'user_id' ),
				wp_list_pluck( $coming_birthdays, 'user_id' )
			)
		);

		/**
		 * Filters whether the viewer gets the company-wide "Who is out" list.
		 *
		 * Names and dates only, never the leave type or reason. Return false to
		 * keep the list to HR managers.
		 *
		 * @param bool $show       Default true.
		 * @param bool $is_manager Whether the viewer is an HR manager.
		 */
		if ( ! $is_manager && ! apply_filters( 'erp_hr_v2_dashboard_show_who_is_out', true, $is_manager ) ) {
			$this_month_leaves = [];
			$next_month_leaves = [];
		}

		$on_leave = [];
		foreach ( $this_month_leaves as $leave ) {
			$on_leave[] = $this->prepare_on_leave_row( $leave, 'this_month' );
		}
		foreach ( $next_month_leaves as $leave ) {
			$on_leave[] = $this->prepare_on_leave_row( $leave, 'next_month' );
		}

		// --- About to end (manager-only): contractual + trainee employees
		// whose job period ends within 21 days (legacy "About to end" widget,
		// gated to managers). -------------------------------------------
		$about_to_end = [ 'contract' => [], 'trainee' => [] ];
		if ( $is_manager ) {
			$about_to_end = $this->about_to_end_employees();
		}

		// --- Birthdays ---------------------------------------------------
		$birthdays_today    = $this->birthday_people( $todays_birthdays, $is_manager );
		$birthdays_upcoming = $this->birthday_people( $coming_birthdays, $is_manager );

		// --- Upcoming holidays (today → +30 days) -----------------------
		// Any holiday that overlaps the window, soonest first: one already under
		// way still counts, and one ending on day 30 (stored `23:59:59`) is kept.
		// `erp_hr_get_holidays()` filters `start >= from AND end <= to` unordered.
		$holidays     = [];
		$holiday_rows = \WeDevs\ERP\HRM\Models\LeaveHoliday::select( [ 'id', 'title', 'start', 'end', 'description' ] )
			->where( 'end', '>=', current_time( 'Y-m-d' ) . ' 00:00:00' )
			->where( 'start', '<=', gmdate( 'Y-m-d', strtotime( '+30 days', current_time( 'timestamp' ) ) ) . ' 23:59:59' )
			->orderBy( 'start', 'ASC' )
			->orderBy( 'id', 'ASC' )
			->get()
			->toArray();
		$holiday_rows = erp_array_to_object( $holiday_rows );
		foreach ( (array) $holiday_rows as $holiday ) {
			$holidays[] = [
				'id'          => (int) ( $holiday->id ?? 0 ),
				'title'       => $this->cast_string_or_null( $holiday->title ?? '' ) ?? '',
				// Bare calendar days, not instants: the rows end at `23:59:59`, and
				// an ISO datetime rendered in the viewer's timezone tips that onto
				// the next date — the widget listed a single-day holiday as
				// "Aug 10 – Aug 11". Same fix as `HolidaysController`.
				'start'       => $this->cast_calendar_day( $holiday->start ?? null ),
				'end'         => $this->cast_calendar_day( $holiday->end ?? null ),
				'description' => $this->cast_string_or_null( $holiday->description ?? '' ),
			];
		}

		// --- Latest announcements ---------------------------------------
		// Mirrors the legacy "Latest Announcement" widget: managers see the 5
		// most recent published announcements (no per-user read state), everyone
		// else sees their assigned announcements with a per-user read/unread flag.
		$announcements = [];
		if ( $is_manager ) {
			$posts = erp_hr_get_announcements( [ 'numberposts' => 5, 'post_status' => 'publish' ] );
			foreach ( (array) $posts as $post ) {
				$announcements[] = [
					'id'      => (int) $post->ID,
					'title'   => $this->cast_string_or_null( AnnouncementsController::plain_title( (string) $post->post_title ) ) ?? __( '(no title)', 'erp' ),
					'excerpt' => $this->announcement_excerpt( (int) $post->ID ),
					'date'    => $this->cast_date_iso( $post->post_date ),
					'read'    => true,
				];
			}
		} else {
			$assigned = erp_hr_employee_dashboard_announcement( get_current_user_id() );
			foreach ( (array) $assigned as $row ) {
				$announcements[] = [
					'id'      => (int) ( $row->post_id ?? $row->ID ?? 0 ),
					'title'   => $this->cast_string_or_null( AnnouncementsController::plain_title( (string) ( $row->post_title ?? '' ) ) ) ?? __( '(no title)', 'erp' ),
					'excerpt' => $this->announcement_excerpt( (int) ( $row->post_id ?? $row->ID ?? 0 ) ),
					'date'    => $this->cast_date_iso( $row->post_date ?? null ),
					'read'    => ( $row->status ?? 'unread' ) === 'read',
				];
			}
		}

		// --- Charts ------------------------------------------------------
		$charts = [
			'headcount_trend' => $this->headcount_trend(),
			'gender'          => $this->gender_split(),
			'departments'     => $this->department_distribution( (array) $departments ),
			'leave_status'    => $leave_status,
		];

		$payload = [
			'is_hr_manager' => $this->cast_bool( $is_manager ),
			'summary'       => [
				'total_employees'      => $total_employees,
				'total_departments'    => count( (array) $departments ),
				'total_designations'   => count( (array) $designations ),
				'pending_requests'     => $pending_requests,
				'present_today'        => $this->present_today(),
			],
			'on_leave'           => $on_leave,
			'about_to_end'       => $about_to_end,
			'birthdays_today'    => $birthdays_today,
			'birthdays_upcoming' => $birthdays_upcoming,
			'holidays_upcoming'  => $holidays,
			'announcements'      => $announcements,
			'charts'             => $charts,
			// Pro modules push meaningful summary widgets here via the filter below;
			// the React dashboard renders each entry under "Upcoming Holidays".
			'pro_widgets'        => [],
		];

		/**
		 * Filter the HR dashboard payload.
		 *
		 * Active pro modules (recruitment, assets, reimbursement, attendance,
		 * payroll) append a widget to `pro_widgets` — each: `id`, `title`,
		 * optional `icon`/`to`, a `stats` list (`label` + `value`) and/or an
		 * `items` list (`label` + optional `meta`/`to`). Manager-gated figures
		 * should respect `$is_manager`.
		 *
		 * @since 1.13.5
		 *
		 * @param array $payload    Dashboard payload.
		 * @param bool  $is_manager Whether the current user is an HR manager.
		 */
		$payload = (array) apply_filters( 'erp_hr_v2_dashboard', $payload, $this->cast_bool( $is_manager ) );

		return rest_ensure_response( $payload );
	}

	/**
	 * 12-month active-headcount series ending this month (oldest → newest).
	 *
	 * Same derivation as the Headcount report / `views/reporting/headcount.php`.
	 *
	 * @return array
	 */
	private function headcount_trend(): array {
		$this_month = current_time( 'Y-m-01' );
		$trend      = [];

		for ( $i = 0; $i <= 11; $i++ ) {
			$month   = gmdate( 'Y-m', strtotime( $this_month . " -$i months" ) );
			$trend[] = [
				'month' => $month,
				'count' => (int) erp_hr_get_headcount( $month, '', 'month' ),
			];
		}

		return array_reverse( $trend );
	}

	/**
	 * Active-employee gender split (mirrors `erp_hr_get_gender_count()`).
	 *
	 * @return array
	 */
	private function gender_split(): array {
		$counts = (array) erp_hr_get_gender_count();

		return [
			'male'   => (int) ( $counts['male'] ?? 0 ),
			'female' => (int) ( $counts['female'] ?? 0 ),
			'other'  => (int) ( $counts['other'] ?? 0 ),
		];
	}

	/**
	 * Active-employee count per department (top 8, descending).
	 *
	 * @param array $departments Department objects (id + title).
	 *
	 * @return array
	 */
	private function department_distribution( array $departments ): array {
		global $wpdb;

		$rows = $wpdb->get_results(
			"SELECT department, COUNT(*) AS total
			 FROM {$wpdb->prefix}erp_hr_employees
			 WHERE status = 'active' AND deleted_at IS NULL AND department > 0
			 GROUP BY department",
			ARRAY_A
		);

		$by_id = [];
		foreach ( (array) $rows as $row ) {
			$by_id[ (int) $row['department'] ] = (int) $row['total'];
		}

		$out = [];
		foreach ( $departments as $department ) {
			$id = (int) ( $department->id ?? 0 );
			if ( ! $id || empty( $by_id[ $id ] ) ) {
				continue;
			}
			$out[] = [
				'name'  => $this->cast_string_or_null( $department->title ?? '' ) ?? '',
				'count' => $by_id[ $id ],
			];
		}

		usort( $out, static function ( $a, $b ) {
			return $b['count'] <=> $a['count'];
		} );

		// Eight bars at most; past that the smaller departments share one bar,
		// so the chart still adds up to everyone with a department.
		if ( count( $out ) > 8 ) {
			$rest  = array_slice( $out, 7 );
			$out   = array_slice( $out, 0, 7 );
			$out[] = [
				'name'  => __( 'Other departments', 'erp' ),
				'count' => array_sum( array_column( $rest, 'count' ) ),
			];
		}

		return $out;
	}

	/**
	 * Map a birthday employee collection to display rows.
	 *
	 * The free birthday functions return only `user_id` (+ `date_of_birth` for
	 * the upcoming list), so the name + avatar are resolved per user.
	 *
	 * @param mixed $collection Birthday employee collection.
	 * @param bool  $is_manager Whether the viewer is an HR manager.
	 *
	 * @return array
	 */
	private function birthday_people( $collection, bool $is_manager ): array {
		$people = [];

		// Recipients the current user has already wished this year (persisted
		// "sent" state so the button stays disabled after a refresh).
		$wished = array_map( 'intval', (array) get_user_meta( get_current_user_id(), $this->birthday_wish_meta_key(), true ) );

		foreach ( (array) $collection as $row ) {
			$user_id = (int) ( $row->user_id ?? 0 );
			if ( ! $user_id ) {
				continue;
			}

			$user = get_user_by( 'ID', $user_id );

			$people[] = [
				'user_id'       => $user_id,
				'name'          => $user instanceof \WP_User ? ( $this->cast_string_or_null( $user->display_name ) ?? '' ) : '',
				'avatar_url'    => get_avatar_url( $user_id, [ 'size' => 40 ] ) ?: '',
				'designation'   => $this->designation_title( $user_id ),
				// Coworkers get the day, only HR gets the year.
				'date_of_birth' => $is_manager
					? $this->cast_date_iso( $row->date_of_birth ?? null )
					: $this->birthday_without_year( $row->date_of_birth ?? null ),
				'wished'        => in_array( $user_id, $wished, true ),
			];
		}

		return $people;
	}

	/**
	 * A birthday as this year's calendar day (`YYYY-MM-DD`), so the list can
	 * still print "October 7" without the payload carrying the year of birth.
	 *
	 * @param mixed $value Stored date of birth.
	 *
	 * @return string|null
	 */
	private function birthday_without_year( $value ): ?string {
		$timestamp = \is_string( $value ) && 0 !== strpos( $value, '0000-00-00' ) ? strtotime( $value ) : false;

		if ( ! $timestamp ) {
			return null;
		}

		$month = (int) gmdate( 'n', $timestamp );
		$day   = (int) gmdate( 'j', $timestamp );
		$year  = (int) current_time( 'Y' );

		// 29 February only exists in a leap year.
		while ( ! checkdate( $month, $day, $year ) ) {
			$year++;
		}

		return sprintf( '%04d-%02d-%02d', $year, $month, $day );
	}

	/**
	 * Per-user, per-year meta key holding the recipients this user has already
	 * sent a birthday wish to (so the "Sent" state survives a page refresh).
	 *
	 * @return string
	 */
	private function birthday_wish_meta_key(): string {
		return '_erp_hr_birthday_wishes_' . wp_date( 'Y' );
	}

	/**
	 * Shape a "who is out" leave row.
	 *
	 * @param mixed  $leave  Leave row (from `erp_hr_get_*_month_leave_list()`).
	 * @param string $period 'this_month' | 'next_month'.
	 *
	 * @return array
	 */
	private function prepare_on_leave_row( $leave, string $period ): array {
		$day_status_id = (int) ( $leave->day_status_id ?? 1 );

		return [
			'user_id'       => (int) ( $leave->user_id ?? 0 ),
			'name'          => $this->cast_string_or_null( $leave->display_name ?? '' ) ?? '',
			'avatar_url'    => get_avatar_url( (int) ( $leave->user_id ?? 0 ), [ 'size' => 40 ] ) ?: '',
			'designation'   => $this->designation_title( (int) ( $leave->user_id ?? 0 ) ),
			'start_date'    => $this->ts_to_iso( $leave->start_date ?? null ),
			'end_date'      => $this->ts_to_iso( $leave->end_date ?? null ),
			'period'        => $period,
			// 1 = full day (no badge), 2 = Morning half-day, 3 = Afternoon half-day.
			'day_status_id' => $day_status_id,
			'day_status'    => $day_status_id > 1 && function_exists( 'erp_hr_leave_request_get_day_statuses' )
				? ( $this->cast_string_or_null( erp_hr_leave_request_get_day_statuses( $day_status_id ) ) ?? '' )
				: '',
		];
	}

	/**
	 * Designation titles keyed by user id, filled by `prime_designations()`.
	 *
	 * @var array
	 */
	private $designations = [];

	/**
	 * Load the designation title of a set of employees in one batch.
	 *
	 * @param array $user_ids Employee WP user ids.
	 *
	 * @return void
	 */
	private function prime_designations( array $user_ids ): void {
		foreach ( erp_hr_get_employee_display_data( $user_ids ) as $user_id => $employee ) {
			$this->designations[ $user_id ] = $employee['designation_title'];
		}
	}

	/**
	 * Resolve an employee's designation title for the who-is-out / birthday rows.
	 *
	 * @param int $user_id Employee WP user id.
	 *
	 * @return string Designation title, or '' when none.
	 */
	private function designation_title( int $user_id ): string {
		if ( ! $user_id ) {
			return '';
		}

		if ( \array_key_exists( $user_id, $this->designations ) ) {
			return $this->cast_string_or_null( $this->designations[ $user_id ] ) ?? '';
		}

		$employee = new \WeDevs\ERP\HRM\Employee( $user_id );

		return $this->cast_string_or_null( $employee->get_designation( 'view' ) ) ?? '';
	}

	/**
	 * One-line plain-text excerpt for an announcement row (Figma: cropped
	 * description under the title).
	 *
	 * @param int $post_id Announcement post id.
	 *
	 * @return string Trimmed excerpt, or '' when empty.
	 */
	private function announcement_excerpt( int $post_id ): string {
		if ( ! $post_id ) {
			return '';
		}

		// Shared excerpt: keeps "&", "<" and ">" as written (wp_strip_all_tags left "&amp;").
		$excerpt = AnnouncementsController::build_excerpt( (string) get_post_field( 'post_content', $post_id ), 14 );

		return $this->cast_string_or_null( $excerpt ) ?? '';
	}

	/**
	 * Contractual + trainee employees whose job period ends within 21 days.
	 *
	 * Mirrors `erp_hr_dashboard_widget_about_to_end()`: reads each employee's
	 * `end_date` user-meta, keeps those 1–20 days out, splits by type and sorts
	 * ascending by end date. Legacy bounded only the *distance*, never the
	 * direction, so it listed already-expired periods too; both now keep
	 * strictly future dates.
	 *
	 * @return array{contract:array,trainee:array}
	 */
	private function about_to_end_employees(): array {
		$contract = [];
		$trainee  = [];

		$today = date_create( current_time( 'Y-m-d' ) );
		$users = (array) erp_hr_get_contractual_employee();

		// One meta query for the whole list instead of one per employee.
		update_meta_cache( 'user', array_map( 'intval', wp_list_pluck( $users, 'user_id' ) ) );

		foreach ( $users as $user ) {
			$user_id  = (int) ( $user->user_id ?? 0 );
			$end_date = $user_id ? (string) get_user_meta( $user_id, 'end_date', true ) : '';

			if ( ! $user_id || '' === $end_date ) {
				continue;
			}

			$end = date_create( $end_date );
			if ( ! $end ) {
				continue;
			}

			$diff = date_diff( $today, $end );

			// "About to end" means the period is still running: keep strictly
			// future end dates inside the 21-day window. `invert` is 1 when
			// `$end` sits *behind* today, so the previous `!== 1` kept exactly
			// the contracts that had already expired and dropped every one HR
			// could still act on.
			if ( 0 !== $diff->invert || $diff->days <= 0 || $diff->days >= 21 ) {
				continue;
			}

			$employee = new \WeDevs\ERP\HRM\Employee( $user_id );
			$row      = [
				'user_id'  => $user_id,
				'name'     => $this->cast_string_or_null( $employee->get_full_name() ) ?? '',
				'end_date' => $this->cast_date_iso( $end_date ),
			];

			if ( 'contract' === ( $user->type ?? '' ) ) {
				$contract[] = $row;
			} elseif ( 'trainee' === ( $user->type ?? '' ) ) {
				$trainee[] = $row;
			}
		}

		$sort_by_end = static function ( $a, $b ) {
			return strcmp( (string) ( $a['end_date'] ?? '' ), (string) ( $b['end_date'] ?? '' ) );
		};
		usort( $contract, $sort_by_end );
		usort( $trainee, $sort_by_end );

		return [ 'contract' => $contract, 'trainee' => $trainee ];
	}

	/**
	 * Convert a stored unix timestamp (leave dates are stored as timestamps) to
	 * an ISO-8601 date. Returns null for empty/invalid input.
	 *
	 * @param mixed $value Unix timestamp.
	 *
	 * @return string|null
	 */
	private function ts_to_iso( $value ): ?string {
		if ( $value === null || $value === '' ) {
			return null;
		}
		if ( ! is_numeric( $value ) ) {
			// Already a date string — defer to the shared caster.
			return $this->cast_date_iso( $value );
		}
		// Leave/holiday dates are calendar days stored as the instant of
		// site-local midnight — format in the site timezone (`wp_date`), not
		// UTC, or the day shifts back one for positive-offset sites.
		return wp_date( 'Y-m-d', (int) $value );
	}

	/**
	 * How many active employees are checked in on today's roster.
	 *
	 * Only ERP Pro Attendance records presence. Without it there is nothing to
	 * count, so this is null and the dashboard leaves the card out.
	 *
	 * @since 2.0.0
	 *
	 * @return int|null
	 */
	private function present_today(): ?int {
		global $wpdb;

		if ( ! function_exists( 'erp_att_get_all_attendance' ) ) {
			return null;
		}

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT( DISTINCT ds.user_id ) FROM {$wpdb->prefix}erp_attendance_date_shift AS ds
				INNER JOIN {$wpdb->prefix}erp_hr_employees AS e ON e.user_id = ds.user_id AND e.status = 'active'
				WHERE ds.date = %s AND ds.present = 1",
				erp_current_datetime()->format( 'Y-m-d' )
			)
		);
	}
}
