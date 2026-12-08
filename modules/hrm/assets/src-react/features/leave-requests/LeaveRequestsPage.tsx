/**
 * `/leave/requests` route — central leave-request queue.
 *
 * Layout follows the Employees table conventions exactly: status tabs on the
 * left of the toolbar, a search box + Filter funnel on the right, a collapsible
 * secondary filter row (`LeaveRequestsFilters`), and the shared paginated table
 * (`LeaveRequestsTable` + `OrgPagination`, identical to `EmployeesTable`'s).
 *
 * This file owns the query/selection state and the moderate/delete/bulk flows;
 * the filter row and the table are presentational siblings. Approve / reject /
 * delete delegate (server-side) to the unchanged v1 model layer, so balance
 * adjustments, status-history rows, e-mail notifications and cascade delete all
 * stay.
 */

import { addAction, removeAction } from '@wordpress/hooks';
import { Button, Input, toast } from '@wedevs/plugin-ui';
import { CalendarDays, Check, Plus, Search, Trash2, X } from 'lucide-react';
import { useContext, useEffect, useMemo, useRef, useState } from 'react';
import type { JSX } from 'react';

import { RequestsActionSlot } from '../requests/RequestsActionSlot';
import { RequestsCountsContext, RequestsTabContext } from '../requests/requests-tab-context';

import { TYPE_OPTIONS } from '@/features/employee-create/options';
import { loadLookup } from '@/features/employees/filters/lookups';
import type { LookupOption } from '@/features/employees/filters/lookups';
import { CapabilityGate } from '@/shared/components/CapabilityGate';
import { EmptyState } from '@/shared/components/EmptyState';
import { ErrorBoundary } from '@/shared/components/ErrorBoundary';
import { FilterButton } from '@/shared/components/FilterButton';
import { StatusTabs } from '@/shared/components/StatusTabs';
import { TableSkeleton } from '@/shared/components/TableSkeleton';
import { TextButton } from '@/shared/components/TextButton';
import { useBoot } from '@/shared/hooks/useBoot';
import { useCan } from '@/shared/hooks/useCan';
import { __, sprintf } from '@/shared/i18n';
import { ACTIONS } from '@/shared/filters';
import { useModalParam } from '@/shared/useModalParam';
import type { ApiError } from '@/shared/utils/apiFetch';

import { OrgDeleteDialog } from '../org/OrgDeleteDialog';
import { OrgPagination } from '../org/OrgPagination';
import { LeaveRequestModerateDialog } from './LeaveRequestModerateDialog';
import { LeaveRequestsFilters } from './LeaveRequestsFilters';
import { LeaveRequestsTable } from './LeaveRequestsTable';
import { NewLeaveRequestDialog } from './NewLeaveRequestDialog';
import type { LeaveRequest } from './types';
import type { LeaveTypeOption } from './useLeaveRequests';
import { useLeaveRequests } from './useLeaveRequests';
import { siteToday } from '@/shared/utils/date';

/**
 * Status tabs. `4` (Forwarded) only exists when ERP Pro's Advanced Leave
 * multilevel approval is on — without a tab of its own a forwarded request
 * belonged to no tab at all, so `All` disagreed with the sum of the others and
 * the request fell out of the approver's queue entirely.
 *
 * The flag is the sub-feature, not the module: free drops the `4` bucket from its
 * own counts unless `erp_pro_multilevel_approval` is on, so the tab has to come
 * and go on the same condition. Requests already at status 4 stay under "All",
 * named and approvable, when it is off.
 */
const STATUS_TABS: ReadonlyArray< { value: number; label: string; module?: string } > = [
	{ value: 0, label: __( 'All', 'erp' ) },
	{ value: 2, label: __( 'Pending', 'erp' ) },
	{ value: 4, label: __( 'Forwarded', 'erp' ), module: 'advanced_leave_multilevel' },
	{ value: 1, label: __( 'Approved', 'erp' ) },
	{ value: 3, label: __( 'Rejected', 'erp' ) },
];

const SEARCH_DEBOUNCE_MS = 350;

function LeaveRequestsInner(): JSX.Element {
	const canManage = useCan( 'erp_leave_manage' );
	// A department lead approves and rejects their team's requests; the list
	// route already scopes them to the departments they lead.
	const canModerate = useCan( 'erp_leave_moderate' );
	// A lead may not moderate their own request (only `erp_leave_manage` may).
	const currentUserId = useBoot().currentUserId;
	// Which pro sub-modules are on — decides whether the Forwarded tab exists.
	const activeModules = useBoot().modules ?? [];

	// Default to the Pending tab — the requests needing action.
	const inTabs = useContext( RequestsTabContext );
	const [ status, setStatus ] = useState( 2 );
	const [ leaveId, setLeaveId ] = useState( 0 );
	// Open on the present year, so the list is not years of history; the
	// filter keeps whatever the user picks after that (0 = all years).
	const [ year, setYear ] = useState( () => siteToday().getFullYear() );
	const [ departmentId, setDepartmentId ] = useState( 0 );
	const [ designationId, setDesignationId ] = useState( 0 );
	const [ employmentType, setEmploymentType ] = useState( '' );
	const [ startDate, setStartDate ] = useState( '' );
	const [ endDate, setEndDate ] = useState( '' );
	// Default order is by leave date: leave still to come first (soonest first),
	// then past leave. HR reads the list as "who is off next", not "who applied last".
	const [ orderby, setOrderby ] = useState( 'upcoming' );
	const [ order, setOrder ] = useState< 'asc' | 'desc' >( 'asc' );
	const [ searchInput, setSearchInput ] = useState( '' );
	const [ search, setSearch ] = useState( '' );
	const [ showFilters, setShowFilters ] = useState( false );
	const [ page, setPage ] = useState( 1 );
	const [ perPage, setPerPage ] = useState( 20 );

	const rangeStart = startDate;
	const rangeEnd = endDate;

	const {
		rows,
		total,
		counts,
		loading,
		error,
		reload,
		approve,
		reject,
		remove,
		bulk,
		loadLeaveTypes,
	} = useLeaveRequests( {
		status,
		leaveId,
		year,
		departmentId,
		designationId,
		type: employmentType,
		search,
		startDate: rangeStart,
		endDate: rangeEnd,
		orderby,
		order,
		page,
		perPage,
	} );

	const [ leaveTypes, setLeaveTypes ] = useState<
		readonly LeaveTypeOption[]
	>( [] );
	const [ departments, setDepartments ] = useState< readonly LookupOption[] >(
		[]
	);
	const [ designations, setDesignations ] = useState<
		readonly LookupOption[]
	>( [] );
	const [ moderate, setModerate ] = useState< {
		action: 'approve' | 'reject';
		request: LeaveRequest;
	} | null >( null );
	const [ deleting, setDeleting ] = useState< LeaveRequest | null >( null );
	// Create modal open-state lives in the URL (`?form=new`) so a browser
	// refresh re-opens it.
	const [ formParam, setFormParam ] = useModalParam( 'form' );
	const [ busy, setBusy ] = useState( false );
	const [ moderateError, setModerateError ] = useState< string | null >(
		null
	);
	const [ selected, setSelected ] = useState< ReadonlySet< number > >(
		new Set()
	);
	const [ bulkDeleting, setBulkDeleting ] = useState( false );

	const totalPages = Math.max( 1, Math.ceil( total / perPage ) );

	// Debounced search → committed query.
	useEffect( () => {
		const id = window.setTimeout(
			() => setSearch( searchInput ),
			SEARCH_DEBOUNCE_MS
		);
		return () => window.clearTimeout( id );
	}, [ searchInput ] );

	useEffect( () => {
		setPage( 1 );
	}, [
		status,
		leaveId,
		year,
		departmentId,
		designationId,
		employmentType,
		rangeStart,
		rangeEnd,
		orderby,
		order,
		search,
	] );

	// Toggle sort: same column flips direction, a new column starts ascending.
	function handleSort( column: string ): void {
		if ( orderby === 'upcoming' && column === 'start_date' ) {
			// The default order already reads as Duration ascending; a click flips it.
			setOrderby( 'start_date' );
			setOrder( 'desc' );
		} else if ( orderby === column ) {
			setOrder( ( prev ) => ( prev === 'asc' ? 'desc' : 'asc' ) );
		} else {
			setOrderby( column );
			setOrder( 'asc' );
		}
	}

	useEffect( () => {
		let active = true;
		void loadLeaveTypes().then( ( list ) => {
			if ( active ) {
				setLeaveTypes( list );
			}
		} );
		return () => {
			active = false;
		};
	}, [ loadLeaveTypes ] );

	// Department + Designation options reuse the shared lookup cache (same
	// source as the Employees-table filters).
	useEffect( () => {
		let active = true;
		void loadLookup( 'departments' ).then( ( list ) => {
			if ( active ) {
				setDepartments( list );
			}
		} );
		void loadLookup( 'designations' ).then( ( list ) => {
			if ( active ) {
				setDesignations( list );
			}
		} );
		return () => {
			active = false;
		};
	}, [] );

	const yearOptions = useMemo( () => {
		const now = siteToday().getFullYear();
		const years: Array< { value: string; label: string } > = [
			{ value: '', label: __( 'All Years', 'erp' ) },
		];
		for ( let y = now + 1; y >= now - 5; y-- ) {
			years.push( { value: String( y ), label: String( y ) } );
		}
		return years;
	}, [] );

	const leaveTypeFilterOpts = useMemo(
		() => [
			{ value: '', label: __( 'All Types', 'erp' ) },
			...leaveTypes.map( ( t ) => ( {
				value: String( t.value ),
				label: t.label,
			} ) ),
		],
		[ leaveTypes ]
	);

	const departmentOpts = useMemo(
		() => [
			{ value: '', label: __( 'All Departments', 'erp' ) },
			...departments.map( ( d ) => ( {
				value: String( d.id ),
				label: d.title,
			} ) ),
		],
		[ departments ]
	);

	const designationOpts = useMemo(
		() => [
			{ value: '', label: __( 'All Designations', 'erp' ) },
			...designations.map( ( d ) => ( {
				value: String( d.id ),
				label: d.title,
			} ) ),
		],
		[ designations ]
	);

	const employmentTypeOpts = useMemo(
		() => [
			{ value: '', label: __( 'All Employment Types', 'erp' ) },
			...TYPE_OPTIONS.map( ( t ) => ( {
				value: t.value,
				label: t.label,
			} ) ),
		],
		[]
	);

	const dateFilterActive = Boolean( rangeStart && rangeEnd );
	const activeFilterCount =
		( leaveId ? 1 : 0 ) +
		( year ? 1 : 0 ) +
		( departmentId ? 1 : 0 ) +
		( designationId ? 1 : 0 ) +
		( employmentType ? 1 : 0 ) +
		( dateFilterActive ? 1 : 0 );
	const filterButtonActive = showFilters || activeFilterCount > 0;

	function openModerate(
		action: 'approve' | 'reject',
		request: LeaveRequest
	): void {
		setModerateError( null );
		setModerate( { action, request } );
	}

	async function handleModerate( reason: string ): Promise< void > {
		if ( ! moderate ) {
			return;
		}
		setBusy( true );
		setModerateError( null );
		try {
			if ( moderate.action === 'approve' ) {
				const res = await approve( moderate.request.id, reason );
				toast.success( res?.message || __( 'Leave request approved.', 'erp' ) );
			} else {
				const res = await reject( moderate.request.id, reason );
				toast.success( res?.message || __( 'Leave request rejected.', 'erp' ) );
			}
			setModerate( null );
		} catch ( raw ) {
			setModerateError(
				( raw as ApiError )?.message ??
					__( 'Could not update the request.', 'erp' )
			);
		} finally {
			setBusy( false );
		}
	}

	async function handleDelete(): Promise< void > {
		if ( ! deleting ) {
			return;
		}
		setBusy( true );
		try {
			await remove( deleting.id );
			toast.success( __( 'Leave request deleted.', 'erp' ) );
			setDeleting( null );
		} catch ( raw ) {
			toast.error(
				( raw as ApiError )?.message ??
					__( 'Could not delete the request.', 'erp' )
			);
			setDeleting( null );
		} finally {
			setBusy( false );
		}
	}

	// Clear the selection whenever the visible rows change (filter / page / reload).
	useEffect( () => {
		setSelected( new Set() );
	}, [ rows ] );

	// A pro module can move a request through its own endpoint — Advanced Leave's
	// Forward dialog does. Listen for its refresh request so the row stops showing
	// a status it no longer has.
	useEffect( () => {
		addAction(
			ACTIONS.LEAVE_REQUESTS_REFRESH_REQUESTED,
			'erp-hr/leave-requests',
			() => {
				void reload();
			}
		);
		return () => {
			removeAction( ACTIONS.LEAVE_REQUESTS_REFRESH_REQUESTED, 'erp-hr/leave-requests' );
		};
	}, [ reload ] );

	// Inside People > Requests, refetch the tab badges whenever these counts move
	// (approve, reject, delete, a new request, a pro Forward), not just once.
	const refreshRequestCounts = useContext( RequestsCountsContext );
	const countsKey = [ counts.all, counts.pending, counts.approved, counts.rejected, counts.forwarded ].join( '|' );
	const lastCountsKey = useRef< string | null >( null );
	useEffect( () => {
		if ( loading ) {
			return;
		}
		if ( null !== lastCountsKey.current && lastCountsKey.current !== countsKey ) {
			refreshRequestCounts();
		}
		lastCountsKey.current = countsKey;
	}, [ countsKey, loading, refreshRequestCounts ] );

	const allOnPageSelected =
		rows.length > 0 && rows.every( ( r ) => selected.has( r.id ) );

	function toggleAll(): void {
		setSelected(
			allOnPageSelected ? new Set() : new Set( rows.map( ( r ) => r.id ) )
		);
	}

	function toggleOne( id: number ): void {
		setSelected( ( prev ) => {
			const next = new Set( prev );
			if ( next.has( id ) ) {
				next.delete( id );
			} else {
				next.add( id );
			}
			return next;
		} );
	}

	async function runBulk(
		action: 'approve' | 'reject' | 'delete'
	): Promise< void > {
		const ids = [ ...selected ];
		if ( ids.length === 0 ) {
			return;
		}
		setBusy( true );
		try {
			const failed = await bulk( action, ids );
			if ( failed > 0 ) {
				toast.error(
					sprintf(
						action === 'approve'
							/* translators: 1: requests not approved, 2: requests selected */
							? __( '%1$d of %2$d request(s) could not be approved.', 'erp' )
							: action === 'reject'
							/* translators: 1: requests not rejected, 2: requests selected */
							? __( '%1$d of %2$d request(s) could not be rejected.', 'erp' )
							/* translators: 1: requests not deleted, 2: requests selected */
							: __( '%1$d of %2$d request(s) could not be deleted.', 'erp' ),
						failed,
						ids.length
					)
				);
			} else {
				toast.success(
					action === 'approve'
						? __( 'Selected requests approved.', 'erp' )
						: action === 'reject'
						? __( 'Selected requests rejected.', 'erp' )
						: __( 'Selected requests deleted.', 'erp' )
				);
			}
			setSelected( new Set() );
			setBulkDeleting( false );
		} catch ( raw ) {
			toast.error(
				( raw as ApiError )?.message ??
					__( 'Bulk action failed.', 'erp' )
			);
		} finally {
			setBusy( false );
		}
	}

	return (
		<section className="mx-auto w-full max-w-full">
			{ inTabs ? (
				canManage ? (
					<RequestsActionSlot>
						<Button className="h-10 gap-1.5 px-4" onClick={ () => setFormParam( 'new' ) }>
							<Plus size={ 16 } aria-hidden="true" />
							{ __( 'New Request', 'erp' ) }
						</Button>
					</RequestsActionSlot>
				) : null
			) : (
				<header className="mb-6 flex flex-wrap items-center justify-between gap-4">
					<h1 className="text-2xl font-bold leading-8 text-foreground">
						{ __( 'Leave Requests', 'erp' ) }
					</h1>
					{ canManage ? (
						<Button
							className="h-10 gap-1.5 px-4"
							onClick={ () => setFormParam( 'new' ) }
						>
							<Plus size={ 16 } aria-hidden="true" />
							{ __( 'New Request', 'erp' ) }
						</Button>
					) : null }
				</header>
			) }

			<div className="rounded-[10px] border border-border bg-card shadow-sm">
				{ /* Toolbar — status tabs (left) + search + filter funnel (right). */ }
				<div className="flex flex-wrap items-center justify-between gap-3 border-b border-border px-4 pt-3 pb-2">
					<StatusTabs
						tabs={ STATUS_TABS.filter(
							( tab ) => ! tab.module || activeModules.includes( tab.module )
						).map( ( tab ) => ( {
							value: tab.value,
							label: tab.label,
							count:
								tab.value === 0
									? counts.all
									: tab.value === 1
									? counts.approved
									: tab.value === 2
									? counts.pending
									: tab.value === 4
									? counts.forwarded
									: counts.rejected,
						} ) ) }
						value={ status }
						onChange={ setStatus }
						ariaLabel={ __( 'Leave request status', 'erp' ) }
					/>
					<div className="flex items-center gap-3">
						<div className="relative">
							<Search
								size={ 16 }
								aria-hidden="true"
								className="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-muted-foreground"
							/>
							<Input
								type="search"
								value={ searchInput }
								onChange={ ( e ) =>
									setSearchInput( e.target.value )
								}
								placeholder={ __( 'Search name or employee ID', 'erp' ) }
								className="h-9 w-60 rounded-md border-border pl-9 text-sm"
								aria-label={ __(
									'Search leave requests by employee',
									'erp'
								) }
							/>
						</div>
						<FilterButton
							active={ filterButtonActive }
							count={ activeFilterCount }
							onToggle={ () => setShowFilters( ( prev ) => ! prev ) }
						/>
					</div>
				</div>

				{ filterButtonActive ? (
					<LeaveRequestsFilters
						leaveId={ leaveId }
						onLeaveId={ setLeaveId }
						year={ year }
						onYear={ setYear }
						departmentId={ departmentId }
						onDepartmentId={ setDepartmentId }
						designationId={ designationId }
						onDesignationId={ setDesignationId }
						employmentType={ employmentType }
						onEmploymentType={ setEmploymentType }
						startDate={ startDate }
						onStartDate={ setStartDate }
						endDate={ endDate }
						onEndDate={ setEndDate }
						leaveTypeOptions={ leaveTypeFilterOpts }
						yearOptions={ yearOptions }
						departmentOptions={ departmentOpts }
						designationOptions={ designationOpts }
						employmentTypeOptions={ employmentTypeOpts }
					/>
				) : null }

				{ canManage && selected.size > 0 ? (
					<div className="flex flex-wrap items-center gap-3 border-b border-border bg-primary/5 px-4 py-2.5">
						<span className="text-sm font-medium text-foreground">
							{ sprintf(
								__( '%d selected', 'erp' ),
								selected.size
							) }
						</span>
						<div className="flex items-center gap-2">
							<Button
								size="sm"
								variant="outline"
								disabled={ busy }
								onClick={ () => void runBulk( 'approve' ) }
								className="h-8 gap-1.5"
							>
								<Check size={ 16 } aria-hidden="true" />{ ' ' }
								{ __( 'Approve', 'erp' ) }
							</Button>
							<Button
								size="sm"
								variant="outline"
								disabled={ busy }
								onClick={ () => void runBulk( 'reject' ) }
								className="h-8 gap-1.5 border-destructive text-destructive hover:border-destructive hover:text-destructive"
							>
								<X size={ 16 } aria-hidden="true" />{ ' ' }
								{ __( 'Reject', 'erp' ) }
							</Button>
							<Button
								size="sm"
								variant="outline"
								disabled={ busy }
								onClick={ () => setBulkDeleting( true ) }
								className="h-8 gap-1.5 border-destructive text-destructive hover:border-destructive hover:text-destructive"
							>
								<Trash2 size={ 16 } aria-hidden="true" />{ ' ' }
								{ __( 'Delete', 'erp' ) }
							</Button>
						</div>
						<TextButton onClick={ () => setSelected( new Set() ) }>
							{ __( 'Clear', 'erp' ) }
						</TextButton>
					</div>
				) : null }

				{ error ? (
					<p className="p-6 text-sm text-destructive">{ error }</p>
				) : loading ? (
					<TableSkeleton rows={ 6 } />
				) : rows.length === 0 ? (
					// Only a filter or search the user set counts as "filtered"; an
					// empty status tab (Pending is the default) is not a filter.
					activeFilterCount > 0 || search ? (
						<EmptyState
							size="page"
							icon={ CalendarDays }
							title={ __( 'No leave requests match these filters.', 'erp' ) }
							description={ __( 'Change or clear the search and filters to see more requests.', 'erp' ) }
						/>
					) : 0 === status || 0 === counts.all ? (
						<EmptyState
							size="page"
							icon={ CalendarDays }
							title={ __( 'No leave requests yet.', 'erp' ) }
							description={ __( 'Time off your people ask for shows up here for you to approve. Add a request for an employee, or let them apply from their dashboard.', 'erp' ) }
							action={ canManage ? (
								<Button className="h-10 gap-1.5 px-4" onClick={ () => setFormParam( 'new' ) }>
									<Plus size={ 16 } aria-hidden="true" />
									{ __( 'New Request', 'erp' ) }
								</Button>
							) : undefined }
						/>
					) : (
						<EmptyState
							size="page"
							icon={ CalendarDays }
							title={ __( 'No leave requests with this status.', 'erp' ) }
							description={ __( 'Requests move between these tabs as they are approved or rejected. Open the All tab to see every request.', 'erp' ) }
						/>
					)
				) : (
					<LeaveRequestsTable
						rows={ rows }
						canManage={ canManage }
						canModerate={ canModerate }
						currentUserId={ currentUserId }
						selected={ selected }
						allOnPageSelected={ allOnPageSelected }
						statusFilter={ status }
						orderby={ orderby === 'upcoming' ? 'start_date' : orderby }
						order={ order }
						onSort={ handleSort }
						onToggleAll={ toggleAll }
						onToggleOne={ toggleOne }
						onModerate={ openModerate }
						onDelete={ setDeleting }
					/>
				) }

				{ ! error && ! loading && total > 0 ? (
					<OrgPagination
						page={ page }
						totalPages={ totalPages }
						total={ total }
						perPage={ perPage }
						onPage={ setPage }
						onPerPage={ ( n ) => {
							setPerPage( n );
							setPage( 1 );
						} }
					/>
				) : null }
			</div>

			<NewLeaveRequestDialog
				open={ formParam !== null }
				onClose={ () => setFormParam( null ) }
				onSubmitted={ () => {
					setFormParam( null );
					toast.success( __( 'Leave request submitted.', 'erp' ) );
					void reload();
				} }
			/>

			<LeaveRequestModerateDialog
				open={ moderate !== null }
				action={ moderate?.action ?? 'approve' }
				request={ moderate?.request ?? null }
				busy={ busy }
				error={ moderateError }
				onConfirm={ ( reason ) => void handleModerate( reason ) }
				onCancel={ () => setModerate( null ) }
			/>

			<OrgDeleteDialog
				open={ deleting !== null }
				title={ __( 'Delete leave request?', 'erp' ) }
				description={
					deleting
						? sprintf(
								__(
									'%1$s’s %2$s request will be permanently deleted and any used balance restored. This cannot be undone.',
									'erp'
								),
								deleting.name,
								deleting.policy_name
						  )
						: ''
				}
				busy={ busy }
				onConfirm={ () => void handleDelete() }
				onCancel={ () => setDeleting( null ) }
			/>

			<OrgDeleteDialog
				open={ bulkDeleting }
				title={ __( 'Delete selected requests?', 'erp' ) }
				description={ sprintf(
					__(
						'%d leave request(s) will be permanently deleted and any used balance restored. This cannot be undone.',
						'erp'
					),
					selected.size
				) }
				busy={ busy }
				onConfirm={ () => void runBulk( 'delete' ) }
				onCancel={ () => setBulkDeleting( false ) }
			/>
		</section>
	);
}

export function LeaveRequestsPage(): JSX.Element {
	return (
		<CapabilityGate caps={ [ 'erp_leave_moderate' ] }>
			<ErrorBoundary>
				<LeaveRequestsInner />
			</ErrorBoundary>
		</CapabilityGate>
	);
}
