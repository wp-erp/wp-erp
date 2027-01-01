import { test, expect } from '@utils/test';
import type { Browser, BrowserContext, Page } from '@playwright/test';
import { data } from '@utils/testData';
import { dbUtils } from '@utils/dbUtils';
import { exeCommandWpcli, toPath } from '@utils/helpers';

/**
 * A working day at a company running WP ERP, driven through the browser as each role.
 *
 * These specs cover the security hardening merged in wp-erp#1745 from the user's side of the
 * screen: the things people really do (book leave with documents, look up a colleague, add a
 * lead, sign up on the website, open an invoice link) keep working, and the same screens refuse
 * what they must refuse.
 *
 *   HR manager   books sick leave for a colleague and attaches documents
 *   HR manager   opens lists holding names saved before output was escaped
 *   Employee     browses the staff directory, and tries the screens that are not theirs
 *   CRM agent    works own contacts, tries a colleague's contact, adds a lead
 *   Visitor      signs up through the public form, then tampers with it
 *   Customer     opens the invoice link from an email; a guessed link shows nothing
 *
 * Fixtures are created by one `wp eval` in beforeAll and removed in afterAll; everything carries
 * a per-run `pwwf…` marker. HR runs on the React screens (the suite's site forces that engine),
 * CRM on its own admin screens. The request-level checks for the same fixes live in
 * tests/api/security/auditHardening.*.api.spec.ts and the PHP ones in tests/phpunit.
 */

test.describe.configure({ mode: 'serial' });

const P = `${process.env.DB_PREFIX ?? 'wp'}_`;
const EMPLOYEE_ID = Number(process.env.EMPLOYEE_USER_ID ?? 5);
const HR_MANAGER_ID = Number(process.env.HR_MANAGER_ID ?? 2);
const CRM_MANAGER_ID = Number(process.env.CRM_MANAGER_ID ?? 3);
const CRM_AGENT_ID = Number(process.env.CRM_AGENT_ID ?? 6);
const TAGS = (...t: string[]) => ({ tag: ['@lite', '@security', '@workflow', ...t] });

const hrUrl = (route: string) => toPath(`wp-admin/admin.php?page=erp-hr#${route}`);
const contactUrl = (id: number) => toPath(`wp-admin/admin.php?page=erp-crm&section=contact&sub-section=contacts&action=view&id=${id}`);

// ─── wp-cli helpers (local, as in the other regression specs) ────────────────
function php(code: string): string {
    const b64 = Buffer.from(code).toString('base64');
    return exeCommandWpcli(`eval 'eval(base64_decode("${b64}"));'`);
}

function phpJson<T>(code: string): T {
    const out = php(`function pw_out( $v ) { echo "\\n@@PW@@" . wp_json_encode( $v ) . "@@PW@@\\n"; }\n${code}`);
    const m = out.match(/@@PW@@([\s\S]*?)@@PW@@/);
    expect(m, `wp eval printed JSON, got: ${out.slice(0, 500)}`).toBeTruthy();
    return JSON.parse((m as RegExpMatchArray)[1] ?? 'null') as T;
}

const phpStr = (v: unknown) => `json_decode( base64_decode( '${Buffer.from(JSON.stringify(v)).toString('base64')}' ), true )`;

// eslint-disable-next-line @typescript-eslint/no-explicit-any
async function q(sql: string, params: unknown[] = []): Promise<any[]> {
    return dbUtils.dbQuery(sql, params);
}

// ─── fixtures ─────────────────────────────────────────────────────────────────
type Seed = {
    tag: string;
    engine_set?: number;
    react_ui?: boolean;
    engine_prev?: string | null;
    welcomed?: number[];
    error?: string;
    staff: number;
    staff_name: string;
    former: number;
    leave: number;
    fy: number;
    created_fy: number;
    policy: number;
    leave_days: string[];
    dept: number;
    desig: number;
    contact_agent: number;
    contact_manager: number;
    contact_customer: number;
    group_public: number;
    group_private: number;
    page: number;
    page_url: string;
    invoice: number;
    invoice_url: string;
    invoice_forged_url: string;
    modules: string[];
};

let S: Seed;

const SEED_PHP = String.raw`
wp_set_current_user( 1 );
global $wpdb;
$p   = $wpdb->prefix;
$tag = 'pwwf' . substr( str_shuffle( 'abcdefghijklmnopqrstuvwxyz' ), 0, 6 );
$now = time();
$o   = [ 'tag' => $tag, 'created_fy' => 0 ];

// The story needs all three modules.
$o['modules'] = array_keys( wperp()->modules->get_active_modules() );
$missing      = array_values( array_diff( [ 'hrm', 'crm', 'accounting' ], $o['modules'] ) );
if ( $missing ) { pw_out( [ 'tag' => $tag, 'error' => 'modules not active: ' . implode( ',', $missing ) ] ); return; }

// People: a colleague on staff, and one who left the company.
foreach ( [ 'staff' => 'active', 'former' => 'terminated' ] as $slug => $status ) {
    $id = erp_hr_employee_create( [
        'user_email' => "{$tag}_{$slug}@example.com",
        'personal'   => [ 'first_name' => 'Pw' . ucfirst( $slug ), 'last_name' => ucfirst( $tag ) ],
        'work'       => [ 'hiring_date' => '2024-01-01', 'status' => 'active', 'type' => 'permanent' ],
    ] );
    if ( ! is_numeric( $id ) ) { pw_out( [ 'tag' => $tag, 'error' => "employee $slug: " . wp_json_encode( $id ) ] ); return; }
    $o[ $slug ] = (int) $id;
    if ( 'active' !== $status ) { $wpdb->update( "{$p}erp_hr_employees", [ 'status' => $status ], [ 'user_id' => $id ] ); }
}
$o['staff_name'] = 'PwStaff ' . ucfirst( $tag );

// Names saved before output was escaped: written straight to the tables.
$wpdb->insert( "{$p}erp_hr_depts", [ 'title' => "PwDept $tag <img src=x id=pwxss{$tag}dept onerror=window.__pwxss=1>", 'description' => '', 'lead' => 0, 'parent' => 0, 'status' => 1, 'created_at' => current_time( 'mysql' ), 'updated_at' => current_time( 'mysql' ) ] );
$o['dept'] = (int) $wpdb->insert_id;
$wpdb->insert( "{$p}erp_hr_designations", [ 'title' => "PwDesig $tag <img src=x id=pwxss{$tag}desig onerror=window.__pwxss=1>", 'description' => '', 'status' => 1, 'created_at' => current_time( 'mysql' ), 'updated_at' => current_time( 'mysql' ) ] );
$o['desig'] = (int) $wpdb->insert_id;
$wpdb->update( "{$p}erp_hr_employees", [ 'department' => $o['dept'], 'designation' => $o['desig'] ], [ 'user_id' => $o['staff'] ] );

// Leave: a leave type, the current leave year, a policy and the colleague's entitlement.
$wpdb->insert( "{$p}erp_hr_leaves", [ 'name' => "Pw sick leave $tag", 'description' => '', 'created_at' => $now, 'updated_at' => $now ] );
$o['leave'] = (int) $wpdb->insert_id;
$fy = erp_hr_get_financial_year_from_date();
if ( empty( $fy ) ) {
    $wpdb->insert( "{$p}erp_hr_financial_years", [
        'fy_name' => "pw $tag", 'start_date' => erp_current_datetime()->modify( '-200 days' )->setTime( 0, 0, 0 )->getTimestamp(),
        'end_date' => erp_current_datetime()->modify( '+160 days' )->setTime( 23, 59, 59 )->getTimestamp(), 'description' => '',
        'created_by' => 1, 'updated_by' => 1, 'created_at' => $now, 'updated_at' => $now,
    ] );
    $o['fy']         = (int) $wpdb->insert_id;
    $o['created_fy'] = 1;
} else {
    $o['fy'] = (int) ( is_object( $fy ) ? $fy->id : $fy );
}
$wpdb->insert( "{$p}erp_hr_leave_policies", [
    'leave_id' => $o['leave'], 'description' => "pw $tag", 'days' => 10, 'color' => '#fafafa', 'employee_type' => '-1',
    'department_id' => -1, 'location_id' => -1, 'designation_id' => -1, 'gender' => '-1', 'marital' => '-1',
    'f_year' => $o['fy'], 'created_at' => $now, 'updated_at' => $now,
] );
$o['policy'] = (int) $wpdb->insert_id;
$wpdb->insert( "{$p}erp_hr_leave_entitlements", [
    'user_id' => $o['staff'], 'leave_id' => $o['leave'], 'created_by' => 1, 'trn_id' => $o['policy'], 'trn_type' => 'leave_policies',
    'day_in' => 10, 'day_out' => 0, 'description' => "pw $tag", 'f_year' => $o['fy'], 'created_at' => $now, 'updated_at' => $now,
] );

// Two working days inside the leave year and this calendar year (the request list opens on the
// current year): nearest to today, whichever side of it they fall on.
$fy_row = $wpdb->get_row( $wpdb->prepare( "SELECT start_date, end_date FROM {$p}erp_hr_financial_years WHERE id = %d", $o['fy'] ) );
$days   = [];
$cursor = erp_current_datetime()->setTime( 12, 0, 0 );
$year   = $cursor->format( 'Y' );
for ( $n = 0; $n < 60 && count( $days ) < 2; $n++ ) {
    $i  = (int) ceil( $n / 2 ) * ( $n % 2 ? 1 : -1 );
    $d  = $cursor->modify( ( $i >= 0 ? '+' : '' ) . "$i days" );
    $ts = $d->getTimestamp();
    if ( $d->format( 'Y' ) !== $year ) { continue; }
    if ( $ts < (int) $fy_row->start_date || $ts > (int) $fy_row->end_date ) { continue; }
    if ( in_array( (int) $d->format( 'N' ), [ 5, 6, 7 ], true ) ) { continue; }
    if ( function_exists( 'erp_hr_leave_get_holiday_between_date_range' ) ) {
        $h = erp_hr_leave_get_holiday_between_date_range( $d->format( 'Y-m-d' ), $d->format( 'Y-m-d' ) );
        if ( ! empty( $h ) && ! is_wp_error( $h ) ) { continue; }
    }
    $days[] = $d->format( 'Y-m-d' );
}
$o['leave_days'] = $days;

// CRM: one contact owned by the agent, one by the manager, both with markup in the name.
foreach ( [ 'contact_agent' => AGENT_UID, 'contact_manager' => MANAGER_UID ] as $k => $owner ) {
    $pid = erp_insert_people( [
        'type' => 'contact', 'first_name' => 'PwLead', 'last_name' => ucfirst( str_replace( '_', '', $k ) ),
        'email' => "{$tag}_{$k}@example.com", 'contact_owner' => $owner, 'life_stage' => 'lead',
    ] );
    if ( is_wp_error( $pid ) ) { pw_out( [ 'tag' => $tag, 'error' => "contact $k: " . $pid->get_error_message() ] ); return; }
    $o[ $k ] = (int) $pid;
    // The markup goes in afterwards, as it would sit in a table written by an older version.
    // (first_name holds 60 characters, so the marker is kept short.)
    $wpdb->update( "{$p}erp_peoples", [ 'first_name' => "<img src=x id=x{$tag}{$k[8]} onerror=__pwxss=1>", 'last_name' => "PwLead $tag", 'contact_owner' => $owner, 'life_stage' => 'lead' ], [ 'id' => $o[ $k ] ] );
    wp_cache_flush();
}
// An ordinary customer record, for the sign-up form to meet.
$pid = erp_insert_people( [ 'type' => 'contact', 'first_name' => 'Morgan', 'last_name' => 'Customer', 'email' => "{$tag}_customer@example.com", 'contact_owner' => MANAGER_UID, 'life_stage' => 'customer' ] );
if ( is_wp_error( $pid ) ) { pw_out( [ 'tag' => $tag, 'error' => 'customer contact: ' . $pid->get_error_message() ] ); return; }
$o['contact_customer'] = (int) $pid;

// Website: a public newsletter group with its sign-up page, and a private group the form does not offer.
foreach ( [ 'group_public' => 0, 'group_private' => 1 ] as $k => $private ) {
    $wpdb->insert( "{$p}erp_crm_contact_group", [ 'name' => "Pw $k $tag", 'description' => '', 'private' => $private, 'created_at' => current_time( 'mysql' ) ] );
    $o[ $k ] = (int) $wpdb->insert_id;
}
$o['page']     = (int) wp_insert_post( [ 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => "Newsletter $tag", 'post_name' => "newsletter-$tag", 'post_content' => '[erp_subscription_form group="' . $o['group_public'] . '"]' ] );
$o['page_url'] = get_permalink( $o['page'] );

// Accounting: the newest live invoice and its share link.
$o['invoice'] = (int) $wpdb->get_var( "SELECT voucher_no FROM {$p}erp_acct_invoices WHERE status <> 8 AND estimate = 0 ORDER BY id DESC LIMIT 1" );
if ( $o['invoice'] ) {
    $hash = erp_acct_get_invoice_link_hash( $o['invoice'], 'invoice' );
    $o['invoice_url']        = add_query_arg( [ 'query' => 'readonly_invoice', 'trans_id' => $o['invoice'], 'auth' => $hash ], home_url( '/' ) );
    $o['invoice_forged_url'] = add_query_arg( [ 'query' => 'readonly_invoice', 'trans_id' => $o['invoice'], 'auth' => strrev( $hash ) ], home_url( '/' ) );
}
// The story is told in the new HR interface. Force it for the run and skip its one-time welcome;
// both are put back in cleanup.
$o['engine_prev'] = $wpdb->get_var( "SELECT option_value FROM {$wpdb->options} WHERE option_name = 'erp_hr_ui_engine'" );
$o['engine_set']  = 1;
$o['react_ui']    = file_exists( WPERP_HRM_PATH . '/assets/dist-react/employees.asset.php' );
update_option( 'erp_hr_ui_engine', 'react' );
$o['welcomed'] = [];
foreach ( get_users( [ 'fields' => 'ID', 'number' => 50 ] ) as $uid ) {
    if ( ! get_user_meta( $uid, 'erp_hr_ui_welcomed', true ) ) {
        update_user_meta( $uid, 'erp_hr_ui_welcomed', time() );
        $o['welcomed'][] = (int) $uid;
    }
}
pw_out( $o );
`;

function cleanupPhp(s: Partial<Seed>): string {
    return String.raw`
wp_set_current_user( 1 );
require_once ABSPATH . 'wp-admin/includes/user.php';
global $wpdb;
$p = $wpdb->prefix;
$s = ${phpStr(s)};
$id = function ( $k ) use ( $s ) { return isset( $s[ $k ] ) ? (int) $s[ $k ] : 0; };
if ( ! empty( $s['engine_set'] ) ) {
    if ( isset( $s['engine_prev'] ) && '' !== (string) $s['engine_prev'] ) { update_option( 'erp_hr_ui_engine', (string) $s['engine_prev'] ); } else { delete_option( 'erp_hr_ui_engine' ); }
    foreach ( (array) ( $s['welcomed'] ?? [] ) as $uid ) { delete_user_meta( (int) $uid, 'erp_hr_ui_welcomed' ); }
}
$tag = isset( $s['tag'] ) ? (string) $s['tag'] : '';
if ( ! preg_match( '/^pwwf[a-z]{6}$/', $tag ) ) { pw_out( [ 'ok' => false ] ); return; }
$like = '%' . $wpdb->esc_like( $tag ) . '%';

// Leave requests made through the form, with their documents.
foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT id, user_id FROM {$p}erp_hr_leave_requests WHERE reason LIKE %s", $like ) ) as $r ) {
    foreach ( get_user_meta( (int) $r->user_id, 'leave_document_' . $r->id ) as $aid ) { wp_delete_attachment( (int) $aid, true ); }
    delete_user_meta( (int) $r->user_id, 'leave_document_' . $r->id );
    if ( function_exists( 'erp_hr_delete_leave_request' ) ) { erp_hr_delete_leave_request( (int) $r->id ); }
    $wpdb->delete( "{$p}erp_hr_leave_request_details", [ 'leave_request_id' => (int) $r->id ] );
    $wpdb->delete( "{$p}erp_hr_leave_approval_status", [ 'leave_request_id' => (int) $r->id ] );
    $wpdb->delete( "{$p}erp_hr_leave_requests", [ 'id' => (int) $r->id ] );
}
if ( $id( 'leave' ) ) {
    $wpdb->delete( "{$p}erp_hr_leave_entitlements", [ 'leave_id' => $id( 'leave' ) ] );
    $wpdb->delete( "{$p}erp_hr_leave_policies", [ 'leave_id' => $id( 'leave' ) ] );
    $wpdb->delete( "{$p}erp_hr_leaves", [ 'id' => $id( 'leave' ) ] );
}
if ( $id( 'created_fy' ) && $id( 'fy' ) ) { $wpdb->delete( "{$p}erp_hr_financial_years", [ 'id' => $id( 'fy' ) ] ); }
foreach ( [ 'staff', 'former' ] as $k ) {
    if ( $id( $k ) ) { erp_employee_delete( $id( $k ), true ); if ( get_userdata( $id( $k ) ) ) { wp_delete_user( $id( $k ) ); } }
}
$wpdb->query( $wpdb->prepare( "DELETE FROM {$p}erp_hr_depts WHERE title LIKE %s", $like ) );
$wpdb->query( $wpdb->prepare( "DELETE FROM {$p}erp_hr_designations WHERE title LIKE %s", $like ) );

// Contacts seeded here, added through the form, or created by the sign-up form.
$people = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$p}erp_peoples WHERE email LIKE %s OR first_name LIKE %s", $like, $like ) );
foreach ( array_map( 'intval', $people ) as $pid ) {
    $wpdb->delete( "{$p}erp_crm_contact_subscriber", [ 'user_id' => $pid ] );
    $wpdb->delete( "{$p}erp_people_type_relations", [ 'people_id' => $pid ] );
    $wpdb->delete( "{$p}erp_peoplemeta", [ 'erp_people_id' => $pid ] );
    $wpdb->delete( "{$p}erp_peoples", [ 'id' => $pid ] );
}
foreach ( [ 'group_public', 'group_private' ] as $k ) {
    if ( $id( $k ) ) { $wpdb->delete( "{$p}erp_crm_contact_subscriber", [ 'group_id' => $id( $k ) ] ); $wpdb->delete( "{$p}erp_crm_contact_group", [ 'id' => $id( $k ) ] ); }
}
if ( $id( 'page' ) ) { wp_delete_post( $id( 'page' ), true ); }
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\_transient%erp\_crm\_subs\_%'" );
pw_out( [ 'ok' => true ] );
`;
}

// ─── browser helpers ──────────────────────────────────────────────────────────
const contexts: BrowserContext[] = [];

/** A fresh browser window signed in as the given role (or signed out). */
async function windowFor(browser: Browser, storageState: string | { cookies: never[]; origins: never[] }): Promise<Page> {
    const context = await browser.newContext({ storageState, ignoreHTTPSErrors: true });
    contexts.push(context);
    const page = await context.newPage();
    // A script injected through stored markup would announce itself here.
    page.on('dialog', d => void d.dismiss());
    return page;
}

/** True when markup stored in a name was executed or turned into an element. */
async function markupRan(page: Page, marker: string): Promise<boolean> {
    const flag = await page.evaluate(() => (window as unknown as { __pwxss?: number }).__pwxss);
    const injected = await page.locator(`#${marker}`).count();
    return flag !== undefined || injected > 0;
}

// Small real files: PDF and PNG pass WordPress's content sniffing, the last two must not.
const PDF = Buffer.from(
    '%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n2 0 obj<</Type/Pages/Kids[3 0 R]/Count 1>>endobj\n3 0 obj<</Type/Page/Parent 2 0 R/MediaBox[0 0 200 200]>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n',
);
const PNG = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', 'base64');
const SCRIPT = Buffer.from('<?php echo "pwned";');
/** The new HR interface is a separate build (npm run build:react); without it these screens do not exist. */
const NO_NEW_HR = 'the new HR interface bundle (modules/hrm/assets/dist-react) is not built on this site';

const doc = (name: string, mimeType: string, buffer: Buffer) => ({ name, mimeType, buffer });

/** Pick a day in one of the dialog's calendar fields, the way a person does. */
async function pickDay(page: Page, field: string, day: string): Promise<void> {
    const date = new Date(`${day}T12:00:00`);
    const label = date.toLocaleDateString('en-US', { weekday: 'long', month: 'long', day: 'numeric', year: 'numeric' });
    const dialog = page.getByRole('dialog');

    await expect(dialog.locator(field)).toBeEnabled({ timeout: 30_000 });
    await dialog.locator(field).click();
    const grid = page.getByRole('grid');
    await grid.waitFor({ state: 'visible', timeout: 15_000 });
    // Changing year or month slides the old month out; wait until only the new one is left.
    await page.getByLabel('Choose the Year').selectOption(String(date.getFullYear()));
    await expect(page.getByLabel('Choose the Month')).toHaveCount(1, { timeout: 15_000 });
    await page.getByLabel('Choose the Month').selectOption({ index: date.getMonth() });
    await expect(page.getByLabel('Choose the Month')).toHaveCount(1, { timeout: 15_000 });
    await page.getByRole('button', { name: label }).click();
    await expect(dialog.locator(field)).toHaveValue(day, { timeout: 15_000 });
    // The calendar closes on its own once a day is chosen. Escape is not used here: with the
    // calendar already gone it would close the whole dialog.
    await expect(grid).toHaveCount(0, { timeout: 15_000 });
}

/** Fill and submit HR's "New Request" dialog. Returns the server's reply to the submit. */
async function bookLeave(page: Page, day: string, reason: string, files: ReturnType<typeof doc>[]): Promise<{ status: number; body: string }> {
    await page.goto(hrUrl('/leave/requests'), { waitUntil: 'domcontentloaded' });
    await page.getByRole('button', { name: 'New Request' }).click();
    const dialog = page.getByRole('dialog');
    await dialog.waitFor({ state: 'visible', timeout: 30_000 });

    // Employee: a searchable picker.
    await dialog.getByRole('combobox').first().click();
    await page.getByPlaceholder(/Search employees/i).fill('PwStaff');
    await page.getByRole('option', { name: S.staff_name }).click();

    // Leave type: unlocked once the colleague's entitlements are loaded.
    await expect(dialog.locator('#leave_policy')).toBeEnabled({ timeout: 30_000 });
    await dialog.locator('#leave_policy').click();
    await page.getByRole('option', { name: new RegExp(`Pw sick leave ${S.tag}`) }).click();

    await pickDay(page, '#leave_from', day);
    await pickDay(page, '#leave_to', day);

    await dialog.locator('#leave_reason').fill(reason);
    await dialog.locator('#leave_document').setInputFiles(files);
    await expect(dialog).toContainText(`${files.length} file(s) selected`);

    // The button unlocks once the server has confirmed the dates are available.
    const submit = dialog.getByRole('button', { name: 'Submit Request' });
    await expect(submit).toBeEnabled({ timeout: 30_000 });
    const [res] = await Promise.all([
        page.waitForResponse(r => r.request().method() === 'POST' && /\/leave\/requests/.test(r.url()), { timeout: 60_000 }),
        submit.click(),
    ]);
    const reply = { status: res.status(), body: await res.text() };
    await expect(dialog).toHaveCount(0, { timeout: 30_000 });
    return reply;
}

async function leaveDocuments(reason: string): Promise<{ request: number; files: string[] }> {
    const rows = await q(`SELECT id, user_id FROM ${P}erp_hr_leave_requests WHERE reason = ? ORDER BY id DESC LIMIT 1`, [reason]);
    if (!rows[0]) return { request: 0, files: [] };
    const files = await q(
        `SELECT pm.meta_value AS file FROM ${P}usermeta um JOIN ${P}postmeta pm ON pm.post_id = um.meta_value AND pm.meta_key = '_wp_attached_file' WHERE um.user_id = ? AND um.meta_key = ?`,
        [rows[0].user_id, `leave_document_${rows[0].id}`],
    );
    return { request: Number(rows[0].id), files: files.map(f => String(f.file)) };
}

// ─── lifecycle ────────────────────────────────────────────────────────────────
test.beforeAll(async () => {
    test.setTimeout(180_000);
    const out = phpJson<Seed>(SEED_PHP.replace(/AGENT_UID/g, String(CRM_AGENT_ID)).replace(/MANAGER_UID/g, String(CRM_MANAGER_ID)));
    if (out.error) php(cleanupPhp(out));
    expect(out.error, 'fixtures seeded').toBeUndefined();
    S = out;
});

test.afterAll(async () => {
    test.setTimeout(180_000);
    for (const c of contexts) await c.close().catch(() => undefined);
    if (S) phpJson(cleanupPhp(S));
    await dbUtils.close();
});

// ═════════════════════════════════════════════════════════════════════
// HR
// ═════════════════════════════════════════════════════════════════════
test.describe('HR: leave with supporting documents', () => {
    test('HR manager books sick leave for a colleague; at most five documents are kept', TAGS('@hrm', '@manager'), async ({ browser }) => {
        test.skip(!S.react_ui, NO_NEW_HR);
        test.setTimeout(150_000);
        expect(S.leave_days.length, 'two working days in the leave year').toBe(2);
        const page = await windowFor(browser, data.auth.hrManagerFile);
        const reason = `Flu, doctor note attached ${S.tag}`;

        const reply = await bookLeave(page, S.leave_days[0] as string, reason, [
            doc('doctor-note.pdf', 'application/pdf', PDF),
            doc('prescription.png', 'image/png', PNG),
            doc('lab-report.pdf', 'application/pdf', PDF),
            doc('x-ray.png', 'image/png', PNG),
            doc('receipt.pdf', 'application/pdf', PDF),
            doc('one-too-many.png', 'image/png', PNG),
        ]);
        expect(reply.status, `request accepted: ${reply.body.slice(0, 200)}`).toBe(201);

        const { request, files } = await leaveDocuments(reason);
        expect(request, 'the request was saved').toBeGreaterThan(0);
        expect(files.length, `five documents kept, got ${files.join(', ')}`).toBe(5);
        expect(files.join(' ')).not.toContain('one-too-many');

        // The manager sees the request, with its documents, in the list behind the dialog.
        const row = page.locator('#wpbody-content table tbody tr', { hasText: reason });
        await expect(row).toContainText(S.staff_name, { timeout: 30_000 });
        await expect(row).toContainText('doctor-note');
        await expect(row).not.toContainText('one-too-many');
    });

    test('a script, and a script renamed to look like an image, are left out of the documents', TAGS('@hrm', '@manager'), async ({ browser }) => {
        test.skip(!S.react_ui, NO_NEW_HR);
        test.setTimeout(150_000);
        const page = await windowFor(browser, data.auth.hrManagerFile);
        const reason = `Dentist ${S.tag}`;

        const reply = await bookLeave(page, S.leave_days[1] as string, reason, [
            doc(`shell-${S.tag}.php`, 'application/x-php', SCRIPT),
            doc(`holiday-photo-${S.tag}.png`, 'image/png', SCRIPT),
            doc('appointment.pdf', 'application/pdf', PDF),
        ]);
        expect(reply.status, `request accepted: ${reply.body.slice(0, 200)}`).toBe(201);

        const { request, files } = await leaveDocuments(reason);
        expect(request, 'the request itself is still saved').toBeGreaterThan(0);
        expect(files.length, `only the real document kept, got ${files.join(', ')}`).toBe(1);
        expect(files[0]).toMatch(/appointment.*\.pdf$/);

        const stray = await q(`SELECT COUNT(*) AS n FROM ${P}postmeta WHERE meta_key = '_wp_attached_file' AND meta_value LIKE ?`, [`%${S.tag}%`]);
        expect(Number(stray[0].n), 'neither script reached the uploads folder').toBe(0);
    });
});

test.describe('HR: names saved before output was escaped', () => {
    const screens = [
        { name: 'departments', route: '/departments', marker: 'dept', text: 'PwDept' },
        { name: 'designations', route: '/designations', marker: 'desig', text: 'PwDesig' },
        { name: 'employees', route: '/employees', marker: 'desig', text: 'PwStaff' },
    ] as const;

    for (const screen of screens) {
        test(`the ${screen.name} list shows stored markup as text`, TAGS('@hrm', '@manager'), async ({ browser }) => {
            test.skip(!S.react_ui, NO_NEW_HR);
            const page = await windowFor(browser, data.auth.hrManagerFile);
            await page.goto(hrUrl(screen.route), { waitUntil: 'domcontentloaded' });
            // The lists are paged; search for this run's records the way a manager would.
            await page.locator('#wpbody-content').getByPlaceholder(/search/i).first().fill(S.tag);
            const row = page.locator('#wpbody-content table tbody tr', { hasText: S.tag }).first();
            await expect(row).toContainText(screen.text, { timeout: 30_000 });
            expect(await markupRan(page, `pwxss${S.tag}${screen.marker}`), 'stored markup stayed text').toBe(false);
        });
    }
});

test.describe('Employee: the staff directory and other people\'s screens', () => {
    test('an employee sees colleagues who work here, not the ones who left', TAGS('@hrm', '@employee'), async ({ browser }) => {
        test.skip(!S.react_ui, NO_NEW_HR);
        const page = await windowFor(browser, data.auth.employeeFile);
        await page.goto(hrUrl('/employees'), { waitUntil: 'domcontentloaded' });
        const list = page.locator('#wpbody-content');
        await expect(list.locator('table tbody tr', { hasText: S.staff_name })).toHaveCount(1, { timeout: 30_000 });
        await expect(list).not.toContainText('PwFormer');

        // Asking the directory for former staff directly, with the session the screen itself uses,
        // returns none of them either.
        const reply = await page.evaluate(async () => {
            const w = window as unknown as { wpApiSettings: { root: string; nonce: string } };
            const res = await fetch(`${w.wpApiSettings.root}erp/v2/employees?status=terminated&per_page=100`, {
                headers: { 'X-WP-Nonce': w.wpApiSettings.nonce },
                credentials: 'same-origin',
            });
            return { status: res.status, body: await res.text() };
        });
        expect(reply.status).toBeLessThan(500);
        expect(reply.body, 'the server sends no former employee').not.toContain('PwFormer');
    });

    test('the HR manager still finds a former employee under Terminated', TAGS('@hrm', '@manager'), async ({ browser }) => {
        test.skip(!S.react_ui, NO_NEW_HR);
        const page = await windowFor(browser, data.auth.hrManagerFile);
        await page.goto(hrUrl('/employees?status=terminated'), { waitUntil: 'domcontentloaded' });
        await expect(page.locator('#wpbody-content table tbody tr', { hasText: 'PwFormer' })).toHaveCount(1, { timeout: 30_000 });
    });

    for (const screen of [
        { name: 'Accounting', url: 'wp-admin/admin.php?page=erp-accounting' },
        { name: 'CRM', url: 'wp-admin/admin.php?page=erp-crm' },
        { name: 'ERP settings', url: 'wp-admin/admin.php?page=erp-settings' },
    ]) {
        test(`an employee cannot open ${screen.name}`, TAGS('@hrm', '@employee'), async ({ browser }) => {
            const page = await windowFor(browser, data.auth.employeeFile);
            const res = await page.goto(toPath(screen.url), { waitUntil: 'domcontentloaded' });
            expect(res?.status(), `${screen.name} refused`).toBe(403);
            await expect(page.locator('body')).toContainText(/not allowed to access this page/i);
        });
    }

    test('an employee gets no way to book leave for somebody else', TAGS('@hrm', '@employee'), async ({ browser }) => {
        test.skip(!S.react_ui, NO_NEW_HR);
        const page = await windowFor(browser, data.auth.employeeFile);
        await page.goto(hrUrl('/leave/requests'), { waitUntil: 'domcontentloaded' });
        // Wait for the HR app itself: its menu is drawn once the screen has decided what to show.
        await expect(page.locator('#wpbody-content').getByRole('button', { name: 'People' })).toBeVisible({ timeout: 30_000 });
        await expect(page.getByRole('button', { name: 'New Request' })).toHaveCount(0);
        await expect(page.locator('#wpbody-content')).not.toContainText(S.staff_name);
    });
});

// ═════════════════════════════════════════════════════════════════════
// CRM
// ═════════════════════════════════════════════════════════════════════
test.describe('CRM agent: own contacts only', () => {
    test('the agent opens an own contact; markup in the name is shown as text', TAGS('@crm', '@agent'), async ({ browser }) => {
        const page = await windowFor(browser, data.auth.crmAgentFile);
        const res = await page.goto(contactUrl(S.contact_agent), { waitUntil: 'domcontentloaded' });
        expect(res?.status(), 'own contact opens').toBeLessThan(400);
        await expect(page.locator('#wpbody-content')).toContainText(`PwLead ${S.tag}`, { timeout: 30_000 });
        await expect(page.locator('#wpbody-content')).toContainText(`${S.tag}_contact_agent@example.com`);
        expect(await markupRan(page, `x${S.tag}a`), 'stored markup stayed text').toBe(false);
    });

    test("the agent is refused on a colleague's contact", TAGS('@crm', '@agent'), async ({ browser }) => {
        const page = await windowFor(browser, data.auth.crmAgentFile);
        const res = await page.goto(contactUrl(S.contact_manager), { waitUntil: 'domcontentloaded' });
        const body = (await page.locator('body').textContent()) ?? '';
        expect((res?.status() ?? 200) >= 400 || /Unauthorized request/i.test(body), `refused (status ${res?.status()})`).toBe(true);
        expect(body).not.toContain(`${S.tag}_contact_manager@example.com`);
    });

    test("the CRM manager opens the same contact; its name is text there too", TAGS('@crm', '@manager'), async ({ browser }) => {
        const page = await windowFor(browser, data.auth.crmManagerFile);
        await page.goto(contactUrl(S.contact_manager), { waitUntil: 'domcontentloaded' });
        await expect(page.locator('#wpbody-content')).toContainText(`${S.tag}_contact_manager@example.com`, { timeout: 30_000 });
        expect(await markupRan(page, `x${S.tag}m`), 'stored markup stayed text').toBe(false);
    });

    test('the agent adds a lead through the form; it is saved as plain text and owned by the agent', TAGS('@crm', '@agent'), async ({ browser }) => {
        test.setTimeout(120_000);
        const page = await windowFor(browser, data.auth.crmAgentFile);
        const email = `${S.tag}_newlead@example.com`;

        await page.goto(toPath('wp-admin/admin.php?page=erp-crm&section=contact&sub-section=contacts'), { waitUntil: 'domcontentloaded' });
        await page.locator('#erp-customer-new').click();
        await page.locator('#first_name').fill(`Dana <b>${S.tag}</b><script>window.__pwxss=1</script>`);
        await page.locator('#last_name').fill('Newlead');
        await page.locator('#erp-crm-new-contact-email').fill(email);

        // Life stage is required; pick the first real option of the underlying select.
        const stage = page.locator('select[name="contact[meta][life_stage]"]');
        const value = await stage.locator('option').evaluateAll(os => (os as HTMLOptionElement[]).map(o => o.value).find(v => v !== '') ?? '');
        await stage.evaluate((el, v) => {
            (el as HTMLSelectElement).value = v;
            el.dispatchEvent(new Event('change', { bubbles: true }));
        }, value);

        await Promise.all([
            page.waitForResponse(r => r.url().includes('admin-ajax.php') && r.request().method() === 'POST' && (r.request().postData() ?? '').includes(S.tag), { timeout: 60_000 }),
            page.locator('button:has-text("Add New")').click(),
        ]);

        await expect.poll(async () => (await q(`SELECT COUNT(*) AS n FROM ${P}erp_peoples WHERE email = ?`, [email]))[0].n, { timeout: 30_000 }).toBe(1);
        const row = (await q(`SELECT first_name, contact_owner FROM ${P}erp_peoples WHERE email = ?`, [email]))[0];
        expect(String(row.first_name), 'no markup stored').not.toMatch(/[<>]/);
        expect(String(row.first_name)).toContain(S.tag);
        expect(Number(row.contact_owner), 'the agent owns the lead').toBe(CRM_AGENT_ID);
        expect(await markupRan(page, 'none'), 'nothing ran while saving').toBe(false);
    });
});

// ═════════════════════════════════════════════════════════════════════
// Website visitors
// ═════════════════════════════════════════════════════════════════════
test.describe('Visitor: newsletter sign-up form', () => {
    const subscribedTo = async (email: string): Promise<number[]> => {
        const rows = await q(
            `SELECT s.group_id FROM ${P}erp_crm_contact_subscriber s JOIN ${P}erp_peoples p ON p.id = s.user_id WHERE p.email = ? ORDER BY s.group_id`,
            [email],
        );
        return rows.map(r => Number(r.group_id));
    };

    test('a visitor signs up and lands in the list the form is for', TAGS('@crm', '@guest'), async ({ browser }) => {
        const page = await windowFor(browser, data.auth.noAuth.storageState as { cookies: never[]; origins: never[] });
        const email = `${S.tag}_reader@example.com`;

        await page.goto(S.page_url, { waitUntil: 'domcontentloaded' });
        const form = page.locator('form.erp-subscription-form').first();
        await expect(form.locator('input[name="sig"]')).toHaveCount(1);
        await form.locator('input[name="contact[email]"]').fill(email);
        await form.locator('button[type="submit"]').click();

        await expect(form.locator('.erp-subscription-form-msg')).toContainText(/Thank you/i, { timeout: 30_000 });
        expect(await subscribedTo(email)).toEqual([S.group_public]);
    });

    test('pointing the form at a private list is refused', TAGS('@crm', '@guest'), async ({ browser }) => {
        const page = await windowFor(browser, data.auth.noAuth.storageState as { cookies: never[]; origins: never[] });
        const email = `${S.tag}_sneaky@example.com`;

        await page.goto(S.page_url, { waitUntil: 'domcontentloaded' });
        const form = page.locator('form.erp-subscription-form').first();
        await form.locator('input[name="groups[]"]').evaluate((el, id) => {
            (el as HTMLInputElement).value = String(id);
        }, S.group_private);
        await form.locator('input[name="contact[email]"]').fill(email);

        const [res] = await Promise.all([
            page.waitForResponse(r => r.url().includes('admin-ajax.php') && r.request().method() === 'POST', { timeout: 30_000 }),
            form.locator('button[type="submit"]').click(),
        ]);
        expect(await res.text()).toMatch(/"success"\s*:\s*false/);
        await expect(form.locator('.erp-subscription-form-msg')).not.toContainText(/Thank you/i);
        expect(await subscribedTo(email), 'nobody was added to the private list').toEqual([]);
        expect((await q(`SELECT COUNT(*) AS n FROM ${P}erp_peoples WHERE email = ?`, [email]))[0].n, 'no contact was created').toBe(0);
    });

    test('signing up with an address that is already a contact leaves that contact as it was', TAGS('@crm', '@guest'), async ({ browser }) => {
        const page = await windowFor(browser, data.auth.noAuth.storageState as { cookies: never[]; origins: never[] });
        const email = `${S.tag}_customer@example.com`;
        const record = `SELECT first_name, last_name, contact_owner, life_stage FROM ${P}erp_peoples WHERE id = ?`;
        const before = (await q(record, [S.contact_customer]))[0];

        await page.goto(S.page_url, { waitUntil: 'domcontentloaded' });
        const form = page.locator('form.erp-subscription-form').first();
        await form.locator('input[name="contact[email]"]').fill(email);
        await form.locator('button[type="submit"]').click();
        // Same answer as for a new address, so the form does not reveal who is a customer.
        await expect(form.locator('.erp-subscription-form-msg')).toContainText(/Thank you/i, { timeout: 30_000 });

        expect((await q(record, [S.contact_customer]))[0], 'name, owner and life stage untouched').toEqual(before);
        expect((await q(`SELECT COUNT(*) AS n FROM ${P}erp_peoples WHERE email = ?`, [email]))[0].n, 'no duplicate contact').toBe(1);
        expect(await subscribedTo(email)).toEqual([S.group_public]);
    });
});

// ═════════════════════════════════════════════════════════════════════
// Accounting
// ═════════════════════════════════════════════════════════════════════
test.describe('Customer: invoice link from an email', () => {
    test('the genuine link shows the invoice and asks browsers and search engines not to keep it', TAGS('@accounting', '@guest'), async ({ browser }) => {
        expect(S.invoice, 'the setup chain seeds an invoice').toBeGreaterThan(0);
        const page = await windowFor(browser, data.auth.noAuth.storageState as { cookies: never[]; origins: never[] });
        const res = await page.goto(S.invoice_url, { waitUntil: 'domcontentloaded' });

        expect(res?.status()).toBe(200);
        await expect(page.locator('.readonly-invoice-separator').first()).toBeAttached();
        const headers = res?.headers() ?? {};
        expect(headers['x-robots-tag'] ?? '').toContain('noindex');
        expect(headers['cache-control'] ?? '').toContain('no-store');
        expect(headers['referrer-policy'] ?? '').toBe('no-referrer');
    });

    test('a guessed link shows no invoice', TAGS('@accounting', '@guest'), async ({ browser }) => {
        expect(S.invoice, 'the setup chain seeds an invoice').toBeGreaterThan(0);
        const page = await windowFor(browser, data.auth.noAuth.storageState as { cookies: never[]; origins: never[] });
        await page.goto(S.invoice_forged_url, { waitUntil: 'domcontentloaded' });
        await expect(page.locator('.readonly-invoice-separator')).toHaveCount(0);
        await expect(page.locator('.invoice-summary-key')).toHaveCount(0);
    });
});

// Kept last: HR_MANAGER_ID and EMPLOYEE_ID are read so a wrong .env fails loudly here, not as a
// confusing permission error above.
test('the role accounts the story relies on exist', TAGS('@core'), async () => {
    const rows = await q(`SELECT ID FROM ${P}users WHERE ID IN (?, ?, ?, ?)`, [HR_MANAGER_ID, EMPLOYEE_ID, CRM_MANAGER_ID, CRM_AGENT_ID]);
    expect(rows.length).toBe(4);
});
