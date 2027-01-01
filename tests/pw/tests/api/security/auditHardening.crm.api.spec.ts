import { test, expect, request } from '@utils/test';
import type { APIRequestContext } from '@playwright/test';
import { readFileSync } from 'node:fs';
import { data } from '@utils/testData';
import { dbUtils } from '@utils/dbUtils';
import { BASE_URL, exeCommandWpcli, restUrl, toPath } from '@utils/helpers';

/**
 * Regression specs for the CRM part of the security audit hardening.
 *
 *   contact ownership on the erp/v1 contact routes and the legacy AJAX handlers
 *   an agent creating a record over someone else's email, or of another type
 *   contact fields kept as plain text
 *   attachment paths taken from the request
 *   the public sign-up form: signed hidden fields, existing records left alone, rate limit
 *
 * Every refusal is checked against the database as well as the response. The
 * inbound email and Contact Form 7 fixes are not reachable over plain HTTP on a
 * test site (they need a mailbox and the form plugin), so the PHPUnit suite
 * covers those.
 *
 * Fixtures come from one `wp eval` in beforeAll and are removed in afterAll,
 * tagged with a per-run `pwac…` marker.
 */

test.describe.configure({ mode: 'default' });

const ADMIN_AJAX = toPath('wp-admin/admin-ajax.php');
const P = `${process.env.DB_PREFIX ?? 'wp'}_`;
const TAGS = (...t: string[]) => ({ tag: ['@lite', '@security', '@crm', ...t] });

const ACTORS = {
    admin: { file: data.auth.adminFile, uid: 1 },
    crmManager: { file: data.auth.crmManagerFile, uid: Number(process.env.CRM_MANAGER_ID ?? 3) },
    crmAgent: { file: data.auth.crmAgentFile, uid: Number(process.env.CRM_AGENT_ID ?? 6) },
    employee: { file: data.auth.employeeFile, uid: Number(process.env.EMPLOYEE_USER_ID ?? 5) },
} as const;
type Actor = keyof typeof ACTORS;
const AGENT = ACTORS.crmAgent.uid;
const NONCE_ACTIONS = ['wp_rest', 'wp-erp-crm-nonce', 'wp-erp-crm-customer-feed', 'wp-erp-crm-customer-social-nonce'] as const;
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
    contact_admin: number;
    contact_agent: number;
    contact_listed: number;
    vendor: number;
    group_form: number;
    group_other: number;
    group_private: number;
    wp_user: number;
    file: string;
    file_dir: string;
    guest_nonce: string;
    sig_form: string;
    sig_form_lead: string;
};

let S: Seed;
let nonces: Record<Actor, Record<NonceAction, string>>;
const ctxs: Partial<Record<Actor | 'guest', APIRequestContext>> = {};

async function ctx(actor: Actor | 'guest'): Promise<APIRequestContext> {
    if (!ctxs[actor]) {
        ctxs[actor] =
            actor === 'guest'
                ? await request.newContext({ baseURL: BASE_URL, ...data.auth.noAuth, ignoreHTTPSErrors: true })
                : await request.newContext({ baseURL: BASE_URL, storageState: ACTORS[actor].file, ignoreHTTPSErrors: true });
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

async function rest(actor: Actor, method: string, route: string, body?: unknown) {
    const res = await (await ctx(actor)).fetch(restUrl(`/erp/v1/${route}`), {
        method,
        headers: { 'X-WP-Nonce': nonces[actor].wp_rest, ...(body !== undefined ? { 'Content-Type': 'application/json' } : {}) },
        ...(body !== undefined ? { data: JSON.stringify(body) } : {}),
    });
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

/** Submit the public sign-up form the way the front-end script does, as a visitor. */
async function signUp(email: string, groups: number[], sig: string | null, extra: Record<string, string> = {}) {
    const form = new URLSearchParams();
    form.append('contact[email]', email);
    form.append('contact[first_name]', 'Pw');
    for (const g of groups) form.append('groups[]', String(g));
    if (sig !== null) form.append('sig', sig);
    for (const [k, v] of Object.entries(extra)) form.append(k, v);
    const res = await (await ctx('guest')).post(ADMIN_AJAX, {
        form: { action: 'erp_subscript_form_save_data', _wpnonce: S.guest_nonce, form_data: form.toString() },
    });
    return { status: res.status(), body: await res.text() };
}

// eslint-disable-next-line @typescript-eslint/no-explicit-any
async function q(sql: string, params: unknown[] = []): Promise<any[]> {
    return dbUtils.dbQuery(sql, params);
}

const person = async (id: number) => (await q(`SELECT * FROM ${P}erp_peoples WHERE id = ?`, [id]))[0];
const personByEmail = async (email: string) => (await q(`SELECT * FROM ${P}erp_peoples WHERE email = ?`, [email]))[0];
const typesOf = async (id: number) =>
    (
        await q(
            `SELECT t.name FROM ${P}erp_people_type_relations r JOIN ${P}erp_people_types t ON t.id = r.people_types_id WHERE r.people_id = ? AND r.deleted_at IS NULL`,
            [id],
        )
    ).map(r => r.name as string);
const subscriptions = async (peopleId: number) =>
    (await q(`SELECT group_id, status FROM ${P}erp_crm_contact_subscriber WHERE user_id = ? ORDER BY group_id`, [peopleId])) as { group_id: number; status: string }[];
const clearThrottle = () => q(`DELETE FROM ${P}options WHERE option_name LIKE ?`, ['%erp_crm_subs_%']);

// ─── seed / cleanup ───────────────────────────────────────────────────────────
const SEED_PHP = String.raw`
wp_set_current_user( 0 );
global $wpdb;
$p   = $wpdb->prefix;
$tag = 'pwac' . substr( str_shuffle( 'abcdefghijklmnopqrstuvwxyz' ), 0, 6 );
$now = current_time( 'mysql' );
$o   = [ 'tag' => $tag ];

// A visitor's nonce for the public sign-up form, minted with no session at all
unset( $_COOKIE[ LOGGED_IN_COOKIE ] );
$o['guest_nonce'] = wp_create_nonce( 'erp-subscription-form' );

wp_set_current_user( 1 );

$type_id = function ( $name ) use ( $wpdb, $p ) { return (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$p}erp_people_types WHERE name = %s", $name ) ); };
$people  = function ( $slug, $owner, $type ) use ( $wpdb, $p, $tag, $now, $type_id ) {
    $wpdb->insert( "{$p}erp_peoples", [
        'first_name' => 'Pw', 'last_name' => ucfirst( $tag ) . ucfirst( $slug ), 'email' => "{$tag}_{$slug}@example.com",
        'phone' => '+1-555-0100', 'life_stage' => 'lead', 'contact_owner' => $owner, 'hash' => sha1( $tag . $slug ), 'created_by' => 1, 'created' => $now,
    ] );
    $id = (int) $wpdb->insert_id;
    $wpdb->insert( "{$p}erp_people_type_relations", [ 'people_id' => $id, 'people_types_id' => $type_id( $type ) ] );
    return $id;
};
$o['contact_admin']  = $people( 'admin', 1, 'contact' );
$o['contact_agent']  = $people( 'agent', AGENT_UID, 'contact' );
$o['contact_listed'] = $people( 'listed', 1, 'contact' );
$o['vendor']         = $people( 'vendor', 0, 'vendor' );

foreach ( [ 'group_form' => 0, 'group_other' => 0, 'group_private' => 1 ] as $k => $private ) {
    $wpdb->insert( "{$p}erp_crm_contact_group", [ 'name' => "pw $k $tag", 'description' => '', 'private' => $private, 'created_at' => $now, 'updated_at' => $now ] );
    $o[ $k ] = (int) $wpdb->insert_id;
}
// Already on another list, confirmed
$wpdb->insert( "{$p}erp_crm_contact_subscriber", [ 'user_id' => $o['contact_listed'], 'group_id' => $o['group_other'], 'status' => 'subscribe', 'subscribe_at' => $now, 'unsubscribe_at' => null, 'hash' => sha1( $tag . 'listed' ) ] );

$o['sig_form']      = \WeDevs\ERP\CRM\Subscription::sign_form( [ $o['group_form'] ], '' );
$o['sig_form_lead'] = \WeDevs\ERP\CRM\Subscription::sign_form( [ $o['group_form'] ], 'lead' );

// A WordPress account that is nobody's contact, and a real file in the CRM attachment directory
$o['wp_user']  = (int) wp_insert_user( [ 'user_login' => "{$tag}_wpuser", 'user_email' => "{$tag}_wpuser@example.com", 'user_pass' => wp_generate_password( 24 ), 'role' => 'subscriber' ] );
$o['file_dir'] = trailingslashit( wp_normalize_path( realpath( erp_crm_get_attachment_dir() ) ) );
$o['file']     = "{$tag}-note.txt";
file_put_contents( $o['file_dir'] . $o['file'], 'pw attachment' );

$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '%erp_crm_subs_%'" );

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
if ( ! empty( $s['tag'] ) ) {
    $like = '%' . $wpdb->esc_like( $s['tag'] ) . '%';
    $ids  = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$p}erp_peoples WHERE email LIKE %s", $like ) ) );
    if ( $ids ) {
        $in = implode( ',', $ids );
        $wpdb->query( "DELETE FROM {$p}erp_people_type_relations WHERE people_id IN ($in)" );
        $wpdb->query( "DELETE FROM {$p}erp_peoplemeta WHERE erp_people_id IN ($in)" );
        $wpdb->query( "DELETE FROM {$p}erp_crm_contact_subscriber WHERE user_id IN ($in)" );
        $wpdb->query( "DELETE FROM {$p}erp_crm_customer_activities WHERE user_id IN ($in)" );
        $wpdb->query( "DELETE FROM {$p}erp_peoples WHERE id IN ($in)" );
    }
    $wpdb->query( $wpdb->prepare( "DELETE FROM {$p}erp_crm_contact_group WHERE name LIKE %s", $like ) );
    foreach ( get_users( [ 'search' => $s['tag'] . '*', 'search_columns' => [ 'user_login' ], 'fields' => 'ID' ] ) as $uid ) { wp_delete_user( (int) $uid ); }
}
if ( ! empty( $s['file'] ) && ! empty( $s['file_dir'] ) && file_exists( $s['file_dir'] . $s['file'] ) ) { unlink( $s['file_dir'] . $s['file'] ); }
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '%erp_crm_subs_%'" );
pw_out( [ 'ok' => true ] );
`;
}

test.beforeAll(async () => {
    test.setTimeout(120_000);
    const nonceReq = Object.fromEntries(
        (Object.keys(ACTORS) as Actor[]).map(a => {
            const c = loggedInCookie(ACTORS[a].file);
            return [a, { uid: ACTORS[a].uid, cookie_name: c.name, cookie: c.value }];
        }),
    );
    const code = SEED_PHP.replace(/AGENT_UID/g, String(AGENT)).replace('NONCE_REQ', phpStr(nonceReq)).replace('NONCE_ACTIONS', phpStr(NONCE_ACTIONS));
    const out = phpJson<Seed & { nonces: typeof nonces }>(code);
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
// Contact ownership over REST
// ═════════════════════════════════════════════════════════════════════
test.describe('CRM agents work on their own contacts only (erp/v1)', () => {
    test('an agent cannot read a contact owned by someone else', TAGS('@agent'), async () => {
        const r = await rest('crmAgent', 'GET', `crm/contacts/${S.contact_admin}`);
        expect([401, 403]).toContain(r.status);
        expect(r.text).not.toContain(`${S.tag}_admin@example.com`);
    });

    test('an agent reads their own contact and a manager reads any', TAGS('@agent', '@manager'), async () => {
        const own = await rest('crmAgent', 'GET', `crm/contacts/${S.contact_agent}`);
        expect(own.status).toBe(200);
        expect(own.text).toContain(`${S.tag}_agent@example.com`);

        const any = await rest('crmManager', 'GET', `crm/contacts/${S.contact_admin}`);
        expect(any.status).toBe(200);
    });

    test('an agent cannot change or delete a contact owned by someone else', TAGS('@agent'), async () => {
        const before = await person(S.contact_admin);

        const put = await rest('crmAgent', 'PUT', `crm/contacts/${S.contact_admin}`, { id: S.contact_admin, first_name: 'Hijacked', owner: AGENT });
        expect([401, 403]).toContain(put.status);

        const del = await rest('crmAgent', 'DELETE', `crm/contacts/${S.contact_admin}`);
        expect([401, 403]).toContain(del.status);

        const after = await person(S.contact_admin);
        expect(after.first_name).toBe(before.first_name);
        expect(Number(after.contact_owner)).toBe(1);
        expect(await typesOf(S.contact_admin), 'still an active contact').toEqual(['contact']);
    });

    test('an agent can edit an own contact but cannot hand it to someone else', TAGS('@agent'), async () => {
        const r = await rest('crmAgent', 'PUT', `crm/contacts/${S.contact_agent}`, { id: S.contact_agent, first_name: 'Renamed', owner: 1 });
        expect(r.status).toBe(201);

        const row = await person(S.contact_agent);
        expect(row.first_name).toBe('Renamed');
        expect(Number(row.contact_owner), 'ownership did not move').toBe(AGENT);
    });

    test('a manager can reassign a contact', TAGS('@manager'), async () => {
        const r = await rest('crmManager', 'PUT', `crm/contacts/${S.contact_listed}`, { id: S.contact_listed, owner: ACTORS.crmManager.uid });
        expect(r.status).toBe(201);
        expect(Number((await person(S.contact_listed)).contact_owner)).toBe(ACTORS.crmManager.uid);
    });

    test('creating over an existing email does not overwrite or take the record', TAGS('@agent'), async () => {
        const email = `${S.tag}_admin@example.com`;
        const r = await rest('crmAgent', 'POST', 'crm/contacts', { id: S.contact_admin, first_name: 'Hijacked', last_name: 'Byemail', email, owner: AGENT, life_stage: 'lead' });
        expect(r.status, r.text.slice(0, 300)).toBeGreaterThanOrEqual(400);

        const rows = await q(`SELECT id, first_name, contact_owner FROM ${P}erp_peoples WHERE email = ?`, [email]);
        expect(rows).toHaveLength(1);
        expect(rows[0].first_name).toBe('Pw');
        expect(Number(rows[0].contact_owner)).toBe(1);
    });

    test('an agent creating a record gets a contact of their own, whatever the request says', TAGS('@agent'), async () => {
        const email = `${S.tag}_made@example.com`;
        const r = await rest('crmAgent', 'POST', 'crm/contacts', { first_name: 'Made', last_name: 'Byagent', email, type: 'vendor', owner: 1, life_stage: 'lead' });
        expect(r.status, r.text.slice(0, 300)).toBe(201);

        const row = await personByEmail(email);
        expect(row, 'the record exists').toBeTruthy();
        expect(Number(row.contact_owner)).toBe(AGENT);
        expect(await typesOf(row.id)).toEqual(['contact']);
    });

    test('bulk create applies the same rule to every row', TAGS('@agent'), async () => {
        const emails = [`${S.tag}_bulka@example.com`, `${S.tag}_bulkb@example.com`];
        const r = await rest('crmAgent', 'POST', 'crm/contacts/bulk', [
            { first_name: 'Bulk', last_name: 'One', email: emails[0], type: 'customer', owner: 1, life_stage: 'lead' },
            { first_name: 'Bulk', last_name: 'Two', email: emails[1], type: 'employee', owner: ACTORS.crmManager.uid, life_stage: 'lead' },
        ]);
        expect(r.status, r.text.slice(0, 300)).toBe(201);

        for (const email of emails) {
            const row = await personByEmail(email);
            expect(row, `${email} was created`).toBeTruthy();
            expect(Number(row.contact_owner)).toBe(AGENT);
            expect(await typesOf(row.id)).toEqual(['contact']);
        }
    });

    test('contact fields are stored as plain text', TAGS('@agent'), async () => {
        const email = `${S.tag}_markup@example.com`;
        const r = await rest('crmAgent', 'POST', 'crm/contacts', {
            first_name: 'Bob<img src=x onerror=pwac>',
            last_name: '<b>Builder</b>',
            email,
            notes: '<script>pwac()</script>plain note',
            owner: AGENT,
            life_stage: 'lead',
        });
        expect(r.status, r.text.slice(0, 300)).toBe(201);

        const row = await personByEmail(email);
        for (const field of ['first_name', 'last_name', 'notes']) {
            expect(String(row[field]), `${field} holds no markup`).not.toMatch(/[<>]/);
        }
        expect(row.first_name).toContain('Bob');
        expect(row.last_name).toBe('Builder');
    });

    test('a user outside the CRM cannot list or create contacts', TAGS('@employee'), async () => {
        const list = await rest('employee', 'GET', 'crm/contacts');
        expect([401, 403]).toContain(list.status);

        const email = `${S.tag}_outsider@example.com`;
        const make = await rest('employee', 'POST', 'crm/contacts', { first_name: 'No', last_name: 'Access', email, owner: 1, life_stage: 'lead' });
        expect([401, 403]).toContain(make.status);
        expect(await personByEmail(email)).toBeUndefined();
    });
});

// ═════════════════════════════════════════════════════════════════════
// Contact ownership over the legacy AJAX handlers
// ═════════════════════════════════════════════════════════════════════
test.describe('CRM agents work on their own contacts only (admin-ajax)', () => {
    test('an agent cannot trash a contact owned by someone else', TAGS('@agent'), async () => {
        const r = await ajax('crmAgent', { action: 'erp-crm-customer-delete', id: S.contact_admin, type: 'contact', hard: 0 }, 'wp-erp-crm-nonce');
        expect(refused(r.status, r.body), r.body.slice(0, 300)).toBe(true);
        expect(await typesOf(S.contact_admin)).toEqual(['contact']);
        expect(await person(S.contact_admin)).toBeTruthy();
    });

    test('an agent cannot write the social profile of a contact owned by someone else', TAGS('@agent'), async () => {
        const r = await ajax('crmAgent', { action: 'erp-crm-customer-social', customer_id: S.contact_admin, facebook: `https://example.com/${S.tag}` }, 'wp-erp-crm-customer-social-nonce');
        expect(refused(r.status, r.body), r.body.slice(0, 300)).toBe(true);
        expect(await q(`SELECT meta_id FROM ${P}erp_peoplemeta WHERE erp_people_id = ? AND meta_key = 'crm_social_profile'`, [S.contact_admin])).toHaveLength(0);
    });

    test('an agent can write the social profile of an own contact', TAGS('@agent'), async () => {
        const r = await ajax('crmAgent', { action: 'erp-crm-customer-social', customer_id: S.contact_agent, facebook: `https://example.com/${S.tag}` }, 'wp-erp-crm-customer-social-nonce');
        expect(succeeded(r.body), r.body.slice(0, 300)).toBe(true);
        const meta = await q(`SELECT meta_value FROM ${P}erp_peoplemeta WHERE erp_people_id = ? AND meta_key = 'crm_social_profile'`, [S.contact_agent]);
        expect(meta).toHaveLength(1);
        expect(String(meta[0].meta_value)).toContain(S.tag);
    });

    test('an agent cannot pull a WordPress account into the CRM', TAGS('@agent'), async () => {
        const r = await ajax(
            'crmAgent',
            { action: 'erp-crm-convert-user-to-contact', user_id: S.wp_user, type: 'contact', is_wp: 'yes', first_name: 'Pulled', last_name: 'In', life_stage: 'lead' },
            'wp-erp-crm-nonce',
        );
        expect(refused(r.status, r.body), r.body.slice(0, 300)).toBe(true);
        expect(await q(`SELECT id FROM ${P}erp_peoples WHERE user_id = ?`, [S.wp_user])).toHaveLength(0);
    });

    test('an agent cannot convert a record owned by someone else', TAGS('@agent'), async () => {
        const r = await ajax('crmAgent', { action: 'erp-crm-convert-user-to-contact', user_id: S.vendor, type: 'contact', is_wp: 'no' }, 'wp-erp-crm-nonce');
        expect(refused(r.status, r.body), r.body.slice(0, 300)).toBe(true);
        expect(await typesOf(S.vendor)).toEqual(['vendor']);
        expect(Number((await person(S.vendor)).contact_owner)).toBe(0);
    });
});

// ═════════════════════════════════════════════════════════════════════
// Attachment paths
// ═════════════════════════════════════════════════════════════════════
test.describe('Activity attachments stay inside the CRM attachment directory', () => {
    async function noteAttachments(marker: string): Promise<{ path?: string; name?: string }[]> {
        const rows = await q(`SELECT extra FROM ${P}erp_crm_customer_activities WHERE user_id = ? AND message LIKE ? ORDER BY id DESC LIMIT 1`, [S.contact_agent, `%${marker}%`]);
        expect(rows, 'the note was saved').toHaveLength(1);
        const extra = JSON.parse(Buffer.from(String(rows[0].extra), 'base64').toString('utf8')) as { attachments?: { path?: string; name?: string }[] };
        return extra.attachments ?? [];
    }

    test('a path pointing at a server file is dropped', TAGS('@agent'), async () => {
        const marker = `traversal ${S.tag}`;
        const r = await ajax(
            'crmAgent',
            {
                action: 'erp_customer_feeds_save_notes',
                type: 'new_note',
                user_id: S.contact_agent,
                message: `pw note ${marker}`,
                'attachments[0][name]': 'wp-config.php',
                'attachments[0][path]': '/var/www/html/wp-config.php',
                'attachments[1][name]': 'passwd',
                'attachments[1][path]': `${S.file_dir}../../../../../../etc/passwd`,
            },
            'wp-erp-crm-customer-feed',
        );
        expect(succeeded(r.body), r.body.slice(0, 300)).toBe(true);
        expect(await noteAttachments(marker)).toEqual([]);
    });

    test('a file that really is in the attachment directory is kept', TAGS('@agent'), async () => {
        const marker = `genuine ${S.tag}`;
        const r = await ajax(
            'crmAgent',
            {
                action: 'erp_customer_feeds_save_notes',
                type: 'new_note',
                user_id: S.contact_agent,
                message: `pw note ${marker}`,
                'attachments[0][name]': S.file,
                // Whatever directory the request names, the file is looked up in the CRM one.
                'attachments[0][path]': `/tmp/elsewhere/${S.file}`,
            },
            'wp-erp-crm-customer-feed',
        );
        expect(succeeded(r.body), r.body.slice(0, 300)).toBe(true);

        const kept = await noteAttachments(marker);
        expect(kept).toHaveLength(1);
        expect(kept[0]?.path).toBe(`${S.file_dir}${S.file}`);
    });

    test('an agent cannot add a note to a contact owned by someone else', TAGS('@agent'), async () => {
        const marker = `foreign ${S.tag}`;
        const r = await ajax('crmAgent', { action: 'erp_customer_feeds_save_notes', type: 'new_note', user_id: S.contact_admin, message: `pw note ${marker}` }, 'wp-erp-crm-customer-feed');
        expect(refused(r.status, r.body), r.body.slice(0, 300)).toBe(true);
        expect(await q(`SELECT id FROM ${P}erp_crm_customer_activities WHERE user_id = ? AND message LIKE ?`, [S.contact_admin, `%${marker}%`])).toHaveLength(0);
    });
});

// ═════════════════════════════════════════════════════════════════════
// Public sign-up form
// ═════════════════════════════════════════════════════════════════════
test.describe('Public sign-up form', () => {
    test.beforeEach(async () => {
        // The form allows ten submissions per address every ten minutes.
        await clearThrottle();
    });

    test('a visitor signs up through a form as it was printed', TAGS('@guest'), async () => {
        const email = `${S.tag}_visitor@example.com`;
        const r = await signUp(email, [S.group_form], S.sig_form);
        expect(succeeded(r.body), r.body.slice(0, 300)).toBe(true);

        const row = await personByEmail(email);
        expect(row, 'a contact was created').toBeTruthy();
        expect(await typesOf(row.id)).toEqual(['contact']);
        expect((await subscriptions(row.id)).map(s => Number(s.group_id))).toEqual([S.group_form]);
    });

    test('a submission without the signature is refused', TAGS('@guest'), async () => {
        const email = `${S.tag}_unsigned@example.com`;
        const r = await signUp(email, [S.group_form], null);
        expect(refused(r.status, r.body), r.body.slice(0, 300)).toBe(true);
        expect(await personByEmail(email)).toBeUndefined();
    });

    test('swapping in another group or life stage breaks the signature', TAGS('@guest'), async () => {
        const email = `${S.tag}_tampered@example.com`;

        const group = await signUp(email, [S.group_private], S.sig_form);
        expect(refused(group.status, group.body), group.body.slice(0, 300)).toBe(true);

        const extra = await signUp(email, [S.group_form, S.group_private], S.sig_form);
        expect(refused(extra.status, extra.body), extra.body.slice(0, 300)).toBe(true);

        const stage = await signUp(email, [S.group_form], S.sig_form, { life_stage: 'customer' });
        expect(refused(stage.status, stage.body), stage.body.slice(0, 300)).toBe(true);

        expect(await personByEmail(email)).toBeUndefined();
        expect(await q(`SELECT id FROM ${P}erp_crm_contact_subscriber WHERE group_id = ?`, [S.group_private])).toHaveLength(0);
    });

    test('a visitor cannot skip the confirmation email', TAGS('@guest'), async () => {
        const email = `${S.tag}_forced@example.com`;
        const r = await signUp(email, [S.group_form], S.sig_form, { force_subscribe_to: 'subscribe' });
        expect(succeeded(r.body), r.body.slice(0, 300)).toBe(true);

        const row = await personByEmail(email);
        const subs = await subscriptions(row.id);
        expect(subs).toHaveLength(1);
        expect(subs[0]?.status, 'still waiting for confirmation').not.toBe('subscribe');
    });

    test('signing up with a known address leaves that contact and its other lists alone', TAGS('@guest'), async () => {
        const before = await person(S.contact_listed);
        const r = await signUp(`${S.tag}_listed@example.com`, [S.group_form], S.sig_form, { 'contact[first_name]': 'Overwritten', 'contact[last_name]': 'Overwritten' });
        expect(succeeded(r.body), r.body.slice(0, 300)).toBe(true);

        const after = await person(S.contact_listed);
        expect(after.first_name).toBe(before.first_name);
        expect(after.last_name).toBe(before.last_name);
        expect(Number(after.contact_owner)).toBe(Number(before.contact_owner));

        const subs = await subscriptions(S.contact_listed);
        const other = subs.find(s => Number(s.group_id) === S.group_other);
        expect(other?.status, 'the existing subscription is untouched').toBe('subscribe');
        expect(subs.map(s => Number(s.group_id))).toContain(S.group_form);
    });

    test('an address that belongs to a vendor is not turned into a contact', TAGS('@guest'), async () => {
        const r = await signUp(`${S.tag}_vendor@example.com`, [S.group_form], S.sig_form);
        // Same answer as any other sign-up, so the form says nothing about who is on file.
        expect(succeeded(r.body), r.body.slice(0, 300)).toBe(true);
        expect(await typesOf(S.vendor)).toEqual(['vendor']);
        expect(await subscriptions(S.vendor)).toEqual([]);
    });

    test('the form stops answering after ten submissions from one address', TAGS('@guest'), async () => {
        const results: boolean[] = [];
        for (let i = 0; i < 11; i++) {
            const r = await signUp(`${S.tag}_flood${i}@example.com`, [S.group_form], null);
            results.push(/Too many requests/i.test(r.body));
        }
        expect(results.slice(0, 10), 'the first ten are judged on their content').not.toContain(true);
        expect(results[10], 'the eleventh is turned away').toBe(true);

        const late = `${S.tag}_late@example.com`;
        const r = await signUp(late, [S.group_form], S.sig_form);
        expect(refused(r.status, r.body), r.body.slice(0, 300)).toBe(true);
        expect(await personByEmail(late)).toBeUndefined();
    });
});
