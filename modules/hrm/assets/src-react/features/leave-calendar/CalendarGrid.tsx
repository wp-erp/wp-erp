/**
 * The day-grid: weekday header + a grid of day cells (6 weeks for the month
 * view, 1 week for the week view), each with its holiday/leave chips and
 * weekend / out-of-month / today styling. Loading shows a translucent overlay.
 * Pure presentation — data is pre-bucketed by the page.
 */

import { Avatar, AvatarFallback, AvatarImage, Popover, PopoverContent, PopoverTrigger } from '@wedevs/plugin-ui';
import { NavLink } from 'react-router-dom';
import type { JSX } from 'react';

import { makeInitials } from '@/shared/components/PersonCell';
import { __ } from '@/shared/i18n';
import { formatDisplayDate } from '@/shared/utils/date';

import type { CalendarEvent } from './types';
import { WEEKDAYS, ymd, type DayEvents } from './leave-calendar-format';

/** Gray diagonal hatch for weekend cells (same as the dashboard mini calendar) —
 * drawn off the border token so it adapts to light/dark. */
const WEEKEND_HATCH = {
	backgroundImage:
		'repeating-linear-gradient(-45deg, color-mix(in srgb, var(--border) 65%, transparent) 0, color-mix(in srgb, var(--border) 65%, transparent) 1px, transparent 1px, transparent 7px)',
} as const;

/**
 * A single leave chip — shows an initials avatar + the employee name. Clicking
 * it opens a popover with the leave type, dates and the full reason; when the
 * event carries a `user_id`, the name there links to that employee's profile.
 */
export function LeaveChip( { ev }: { ev: CalendarEvent } ): JSX.Element {
	// status 2 = pending (matches the v2 controller). Show a pending pill like the
	// employee leave list, and drop the redundant "( Pending )" the API appends to
	// the policy title so it is not shown twice.
	const isPending = ev.status === 2;
	const rawLabel  = ev.employee_name || ev.title;
	const label     = isPending ? rawLabel.replace( /\s*\(\s*Pending\s*\)\s*/i, ' ' ).trim() : rawLabel;
	const policy    = ( ev.title || '' ).replace( /\s*\(\s*Pending\s*\)\s*/i, ' ' ).trim();
	const title     = [ ev.employee_name, policy ].filter( Boolean ).join( ' — ' );
	const dates     = ev.start && ev.end && ev.end !== ev.start
		? `${ formatDisplayDate( ev.start ) } – ${ formatDisplayDate( ev.end ) }`
		: formatDisplayDate( ev.start );
	// A pending request is yellow whatever its leave type, so it stands out
	// from approved leave; approved leave keeps the leave type's tint.
	const tint      = ev.color ? `${ ev.color }22` : 'var(--muted)';
	const style     = { backgroundColor: isPending ? 'var(--warning-light)' : tint };

	return (
		<Popover>
			<PopoverTrigger
				render={
					<button
						type="button"
						className="flex w-full cursor-pointer items-center gap-1 truncate rounded px-1.5 py-0.5 text-left text-[11px] text-foreground hover:underline"
						style={ style }
						title={ title }
					>
						<Avatar className="size-4 shrink-0">
							{ ev.avatar_url ? <AvatarImage src={ ev.avatar_url } alt={ ev.employee_name || ev.title } /> : null }
							<AvatarFallback className="bg-primary/15 text-[8px] font-semibold uppercase text-primary">
								{ makeInitials( ev.employee_name || ev.title ) }
							</AvatarFallback>
						</Avatar>
						<span className="min-w-0 truncate">{ label }</span>
						{ isPending ? (
							<span className="ml-auto shrink-0 rounded-full bg-warning px-1.5 py-px text-[9px] font-semibold uppercase leading-tight text-warning-foreground">
								{ __( 'Pending', 'erp' ) }
							</span>
						) : null }
					</button>
				}
			/>
			<PopoverContent align="start" sideOffset={ 6 } className="w-80 max-w-[calc(100vw-32px)] rounded-xl border border-border bg-popover p-3 text-popover-foreground shadow-lg">
				<div className="flex items-start justify-between gap-2">
					{ ev.user_id && ev.employee_name ? (
						<NavLink
							to={ `/employees/${ ev.user_id }` }
							viewTransition
							className="min-w-0 break-words text-sm font-semibold text-foreground hover:underline"
						>
							{ ev.employee_name }
						</NavLink>
					) : (
						<span className="min-w-0 break-words text-sm font-semibold text-foreground">
							{ ev.employee_name || policy }
						</span>
					) }
					{ isPending ? (
						<span className="shrink-0 rounded-full bg-warning px-1.5 py-px text-[9px] font-semibold uppercase leading-tight text-warning-foreground">
							{ __( 'Pending', 'erp' ) }
						</span>
					) : null }
				</div>
				<p className="m-0 mt-0.5 text-xs text-muted-foreground">
					{ [ ev.employee_name ? policy : '', dates ].filter( Boolean ).join( ' · ' ) }
				</p>
				<p className="m-0 mb-1 mt-3 text-xs font-semibold text-foreground">
					{ __( 'Reason', 'erp' ) }
				</p>
				<p className="m-0 max-h-64 overflow-y-auto whitespace-pre-wrap break-words text-sm text-foreground">
					{ ev.reason || __( 'No reason given.', 'erp' ) }
				</p>
			</PopoverContent>
		</Popover>
	);
}

interface CalendarGridProps {
	readonly weeks:     Date[][];
	readonly byDay:     Map< string, DayEvents >;
	readonly thisMonth: number;
	readonly todayKey:  string;
	readonly loading:   boolean;
	/** Grey out days outside `thisMonth` (month view). Off for the week view. */
	readonly dimOutOfMonth?: boolean;
}

export function CalendarGrid( { weeks, byDay, thisMonth, todayKey, loading, dimOutOfMonth = true }: CalendarGridProps ): JSX.Element {
	return (
		<div className="relative">
			{ loading ? (
				<div className="absolute inset-0 z-10 flex items-center justify-center bg-card/60 text-sm text-muted-foreground">
					{ __( 'Loading…', 'erp' ) }
				</div>
			) : null }

			{ /* Weekday header */ }
			<div className="grid grid-cols-7 border-b border-border">
				{ WEEKDAYS.map( ( wd ) => (
					<div key={ wd } className="px-2 py-2 text-center text-[12px] font-normal uppercase leading-[1.4] tracking-normal text-muted-foreground">
						{ wd }
					</div>
				) ) }
			</div>

			{ /* Day grid */ }
			<div>
				{ weeks.map( ( week, wi ) => (
					<div key={ wi } className="grid grid-cols-7">
						{ week.map( ( day ) => {
							const key       = ymd( day );
							const bucket    = byDay.get( key );
							const inMonth   = ! dimOutOfMonth || day.getMonth() === thisMonth;
							const isToday   = key === todayKey;
							const isWeekend = bucket?.weekend ?? false;
								const holidays  = bucket?.holidays ?? [];
								const isHoliday = holidays.length > 0;
								// Holiday cells get a diagonal striped fill in the holiday
								// colour (matches the frontend calendar), so the whole day
								// reads as a holiday — not just the chip.
								const holidayColor = holidays[ 0 ]?.color || '#FF5354';
								const cellStyle = isHoliday
									? { backgroundImage: `repeating-linear-gradient(-45deg, ${ holidayColor }20, ${ holidayColor }20 5px, transparent 5px, transparent 11px)` }
									: isWeekend ? WEEKEND_HATCH : undefined;

							return (
								<div
									key={ key }
										style={ cellStyle }
									className={ [
										'min-h-24 border-b border-r border-border p-1.5 last:border-r-0',
										inMonth ? '' : 'bg-muted/20',
										'',
									].join( ' ' ) }
								>
									<div className="mb-1 flex items-center justify-between">
										<span
											className={ [
												'inline-flex size-6 items-center justify-center rounded-full text-xs',
												isToday ? 'bg-primary font-semibold text-primary-foreground' : inMonth ? 'text-foreground' : 'text-muted-foreground',
											].join( ' ' ) }
										>
											{ day.getDate() }
										</span>
									</div>

									<div className="flex flex-col gap-1">
										{ ( bucket?.holidays ?? [] ).map( ( ev, i ) => (
											<span
												key={ `h-${ ev.id }-${ i }` }
												className="truncate rounded px-1.5 py-0.5 text-[11px] font-medium text-white"
												style={ { backgroundColor: ev.color || '#FF5354' } }
												title={ ev.title }
											>
												{ ev.title }
											</span>
										) ) }
										{ ( bucket?.leaves ?? [] ).map( ( ev, i ) => (
											<LeaveChip key={ `l-${ ev.id }-${ i }` } ev={ ev } />
										) ) }
									</div>
								</div>
							);
						} ) }
					</div>
				) ) }
			</div>
		</div>
	);
}
