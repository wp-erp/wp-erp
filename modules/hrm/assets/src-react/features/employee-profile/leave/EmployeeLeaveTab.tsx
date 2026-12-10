/**
 * Leave tab for the single-employee profile (read-only).
 *
 * Top: per-policy balance for the current financial year (entitlement / spent /
 * scheduled / available). Bottom: the leave request history with resolved status labels.
 * Requesting/approving leave is a follow-up; this surfaces what the v1 model
 * already tracks.
 */

import { Button, Select, SelectContent, SelectItem, SelectTrigger, SelectValue, Spinner, toast } from '@wedevs/plugin-ui';
import { useSelect } from '@wordpress/data';
import { CalendarDays, Plus } from 'lucide-react';
import { useState } from 'react';
import type { JSX } from 'react';

import { EmptyState } from '@/shared/components/EmptyState';
import { StatusPill } from '@/shared/components/StatusPill';
import { leaveStatusTone } from '@/shared/components/status-tones';
import { useCan } from '@/shared/hooks/useCan';
import { __, sprintf } from '@/shared/i18n';
import { storeName as meStoreName } from '@/stores/me';
import type { MeUser } from '@/stores/me/types';
import { formatCalendarDate, parseServerDate } from '@/shared/utils/date';

import { LeaveRequestDialog } from './LeaveRequestDialog';
import { useEmployeeLeave } from './useEmployeeLeave';
import type { LeaveFilters } from './useEmployeeLeave';

// v1 leave-request status codes: 1 approved, 2 pending, 3 rejected.
function formatDate( iso: string | null ): string {
	// The site-time calendar day, so another timezone cannot move it a day.
	const date = parseServerDate( iso ? iso.slice( 0, 10 ) : iso );
	if ( ! date ) {
		return '—';
	}
	return date.toLocaleDateString( undefined, { month: 'short', day: 'numeric' } );
}

function dateRange( start: string | null, end: string | null ): string {
	if ( ! start ) {
		return '—';
	}
	if ( ! end || start === end ) {
		return formatDate( start );
	}
	return `${ formatDate( start ) } – ${ formatDate( end ) }`;
}

function num( value: number ): string {
	return Number.isInteger( value ) ? String( value ) : value.toFixed( 2 );
}

const SELECT_CLASS =
	'h-8 cursor-pointer rounded-md border border-border bg-card pl-2 pr-6 text-xs font-medium text-foreground focus:border-primary focus:outline-none';

// Accent palette for the leave-balance cards (cycled by index).
const BALANCE_COLORS = [ '#3b82f6', '#ef4444', '#22c55e', '#ec4899', '#a78bfa', '#f59e0b' ];

export function EmployeeLeaveTab( { userId, targetCaps = {} }: { readonly userId: number; readonly targetCaps?: Readonly< Record< string, boolean > > } ): JSX.Element {
	const [ filters, setFilters ] = useState< LeaveFilters >( {} );
	const { data, loading, error, refetch } = useEmployeeLeave( userId, filters );
	const meta = data?.meta;
	const currentUserId = useSelect(
		( select ) => ( select( meStoreName ) as { getUser: () => MeUser | null } ).getUser()?.id ?? 0,
		[],
	);
	// Managers can file for anyone (primitive cap); an employee can file for
	// their OWN profile (self meta-cap) even without the primitive cap.
	// A user without an employee record (an administrator) has no leave to
	// file on their own profile; the server refuses it.
	const isEmployee = useCan( 'employee' );
	const canCreate = ( useCan( 'erp_leave_create_request' ) || Boolean( targetCaps.erp_leave_create_request ) || userId === currentUserId )
		&& ( userId !== currentUserId || isEmployee );
	const [ showRequest, setShowRequest ] = useState( false );

	if ( error ) {
		return <p className="rounded-[10px] border border-border bg-card p-6 text-sm text-destructive">{ error }</p>;
	}

	if ( loading || ! data ) {
		return (
			<div className="flex items-center justify-center gap-2 rounded-[10px] border border-border bg-card p-10 text-sm text-muted-foreground">
				<Spinner className="size-4" />
				{ __( 'Loading leave…', 'erp' ) }
			</div>
		);
	}

	return (
		<div className="space-y-6">
			{ /* Balance per policy */ }
			<section className="overflow-hidden rounded-[10px] bg-card shadow-sm">
				{ /* Rule inset to the card padding, like every other card. As a
				     border-b on this header it ran edge to edge, which read as a
				     different component next to Employment. */ }
				<header className="flex items-center justify-between gap-4 px-6 py-4">
					<h2 className="mt-0 text-2xl font-bold leading-tight tracking-tight text-foreground">{ __( 'Leave Balance', 'erp' ) }</h2>
					{ canCreate ? (
						<Button variant="outline" size="sm" className="h-9 gap-1.5 px-4" onClick={ () => setShowRequest( true ) }>
							<Plus size={ 16 } aria-hidden="true" />
							{ __( 'Request Leave', 'erp' ) }
						</Button>
					) : null }
				</header>
				<div className="mx-6 mb-4 h-px bg-border" />
				{ data.summary.length === 0 ? (
					<EmptyState
						size="compact"
						icon={ CalendarDays }
						title={ __( 'No leave policies assigned.', 'erp' ) }
						description={ __( 'Leave days show up here once a leave policy is assigned to this person on the Leave Entitlements page.', 'erp' ) }
					/>
				) : (
					<div className="grid grid-cols-1 gap-4 p-5 sm:grid-cols-2 lg:grid-cols-3">
						{ data.summary.map( ( row, i ) => {
							const color = BALANCE_COLORS[ i % BALANCE_COLORS.length ];
							const total = Number( row.total ) || 0;
							const spent = Number( row.spent ) || 0;
							const pctUsed = total > 0 ? Math.min( 100, Math.round( ( spent / total ) * 100 ) ) : 0;
							return (
								<div
									key={ row.policy }
									className="group rounded-[10px] border border-border bg-card p-4 transition-all hover:-translate-y-0.5 hover:shadow-md"
								>
									<div className="flex items-center justify-between gap-2">
										<span className="flex items-center gap-2 text-sm font-semibold text-foreground">
											<span className="size-2.5 shrink-0 rounded-full" style={ { backgroundColor: color } } aria-hidden="true" />
											{ row.policy || __( 'Policy', 'erp' ) }
										</span>
										<span className="shrink-0 text-xs font-medium text-muted-foreground">
											{ sprintf( __( '%s%% used', 'erp' ), String( pctUsed ) ) }
										</span>
									</div>
									<div className="mt-3 flex items-end gap-1.5">
										<span className="text-3xl font-bold leading-none text-foreground">{ num( row.available ) }</span>
										<span className="pb-0.5 text-xs text-muted-foreground">
											{ sprintf(
												/* translators: %s: total entitled days */
												__( 'of %s days left', 'erp' ),
												num( row.total )
											) }
										</span>
									</div>
									<div className="mt-3 h-2 w-full overflow-hidden rounded-full bg-muted">
										<div
											className="h-full rounded-full transition-all"
											style={ { width: `${ pctUsed }%`, backgroundColor: color } }
										/>
									</div>
									<div className="mt-2 flex items-center justify-between text-xs text-muted-foreground">
										<span>{ sprintf( __( 'Entitled %s', 'erp' ), num( row.entitlement ) ) }</span>
										<span>{ sprintf( __( 'Taken %s', 'erp' ), num( row.taken ?? row.spent ) ) }</span>
										{ /* Taken: approved days up to today. Scheduled: approved days still ahead (legacy balance table). */ }
										<span>{ sprintf( __( 'Scheduled %s', 'erp' ), num( row.scheduled ?? 0 ) ) }</span>
									</div>
									{ row.unpaid ? (
										<div className="mt-1 text-xs text-destructive">
											{ sprintf( __( '%s days unpaid (over the balance)', 'erp' ), num( row.unpaid ) ) }
										</div>
									) : null }
									{ /* Entitlement period — the window this balance belongs to, the
									     same validity the entitlements list shows. */ }
									{ row.from_date || row.to_date ? (
										<div className="mt-1 text-xs text-muted-foreground">
											{ `${ formatCalendarDate( row.from_date ) } – ${ formatCalendarDate( row.to_date ) }` }
										</div>
									) : null }
								</div>
							);
						} ) }
					</div>
				) }
			</section>

			{ /* Request history */ }
			<section className="rounded-[10px] bg-card p-6 shadow-sm">
				<div className="flex flex-wrap items-center justify-between gap-3">
					<h2 className="mt-0 text-2xl font-bold leading-tight tracking-tight text-foreground">{ __( 'Leave History', 'erp' ) }</h2>
					{ meta ? (
						<div className="flex flex-wrap items-center gap-2">
							<Select
								items={ meta.financial_years.map( ( y ) => ( { value: String( y.id ), label: y.name } ) ) }
								value={ String( filters.year ?? meta.current_year ) }
								onValueChange={ ( v ) => setFilters( ( f ) => ( { ...f, year: parseInt( String( v ), 10 ) } ) ) }
							>
								<SelectTrigger className={ SELECT_CLASS } aria-label={ __( 'Financial year', 'erp' ) }>
									<SelectValue placeholder={ __( 'Financial year', 'erp' ) } />
								</SelectTrigger>
								<SelectContent align="start" alignItemWithTrigger={ false }>
									{ meta.financial_years.map( ( y ) => (
										<SelectItem key={ y.id } value={ String( y.id ) }>{ y.name }</SelectItem>
									) ) }
								</SelectContent>
							</Select>
							<Select
								items={ [ { value: 'all', label: __( 'All Status', 'erp' ) }, ...meta.statuses.filter( ( s ) => s.value !== 'all' ).map( ( s ) => ( { value: s.value, label: s.label } ) ) ] }
								value={ filters.status ?? 'all' }
								onValueChange={ ( v ) => setFilters( ( f ) => ( { ...f, status: v == null ? '' : String( v ) } ) ) }
							>
								<SelectTrigger className={ SELECT_CLASS } aria-label={ __( 'Status', 'erp' ) }>
									<SelectValue placeholder={ __( 'Status', 'erp' ) } />
								</SelectTrigger>
								<SelectContent align="start" alignItemWithTrigger={ false }>
									<SelectItem value="all">{ __( 'All Status', 'erp' ) }</SelectItem>
									{ meta.statuses
										.filter( ( s ) => s.value !== 'all' )
										.map( ( s ) => (
											<SelectItem key={ s.value } value={ s.value }>{ s.label }</SelectItem>
										) ) }
								</SelectContent>
							</Select>
							<Select
								items={ [ { value: '0', label: __( 'All Policies', 'erp' ) }, ...meta.policies.map( ( p ) => ( { value: String( p.id ), label: p.name } ) ) ] }
								value={ String( filters.policy_id ?? 0 ) }
								onValueChange={ ( v ) => setFilters( ( f ) => ( { ...f, policy_id: parseInt( String( v ), 10 ) } ) ) }
							>
								<SelectTrigger className={ SELECT_CLASS } aria-label={ __( 'Policy', 'erp' ) }>
									<SelectValue placeholder={ __( 'Policy', 'erp' ) } />
								</SelectTrigger>
								<SelectContent align="start" alignItemWithTrigger={ false }>
									<SelectItem value="0">{ __( 'All Policies', 'erp' ) }</SelectItem>
									{ meta.policies.map( ( p ) => (
										<SelectItem key={ p.id } value={ String( p.id ) }>{ p.name }</SelectItem>
									) ) }
								</SelectContent>
							</Select>
						</div>
					) : null }
				</div>
				<div className="mb-4 mt-4 h-px w-full bg-border" />
				{ data.requests.length === 0 ? (
					<EmptyState
						size="compact"
						icon={ CalendarDays }
						title={ __( 'No leave requests found.', 'erp' ) }
						description={ ( filters.status && 'all' !== filters.status ) || filters.policy_id
							? __( 'Change the status or policy filter to see more requests.', 'erp' )
							: __( 'Leave this person asks for in the selected year shows up here, with its status.', 'erp' ) }
					/>
				) : (
					<div className="erp-card-in overflow-hidden rounded-[10px] border border-border bg-card shadow-sm">
						<div className="overflow-x-auto">
						<table className="w-full text-left">
							<thead className="border-b border-border bg-card">
								<tr className="h-10">
									<th scope="col" className="whitespace-nowrap px-4 text-[12px] font-normal uppercase leading-[1.4] tracking-normal text-muted-foreground">{ __( 'Date', 'erp' ) }</th>
									<th scope="col" className="whitespace-nowrap px-2 text-[12px] font-normal uppercase leading-[1.4] tracking-normal text-muted-foreground">{ __( 'Policy', 'erp' ) }</th>
									<th scope="col" className="whitespace-nowrap px-2 text-[12px] font-normal uppercase leading-[1.4] tracking-normal text-muted-foreground">{ __( 'Reason', 'erp' ) }</th>
									<th scope="col" className="whitespace-nowrap px-2 text-[12px] font-normal uppercase leading-[1.4] tracking-normal text-muted-foreground">{ __( 'Request', 'erp' ) }</th>
									<th scope="col" className="whitespace-nowrap px-2 text-[12px] font-normal uppercase leading-[1.4] tracking-normal text-muted-foreground">{ __( 'Status', 'erp' ) }</th>
								</tr>
							</thead>
							<tbody>
								{ data.requests.map( ( row ) => (
									<tr key={ row.id } className="h-18 border-b border-border bg-card last:border-b-0 hover:bg-muted/40">
										<td className="whitespace-nowrap px-4 align-middle text-sm text-foreground">{ dateRange( row.start_date, row.end_date ) }</td>
										<td className="whitespace-nowrap px-2 align-middle text-sm text-foreground">{ row.policy || '—' }</td>
										<td className="whitespace-pre-line px-2 py-3 align-middle text-sm text-muted-foreground [overflow-wrap:anywhere]">{ row.reason || '—' }</td>
										<td className="px-2 align-middle text-sm text-foreground">
											{ row.duration || sprintf(
												/* translators: %s: number of days */
												Number( row.days ) === 1 ? __( '%s day', 'erp' ) : __( '%s days', 'erp' ),
												num( row.days )
											) }
										</td>
										<td className="px-2 align-middle">
											{ row.status ? (
												<StatusPill tone={ leaveStatusTone( row.status_code ) }>{ row.status }</StatusPill>
											) : '—' }
											{ row.approver_note ? (
												<span className="mt-1 block max-w-48 truncate text-xs italic text-muted-foreground" title={ row.approver_note }>
													{ row.approver_note }
												</span>
											) : null }
										</td>
									</tr>
								) ) }
							</tbody>
						</table>
					</div>
				</div>
				) }
			</section>

			<LeaveRequestDialog
				open={ showRequest }
				userId={ userId }
				financialYears={ meta?.financial_years ?? [] }
				currentYear={ meta?.current_year ?? 0 }
				onClose={ () => setShowRequest( false ) }
				onSubmitted={ () => {
					toast.success( __( 'Leave request submitted.', 'erp' ) );
					setShowRequest( false );
					refetch();
				} }
			/>
		</div>
	);
}
