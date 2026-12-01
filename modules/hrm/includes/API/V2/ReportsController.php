<?php
/**
 * WP-ERP HR — `erp/v2/reports` REST controller (read-only, FREE reports).
 *
 * Endpoints:
 *   GET /erp/v2/reports                        — report catalogue (key/title/description).
 *   GET /erp/v2/reports/age-profile            — age breakdown by department.
 *   GET /erp/v2/reports/gender-profile         — gender ratio.
 *   GET /erp/v2/reports/blood-group            — blood group split + active employee list.
 *   GET /erp/v2/reports/headcount              — headcount-by-month chart + active list.
 *   GET /erp/v2/reports/salary-history         — compensation history per active employee.
 *   GET /erp/v2/reports/years-of-service       — hire anniversaries grouped by month/day.
 *   GET /erp/v2/reports/leaves                 — employee-based leave matrix (spent/days per policy).
 *   GET /erp/v2/reports/leaves/form-options    — filter pickers for the leaves report.
 *
 * Mirrors the legacy reporting views in modules/hrm/views/reporting/* and the
 * `LeaveReportEmployeeBased` WP_List_Table. The legacy admin renders these
 * directly in PHP (no AJAX); this controller exposes the exact same data via the
 * same data functions: `erp_hr_get_age_breakdown_data()`,
 * `erp_hr_get_gender_ratio_data()`, `erp_hr_get_headcount()`,
 * `erp_get_leave_report()`, `erp_hr_get_reports()`. The legacy menu gates the
 * Reports page on the HR-manager role (`erp_hr_manager`), so every route here
 * uses that same gate. No write paths exist; `erp/v1` stays untouched.
 */

namespace WeDevs\ERP\HRM\API\V2;

use WeDevs\ERP\HRM\Employee;
use WeDevs\ERP\HRM\Models\Employee as EmployeeModel;
use WeDevs\ERP\HRM\Models\FinancialYear;
use WeDevs\ERP\HRM\Models\LeavePolicy;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

\defined( 'ABSPATH' ) || exit;

class ReportsController extends RestController {

	/**
	 * @var string
	 */
	protected $rest_base = 'reports';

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
					'callback'            => [ $this, 'get_catalogue' ],
					'permission_callback' => [ $this, 'permission_view' ],
				],
			]
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/age-profile',
			[
				[
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => [ $this, 'get_age_profile' ],
					'permission_callback' => [ $this, 'permission_view' ],
				],
			]
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/gender-profile',
			[
				[
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => [ $this, 'get_gender_profile' ],
					'permission_callback' => [ $this, 'permission_view' ],
				],
			]
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/blood-group',
			[
				[
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => [ $this, 'get_blood_group_profile' ],
					'permission_callback' => [ $this, 'permission_view' ],
				],
			]
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/headcount',
			[
				[
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => [ $this, 'get_headcount' ],
					'permission_callback' => [ $this, 'permission_view' ],
					'args'                => [
						'year'       => [
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_text_field',
							// Empty and -1 both mean "this year" (legacy select).
							'validate_callback' => static function ( $value ) {
								return \is_scalar( $value ) && ( \in_array( (string) $value, [ '', '-1' ], true ) || 1 === preg_match( '/^\d{4}$/', (string) $value ) );
							},
						],
						'department' => [
							'type'              => 'integer',
							'sanitize_callback' => 'absint',
						],
					],
				],
			]
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/salary-history',
			[
				[
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => [ $this, 'get_salary_history' ],
					'permission_callback' => [ $this, 'permission_view' ],
				],
			]
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/years-of-service',
			[
				[
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => [ $this, 'get_years_of_service' ],
					'permission_callback' => [ $this, 'permission_view' ],
				],
			]
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/leaves/form-options',
			[
				[
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => [ $this, 'get_leaves_form_options' ],
					'permission_callback' => [ $this, 'permission_view' ],
				],
			]
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/leaves',
			[
				[
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => [ $this, 'get_leaves' ],
					'permission_callback' => [ $this, 'permission_view' ],
					'args'                => $this->leaves_collection_params(),
				],
			]
		);
	}

	/**
	 * Permission — the Reports menu is gated on the HR-manager role (`erp_hr_manager`)
	 * in modules/hrm/includes/Admin/AdminMenu.php. Match that exactly.
	 *
	 * @return bool
	 */
	public function permission_view(): bool {
		return $this->permission_cap( erp_hr_get_manager_role() );
	}

	// -----------------------------------------------------------------
	// Catalogue
	// -----------------------------------------------------------------

	/**
	 * GET /reports — the free report catalogue (mirrors erp_hr_get_reports()).
	 *
	 * @return WP_REST_Response
	 */
	public function get_catalogue(): WP_REST_Response {
		$reports = erp_hr_get_reports();
		$items   = [];

		foreach ( $reports as $key => $report ) {
			$items[] = [
				'key'         => (string) $key,
				'title'       => $this->cast_string_or_null( $report['title'] ?? '' ) ?? '',
				'description' => $this->cast_string_or_null( $report['description'] ?? '' ) ?? '',
			];
		}

		return rest_ensure_response( $items );
	}

	// -----------------------------------------------------------------
	// Age profile
	// -----------------------------------------------------------------

	/**
	 * GET /reports/age-profile.
	 *
	 * @return WP_REST_Response
	 */
	public function get_age_profile(): WP_REST_Response {
		// Employed today, the same rule as the Head Count list.
		$data = erp_hr_get_age_breakdown_data( current_time( 'Y-m-d' ) );
		$rows = [];

		foreach ( (array) $data as $row ) {
			$rows[] = [
				'department' => $this->cast_string_or_null( $row->department ?? '' ) ?? '',
				'under_18'   => (int) ( $row->_under18 ?? 0 ),
				'age_18_25'  => (int) ( $row->_18_to_25 ?? 0 ),
				'age_26_35'  => (int) ( $row->_26_to_35 ?? 0 ),
				'age_36_45'  => (int) ( $row->_36_to_45 ?? 0 ),
				'age_46_55'  => (int) ( $row->_46_to_55 ?? 0 ),
				'age_56_65'  => (int) ( $row->_56_to_65 ?? 0 ),
				'age_65_plus' => (int) ( $row->_65_plus ?? 0 ),
			];
		}

		return rest_ensure_response( [ 'rows' => $rows ] );
	}

	// -----------------------------------------------------------------
	// Gender profile
	// -----------------------------------------------------------------

	/**
	 * GET /reports/gender-profile.
	 *
	 * @return WP_REST_Response
	 */
	public function get_gender_profile(): WP_REST_Response {
		$data = erp_hr_get_gender_ratio_data();
		$rows = [];

		// erp_hr_get_gender_ratio_data() returns null when there are no employees.
		foreach ( (array) $data as $row ) {
			$rows[] = [
				'gender'     => $this->cast_string_or_null( $row->gender ?? '' ) ?? '',
				'count'      => (int) ( $row->count ?? 0 ),
				'percentage' => $this->cast_string_or_null( $row->percentage ?? '' ) ?? '0%',
			];
		}

		// By-department breakdown (mirrors views/reporting/gender-profile.php's
		// "Employee Gender Ratio By Department" table + stacked bar). For each
		// department, `erp_hr_get_gender_count( $dept_id )` returns the active
		// male / female / other counts. The `other` bucket is labelled
		// "Unspecified" in the UI. Legacy caps the view at the department query's
		// default (20); we return all departments for a complete breakdown.
		$by_department = [];

		if ( function_exists( 'erp_hr_get_departments' ) && function_exists( 'erp_hr_get_gender_count' ) ) {
			foreach ( (array) erp_hr_get_departments( [ 'number' => -1 ] ) as $department ) {
				$counts = (array) erp_hr_get_gender_count( (int) ( $department->id ?? 0 ) );

				$by_department[] = [
					'department' => $this->cast_string_or_null( $department->title ?? '' ) ?? '',
					'male'       => (int) ( $counts['male'] ?? 0 ),
					'female'     => (int) ( $counts['female'] ?? 0 ),
					'other'      => (int) ( $counts['other'] ?? 0 ),
				];
			}
		}

		return rest_ensure_response(
			[
				'rows'          => $rows,
				'by_department' => $by_department,
			]
		);
	}

	// -----------------------------------------------------------------
	// Blood group profile
	// -----------------------------------------------------------------

	/**
	 * GET /reports/blood-group.
	 *
	 * Active employees grouped by the `blood_group` user meta: one row per group
	 * (plus "Unspecified" for anyone without one) and a Total row, each with a
	 * count and percentage, and the employee list behind them.
	 *
	 * @return WP_REST_Response
	 */
	public function get_blood_group_profile(): WP_REST_Response {
		global $wpdb;

		$groups = [ 'a+', 'a-', 'b+', 'b-', 'ab+', 'ab-', 'o+', 'o-' ];

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$results = (array) $wpdb->get_results(
			"SELECT e.user_id, e.employee_id, d.title AS department, um.meta_value AS blood_group
			FROM {$wpdb->prefix}erp_hr_employees AS e
			LEFT JOIN {$wpdb->usermeta} AS um ON um.user_id = e.user_id AND um.meta_key = 'blood_group'
			LEFT JOIN {$wpdb->prefix}erp_hr_depts AS d ON d.id = e.department
			WHERE e.status = 'active'
			ORDER BY e.user_id"
		);

		$counts    = array_fill_keys( array_merge( $groups, [ '' ] ), 0 );
		$employees = [];

		foreach ( $results as $row ) {
			$group = strtolower( trim( (string) $row->blood_group ) );
			if ( ! in_array( $group, $groups, true ) ) {
				$group = '';
			}
			++$counts[ $group ];

			$employees[] = [
				'user_id'     => (int) $row->user_id,
				'employee_id' => (string) $row->employee_id,
				'name'        => erp_hr_get_employee_name( (int) $row->user_id ),
				'department'  => (string) $row->department,
				'blood_group' => $group,
			];
		}

		usort( $employees, static fn( $a, $b ) => strcasecmp( $a['name'], $b['name'] ) );

		$total = count( $results );
		$rows  = [];

		foreach ( $counts as $group => $count ) {
			$rows[] = [
				'group'      => $group,
				'label'      => '' === $group ? __( 'Unspecified', 'erp' ) : strtoupper( $group ),
				'count'      => $count,
				'percentage' => $total ? round( $count * 100 / $total, 2 ) . '%' : '0%',
			];
		}

		$rows[] = [
			'group'      => 'total',
			'label'      => __( 'Total', 'erp' ),
			'count'      => $total,
			'percentage' => $total ? '100%' : '0%',
		];

		return rest_ensure_response(
			[
				'rows'      => $rows,
				'employees' => $employees,
			]
		);
	}

	// -----------------------------------------------------------------
	// Headcount
	// -----------------------------------------------------------------

	/**
	 * GET /reports/headcount?year=&department= .
	 *
	 * Mirrors views/reporting/headcount.php: the monthly headcount series of the
	 * selected year (January to the current month for the running year), the active
	 * total, the year dropdown range, and the filtered active employee list.
	 *
	 * @param WP_REST_Request $request Request.
	 *
	 * @return WP_REST_Response
	 */
	public function get_headcount( WP_REST_Request $request ): WP_REST_Response {
		global $wpdb;

		$company_starts = erp_get_option( 'gen_com_start', 'erp_settings_general' );
		$start_year     = $company_starts ? (int) gmdate( 'Y', strtotime( $company_starts ) ) : (int) current_time( 'Y' );
		$current_year   = (int) current_time( 'Y' );

		$raw_year   = $request['year'];
		$query_year = ( $raw_year !== null && '' !== $raw_year && '-1' !== (string) $raw_year )
			? (string) $raw_year
			: gmdate( 'Y' );

		// A year that has not started has no headcount yet.
		if ( (int) $query_year > $current_year ) {
			$query_year = (string) $current_year;
		}

		$raw_dept   = $request['department'];
		$query_dept = ( $raw_dept !== null && '' !== $raw_dept && '-1' !== (string) $raw_dept )
			? (int) $raw_dept
			: '';

		$this_month = $query_year ? gmdate( $query_year . '-12-01' ) : current_time( 'Y-m-01' );

		$current_month = current_time( 'Y-m' );

		$chart = [];
		for ( $i = 0; $i <= 11; $i++ ) {
			$month   = gmdate( 'Y-m', strtotime( $this_month . " -$i months" ) );

			// The running year stops at this month: a month that has not started
			// has no headcount, and plotting one drew hires dated in the future.
			if ( $month > $current_month ) {
				continue;
			}

			$chart[] = [
				'month' => $month,
				'count' => (int) erp_hr_get_headcount( $month, $query_dept, 'month' ),
			];
		}
		// Oldest month first (the view builds newest-first then plots by timestamp).
		$chart = array_reverse( $chart );

		// Employed on the "as of" day (today, or the last day of a past year): hired
		// by then and not yet gone. A future hire is not counted yet, and someone
		// leaving later in the year still is. No hire date ('0000-00-00' or NULL)
		// counts as hired, as Total Employees counts every active employee. A
		// trashed employee keeps `status = 'active'`; only `deleted_at` marks them.
		$as_of = ( $query_year && $query_year < (int) current_time( 'Y' ) ) ? $query_year . '-12-31' : current_time( 'Y-m-d' );

		$user_all = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT user_id, department FROM {$wpdb->prefix}erp_hr_employees
				WHERE deleted_at IS NULL AND ( hiring_date IS NULL OR hiring_date <= %s )
				AND ( status = 'active' OR ( termination_date IS NOT NULL AND termination_date <> '0000-00-00' AND termination_date >= %s ) )",
				$as_of,
				$as_of
			)
		);
		$total_emp_count = count( $user_all );
		$user_filtered   = [];

		foreach ( $user_all as $user ) {
			if ( $query_dept && $user->department != $query_dept ) {
				continue;
			}

			$user_filtered[] = (int) $user->user_id;
		}

		// One batched load for the whole list: an `Employee` object per row cost
		// thousands of queries on a few hundred employees.
		$people    = erp_hr_get_employee_display_data( $user_filtered, 60 );
		$employees = [];
		foreach ( $user_filtered as $user_id ) {
			if ( ! isset( $people[ $user_id ] ) ) {
				continue;
			}

			$employee    = $people[ $user_id ];
			$employees[] = [
				'user_id'          => (int) $employee['user_id'],
				'employee_id'      => $this->cast_string_or_null( $employee['employee_id'] ),
				'name'             => $this->cast_string_or_null( $employee['display_name'] ) ?? '',
				'avatar'           => $employee['avatar'] ?: null,
				'hire_date'        => $this->cast_date_iso( $employee['hiring_date'] ),
				// `Employee::__get()` resolves `foo` through `get_foo()`. There is no
				// `get_designation_title()` and no `get_location_name()`, so those two
				// names fell through every branch and returned null — both columns
				// rendered as em dashes for employees that had a job title and a work
				// location. `job_title` and `work_location` are the accessors that
				// exist. (`department_title` works only because a deprecated
				// `get_department_title()` happens to be there.)
				'designation'      => $this->cast_string_or_null( $employee['designation_title'] ),
				'department'       => $this->cast_string_or_null( $employee['department_title'] ),
				'location'         => $this->cast_string_or_null( $employee['location_name'] ),
				'status'           => $this->cast_string_or_null( $employee['status'] ),
			];
		}

		// Year dropdown range (descending, like the legacy <select>).
		$years = [];
		for ( $y = $current_year; $y >= $start_year; $y-- ) {
			$years[] = $y;
		}

		// Department dropdown (legacy used erp_hr_get_departments_dropdown_raw()).
		$departments = [];
		foreach ( erp_hr_get_departments( [ 'number' => '-1' ] ) as $department ) {
			$departments[] = [
				'id'    => (int) $department->id,
				'label' => $this->cast_string_or_null( $department->title ) ?? '',
			];
		}

		return rest_ensure_response( [
			'chart'       => $chart,
			'total'       => $total_emp_count,
			'employees'   => $employees,
			'years'       => $years,
			'departments' => $departments,
			'filters'     => [
				'year'       => (string) $query_year,
				'department' => $query_dept === '' ? null : (int) $query_dept,
			],
		] );
	}

	// -----------------------------------------------------------------
	// Salary history
	// -----------------------------------------------------------------

	/**
	 * GET /reports/salary-history.
	 *
	 * @return WP_REST_Response
	 */
	public function get_salary_history(): WP_REST_Response {
		global $wpdb;

		$all_user_id = $wpdb->get_col( "SELECT user_id FROM {$wpdb->prefix}erp_hr_employees WHERE status = 'active' AND deleted_at IS NULL ORDER BY hiring_date DESC" );
		$rows        = [];

		// Every compensation entry in one query, newest first, instead of one
		// `Employee` object and one history query per employee.
		$histories = [];
		$history_rows = $wpdb->get_results(
			"SELECT user_id, type, category, date
			 FROM {$wpdb->prefix}erp_hr_employee_history
			 WHERE module = 'compensation'
			   AND user_id IN ( SELECT user_id FROM {$wpdb->prefix}erp_hr_employees WHERE status = 'active' AND deleted_at IS NULL )
			 ORDER BY date DESC, id DESC"
		);
		foreach ( (array) $history_rows as $history ) {
			$histories[ (int) $history->user_id ][] = $history;
		}

		$all_user_id = array_values( array_filter( array_map( 'intval', (array) $all_user_id ), static function ( $user_id ) use ( $histories ) {
			return isset( $histories[ $user_id ] );
		} ) );
		$people      = erp_hr_get_employee_display_data( $all_user_id, 60 );

		foreach ( $all_user_id as $user_id ) {
			if ( empty( $people[ $user_id ]['user_id'] ) ) {
				continue;
			}

			$employee = $people[ $user_id ];

			// `Employee::get_job_histories()` returns the 30 latest entries.
			foreach ( \array_slice( $histories[ $user_id ], 0, 30 ) as $line => $compensation ) {
				$rows[] = [
					'user_id'     => (int) $employee['user_id'],
					'employee_id' => $this->cast_string_or_null( $employee['employee_id'] ),
					// Name shown only on the first row per employee (legacy rowspan behaviour).
					'name'        => 0 === $line ? ( $this->cast_string_or_null( $employee['display_name'] ) ?? '' ) : '',
					'avatar'      => 0 === $line ? ( $employee['avatar'] ?: null ) : null,
					'date'        => $this->cast_date_iso( $compensation->date ?? '' ),
					'pay_rate'    => $this->cast_string_or_null( $compensation->type ?? '' ),
					'pay_type'    => $this->cast_string_or_null( $compensation->category ?? '' ),
				];
			}
		}

		return rest_ensure_response( [ 'rows' => $rows ] );
	}

	// -----------------------------------------------------------------
	// Years of service
	// -----------------------------------------------------------------

	/**
	 * GET /reports/years-of-service.
	 *
	 * Mirrors views/reporting/years-of-service.php: employees employed today grouped by
	 * hire month then day, each carrying the completed years of service.
	 *
	 * @return WP_REST_Response
	 */
	public function get_years_of_service(): WP_REST_Response {
		global $wpdb;

		// Employed today, the same rule as the Head Count list: hired by today and
		// active, or leaving on a later date.
		$as_of       = current_time( 'Y-m-d' );
		$all_user_id = array_map(
			'intval',
			(array) $wpdb->get_col(
				$wpdb->prepare(
					"SELECT user_id FROM {$wpdb->prefix}erp_hr_employees
					WHERE deleted_at IS NULL AND ( hiring_date IS NULL OR hiring_date <= %s )
					AND ( status = 'active' OR ( termination_date IS NOT NULL AND termination_date <> '0000-00-00' AND termination_date >= %s ) )",
					$as_of,
					$as_of
				)
			)
		);
		$people      = erp_hr_get_employee_display_data( $all_user_id, 60 );
		$hire_data   = [];

		foreach ( $all_user_id as $user_id ) {
			if ( ! isset( $people[ $user_id ] ) ) {
				continue;
			}

			$employee = $people[ $user_id ];

			// No hire date, no anniversary: '0000-00-00' would parse as year 0.
			if ( empty( $employee['hiring_date'] ) || '0000-00-00' === $employee['hiring_date'] ) {
				continue;
			}

			$date     = date_parse_from_format( 'Y-m-d', $employee['hiring_date'] );
			$month    = (int) $date['month'];
			$day      = (int) $date['day'];

			if ( $month <= 0 ) {
				continue;
			}

			// Completed years of service, from the full date rather than by
			// subtracting calendar years (which called someone hired in December
			// "1 year" on 1 January). Anyone still in their first year keeps a
			// row with `years = 0`: this is an anniversary report, and the cohort
			// whose first anniversary is coming up is precisely the one that must
			// not be dropped — v1 lists them too.
			$years     = 0;
			$hired_ts  = strtotime( (string) $employee['hiring_date'] );

			if ( $hired_ts ) {
				$hired = date_create( gmdate( 'Y-m-d', $hired_ts ) );
				$today = date_create( wp_date( 'Y-m-d' ) );

				if ( $hired && $today && $hired <= $today ) {
					$years = (int) $hired->diff( $today )->y;
				}
			}

			$hire_data[ $month ][ $day ][] = [
				'user_id'     => (int) $employee['user_id'],
				'name'        => $this->cast_string_or_null( $employee['display_name'] ) ?? '',
				'avatar'      => $employee['avatar'] ?: null,
				'hiring_date' => $this->cast_date_iso( $employee['hiring_date'] ),
				'years'       => $years,
			];
		}

		ksort( $hire_data );

		$months = [];
		foreach ( $hire_data as $month => $days ) {
			ksort( $days );

			$day_rows = [];
			foreach ( $days as $day => $people ) {
				$day_rows[] = [
					'day'    => (int) $day,
					'people' => $people,
				];
			}

			$months[] = [
				'month'      => (int) $month,
				'month_name' => gmdate( 'F', mktime( 0, 0, 0, (int) $month, 1 ) ),
				'days'       => $day_rows,
			];
		}

		return rest_ensure_response( [ 'months' => $months ] );
	}

	// -----------------------------------------------------------------
	// Leaves
	// -----------------------------------------------------------------

	/**
	 * Collection params for the leaves report (mirror LeaveReportEmployeeBased filters).
	 *
	 * @return array
	 */
	private function leaves_collection_params(): array {
		return [
			'page'                   => [
				'type'              => 'integer',
				'default'           => 1,
				'minimum'           => 1,
				'sanitize_callback' => 'absint',
			],
			'per_page'               => [
				'type'              => 'integer',
				'default'           => 20,
				'minimum'           => 1,
				'maximum'           => 100,
				'sanitize_callback' => 'absint',
			],
			'filter_year'            => [
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			],
			'filter_designation'     => [
				'type'              => 'integer',
				'sanitize_callback' => 'absint',
			],
			'filter_department'      => [
				'type'              => 'integer',
				'sanitize_callback' => 'absint',
			],
			'filter_employment_type' => [
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			],
			'start'                  => [
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			],
			'end'                    => [
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			],
		];
	}

	/**
	 * GET /reports/leaves/form-options — filter pickers for the leaves report.
	 *
	 * @return WP_REST_Response
	 */
	public function get_leaves_form_options(): WP_REST_Response {
		$financial_years = [];
		foreach ( FinancialYear::all() as $fy ) {
			$financial_years[] = [
				'id'    => (int) $fy->id,
				'label' => $this->cast_string_or_null( $fy->fy_name ) ?? '',
			];
		}

		$designations = [];
		foreach ( erp_hr_get_designations( [ 'number' => '-1' ] ) as $designation ) {
			$designations[] = [
				'id'    => (int) $designation->id,
				'label' => $this->cast_string_or_null( $designation->title ) ?? '',
			];
		}

		$departments = [];
		foreach ( erp_hr_get_departments( [ 'number' => '-1' ] ) as $department ) {
			$departments[] = [
				'id'    => (int) $department->id,
				'label' => $this->cast_string_or_null( $department->title ) ?? '',
			];
		}

		$employment_types = [];
		foreach ( erp_hr_get_employee_types() as $key => $title ) {
			$employment_types[] = [
				'value' => (string) $key,
				'label' => $this->cast_string_or_null( $title ) ?? '',
			];
		}

		$current_f_year = erp_hr_get_financial_year_from_date();

		return rest_ensure_response( [
			'financial_years'  => $financial_years,
			'designations'     => $designations,
			'departments'      => $departments,
			'employment_types' => $employment_types,
			'current_f_year'   => ! empty( $current_f_year ) ? (int) $current_f_year->id : 0,
		] );
	}

	/**
	 * GET /reports/leaves — employee-based leave matrix.
	 *
	 * Mirrors LeaveReportEmployeeBased::prepare_items(): paginate active
	 * employees (optionally filtered by designation/department/type), build the
	 * per-policy columns, and fill each cell from erp_get_leave_report().
	 *
	 * @param WP_REST_Request $request Request.
	 *
	 * @return WP_REST_Response
	 */
	public function get_leaves( WP_REST_Request $request ): WP_REST_Response {
		global $wpdb;

		$policy_tbl     = "{$wpdb->prefix}erp_hr_leave_policies";
		$leave_name_tbl = "{$wpdb->prefix}erp_hr_leaves";

		$policies = LeavePolicy::select( "$leave_name_tbl.name", "$policy_tbl.id", "$policy_tbl.leave_id" )
			->leftJoin( $leave_name_tbl, "$policy_tbl.leave_id", '=', "$leave_name_tbl.id" )
			->get();

		// Columns keyed by leave_id (legacy get_columns()).
		$columns = [];
		$seen    = [];
		foreach ( $policies as $policy ) {
			$leave_id = (int) $policy->leave_id;
			if ( isset( $seen[ $leave_id ] ) ) {
				continue;
			}
			$seen[ $leave_id ] = true;
			$columns[]         = [
				'leave_id' => $leave_id,
				'name'     => $this->cast_string_or_null( $policy->name ) ?? '',
			];
		}

		$f_year         = erp_hr_get_financial_year_from_date();
		$current_f_year = ! empty( $f_year ) ? (int) $f_year->id : 0;

		$page     = max( 1, (int) ( $request['page'] ?? 1 ) );
		$per_page = (int) ( $request['per_page'] ?? 20 );
		if ( $per_page < 1 ) {
			$per_page = 20;
		}
		// Each row runs several queries, so cap the page like the other v2 lists.
		$per_page = min( 100, $per_page );
		$offset   = ( $page - 1 ) * $per_page;

		$selected_designation = $request['filter_designation'] !== null ? (int) $request['filter_designation'] : 0;
		$selected_department  = $request['filter_department'] !== null ? (int) $request['filter_department'] : 0;
		$selected_type        = $request['filter_employment_type'] !== null ? (string) $request['filter_employment_type'] : '';
		$selected_f_year      = ( $request['filter_year'] !== null && '' !== $request['filter_year'] )
			? (string) $request['filter_year']
			: (string) $current_f_year;
		$start_date           = $request['start'] !== null && '' !== $request['start'] ? (string) $request['start'] : null;
		$end_date             = $request['end'] !== null && '' !== $request['end'] ? (string) $request['end'] : null;

		// Everyone employed at some point in the period, so leave taken by someone
		// who has since left still shows: active, or gone on/after the period start.
		global $wpdb;
		$fy_start     = $wpdb->get_var( $wpdb->prepare( "SELECT start_date FROM {$wpdb->prefix}erp_hr_financial_years WHERE id = %d", (int) $selected_f_year ) );
		$period_start = $start_date ? gmdate( 'Y-m-d', strtotime( $start_date ) ) : ( $fy_start ? erp_current_datetime()->setTimestamp( (int) $fy_start )->format( 'Y-m-d' ) : current_time( 'Y-m-d' ) );

		$query = EmployeeModel::where(
			static function ( $q ) use ( $period_start ) {
				$q->where( 'status', 'active' )->orWhere( 'termination_date', '>=', $period_start );
			}
		)->select( 'user_id' )->orderBy( 'hiring_date', 'desc' );

		if ( $selected_department && -1 != $selected_department ) {
			$query->where( 'department', $selected_department );
		}

		if ( $selected_designation && -1 != $selected_designation ) {
			$query->where( 'designation', $selected_designation );
		}

		if ( $selected_type && '-1' != $selected_type ) {
			$query->where( 'type', $selected_type );
		}

		$total_count = $query->count();

		$employees_obj = $query->skip( $offset )->take( $per_page )->get()->toArray();
		$employees     = wp_list_pluck( $employees_obj, 'user_id' );

		$reports = erp_get_leave_report( $employees, $selected_f_year, $start_date, $end_date );

		$rows = [];
		foreach ( $employees as $user_id ) {
			$user_id = (int) $user_id;
			$user    = get_user_by( 'ID', $user_id );

			$cells = [];
			$report = isset( $reports[ $user_id ] ) ? $reports[ $user_id ] : [];

			foreach ( $columns as $column ) {
				$leave_id = $column['leave_id'];

				if ( isset( $report[ $leave_id ] ) ) {
					$summary  = $report[ $leave_id ];
					$cells[ (string) $leave_id ] = [
						'spent' => (float) ( $summary['spent'] ?? 0 ),
						'days'  => (float) ( $summary['days'] ?? 0 ),
					];
				} else {
					$cells[ (string) $leave_id ] = null;
				}
			}

			$employee = new Employee( $user_id );
			$rows[] = [
				'user_id' => $user_id,
				'name'    => $this->full_name( $user ),
				'avatar'  => $employee->get_avatar_url( 60 ) ?: null,
				'cells'   => $cells,
			];
		}

		$response = rest_ensure_response( [
			'columns'        => $columns,
			'rows'           => $rows,
			'current_f_year' => $current_f_year,
		] );

		return $this->paginate( $response, $request, (int) $total_count, $per_page );
	}

	/**
	 * Build a user's full name (first middle last), like LeaveReportEmployeeBased.
	 *
	 * @param \WP_User|false $user User.
	 *
	 * @return string
	 */
	private function full_name( $user ): string {
		if ( ! $user instanceof \WP_User ) {
			return '';
		}

		$name = [];
		if ( $user->first_name ) {
			$name[] = $user->first_name;
		}
		if ( $user->middle_name ) {
			$name[] = $user->middle_name;
		}
		if ( $user->last_name ) {
			$name[] = $user->last_name;
		}

		$full = trim( implode( ' ', $name ) );

		return '' !== $full ? $full : ( $this->cast_string_or_null( $user->display_name ) ?? '' );
	}
}
