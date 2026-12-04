/**
 * Leave-request shapes for the `erp/v2/leave-requests` endpoints.
 *
 * Status codes (legacy `last_status`): 1 = approved, 2 = pending, 3 = rejected.
 */
import type { LucideIcon } from 'lucide-react';

export type LeaveRequestStatus = 1 | 2 | 3;

/** An uploaded supporting document on a leave request. */
export interface LeaveRequestAttachment {
	readonly id:       number;
	readonly url:      string;
	readonly filename: string;
}

/**
 * A pro-appended dropdown action for a leave-request row (Advanced Leave
 * multilevel: "Forward"). Supplied via the `erp_hr.leave.request_row_actions`
 * filter; the free table renders each as a dropdown item.
 */
export interface LeaveRequestRowAction {
	readonly id:        string;
	readonly label:     string;
	/** Optional lucide icon component, shown before the label like the built-in actions. */
	readonly icon?:     LucideIcon;
	readonly onSelect:  ( request: LeaveRequest ) => void;
	readonly variant?:  'default' | 'destructive';
}

/** A formatted leave-request list row (`GET /leave-requests`). */
export interface LeaveRequest {
	readonly id:            number;
	readonly user_id:       number | null;
	readonly name:          string;
	readonly avatar:        string | null;
	readonly employee_id?:  string;
	readonly leave_id:      number | null;
	readonly policy_name:   string;
	readonly start_date:    string | null;
	readonly end_date:      string | null;
	readonly days:          number;
	/** 1 Full Day / 2 Morning / 3 Afternoon. */
	readonly day_status_id:    number;
	/** Period label, empty for a full day (legacy printed it only for halves). */
	readonly day_status_label: string;
	readonly available:     number;
	readonly extra_leaves:  number;
	/** Days of this pending request over the balance (unpaid if approved). */
	readonly request_extra_days?: number;
	/** False once this lead has responded and the request waits for HR. */
	readonly can_respond?: boolean;
	readonly spent:         number;
	readonly status:        number;
	readonly status_label:  string;
	readonly reason:        string;
	readonly message:       string;
	readonly color:         string;
	readonly f_year:        number | null;
	readonly created_at:    string | null;
	readonly approved_by:   string;
	readonly approved_at:   string | null;
	readonly approver_note: string;
	readonly attachments:   readonly LeaveRequestAttachment[];
}
