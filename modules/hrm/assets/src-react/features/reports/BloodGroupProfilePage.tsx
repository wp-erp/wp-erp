/**
 * `/reports/blood-group` — active employees by blood group.
 *
 * A pie of the groups, a count / percentage table (plus Unspecified and a
 * Total row) and the employee list behind it, filterable by group so HR can
 * find donors quickly. Data from `GET /reports/blood-group`.
 */

import { ChartContainer, ChartTooltip, ChartTooltipContent, SmartSelect } from '@wedevs/plugin-ui';
import { useMemo, useState } from 'react';
import type { JSX } from 'react';
import { Cell, Pie, PieChart } from 'recharts';

import { FilterLabel } from '@/shared/components/FieldLabels';
import { __ } from '@/shared/i18n';

import { ReportShell, ReportState } from './ReportShell';
import type { BloodGroupProfileResponse } from './types';
import { useReport } from './useReports';

/** Distinct colour per group slice. */
const GROUP_COLORS = [ '#ef4444', '#f97316', '#3b82f6', '#6366f1', '#a855f7', '#ec4899', '#22c55e', '#14b8a6', '#94a3b8' ];

function groupColor( i: number ): string {
	return GROUP_COLORS[ i % GROUP_COLORS.length ] ?? '#ef4444';
}

export function BloodGroupProfilePage(): JSX.Element {
	const { data, loading, error } = useReport< BloodGroupProfileResponse >( '/reports/blood-group' );
	const rows      = data?.rows ?? [];
	const employees = data?.employees ?? [];
	const [ filter, setFilter ] = useState( '' );

	// Every row but the trailing Total.
	const groupRows = useMemo( () => rows.filter( ( r ) => r.group !== 'total' ), [ rows ] );

	const pieData = useMemo(
		() =>
			groupRows
				.map( ( row, i ) => ( { key: row.label, value: row.count, fill: groupColor( i ) } ) )
				.filter( ( d ) => d.value > 0 ),
		[ groupRows ]
	);

	const pieConfig = useMemo(
		() => Object.fromEntries( pieData.map( ( d ) => [ d.key, { label: d.key, color: d.fill } ] ) ),
		[ pieData ]
	);

	const filterOptions = useMemo(
		() => [
			{ value: '', label: __( 'All blood groups', 'erp' ) },
			...groupRows.map( ( r ) => ( { value: r.group || 'none', label: `${ r.label } (${ r.count })` } ) ),
		],
		[ groupRows ]
	);

	const labelOf = useMemo(
		() => new Map( groupRows.map( ( r ) => [ r.group, r.label ] ) ),
		[ groupRows ]
	);

	const listed = useMemo(
		() => ( filter ? employees.filter( ( e ) => ( e.blood_group || 'none' ) === filter ) : employees ),
		[ employees, filter ]
	);

	return (
		<ReportShell title={ __( 'Blood Group Profile', 'erp' ) }>
			<ReportState
				loading={ loading }
				error={ error }
				empty={ rows.length === 0 }
				emptyText={ __( 'No employee data available.', 'erp' ) }
			>
				{ /* Chart and summary table side by side; stacked on narrow screens. */ }
				<div className="grid grid-cols-1 items-stretch gap-6 lg:grid-cols-2">
				{ pieData.length > 0 ? (
					<div className="flex h-full flex-col">
						<h3 className="mb-3 text-sm font-semibold text-foreground">{ __( 'Blood Group Ratio', 'erp' ) }</h3>
						<div className="flex flex-1 items-center justify-center">
						<ChartContainer config={ pieConfig } className="aspect-square h-[260px]">
							<PieChart>
								<ChartTooltip content={ <ChartTooltipContent nameKey="key" hideLabel /> } />
								<Pie data={ pieData } dataKey="value" nameKey="key" innerRadius={ 60 } strokeWidth={ 4 } label>
									{ pieData.map( ( d ) => <Cell key={ d.key } fill={ d.fill } /> ) }
								</Pie>
							</PieChart>
						</ChartContainer>
						</div>
					</div>
				) : null }

				<div className="erp-card-in overflow-hidden rounded-[10px] border border-border bg-card shadow-sm">
					<div className="overflow-x-auto">
						<table className="w-full text-left">
							<thead className="border-b border-border bg-card">
								<tr className="h-10">
									<th scope="col" className="whitespace-nowrap px-4 text-[12px] font-normal uppercase leading-[1.4] tracking-normal text-muted-foreground">{ __( 'Blood Group', 'erp' ) }</th>
									<th scope="col" className="whitespace-nowrap px-2 text-right text-[12px] font-normal uppercase leading-[1.4] tracking-normal text-muted-foreground">{ __( 'Count', 'erp' ) }</th>
									<th scope="col" className="whitespace-nowrap px-2 pr-4 text-right text-[12px] font-normal uppercase leading-[1.4] tracking-normal text-muted-foreground">{ __( 'Percentage', 'erp' ) }</th>
								</tr>
							</thead>
							<tbody>
								{ rows.map( ( row ) => {
									const isTotal = row.group === 'total';
									return (
										<tr
											key={ row.group || 'none' }
											className={ [
												'h-11 border-b border-border last:border-b-0',
												isTotal ? 'bg-muted/30 font-semibold text-foreground' : 'bg-card hover:bg-muted/40',
											].join( ' ' ) }
										>
											<td className="px-4 align-middle font-medium text-foreground">{ row.label }</td>
											<td className="px-2 text-right align-middle text-sm text-foreground">{ row.count }</td>
											<td className="px-2 pr-4 text-right align-middle text-sm text-foreground">{ row.percentage }</td>
										</tr>
									);
								} ) }
							</tbody>
						</table>
					</div>
				</div>
				</div>

				<div className="mt-6 border-t border-border pt-6">
					<div className="mb-3 flex flex-wrap items-end justify-between gap-3">
						<h3 className="text-sm font-semibold text-foreground">{ __( 'Employees', 'erp' ) }</h3>
						<FilterLabel>
							{ __( 'Blood group', 'erp' ) }
							<SmartSelect
								options={ filterOptions }
								value={ filter }
								onValueChange={ ( v ) => setFilter( v ?? '' ) }
								placeholder={ __( 'All blood groups', 'erp' ) }
								className="h-9 w-48 bg-background"
							/>
						</FilterLabel>
					</div>
					<div className="erp-card-in overflow-hidden rounded-[10px] border border-border bg-card shadow-sm">
						<div className="overflow-x-auto">
							<table className="w-full min-w-160 text-left">
								<thead className="border-b border-border bg-card">
									<tr className="h-10">
										<th scope="col" className="whitespace-nowrap px-4 text-[12px] font-normal uppercase leading-[1.4] tracking-normal text-muted-foreground">{ __( 'Employee ID', 'erp' ) }</th>
										<th scope="col" className="whitespace-nowrap px-2 text-[12px] font-normal uppercase leading-[1.4] tracking-normal text-muted-foreground">{ __( 'Name', 'erp' ) }</th>
										<th scope="col" className="whitespace-nowrap px-2 text-[12px] font-normal uppercase leading-[1.4] tracking-normal text-muted-foreground">{ __( 'Department', 'erp' ) }</th>
										<th scope="col" className="whitespace-nowrap px-2 pr-4 text-[12px] font-normal uppercase leading-[1.4] tracking-normal text-muted-foreground">{ __( 'Blood Group', 'erp' ) }</th>
									</tr>
								</thead>
								<tbody>
									{ listed.length === 0 ? (
										<tr className="h-14">
											<td colSpan={ 4 } className="px-4 text-center align-middle text-sm text-muted-foreground">{ __( 'No employees in this group.', 'erp' ) }</td>
										</tr>
									) : listed.map( ( e ) => (
										<tr key={ e.user_id } className="h-14 border-b border-border bg-card last:border-b-0 hover:bg-muted/40">
											<td className="px-4 align-middle text-sm text-muted-foreground">{ e.employee_id || '—' }</td>
											<td className="px-2 align-middle text-sm font-medium text-foreground">{ e.name || '—' }</td>
											<td className="px-2 align-middle text-sm text-foreground">{ e.department || '—' }</td>
											<td className="px-2 pr-4 align-middle text-sm font-medium text-foreground">{ labelOf.get( e.blood_group ) ?? '—' }</td>
										</tr>
									) ) }
								</tbody>
							</table>
						</div>
					</div>
				</div>
			</ReportState>
		</ReportShell>
	);
}
