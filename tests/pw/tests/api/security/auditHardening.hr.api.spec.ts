import { test, expect, request } from '@utils/test';
import type { APIRequestContext } from '@playwright/test';
import { readFileSync } from 'node:fs';
import { data } from '@utils/testData';
import { dbUtils } from '@utils/dbUtils';
import { BASE_URL, exeCommandWpcli, restUrl, toPath } from '@utils/helpers';

/**
 * Regression specs for the HR part of the security audit hardening.
 *
 *   live employee search returned the whole employee record to every employee
 *   CSV export read any property off the record, the password hash included
 *   department / delete / terminate handlers and who may use them
 *   an HR manager acting on an administrator's HR record
 *   the colleague directory (erp/v2) listing former employees and when they left
 *   a department lead deleting a review written about themselves
 *
 * Every case pairs the request that must be refused with the one that must keep
 * working, and checks the database after the refusal: a "success: false" answer
 * with the row changed anyway is still a hole.
 *
 * Fixtures are created by one `wp eval` in beforeAll and removed in afterAll,
 * tagged with a per-run `pwah…` marker. The shared employee account is made the
 * lead of a seeded department for the run and put back afterwards.
 */

test.describe.configure({ mode: 'default' });

const ADMIN_AJAX = toPath('wp-admin/admin-ajax.php');
const P = `${process.env.DB_PREFIX ?? 'wp'}_`;
const EMPLOYEE_ID = Number(process.env.EMPLOYEE_USER_ID ?? 5);
const TAGS = (...t: string[]) => ({ tag: ['@lite', '@security', '@hrm', ...t] });

const ACTORS = {
    admin: { file: data.auth.adminFile, uid: 1 },
    hrManager: { file: data.auth.hrManagerFile, uid: Number(process.env.HR_MANAGER_ID ?? 2) },
    employee: { file: data.auth.employeeFile, uid: EMPLOYEE_ID },
    crmAgent: { file: data.auth.crmAgentFile, uid: Number(process.env.CRM_AGENT_ID ?? 6) },
} as const;
type Actor = keyof typeof ACTORS;
const NONCE_ACTIONS = ['wp_rest', 'wp-erp-hr-nonce', 'erp-new-dept', 'employee_update_terminate', 'erp-import-export-nonce'] as const;
type NonceAction = (typeof NONCE_ACTIONS)[number];

// ─── wp-cli helpers ───────────────────────────────────────────────────────────
function php(code: string): string {
    const b64 = Buffer.from(code).toString('base64');
    return exeCommandWpcli(`eval 'eval(base64_decode("${b64}"));'`);
}

/** Run PHP that calls `pw_out( $value )`; returns the JSON it printed. */
function phpJson<T>(code: string): T {
    const out = php(`function pw_out( $v ) { echo "\\n@@PW@@" . wp_json_encode( $v ) . "@@PW@@\\n"; }\n${code}`);
    const m = out.match(/@@PW@@([\s\S]*?)@@PW@@/);
    expect(m, `wp eval printed JSON, got: ${out.slice(0, 500)}`).toBeTruthy();
    return JSON.parse((m as RegExpMatchArray)[1] ?? 'null') as T;
}

const phpStr = (v: unknown) => `json_decode( base64_decode( '${Buffer.from(JSON.stringify(v)).toString('base64')}' ), true )`;

function loggedInCookie(stateFile: string): { name: string; value: string } {
    const state = JSON.parse(readFileSync(stateFile, 'utf8')) as { cookies: { name: string; value: string }[] };
    const c = state.cookies.find(k => k.name.startsWith('wordpress_logged_in_'));
    expect(c, `logged_in cookie in ${stateFile}`).toBeTruthy();
    return { name: (c as { name: string }).name, value: decodeURIComponent((c as { value: string }).value) };
}

// ─── shared state ─────────────────────────────────────────────────────────────
type Seed = {
    tag: string;
    victim: number;
    gone: number;
    hostile: number;
    priv: number;
    plain: number;
    member: number;
    dept: number;
    perf_own: number;
    perf_own_v2: number;
    perf_member: number;
    perf_member_v2: number;
    victim_email: string;
    employee_row: Record<string, string | number | null>;
};

let S: Seed;
let nonces: Record<Actor, Record<NonceAction, string>>;
const ctxs: Partial<Record<Actor, APIRequestContext>> = {};

async function ctx(actor: Actor): Promise<APIRequestContext> {
    if (!ctxs[actor]) {
        ctxs[actor] = await request.newContext({ baseURL: BASE_URL, storageState: ACTORS[actor].file, ignoreHTTPSErrors: true });
    }
    return ctxs[actor] as APIRequestContext;
}

async function ajax(actor: Actor, form: Record<string, string | number>, nonceAction: NonceAction) {
    const body: Record<string, string> = Object.fromEntries(Object.entries(form).map(([k, v]) => [k, String(v)]));
    body._wpnonce = nonces[actor][nonceAction];
    const res = await (await ctx(actor)).post(ADMIN_AJAX, { form: body });
    return { status: res.status(), body: await res.text() };
}

const succeeded = (body: string) => /"success"\s*:\s*true/.test(body);
const refused = (status: number, body: string) => status >= 400 || ['0', '-1'].includes(body.trim()) || /"success"\s*:\s*false/.test(body);

async function rest(actor: Actor, method: string, route: string, query: Record<string, string | number> = {}) {
    const qs = new URLSearchParams(Object.entries(query).map(([k, v]) => [k, String(v)])).toString();
    let url = restUrl(`/erp/v2/${route}`);
    if (qs) url += `${url.includes('?') ? '&' : '?'}${qs}`;
    const res = await (await ctx(actor)).fetch(url, { method, headers: { 'X-WP-Nonce': nonces[actor].wp_rest } });
    const text = await res.text();
    let json: unknown = undefined;
    try {
        json = JSON.parse(text);
    } catch {
        /* not json */
    }
    // eslint-disable-next-line @typescript-eslint/no-explicit-any
    return { status: res.status(), text, json: json as any };
}

/** POST the legacy export form. It is handled on admin_init, which admin-ajax fires too. */
async function exportCsv(actor: Actor, type: string, fields: string[]) {
    const form = new URLSearchParams();
    form.append('action', 'pw_audit_noop');
    form.append('erp_export_csv', '1');
    form.append('type', type);
    for (const f of fields) form.append('fields[]', f);
    form.append('_wpnonce', nonces[actor]['erp-import-export-nonce']);
    const res = await (await ctx(actor)).post(ADMIN_AJAX, {
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        data: form.toString(),
    });
    return { status: res.status(), body: await res.text(), type: res.headers()['content-type'] ?? '' };
}

// eslint-disable-next-line @typescript-eslint/no-explicit-any
async function q(sql: string, params: unknown[] = []): Promise<any[]> {
    return dbUtils.dbQuery(sql, params);
}

const employeeStatus = async (uid: number) => (await q(`SELECT status FROM ${P}erp_hr_employees WHERE user_id = ?`, [uid]))[0]?.status as string | undefined;
const reviewExists = async (id: number) => (await q(`SELECT id FROM ${P}erp_hr_employee_performance WHERE id = ?`, [id])).length === 1;

// ─── seed / cleanup ───────────────────────────────────────────────────────────
const SEED_PHP = String.raw`
wp_set_current_user( 1 );
global $wpdb;
$p   = $wpdb->prefix;
$tag = 'pwah' . substr( str_shuffle( 'abcdefghijklmnopqrstuvwxyz' ), 0, 6 );
$emp_uid = EMPLOYEE_UID;
$o   = [ 'tag' => $tag ];

$o['employee_row'] = $wpdb->get_row( $wpdb->prepare( "SELECT department, designation, pay_rate, pay_type, type, status, employee_id FROM {$p}erp_hr_employees WHERE user_id = %d", $emp_uid ), ARRAY_A );

foreach ( [ 'victim', 'gone', 'hostile', 'priv', 'plain', 'member' ] as $slug ) {
    $id = erp_hr_employee_create( [
        'user_email' => "{$tag}_{$slug}@example.com",
        'personal'   => [ 'first_name' => 'Pw' . ucfirst( $slug ), 'last_name' => ucfirst( $tag ) ],
        'work'       => [ 'hiring_date' => '2024-01-01', 'status' => 'active', 'type' => 'permanent', 'pay_rate' => '98765' ],
    ] );
    if ( ! is_numeric( $id ) ) { pw_out( [ 'error' => "employee $slug: " . ( is_wp_error( $id ) ? $id->get_error_message() : $id ) ] ); return; }
    $o[ $slug ] = (int) $id;
}
$o['victim_email'] = "{$tag}_victim@example.com";

// A former employee, a name stored with markup before names were cleaned, and an HR record on an administrator
$wpdb->update( "{$p}erp_hr_employees", [ 'status' => 'terminated', 'termination_date' => current_time( 'Y-m-d' ) ], [ 'user_id' => $o['gone'] ] );
update_user_meta( $o['hostile'], 'first_name', '<img src=x onerror=pwah' . $tag . '>' );
( new WP_User( $o['priv'] ) )->add_role( 'administrator' );

// The shared employee account leads a department that holds one other member
$wpdb->insert( "{$p}erp_hr_depts", [ 'title' => "PwDept $tag", 'description' => '', 'lead' => $emp_uid, 'parent' => 0, 'status' => 1, 'created_at' => current_time( 'mysql' ), 'updated_at' => current_time( 'mysql' ) ] );
$o['dept'] = (int) $wpdb->insert_id;
$wpdb->update( "{$p}erp_hr_employees", [ 'department' => $o['dept'] ], [ 'user_id' => $emp_uid ] );
$wpdb->update( "{$p}erp_hr_employees", [ 'department' => $o['dept'] ], [ 'user_id' => $o['member'] ] );

foreach ( [ 'perf_own' => $emp_uid, 'perf_own_v2' => $emp_uid, 'perf_member' => $o['member'], 'perf_member_v2' => $o['member'] ] as $k => $uid ) {
    $wpdb->insert( "{$p}erp_hr_employee_performance", [
        'employee_id' => $uid, 'reporting_to' => 0, 'job_knowledge' => '', 'work_quality' => '', 'attendance' => '', 'communication' => '',
        'dependablity' => '', 'reviewer' => 0, 'comments' => "pw review $tag", 'type' => 'reviews', 'performance_date' => current_time( 'mysql' ),
    ] );
    $o[ $k ] = (int) $wpdb->insert_id;
}

// Nonces for each role's real session (the logged_in cookie carries the session token)
$n = [];
foreach ( NONCE_REQ as $actor => $r ) {
    $_COOKIE[ $r['cookie_name'] ] = $r['cookie'];
    wp_set_current_user( $r['uid'] );
    foreach ( NONCE_ACTIONS as $a ) { $n[ $actor ][ $a ] = wp_create_nonce( $a ); }
}
$o['nonces'] = $n;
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
foreach ( [ 'victim', 'gone', 'hostile', 'priv', 'plain', 'member' ] as $k ) {
    if ( ! $id( $k ) ) { continue; }
    $wpdb->delete( "{$p}erp_hr_employee_history", [ 'user_id' => $id( $k ) ] );
    erp_employee_delete( $id( $k ), true );
    if ( get_userdata( $id( $k ) ) ) { wp_delete_user( $id( $k ) ); }
}
if ( ! empty( $s['employee_row'] ) ) {
    $wpdb->update( "{$p}erp_hr_employees", $s['employee_row'], [ 'user_id' => EMPLOYEE_UID ] );
}
if ( ! empty( $s['tag'] ) ) {
    $like = '%' . $wpdb->esc_like( $s['tag'] ) . '%';
    $wpdb->query( $wpdb->prepare( "DELETE FROM {$p}erp_hr_depts WHERE title LIKE %s", $like ) );
    $wpdb->query( $wpdb->prepare( "DELETE FROM {$p}erp_hr_employee_performance WHERE comments LIKE %s", $like ) );
}
pw_out( [ 'ok' => true ] );
`.replace(/EMPLOYEE_UID/g, String(EMPLOYEE_ID));
}

test.beforeAll(async () => {
    test.setTimeout(120_000);
    const nonceReq = Object.fromEntries(
        (Object.keys(ACTORS) as Actor[]).map(a => {
            const c = loggedInCookie(ACTORS[a].file);
            return [a, { uid: ACTORS[a].uid, cookie_name: c.name, cookie: c.value }];
        }),
    );
    const code = SEED_PHP.replace(/EMPLOYEE_UID/g, String(EMPLOYEE_ID)).replace('NONCE_REQ', phpStr(nonceReq)).replace('NONCE_ACTIONS', phpStr(NONCE_ACTIONS));
    const out = phpJson<Seed & { nonces: typeof nonces; error?: string }>(code);
    if (out.error) {
        php(cleanupPhp(out));
    }
    expect(out.error, 'fixtures seeded').toBeUndefined();
    nonces = out.nonces;
    S = out;
});

test.afterAll(async () => {
    test.setTimeout(120_000);
    for (const c of Object.values(ctxs)) await c?.dispose();
    if (S) phpJson(cleanupPhp(S));
    await dbUtils.close();
});

// ═════════════════════════════════════════════════════════════════════
// Live employee search
// ═════════════════════════════════════════════════════════════════════
test.describe('Live employee search returns only what the dropdown shows', () => {
    test('an employee gets a name, an avatar and a designation, nothing else', TAGS('@employee'), async () => {
        const r = await ajax('employee', { action: 'search_live_employee', employee_name: S.tag }, 'wp-erp-hr-nonce');
        expect(succeeded(r.body), r.body.slice(0, 300)).toBe(true);

        const rows = JSON.parse(r.body).data as Record<string, unknown>[];
        expect(rows.length, 'the seeded colleagues are found').toBeGreaterThanOrEqual(5);
        for (const row of rows) {
            expect(Object.keys(row).sort()).toEqual(['avatar', 'id', 'name', 'user_id', 'work']);
            expect(Object.keys(row.name as object)).toEqual(['full_name']);
            expect(Object.keys(row.avatar as object)).toEqual(['image']);
        }

        // Email, pay and the rest of the record stay on the server.
        expect(r.body).not.toContain(S.victim_email);
        expect(r.body).not.toContain('98765');
        expect(r.body).not.toMatch(/pay_rate|date_of_birth|user_email|street_1/);
    });

    test('a name stored with markup comes back escaped', TAGS('@employee'), async () => {
        const r = await ajax('employee', { action: 'search_live_employee', employee_name: S.tag }, 'wp-erp-hr-nonce');
        const rows = JSON.parse(r.body).data as { id: number; name: { full_name: string } }[];
        const hostile = rows.find(x => x.id === S.hostile);
        expect(hostile, 'the employee with the hostile name is in the result').toBeTruthy();
        expect(hostile?.name.full_name).not.toMatch(/[<>]/);
        expect(hostile?.name.full_name).toContain('&lt;img');
    });

    test('the HR manager can still search', TAGS('@manager'), async () => {
        const r = await ajax('hrManager', { action: 'search_live_employee', employee_name: S.tag }, 'wp-erp-hr-nonce');
        expect(succeeded(r.body), r.body.slice(0, 300)).toBe(true);
    });

    test('a user without HR access is refused', TAGS('@agent'), async () => {
        const r = await ajax('crmAgent', { action: 'search_live_employee', employee_name: S.tag }, 'wp-erp-hr-nonce');
        expect(refused(r.status, r.body), r.body.slice(0, 300)).toBe(true);
        expect(r.body).not.toContain('full_name');
    });
});

// ═════════════════════════════════════════════════════════════════════
// CSV export
// ═════════════════════════════════════════════════════════════════════
test.describe('Employee CSV export is a manager task with a fixed field list', () => {
    test('an employee cannot export the employee list', TAGS('@employee'), async () => {
        const r = await exportCsv('employee', 'employee', ['first_name', 'user_email', 'pay_rate', 'user_pass']);
        expect(r.type).not.toContain('text/csv');
        expect(r.body).not.toContain(S.victim_email);
        expect(r.body).not.toContain('98765');
    });

    test('the HR manager exports the offered columns and never the password hash', TAGS('@manager'), async () => {
        const r = await exportCsv('hrManager', 'employee', ['first_name', 'user_email', 'user_pass', 'user_activation_key']);
        expect(r.type).toContain('text/csv');
        expect(r.body).toContain(S.victim_email);

        const header = r.body.split('\n')[0] ?? '';
        expect(header).toContain('First Name');
        expect(header).toContain('User Email');
        expect(header).not.toMatch(/User Pass|Activation/i);
        // Neither the classic ($P$) nor the current ($wp$ / bcrypt) hash format.
        expect(r.body).not.toMatch(/\$P\$|\$wp\$|\$2y\$/);
    });

    test('an export asking only for fields that are not offered returns nothing', TAGS('@manager'), async () => {
        const r = await exportCsv('hrManager', 'employee', ['user_pass']);
        expect(r.type).not.toContain('text/csv');
        expect(r.body).not.toMatch(/\$P\$|\$wp\$|\$2y\$/);
    });
});

// ═════════════════════════════════════════════════════════════════════
// Department, delete and terminate handlers
// ═════════════════════════════════════════════════════════════════════
test.describe('HR write handlers check who is asking', () => {
    test('an employee cannot create a department', TAGS('@employee'), async () => {
        const title = `PwDept refused ${S.tag}`;
        const r = await ajax('employee', { action: 'erp-hr-new-dept', title, 'dept-desc': '', dept_id: 0, lead: 0, parent: 0 }, 'erp-new-dept');
        expect(refused(r.status, r.body), r.body.slice(0, 300)).toBe(true);
        expect(await q(`SELECT id FROM ${P}erp_hr_depts WHERE title = ?`, [title])).toHaveLength(0);
    });

    test('the HR manager can create a department', TAGS('@manager'), async () => {
        const title = `PwDept made ${S.tag}`;
        const r = await ajax('hrManager', { action: 'erp-hr-new-dept', title, 'dept-desc': '', dept_id: 0, lead: 0, parent: 0 }, 'erp-new-dept');
        expect(succeeded(r.body), r.body.slice(0, 300)).toBe(true);
        expect(await q(`SELECT id FROM ${P}erp_hr_depts WHERE title = ?`, [title])).toHaveLength(1);
    });

    test('an employee cannot delete a colleague', TAGS('@employee'), async () => {
        const r = await ajax('employee', { action: 'erp-hr-emp-delete', id: S.victim, hard: 1 }, 'wp-erp-hr-nonce');
        expect(refused(r.status, r.body), r.body.slice(0, 300)).toBe(true);

        const rows = await q(`SELECT deleted_at FROM ${P}erp_hr_employees WHERE user_id = ?`, [S.victim]);
        expect(rows, 'the HR record is still there').toHaveLength(1);
        expect(rows[0].deleted_at, 'and not in the trash').toBeNull();
        expect(await q(`SELECT ID FROM ${P}users WHERE ID = ?`, [S.victim])).toHaveLength(1);
    });

    test('an employee cannot terminate a colleague or record their own termination', TAGS('@employee'), async () => {
        for (const target of [S.victim, EMPLOYEE_ID]) {
            const r = await ajax(
                'employee',
                { action: 'erp-hr-emp-update-terminate-reason', user_id: target, employee_id: target, terminate_date: '2026-01-15', termination_type: 'voluntary', termination_reason: 'other', eligible_for_rehire: 'yes' },
                'employee_update_terminate',
            );
            expect(refused(r.status, r.body), `terminating ${target}: ${r.body.slice(0, 300)}`).toBe(true);
            expect(await employeeStatus(target)).toBe('active');
        }
    });

    test('the HR manager cannot terminate an administrator', TAGS('@manager'), async () => {
        const r = await ajax(
            'hrManager',
            { action: 'erp-hr-emp-update-terminate-reason', user_id: S.priv, employee_id: S.priv, terminate_date: '2026-01-15', termination_type: 'voluntary', termination_reason: 'other', eligible_for_rehire: 'yes' },
            'employee_update_terminate',
        );
        expect(refused(r.status, r.body), r.body.slice(0, 300)).toBe(true);
        expect(await employeeStatus(S.priv)).toBe('active');
    });

    test('the HR manager can terminate an ordinary employee', TAGS('@manager'), async () => {
        const r = await ajax(
            'hrManager',
            { action: 'erp-hr-emp-update-terminate-reason', user_id: S.plain, employee_id: S.plain, terminate_date: '2026-01-15', termination_type: 'voluntary', termination_reason: 'other', eligible_for_rehire: 'yes' },
            'employee_update_terminate',
        );
        expect(succeeded(r.body), r.body.slice(0, 300)).toBe(true);
        expect(await employeeStatus(S.plain)).toBe('terminated');
    });
});

// ═════════════════════════════════════════════════════════════════════
// Colleague directory (erp/v2)
// ═════════════════════════════════════════════════════════════════════
test.describe('The colleague directory keeps former employees to HR', () => {
    test('an employee listing every status sees active colleagues only', TAGS('@employee'), async () => {
        const r = await rest('employee', 'GET', 'employees', { status: 'all', search: S.tag, per_page: 100 });
        expect(r.status).toBe(200);

        const ids = (r.json as { user_id: number }[]).map(x => x.user_id);
        expect(ids).toContain(S.victim);
        expect(ids).not.toContain(S.gone);
        for (const row of r.json as Record<string, unknown>[]) {
            expect(row.status).toBe('active');
            expect(row.termination_date).toBeNull();
            expect(row.status_date).toBeNull();
        }
    });

    test('asking for the terminated list as an employee does not return it', TAGS('@employee'), async () => {
        const r = await rest('employee', 'GET', 'employees', { status: 'terminated', search: S.tag, per_page: 100 });
        expect(r.status).toBe(200);
        expect((r.json as { user_id: number }[]).map(x => x.user_id)).not.toContain(S.gone);
    });

    test('an employee cannot open a former colleague by id', TAGS('@employee'), async () => {
        const r = await rest('employee', 'GET', `employees/${S.gone}`);
        expect(r.status).toBe(404);
        expect(r.text).not.toContain(`${S.tag}_gone@example.com`);
    });

    test('the HR manager still lists and opens former employees', TAGS('@manager'), async () => {
        const list = await rest('hrManager', 'GET', 'employees', { status: 'terminated', search: S.tag, per_page: 100 });
        expect(list.status).toBe(200);
        expect((list.json as { user_id: number }[]).map(x => x.user_id)).toContain(S.gone);

        const one = await rest('hrManager', 'GET', `employees/${S.gone}`);
        expect(one.status).toBe(200);
    });
});

// ═════════════════════════════════════════════════════════════════════
// Performance reviews
// ═════════════════════════════════════════════════════════════════════
test.describe('A department lead cannot delete a review about themselves', () => {
    test('legacy handler refuses the lead on their own review', TAGS('@employee'), async () => {
        const r = await ajax('employee', { action: 'erp-hr-emp-delete-performance', id: S.perf_own, user_id: S.member }, 'wp-erp-hr-nonce');
        expect(refused(r.status, r.body), r.body.slice(0, 300)).toBe(true);
        expect(await reviewExists(S.perf_own)).toBe(true);
    });

    test('erp/v2 refuses the lead on their own review', TAGS('@employee'), async () => {
        const r = await rest('employee', 'DELETE', `employees/${EMPLOYEE_ID}/performance/${S.perf_own_v2}`);
        expect([401, 403]).toContain(r.status);
        expect(await reviewExists(S.perf_own_v2)).toBe(true);
    });

    test('the lead can still delete a review of a team member', TAGS('@employee'), async () => {
        const legacy = await ajax('employee', { action: 'erp-hr-emp-delete-performance', id: S.perf_member }, 'wp-erp-hr-nonce');
        expect(succeeded(legacy.body), legacy.body.slice(0, 300)).toBe(true);
        expect(await reviewExists(S.perf_member)).toBe(false);

        const v2 = await rest('employee', 'DELETE', `employees/${S.member}/performance/${S.perf_member_v2}`);
        expect(v2.status).toBe(200);
        expect(await reviewExists(S.perf_member_v2)).toBe(false);
    });

    test('a user outside HR cannot delete any review', TAGS('@agent'), async () => {
        const r = await ajax('crmAgent', { action: 'erp-hr-emp-delete-performance', id: S.perf_own }, 'wp-erp-hr-nonce');
        expect(refused(r.status, r.body), r.body.slice(0, 300)).toBe(true);
        expect(await reviewExists(S.perf_own)).toBe(true);
    });
});
