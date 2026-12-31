import { test, expect, request } from '@utils/test';
import type { APIRequestContext } from '@playwright/test';
import { data } from '@utils/testData';
import { dbUtils } from '@utils/dbUtils';
import { BASE_URL, exeCommandWpcli, restUrl } from '@utils/helpers';

/**
 * Regression specs for the MCP server and its OAuth sign-in, part of the
 * security audit hardening.
 *
 *   the endpoint answers a live bearer token and nothing else
 *   a revoked, expired or withdrawn token stops working at once
 *   a read-only token sees no write tools and cannot call one
 *   a person granted self service only cannot reach other people's records
 *   one request cannot queue more than 25 calls; foreign origins are refused
 *   the sign-in page never sends a browser to an address that was not registered
 *   an app cannot register a return address a browser would run
 *
 * The site administrator switches the server on and grants access in
 * beforeAll, the way it is done on the settings screen. An HR manager and an
 * employee then connect their apps. Settings, tokens, clients and the
 * department the HR manager creates are put back in afterAll.
 */

test.describe.configure({ mode: 'default' });

const P = `${process.env.DB_PREFIX ?? 'wp'}_`;
const TAGS = (...t: string[]) => ({ tag: ['@lite', '@security', '@mcp', ...t] });

const HR_UID = Number(process.env.HR_MANAGER_ID ?? 2);
const EMPLOYEE_UID = Number(process.env.EMPLOYEE_USER_ID ?? 5);

const MCP_ROUTE = '/erp/v2/hrm/mcp';
const AUTHORIZE_PATH = '/erp-hr-mcp/authorize';
const REDIRECT = 'https://app.example/callback';
// A valid S256 challenge: 43 url-safe characters.
const CHALLENGE = 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM';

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

// ─── shared state ─────────────────────────────────────────────────────────────
type Grant = { id: number; token: string; refresh_token: string };
type Seed = {
    tag: string;
    client_id: string;
    had_option: boolean;
    original: unknown;
    hr_full: Grant;
    hr_read: Grant;
    hr_revoke: Grant;
    hr_expire: Grant;
    emp_self: Grant;
    emp_withdraw: Grant;
};

type Tool = { name: string; annotations: { readOnlyHint: boolean; destructiveHint: boolean } };
// eslint-disable-next-line @typescript-eslint/no-explicit-any
type Reply = { status: number; headers: Record<string, string>; text: string; json: any };

let S: Seed;
let guest: APIRequestContext;

const seedPhp = (tag: string) => String.raw`
use WeDevs\ERP\HRM\MCP\Access;
use WeDevs\ERP\HRM\MCP\OAuth;
use WeDevs\ERP\HRM\MCP\Settings;
use WeDevs\ERP\HRM\MCP\TokenManager;

global $wpdb;
$tag = ${phpStr(tag)};
$hr  = ${HR_UID};
$emp = ${EMPLOYEE_UID};

$missing  = '__pw_missing__';
$original = get_option( Settings::OPTION, $missing );

$everything = array_fill_keys( array_keys( Access::groups() ), Access::LEVEL_FULL );
$own_only   = array_fill_keys( array_keys( Access::groups() ), Access::LEVEL_NONE );
$own_only['self'] = Access::LEVEL_FULL;

Settings::update( [
    'enabled'         => true,
    'allowed_origins' => [],
    'disabled_tools'  => [],
    'access'          => [
        'roles' => [],
        'users' => [
            $hr  => [ 'mode' => 'custom', 'groups' => $everything ],
            $emp => [ 'mode' => 'custom', 'groups' => $own_only ],
        ],
    ],
] );

$client_id = OAuth::CLIENT_PREFIX . $tag;
$wpdb->insert( OAuth::table(), [
    'client_id'     => $client_id,
    'name'          => $tag . ' desktop app',
    'redirect_uris' => wp_json_encode( [ ${phpStr(REDIRECT)} ] ),
    'created_at'    => current_time( 'mysql', true ),
] );

$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\_transient\_erp\_hr\_mcp\_reg\_%' OR option_name LIKE '\_transient\_timeout\_erp\_hr\_mcp\_reg\_%'" );

$tokens = new TokenManager();
$grant  = function ( $user, $name, $scope ) use ( $tokens, $tag, $client_id ) {
    $made = $tokens->create_grant( $user, $tag . ' ' . $name, $scope, $client_id );
    if ( is_wp_error( $made ) ) {
        return [ 'id' => 0, 'token' => '', 'refresh_token' => '', 'error' => $made->get_error_message() ];
    }
    return [ 'id' => (int) $made['id'], 'token' => $made['token'], 'refresh_token' => $made['refresh_token'] ];
};

pw_out( [
    'tag'          => $tag,
    'client_id'    => $client_id,
    'had_option'   => $missing !== $original,
    'original'     => $missing !== $original ? base64_encode( serialize( $original ) ) : '',
    'hr_full'      => $grant( $hr, 'full', 'full' ),
    'hr_read'      => $grant( $hr, 'read', 'read' ),
    'hr_revoke'    => $grant( $hr, 'revoke', 'full' ),
    'hr_expire'    => $grant( $hr, 'expire', 'full' ),
    'emp_self'     => $grant( $emp, 'self', 'full' ),
    'emp_withdraw' => $grant( $emp, 'withdraw', 'full' ),
] );
`;

/** Block the employee over MCP, the way the administrator would on the access screen. */
const withdrawPhp = () => String.raw`
use WeDevs\ERP\HRM\MCP\Settings;

$access = Settings::get()['access'];
$access['users'][ ${EMPLOYEE_UID} ] = [ 'mode' => 'blocked', 'groups' => [] ];
Settings::update( [ 'access' => $access ] );
pw_out( Settings::get()['access']['users'][ ${EMPLOYEE_UID} ]['mode'] );
`;

const cleanupPhp = (s: Seed) => String.raw`
use WeDevs\ERP\HRM\MCP\AuditLog;
use WeDevs\ERP\HRM\MCP\OAuth;
use WeDevs\ERP\HRM\MCP\Settings;
use WeDevs\ERP\HRM\MCP\TokenManager;

global $wpdb;
$s    = ${phpStr(s)};
$like = $wpdb->esc_like( $s['tag'] ) . '%';

$ids = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM ' . TokenManager::table() . ' WHERE label LIKE %s', $like ) ) );
if ( $ids ) {
    $in = implode( ',', $ids );
    $wpdb->query( "DELETE FROM {$wpdb->prefix}erp_hr_mcp_log WHERE token_id IN ($in)" );
    $wpdb->query( 'DELETE FROM ' . TokenManager::table() . " WHERE id IN ($in)" );
}
$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . OAuth::table() . ' WHERE name LIKE %s', $like ) );
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}erp_hr_depts WHERE title LIKE %s", $like ) );
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\_transient\_erp\_hr\_mcp\_reg\_%' OR option_name LIKE '\_transient\_timeout\_erp\_hr\_mcp\_reg\_%'" );

if ( $s['had_option'] ) {
    update_option( Settings::OPTION, unserialize( base64_decode( $s['original'] ), [ 'allowed_classes' => false ] ) );
} else {
    delete_option( Settings::OPTION );
}

pw_out( [
    'tokens'  => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . TokenManager::table() . ' WHERE label LIKE %s', $like ) ),
    'enabled' => (bool) Settings::get()['enabled'],
] );
`;

// ─── HTTP helpers ─────────────────────────────────────────────────────────────
async function send(url: string, init: { method?: string; headers?: Record<string, string>; body?: string } = {}): Promise<Reply> {
    const res = await guest.fetch(url, {
        method: init.method ?? 'GET',
        headers: init.headers ?? {},
        maxRedirects: 0,
        ...(init.body !== undefined ? { data: init.body } : {}),
    });
    const text = await res.text();
    let json: unknown = undefined;
    try {
        json = JSON.parse(text);
    } catch {
        /* not json */
    }
    return { status: res.status(), headers: res.headers(), text, json };
}

/** POST a JSON-RPC message (or batch) to the MCP endpoint. */
function mcp(token: string | null, message: unknown, headers: Record<string, string> = {}): Promise<Reply> {
    return send(restUrl(MCP_ROUTE), {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', ...(token ? { Authorization: `Bearer ${token}` } : {}), ...headers },
        body: JSON.stringify(message),
    });
}

const rpc = (method: string, params?: unknown, id = 1) => ({ jsonrpc: '2.0', id, method, ...(params !== undefined ? { params } : {}) });
const call = (name: string, args: Record<string, unknown> = {}) => rpc('tools/call', { name, arguments: args });

async function toolsOf(token: string): Promise<Tool[]> {
    const r = await mcp(token, rpc('tools/list'));
    expect(r.status, r.text.slice(0, 300)).toBe(200);
    return r.json.result.tools as Tool[];
}

function authorizeUrl(params: Record<string, string>): string {
    return `${BASE_URL}${AUTHORIZE_PATH}?${new URLSearchParams(params).toString()}`;
}

const register = (body: unknown) => send(restUrl(`${MCP_ROUTE}/oauth/register`), { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) });

// eslint-disable-next-line @typescript-eslint/no-explicit-any
async function q(sql: string, params: unknown[] = []): Promise<any[]> {
    return dbUtils.dbQuery(sql, params);
}
const count = async (sql: string, params: unknown[] = []) => Number((await q(sql, params))[0]?.n ?? 0);
const deptCount = (title: string) => count(`SELECT COUNT(*) AS n FROM ${P}erp_hr_depts WHERE title = ?`, [title]);
const clientCount = (name: string) => count(`SELECT COUNT(*) AS n FROM ${P}erp_hr_mcp_oauth_clients WHERE name = ?`, [name]);

function expectUnauthorized(r: Reply) {
    expect(r.status, r.text.slice(0, 300)).toBe(401);
    expect(r.headers['www-authenticate'] ?? '').toContain('Bearer');
    expect(r.json?.result).toBeUndefined();
    expect(r.text).not.toContain('"tools"');
}

// ─── lifecycle ────────────────────────────────────────────────────────────────
test.beforeAll(async () => {
    test.setTimeout(180_000);
    guest = await request.newContext({ baseURL: BASE_URL, ...data.auth.noAuth, ignoreHTTPSErrors: true });
    S = phpJson<Seed>(seedPhp(`pwam${Date.now().toString(36)}`));
    for (const g of [S.hr_full, S.hr_read, S.hr_revoke, S.hr_expire, S.emp_self, S.emp_withdraw]) {
        expect(g.token, `grant minted: ${JSON.stringify(g)}`).toMatch(/^erp_hr_mcp_/);
    }
});

test.afterAll(async () => {
    test.setTimeout(120_000);
    await guest?.dispose();
    if (S) phpJson(cleanupPhp(S));
    await dbUtils.close();
});

// ═════════════════════════════════════════════════════════════════════
// Bearer token
// ═════════════════════════════════════════════════════════════════════
test.describe('The MCP endpoint answers a live token only', () => {
    test('a request with no token is refused and pointed at sign-in', TAGS('@guest'), async () => {
        const r = await mcp(null, rpc('tools/list'));
        expectUnauthorized(r);
        expect(r.headers['www-authenticate']).toContain('resource_metadata=');
    });

    test('a made-up token is refused', TAGS('@guest'), async () => {
        for (const token of ['erp_hr_mcp_' + 'ab'.repeat(32), 'not-a-token', S.hr_full.token.slice(0, -1) + (S.hr_full.token.endsWith('0') ? '1' : '0')]) {
            expectUnauthorized(await mcp(token, rpc('tools/list')));
        }
    });

    test('a refresh token does not work as an access token', TAGS('@guest'), async () => {
        expectUnauthorized(await mcp(S.hr_full.refresh_token, rpc('tools/list')));
    });

    test('the HR manager\'s app is answered with its own identity', TAGS('@hrManager'), async () => {
        const r = await mcp(S.hr_full.token, call('erp_hr_whoami'));
        expect(r.status, r.text.slice(0, 300)).toBe(200);
        expect(r.json.error).toBeUndefined();
        const who = JSON.parse(r.json.result.content[0].text);
        expect(Number(who.data.user_id)).toBe(HR_UID);
    });

    test('a revoked token stops working at once', TAGS('@hrManager'), async () => {
        expect((await mcp(S.hr_revoke.token, rpc('ping'))).status).toBe(200);

        await q(`UPDATE ${P}erp_hr_mcp_tokens SET revoked_at = UTC_TIMESTAMP() WHERE id = ?`, [S.hr_revoke.id]);

        expectUnauthorized(await mcp(S.hr_revoke.token, rpc('tools/list')));
        // The manager's other app is not affected.
        expect((await mcp(S.hr_full.token, rpc('ping'))).status).toBe(200);
    });

    test('an expired token stops working', TAGS('@hrManager'), async () => {
        expect((await mcp(S.hr_expire.token, rpc('ping'))).status).toBe(200);

        await q(`UPDATE ${P}erp_hr_mcp_tokens SET expires_at = DATE_SUB( UTC_TIMESTAMP(), INTERVAL 1 MINUTE ) WHERE id = ?`, [S.hr_expire.id]);

        expectUnauthorized(await mcp(S.hr_expire.token, rpc('tools/list')));
    });
});

// ═════════════════════════════════════════════════════════════════════
// Read-only scope
// ═════════════════════════════════════════════════════════════════════
test.describe('A read-only token cannot change anything', () => {
    test('its tool list holds no write or delete tool', TAGS('@hrManager'), async () => {
        const readTools = await toolsOf(S.hr_read.token);
        const fullTools = await toolsOf(S.hr_full.token);

        expect(readTools.length).toBeGreaterThan(0);
        expect(readTools.filter(t => !t.annotations.readOnlyHint).map(t => t.name)).toEqual([]);
        expect(readTools.filter(t => t.annotations.destructiveHint).map(t => t.name)).toEqual([]);

        // The same person with a full token does get them.
        const fullNames = fullTools.map(t => t.name);
        expect(fullNames).toContain('erp_hr_create_department');
        expect(fullNames).toContain('erp_hr_delete_department');
        expect(fullTools.length).toBeGreaterThan(readTools.length);
        // Read tools are the same on both.
        expect(readTools.map(t => t.name).sort()).toEqual(fullTools.filter(t => t.annotations.readOnlyHint).map(t => t.name).sort());
    });

    test('calling a write tool is refused and nothing is created', TAGS('@hrManager'), async () => {
        const title = `${S.tag} read only dept`;
        const r = await mcp(S.hr_read.token, call('erp_hr_create_department', { title }));

        expect(r.status).toBe(200);
        expect(r.json.result).toBeUndefined();
        expect(r.json.error.code).toBe(-32602);
        expect(r.json.error.message).toContain('Unknown tool');
        expect(await deptCount(title)).toBe(0);
    });

    test('a write tool hidden inside a batch is refused too', TAGS('@hrManager'), async () => {
        const title = `${S.tag} batch dept`;
        const r = await mcp(S.hr_read.token, [rpc('ping', undefined, 1), { ...call('erp_hr_create_department', { title }), id: 2 }]);

        expect(r.status).toBe(200);
        // eslint-disable-next-line @typescript-eslint/no-explicit-any
        const second = (r.json as any[]).find(m => m.id === 2);
        expect(second.error.code).toBe(-32602);
        expect(await deptCount(title)).toBe(0);
    });

    test('it can still read', TAGS('@hrManager'), async () => {
        const r = await mcp(S.hr_read.token, call('erp_hr_list_departments', { per_page: 5 }));
        expect(r.status).toBe(200);
        expect(r.json.error).toBeUndefined();
        expect(r.json.result.isError ?? false).toBe(false);
    });

    test('the HR manager\'s full token does create the department', TAGS('@hrManager'), async () => {
        const title = `${S.tag} people ops`;
        const r = await mcp(S.hr_full.token, call('erp_hr_create_department', { title }));

        expect(r.status).toBe(200);
        expect(r.json.error, r.text.slice(0, 300)).toBeUndefined();
        expect(r.json.result.isError ?? false, r.text.slice(0, 300)).toBe(false);
        expect(await deptCount(title)).toBe(1);
    });
});

// ═════════════════════════════════════════════════════════════════════
// Access granted by the administrator
// ═════════════════════════════════════════════════════════════════════
test.describe('An app reaches only what its owner was granted', () => {
    test('an employee granted self service sees no tool for other people\'s records', TAGS('@employee'), async () => {
        const mine = (await toolsOf(S.emp_self.token)).map(t => t.name);
        const managers = (await toolsOf(S.hr_full.token)).map(t => t.name);

        expect(mine).toContain('erp_hr_whoami');
        expect(managers).toContain('erp_hr_list_employees');
        for (const name of ['erp_hr_list_employees', 'erp_hr_get_employee', 'erp_hr_create_employee', 'erp_hr_delete_employee', 'erp_hr_terminate_employee', 'erp_hr_create_department']) {
            expect(mine, `${name} offered to an employee`).not.toContain(name);
        }
    });

    test('the employee cannot call a tool that was not offered', TAGS('@employee'), async () => {
        const title = `${S.tag} employee dept`;

        const list = await mcp(S.emp_self.token, call('erp_hr_list_employees'));
        expect(list.json.result).toBeUndefined();
        expect(list.json.error.code).toBe(-32602);

        const create = await mcp(S.emp_self.token, call('erp_hr_create_department', { title }));
        expect(create.json.result).toBeUndefined();
        expect(create.json.error.code).toBe(-32602);
        expect(await deptCount(title)).toBe(0);

        const fire = await mcp(S.emp_self.token, call('erp_hr_delete_employee', { user_id: HR_UID }));
        expect(fire.json.result).toBeUndefined();
        expect(fire.json.error.code).toBe(-32602);
        expect(await count(`SELECT COUNT(*) AS n FROM ${P}users WHERE ID = ?`, [HR_UID])).toBe(1);
        expect(await count(`SELECT COUNT(*) AS n FROM ${P}usermeta WHERE user_id = ? AND meta_key = ? AND meta_value LIKE ?`, [HR_UID, `${P}capabilities`, '%erp_hr_manager%'])).toBe(1);
    });

    test('the employee is answered as themself', TAGS('@employee'), async () => {
        const r = await mcp(S.emp_self.token, call('erp_hr_whoami'));
        expect(r.status).toBe(200);
        expect(r.json.error).toBeUndefined();
        expect(Number(JSON.parse(r.json.result.content[0].text).data.user_id)).toBe(EMPLOYEE_UID);
    });

    test('a refused call is written to the audit log', TAGS('@employee'), async () => {
        await mcp(S.emp_self.token, call('erp_hr_list_employees'));
        const rows = await q(`SELECT tool, status FROM ${P}erp_hr_mcp_log WHERE token_id = ? AND tool = ?`, [S.emp_self.id, 'erp_hr_list_employees']);
        expect(rows.length).toBeGreaterThan(0);
        expect(rows.every(r => r.status === 'refused')).toBe(true);

        // A made-up name is caller-controlled text and is not logged.
        const junk = `${S.tag}_no_such_tool`;
        await mcp(S.emp_self.token, call(junk));
        expect(await count(`SELECT COUNT(*) AS n FROM ${P}erp_hr_mcp_log WHERE tool = ?`, [junk])).toBe(0);
    });
});

// ═════════════════════════════════════════════════════════════════════
// Transport limits
// ═════════════════════════════════════════════════════════════════════
test.describe('The transport refuses oversized and cross-site requests', () => {
    test('a batch over 25 messages is refused whole', TAGS('@hrManager'), async () => {
        const title = `${S.tag} flood dept`;
        const flood = Array.from({ length: 26 }, (_, i) => ({ ...call('erp_hr_create_department', { title }), id: i + 1 }));
        const r = await mcp(S.hr_full.token, flood);

        expect(r.status).toBe(400);
        expect(r.json.error.code).toBe(-32600);
        expect(await deptCount(title)).toBe(0);
    });

    test('a batch of 25 is served', TAGS('@hrManager'), async () => {
        const r = await mcp(
            S.hr_full.token,
            Array.from({ length: 25 }, (_, i) => rpc('ping', undefined, i + 1)),
        );
        expect(r.status).toBe(200);
        expect(r.json).toHaveLength(25);
    });

    test('a request from another website is refused even with a good token', TAGS('@hrManager'), async () => {
        const r = await mcp(S.hr_full.token, rpc('tools/list'), { Origin: 'https://evil.example' });
        expect(r.status).toBe(403);
        expect(r.text).not.toContain('"tools"');
    });

    test('an unsupported protocol version is refused', TAGS('@hrManager'), async () => {
        const r = await mcp(S.hr_full.token, rpc('tools/list'), { 'MCP-Protocol-Version': '1999-01-01' });
        expect(r.status).toBe(400);
        expect(r.text).not.toContain('"tools"');
    });

    test('the endpoint does not answer GET', TAGS('@hrManager'), async () => {
        const r = await send(restUrl(MCP_ROUTE), { headers: { Authorization: `Bearer ${S.hr_full.token}` } });
        expect(r.status).toBe(405);
    });
});

// ═════════════════════════════════════════════════════════════════════
// OAuth sign-in
// ═════════════════════════════════════════════════════════════════════
test.describe('Sign-in never sends a browser to an unregistered address', () => {
    const good = () => ({ response_type: 'code', client_id: S.client_id, redirect_uri: REDIRECT, code_challenge: CHALLENGE, code_challenge_method: 'S256', state: 'st4te' });

    const expectShownHere = (r: Reply) => {
        expect(r.status, r.text.slice(0, 200)).toBe(400);
        expect(r.headers['location']).toBeUndefined();
        expect(r.text).toContain('This sign-in request is not valid');
    };

    test('an unknown app is answered on this site', TAGS('@guest'), async () => {
        const r = await send(authorizeUrl({ ...good(), client_id: 'erp_hr_mcp_client_' + 'f'.repeat(32), redirect_uri: 'https://evil.example/cb' }));
        expectShownHere(r);
        expect(r.text).not.toContain('evil.example');
    });

    test('a registered app with a different return address is answered on this site', TAGS('@guest'), async () => {
        for (const redirect_uri of ['https://evil.example/cb', `${REDIRECT}/../evil`, `${REDIRECT}?next=https://evil.example`, 'https://app.example.evil.example/callback', '']) {
            const r = await send(authorizeUrl({ ...good(), redirect_uri }));
            expectShownHere(r);
        }
    });

    test('a malformed request from a registered app is not bounced to the app', TAGS('@guest'), async () => {
        expectShownHere(await send(authorizeUrl({ ...good(), response_type: 'token' })));
        expectShownHere(await send(authorizeUrl({ ...good(), code_challenge: '' })));
        expectShownHere(await send(authorizeUrl({ ...good(), code_challenge_method: 'plain' })));
    });

    test('a valid request from a signed-out visitor goes to this site\'s login, with no code', TAGS('@guest'), async () => {
        const r = await send(authorizeUrl(good()));
        expect(r.status).toBe(302);
        const to = new URL(r.headers['location'] as string, BASE_URL);
        expect(to.origin).toBe(new URL(BASE_URL).origin);
        expect(to.pathname).toContain('wp-login.php');
        expect(to.searchParams.get('code')).toBeNull();
    });
});

test.describe('App registration accepts safe return addresses only', () => {
    test('addresses a browser would run, or plain http to another host, are refused', TAGS('@guest'), async () => {
        const name = `${S.tag} hostile app`;
        for (const uri of ['javascript:alert(1)', 'data:text/html,<script>1</script>', 'file:///etc/passwd', 'http://evil.example/cb', 'https://app.example/cb#frag', 'ms-settings:x']) {
            const r = await register({ client_name: name, redirect_uris: [uri] });
            expect(r.status, `${uri} answered ${r.status}`).toBe(400);
            expect(r.json.error).toBe('invalid_redirect_uri');
        }
        // One bad address spoils the whole registration.
        const mixed = await register({ client_name: name, redirect_uris: [REDIRECT, 'javascript:alert(1)'] });
        expect(mixed.status).toBe(400);
        expect(await clientCount(name)).toBe(0);
    });

    test('a desktop app with a loopback address registers', TAGS('@guest'), async () => {
        const name = `${S.tag} desktop two`;
        const r = await register({ client_name: name, redirect_uris: ['http://127.0.0.1:53211/callback', REDIRECT] });

        expect(r.status, r.text.slice(0, 300)).toBe(201);
        expect(r.json.client_id).toMatch(/^erp_hr_mcp_client_[0-9a-f]{32}$/);
        expect(r.json.token_endpoint_auth_method).toBe('none');
        expect(r.json.client_secret).toBeUndefined();
        expect(await clientCount(name)).toBe(1);
    });
});

// ═════════════════════════════════════════════════════════════════════
// Withdrawn access. Runs last: it changes the access settings.
// ═════════════════════════════════════════════════════════════════════
test.describe('Withdrawing a person\'s access ends their tokens', () => {
    test('a token stops working when the administrator blocks its owner', TAGS('@employee'), async () => {
        test.setTimeout(120_000);
        expect((await mcp(S.emp_withdraw.token, rpc('ping'))).status).toBe(200);

        expect(phpJson<string>(withdrawPhp())).toBe('blocked');

        expectUnauthorized(await mcp(S.emp_withdraw.token, rpc('tools/list')));
        expectUnauthorized(await mcp(S.emp_self.token, rpc('tools/list')));
        // Nobody revoked the rows: the access check alone refuses them.
        expect(await count(`SELECT COUNT(*) AS n FROM ${P}erp_hr_mcp_tokens WHERE id IN (?, ?) AND revoked_at IS NULL`, [S.emp_withdraw.id, S.emp_self.id])).toBe(2);
        // The HR manager is unaffected.
        expect((await mcp(S.hr_full.token, rpc('ping'))).status).toBe(200);
    });
});
