import { test, expect, request } from '@utils/test';
import type { APIRequestContext } from '@playwright/test';
import { readFileSync } from 'node:fs';
import { data } from '@utils/testData';
import { dbUtils } from '@utils/dbUtils';
import { BASE_URL, exeCommandWpcli, restUrl, toPath } from '@utils/helpers';

/**
 * Regression specs for the Accounting part of the security audit hardening.
 *
 *   accounting routes answer accounting users only
 *   customer and vendor routes keep to records of their own type
 *   edit and void routes are bound to their own voucher type and refuse void documents
 *   ledger accounts that are built in or hold entries cannot be deleted
 *   transfers need a positive amount and two different accounts
 *   the read-only invoice link: unguessable, never indexed or cached
 *
 * The accounting manager drives a real month of work over HTTP in beforeAll
 * (invoice, payment, journal, expense). The specs then attack those documents
 * and check the books after each refusal. Every voucher the run creates is
 * removed from every accounting table in afterAll.
 */

test.describe.configure({ mode: 'default' });

const P = `${process.env.DB_PREFIX ?? 'wp'}_`;
const TAGS = (...t: string[]) => ({ tag: ['@lite', '@security', '@accounting', ...t] });

const ACTORS = {
    admin: { file: data.auth.adminFile, uid: 1 },
    accManager: { file: data.auth.accManagerFile, uid: Number(process.env.ACC_MANAGER_ID ?? 4) },
    employee: { file: data.auth.employeeFile, uid: Number(process.env.EMPLOYEE_USER_ID ?? 5) },
    crmAgent: { file: data.auth.crmAgentFile, uid: Number(process.env.CRM_AGENT_ID ?? 6) },
} as const;
type Actor = keyof typeof ACTORS;
const NONCE_ACTIONS = ['wp_rest'] as const;
type NonceAction = (typeof NONCE_ACTIONS)[number];

const STATUS = { awaitingPayment: 2, paid: 4, void: 8 } as const;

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
    customer: number;
    vendor: number;
    contact: number;
    product: number;
    product_name: string;
    created_product: number;
    cash: number;
    asset: number;
    expense_ledger: number;
    equity_ledger: number;
    system_ledger: number;
};

/** Vouchers the accounting manager created over HTTP before the specs run. */
type Books = { invoice: number; invoiceToVoid: number; payment: number; journal: number; expense: number };

let S: Seed;
let B: Books;
let nonces: Record<Actor, Record<NonceAction, string>>;
const ctxs: Partial<Record<Actor | 'guest', APIRequestContext>> = {};
const vouchers: number[] = [];
const TODAY = new Date().toISOString().slice(0, 10);

async function ctx(actor: Actor | 'guest'): Promise<APIRequestContext> {
    if (!ctxs[actor]) {
        ctxs[actor] =
            actor === 'guest'
                ? await request.newContext({ baseURL: BASE_URL, ...data.auth.noAuth, ignoreHTTPSErrors: true })
                : await request.newContext({ baseURL: BASE_URL, storageState: ACTORS[actor].file, ignoreHTTPSErrors: true });
    }
    return ctxs[actor] as APIRequestContext;
}

async function rest(actor: Actor, method: string, route: string, body?: unknown) {
    const res = await (await ctx(actor)).fetch(restUrl(`/erp/v1/accounting/v1/${route}`), {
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

// eslint-disable-next-line @typescript-eslint/no-explicit-any
async function q(sql: string, params: unknown[] = []): Promise<any[]> {
    return dbUtils.dbQuery(sql, params);
}

const count = async (sql: string, params: unknown[] = []) => Number((await q(sql, params))[0]?.n ?? 0);
const ledgerRows = (voucher: number) => count(`SELECT COUNT(*) AS n FROM ${P}erp_acct_ledger_details WHERE trn_no = ?`, [voucher]);
const statusOf = async (table: string, voucher: number) => Number((await q(`SELECT status FROM ${P}erp_acct_${table} WHERE voucher_no = ?`, [voucher]))[0]?.status ?? -1);
const voucherBy = async (table: string, particulars: string) => Number((await q(`SELECT voucher_no FROM ${P}erp_acct_${table} WHERE particulars = ? ORDER BY id DESC LIMIT 1`, [particulars]))[0]?.voucher_no ?? 0);
const personRow = async (id: number) => (await q(`SELECT first_name, last_name, email FROM ${P}erp_peoples WHERE id = ?`, [id]))[0];

function invoiceBody(particulars: string) {
    return {
        customer_id: S.customer,
        date: TODAY,
        due_date: TODAY,
        billing_address: 'Pw street 1',
        discount_type: 'discount-value',
        tax_rate_id: 0,
        status: STATUS.awaitingPayment,
        type: 'invoice',
        estimate: 0,
        particulars,
        attachments: [],
        line_items: [
            {
                product_id: S.product,
                name: S.product_name,
                qty: 2,
                unit_price: 50,
                discount: 0,
                tax: 0,
                tax_cat_id: null,
                tax_rate: 0,
                tax_amount: 0,
                item_total: 100,
                line_total: 100,
                product_type_name: 'product',
            },
        ],
        amount: 100,
        discount: 0,
        tax: 0,
    };
}

const expenseBody = (particulars: string, extra: Record<string, unknown> = {}) => ({
    people_id: S.vendor,
    trn_date: TODAY,
    trn_by: 1,
    deposit_to: S.cash,
    status: STATUS.paid,
    type: 'expense',
    particulars,
    amount: 40,
    attachments: [],
    bill_details: [{ ledger_id: { id: S.expense_ledger }, description: 'pw', amount: 40 }],
    ...extra,
});

// ─── seed / cleanup ───────────────────────────────────────────────────────────
const SEED_PHP = String.raw`
wp_set_current_user( 1 );
global $wpdb;
$p   = $wpdb->prefix;
$tag = 'pwaa' . substr( str_shuffle( 'abcdefghijklmnopqrstuvwxyz' ), 0, 6 );
$now = current_time( 'mysql' );
$o   = [ 'tag' => $tag, 'created_product' => 0 ];

$type_id = function ( $name ) use ( $wpdb, $p ) { return (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$p}erp_people_types WHERE name = %s", $name ) ); };
foreach ( [ 'customer', 'vendor', 'contact' ] as $type ) {
    $wpdb->insert( "{$p}erp_peoples", [
        'first_name' => 'Pw' . ucfirst( $type ), 'last_name' => ucfirst( $tag ), 'email' => "{$tag}_{$type}@example.com",
        'phone' => '+1-555-0100', 'life_stage' => 'customer', 'contact_owner' => 1, 'hash' => sha1( $tag . $type ), 'created_by' => 1, 'created' => $now,
    ] );
    $o[ $type ] = (int) $wpdb->insert_id;
    $wpdb->insert( "{$p}erp_people_type_relations", [ 'people_id' => $o[ $type ], 'people_types_id' => $type_id( $type ) ] );
}

$product = $wpdb->get_row( "SELECT id, name FROM {$p}erp_acct_products ORDER BY id ASC LIMIT 1" );
if ( ! $product ) {
    $wpdb->insert( "{$p}erp_acct_products", [ 'name' => "Pw product $tag", 'product_type_id' => 1, 'category_id' => 0, 'cost_price' => 10, 'sale_price' => 50, 'created_at' => $now, 'created_by' => 1 ] );
    $product = (object) [ 'id' => (int) $wpdb->insert_id, 'name' => "Pw product $tag" ];
    $o['created_product'] = (int) $product->id;
}
$o['product']      = (int) $product->id;
$o['product_name'] = (string) $product->name;

$ledger = function ( $where ) use ( $wpdb, $p ) { return (int) $wpdb->get_var( "SELECT id FROM {$p}erp_acct_ledgers WHERE $where ORDER BY id ASC LIMIT 1" ); };
$o['cash']           = $ledger( "slug = 'cash'" );
$o['asset']          = $ledger( "chart_id = 1 AND slug = 'office_equipment'" );
$o['expense_ledger'] = $ledger( "chart_id = 5 AND ( ${'`'}system${'`'} IS NULL OR ${'`'}system${'`'} = 0 )" );
$o['equity_ledger']  = $ledger( "slug = 'owners_contribution'" );
$o['system_ledger']  = $ledger( "${'`'}system${'`'} = 1" );
foreach ( [ 'cash', 'asset', 'expense_ledger', 'equity_ledger', 'system_ledger' ] as $k ) {
    if ( ! $o[ $k ] ) { pw_out( array_merge( $o, [ 'error' => "ledger $k not found" ] ) ); return; }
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

function cleanupPhp(s: Partial<Seed>, voucherIds: number[]): string {
    return String.raw`
wp_set_current_user( 1 );
global $wpdb;
$p   = $wpdb->prefix;
$s   = ${phpStr(s)};
$ids = array_values( array_filter( array_map( 'intval', ${phpStr(voucherIds)} ) ) );

if ( ! empty( $s['tag'] ) ) {
    // Anything the run filed that the spec lost track of still carries the tag.
    $like = '%' . $wpdb->esc_like( $s['tag'] ) . '%';
    foreach ( [ 'erp_acct_invoices', 'erp_acct_invoice_receipts', 'erp_acct_journals', 'erp_acct_expenses', 'erp_acct_transfer_voucher' ] as $t ) {
        $ids = array_merge( $ids, array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT voucher_no FROM {$p}{$t} WHERE particulars LIKE %s", $like ) ) ) );
    }
}
$ids = array_values( array_unique( array_filter( $ids ) ) );

if ( $ids ) {
    $in = implode( ',', $ids );
    foreach ( $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $p . 'erp_acct_' ) . '%' ) ) as $table ) {
        $columns = $wpdb->get_col( "SHOW COLUMNS FROM ${'`'}{$table}${'`'}" );
        foreach ( array_intersect( [ 'voucher_no', 'trn_no', 'invoice_no' ], $columns ) as $column ) {
            $wpdb->query( "DELETE FROM ${'`'}{$table}${'`'} WHERE ${'`'}{$column}${'`'} IN ($in)" );
        }
    }
    $wpdb->query( "DELETE FROM {$p}erp_acct_voucher_no WHERE id IN ($in)" );
}

if ( ! empty( $s['tag'] ) ) {
    $like   = '%' . $wpdb->esc_like( $s['tag'] ) . '%';
    $people = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$p}erp_peoples WHERE email LIKE %s", $like ) ) );
    if ( $people ) {
        $in = implode( ',', $people );
        $wpdb->query( "DELETE FROM {$p}erp_people_type_relations WHERE people_id IN ($in)" );
        $wpdb->query( "DELETE FROM {$p}erp_peoplemeta WHERE erp_people_id IN ($in)" );
        $wpdb->query( "DELETE FROM {$p}erp_peoples WHERE id IN ($in)" );
    }
    $wpdb->query( $wpdb->prepare( "DELETE FROM {$p}erp_acct_ledgers WHERE name LIKE %s", $like ) );
}
if ( ! empty( $s['created_product'] ) ) { $wpdb->delete( "{$p}erp_acct_products", [ 'id' => (int) $s['created_product'] ] ); }
pw_out( [ 'ok' => true, 'vouchers' => count( $ids ) ] );
`;
}

test.beforeAll(async () => {
    test.setTimeout(180_000);
    const nonceReq = Object.fromEntries(
        (Object.keys(ACTORS) as Actor[]).map(a => {
            const c = loggedInCookie(ACTORS[a].file);
            return [a, { uid: ACTORS[a].uid, cookie_name: c.name, cookie: c.value }];
        }),
    );
    const code = SEED_PHP.replace('NONCE_REQ', phpStr(nonceReq)).replace('NONCE_ACTIONS', phpStr(NONCE_ACTIONS));
    const out = phpJson<Seed & { nonces: typeof nonces; error?: string }>(code);
    if (out.error) {
        php(cleanupPhp(out, []));
    }
    expect(out.error, 'fixtures seeded').toBeUndefined();
    nonces = out.nonces;
    S = out;

    // The accounting manager's ordinary work, over HTTP, the way the screens do it.
    const file = async (route: string, table: string, body: { particulars: string }) => {
        const r = await rest('accManager', 'POST', route, body);
        expect(r.status, `${route}: ${r.text.slice(0, 300)}`).toBeLessThan(300);
        const voucher = await voucherBy(table, body.particulars);
        expect(voucher, `${route} filed a voucher`).toBeGreaterThan(0);
        vouchers.push(voucher);
        return voucher;
    };

    const invoice = await file('invoices', 'invoices', invoiceBody(`Pw invoice ${S.tag}`));
    const invoiceToVoid = await file('invoices', 'invoices', invoiceBody(`Pw invoice to void ${S.tag}`));
    const payment = await file('payments', 'invoice_receipts', {
        customer_id: S.customer,
        trn_date: TODAY,
        date: TODAY,
        particulars: `Pw payment ${S.tag}`,
        amount: 100,
        trn_by: 1,
        deposit_to: S.cash,
        status: STATUS.paid,
        type: 'payment',
        line_items: [{ invoice_no: invoiceToVoid, voucher_no: invoiceToVoid, amount: 100, due: 100, line_total: 100 }],
        attachments: [],
    } as { particulars: string });
    const journal = await file('journals', 'journals', {
        trn_date: TODAY,
        date: TODAY,
        ref: 'PW',
        particulars: `Pw journal ${S.tag}`,
        type: 'journal',
        attachments: [],
        line_items: [
            { ledger_id: S.asset, particulars: 'dr', debit: 10, credit: 0 },
            { ledger_id: S.equity_ledger, particulars: 'cr', debit: 0, credit: 10 },
        ],
    } as { particulars: string });
    const expense = await file('expenses', 'expenses', expenseBody(`Pw expense ${S.tag}`));

    B = { invoice, invoiceToVoid, payment, journal, expense };
});

test.afterAll(async () => {
    test.setTimeout(120_000);
    for (const c of Object.values(ctxs)) await c?.dispose();
    if (S) phpJson(cleanupPhp(S, vouchers));
    await dbUtils.close();
});

// ═════════════════════════════════════════════════════════════════════
// Who may use the accounting routes
// ═════════════════════════════════════════════════════════════════════
test.describe('Accounting routes answer accounting users only', () => {
    for (const actor of ['employee', 'crmAgent'] as const) {
        test(`${actor} cannot read the books`, TAGS(actor === 'employee' ? '@employee' : '@agent'), async () => {
            for (const route of ['invoices', 'customers', 'vendors', 'ledgers', 'journals', `invoices/${0}`]) {
                const r = await rest(actor, 'GET', route.replace('/0', `/${B.invoice}`));
                expect([401, 403], `GET ${route} answered ${r.status}`).toContain(r.status);
                expect(r.text).not.toContain(S.tag);
            }
        });

        test(`${actor} cannot file, void or delete anything`, TAGS(actor === 'employee' ? '@employee' : '@agent'), async () => {
            const particulars = `Pw refused ${actor} ${S.tag}`;
            const filed = await rest(actor, 'POST', 'invoices', invoiceBody(particulars));
            expect([401, 403]).toContain(filed.status);
            expect(await voucherBy('invoices', particulars)).toBe(0);

            const voided = await rest(actor, 'POST', `invoices/${B.invoice}/void`);
            expect([401, 403]).toContain(voided.status);
            expect(await statusOf('invoices', B.invoice)).toBe(STATUS.awaitingPayment);

            const removed = await rest(actor, 'DELETE', `customers/${S.customer}`);
            expect([401, 403]).toContain(removed.status);
            expect(await personRow(S.customer)).toBeTruthy();
        });
    }

    test('the accounting manager reads the documents filed before the specs', TAGS('@manager'), async () => {
        for (const route of [`invoices/${B.invoice}`, `journals/${B.journal}`, `expenses/${B.expense}`, `payments/${B.payment}`]) {
            const r = await rest('accManager', 'GET', route);
            expect(r.status, `GET ${route}: ${r.text.slice(0, 200)}`).toBe(200);
        }
        expect(await ledgerRows(B.journal), 'the journal is in the ledger').toBe(2);
    });
});

// ═════════════════════════════════════════════════════════════════════
// Customer and vendor routes
// ═════════════════════════════════════════════════════════════════════
test.describe('Customer and vendor routes keep to their own records', () => {
    test('each route serves its own type', TAGS('@manager'), async () => {
        expect((await rest('accManager', 'GET', `customers/${S.customer}`)).status).toBe(200);
        expect((await rest('accManager', 'GET', `vendors/${S.vendor}`)).status).toBe(200);
    });

    test('the customer route does not serve a vendor or a CRM contact', TAGS('@manager'), async () => {
        for (const id of [S.vendor, S.contact]) {
            const r = await rest('accManager', 'GET', `customers/${id}`);
            expect(r.status, `customers/${id}`).toBe(404);
            expect(r.text).not.toContain(S.tag);
        }
    });

    test('the vendor route does not serve a customer or a CRM contact', TAGS('@manager'), async () => {
        for (const id of [S.customer, S.contact]) {
            const r = await rest('accManager', 'GET', `vendors/${id}`);
            expect(r.status, `vendors/${id}`).toBe(404);
            expect(r.text).not.toContain(S.tag);
        }
    });

    test('a record of another type cannot be rewritten or deleted through either route', TAGS('@manager'), async () => {
        const targets: [string, number][] = [
            ['customers', S.vendor],
            ['customers', S.contact],
            ['vendors', S.customer],
            ['vendors', S.contact],
        ];
        for (const [route, id] of targets) {
            const before = await personRow(id);

            const put = await rest('accManager', 'PUT', `${route}/${id}`, { first_name: 'Rewritten', last_name: 'Rewritten', email: `${S.tag}_rewritten@example.com` });
            expect(put.status, `PUT ${route}/${id}: ${put.text.slice(0, 200)}`).toBeGreaterThanOrEqual(400);

            const del = await rest('accManager', 'DELETE', `${route}/${id}`);
            expect(del.status, `DELETE ${route}/${id}`).toBe(404);

            expect(await personRow(id), `${route}/${id} is unchanged`).toEqual(before);
        }
    });
});

// ═════════════════════════════════════════════════════════════════════
// Edit and void routes
// ═════════════════════════════════════════════════════════════════════
test.describe('Edit and void routes act on their own kind of document', () => {
    test('the expense route cannot void a journal', TAGS('@manager'), async () => {
        const before = await ledgerRows(B.journal);
        const r = await rest('accManager', 'POST', `expenses/${B.journal}/void`);
        expect(r.status, r.text.slice(0, 200)).toBe(404);
        expect(await ledgerRows(B.journal), 'the journal entries were not reversed').toBe(before);
    });

    test('expense, payment and bill routes cannot void an invoice', TAGS('@manager'), async () => {
        const before = await ledgerRows(B.invoice);
        for (const route of ['expenses', 'payments', 'bills', 'pay-bills', 'purchases', 'pay-purchases']) {
            const r = await rest('accManager', 'POST', `${route}/${B.invoice}/void`);
            expect(r.status, `${route}/${B.invoice}/void: ${r.text.slice(0, 200)}`).toBe(404);
        }
        expect(await statusOf('invoices', B.invoice)).toBe(STATUS.awaitingPayment);
        expect(await ledgerRows(B.invoice)).toBe(before);
    });

    test('the invoice route cannot void or rewrite an expense', TAGS('@manager'), async () => {
        const before = await ledgerRows(B.expense);
        const voidIt = await rest('accManager', 'POST', `invoices/${B.expense}/void`);
        expect(voidIt.status, voidIt.text.slice(0, 200)).toBe(404);

        const editIt = await rest('accManager', 'PUT', `invoices/${B.expense}`, invoiceBody(`Pw rewritten ${S.tag}`));
        expect(editIt.status, editIt.text.slice(0, 200)).toBe(404);

        expect(await statusOf('expenses', B.expense)).toBe(STATUS.paid);
        expect(await ledgerRows(B.expense)).toBe(before);
        expect(await voucherBy('invoices', `Pw rewritten ${S.tag}`), 'no invoice was written over the expense').toBe(0);
    });

    test('a voucher number that does not exist is not found', TAGS('@manager'), async () => {
        for (const route of ['invoices', 'expenses', 'payments', 'bills']) {
            const r = await rest('accManager', 'POST', `${route}/99999999/void`);
            expect(r.status, `${route}/99999999/void`).toBe(404);
        }
    });

    test('a payment is voided once; after that it cannot be voided or edited', TAGS('@manager'), async () => {
        const first = await rest('accManager', 'POST', `payments/${B.payment}/void`);
        expect(first.status, first.text.slice(0, 200)).toBe(204);
        expect(await statusOf('invoice_receipts', B.payment)).toBe(STATUS.void);

        const rows = await ledgerRows(B.payment);
        const second = await rest('accManager', 'POST', `payments/${B.payment}/void`);
        expect(second.status, second.text.slice(0, 200)).toBe(400);
        expect(await ledgerRows(B.payment), 'the reversal was not filed twice').toBe(rows);

        const edit = await rest('accManager', 'PUT', `payments/${B.payment}`, {
            customer_id: S.customer,
            trn_date: TODAY,
            particulars: `Pw payment revived ${S.tag}`,
            amount: 100,
            trn_by: 1,
            deposit_to: S.cash,
            status: STATUS.paid,
            type: 'payment',
            line_items: [{ invoice_no: B.invoiceToVoid, voucher_no: B.invoiceToVoid, amount: 100, due: 100, line_total: 100 }],
            attachments: [],
        });
        expect(edit.status, edit.text.slice(0, 200)).toBe(400);
        expect(await statusOf('invoice_receipts', B.payment)).toBe(STATUS.void);
    });

    test('an invoice is voided once; after that it cannot be voided or edited', TAGS('@manager'), async () => {
        const first = await rest('accManager', 'POST', `invoices/${B.invoiceToVoid}/void`);
        expect(first.status, first.text.slice(0, 200)).toBe(204);
        expect(await statusOf('invoices', B.invoiceToVoid)).toBe(STATUS.void);

        const second = await rest('accManager', 'POST', `invoices/${B.invoiceToVoid}/void`);
        expect(second.status, second.text.slice(0, 200)).toBe(400);

        const edit = await rest('accManager', 'PUT', `invoices/${B.invoiceToVoid}`, invoiceBody(`Pw invoice revived ${S.tag}`));
        expect(edit.status, edit.text.slice(0, 200)).toBe(400);
        expect(await statusOf('invoices', B.invoiceToVoid)).toBe(STATUS.void);
        expect(await voucherBy('invoices', `Pw invoice revived ${S.tag}`)).toBe(0);
    });

    test('a posted expense is not posted again, and a void one stays void', TAGS('@manager'), async () => {
        // Asking to "convert" a document that is already posted used to file its entries a second time.
        const posted = await ledgerRows(B.expense);
        await rest('accManager', 'PUT', `expenses/${B.expense}`, expenseBody(`Pw expense ${S.tag}`, { convert: 1 }));
        expect(await ledgerRows(B.expense), 'ledger entries were not duplicated').toBeLessThanOrEqual(posted);

        const first = await rest('accManager', 'POST', `expenses/${B.expense}/void`);
        expect(first.status, first.text.slice(0, 200)).toBe(204);
        expect(await statusOf('expenses', B.expense)).toBe(STATUS.void);

        const rows = await ledgerRows(B.expense);
        const second = await rest('accManager', 'POST', `expenses/${B.expense}/void`);
        expect(second.status, second.text.slice(0, 200)).toBe(400);

        const edit = await rest('accManager', 'PUT', `expenses/${B.expense}`, expenseBody(`Pw expense revived ${S.tag}`, { convert: 1 }));
        expect(edit.status, edit.text.slice(0, 200)).toBe(400);
        expect(await statusOf('expenses', B.expense)).toBe(STATUS.void);
        expect(await ledgerRows(B.expense)).toBe(rows);
    });
});

// ═════════════════════════════════════════════════════════════════════
// Ledger accounts and transfers
// ═════════════════════════════════════════════════════════════════════
test.describe('Ledger accounts and transfers', () => {
    const ledgerExists = async (id: number) => (await count(`SELECT COUNT(*) AS n FROM ${P}erp_acct_ledgers WHERE id = ?`, [id])) === 1;

    test('a built-in ledger account cannot be deleted', TAGS('@manager'), async () => {
        const r = await rest('accManager', 'DELETE', `ledgers/${S.system_ledger}`);
        expect(r.status, r.text.slice(0, 200)).toBe(400);
        expect(await ledgerExists(S.system_ledger)).toBe(true);
    });

    test('a ledger account with entries cannot be deleted', TAGS('@manager'), async () => {
        expect(await count(`SELECT COUNT(*) AS n FROM ${P}erp_acct_ledger_details WHERE ledger_id = ?`, [S.equity_ledger]), 'the journal posted to it').toBeGreaterThan(0);
        const r = await rest('accManager', 'DELETE', `ledgers/${S.equity_ledger}`);
        expect(r.status, r.text.slice(0, 200)).toBe(400);
        expect(await ledgerExists(S.equity_ledger)).toBe(true);
    });

    test('an unused ledger account is created with a plain-text name and can be deleted', TAGS('@manager'), async () => {
        const made = await rest('accManager', 'POST', 'ledgers', { chart_id: 5, name: `Pw ledger ${S.tag} <img src=x onerror=pwaa>`, code: `PW${Date.now() % 100000}` });
        expect(made.status, made.text.slice(0, 200)).toBeLessThan(300);

        const rows = await q(`SELECT id, name FROM ${P}erp_acct_ledgers WHERE name LIKE ?`, [`Pw ledger ${S.tag}%`]);
        expect(rows).toHaveLength(1);
        expect(String(rows[0].name)).not.toMatch(/[<>]/);

        const removed = await rest('accManager', 'DELETE', `ledgers/${rows[0].id}`);
        expect(removed.status, removed.text.slice(0, 200)).toBe(204);
        expect(await ledgerExists(Number(rows[0].id))).toBe(false);
    });

    test('a ledger account that does not exist is not found', TAGS('@manager'), async () => {
        expect((await rest('accManager', 'DELETE', 'ledgers/99999999')).status).toBe(404);
    });

    test('a transfer needs a positive amount and two different accounts', TAGS('@manager'), async () => {
        const before = await count(`SELECT COUNT(*) AS n FROM ${P}erp_acct_transfer_voucher`);

        const negative = await rest('accManager', 'POST', 'accounts/transfer', { from_account_id: S.cash, to_account_id: S.asset, amount: -500, date: TODAY, particulars: `Pw negative ${S.tag}` });
        expect(negative.status, negative.text.slice(0, 200)).toBe(400);

        const zero = await rest('accManager', 'POST', 'accounts/transfer', { from_account_id: S.cash, to_account_id: S.asset, amount: 0, date: TODAY, particulars: `Pw zero ${S.tag}` });
        expect(zero.status, zero.text.slice(0, 200)).toBe(400);

        const same = await rest('accManager', 'POST', 'accounts/transfer', { from_account_id: S.cash, to_account_id: S.cash, amount: 5, date: TODAY, particulars: `Pw same ${S.tag}` });
        expect(same.status, same.text.slice(0, 200)).toBe(400);

        expect(await count(`SELECT COUNT(*) AS n FROM ${P}erp_acct_transfer_voucher`), 'nothing was filed').toBe(before);
    });

    test('an ordinary transfer still goes through', TAGS('@manager'), async () => {
        const particulars = `Pw transfer ${S.tag}`;
        const r = await rest('accManager', 'POST', 'accounts/transfer', { from_account_id: S.cash, to_account_id: S.asset, amount: 5, date: TODAY, particulars });
        expect(r.status, r.text.slice(0, 200)).toBe(201);

        const voucher = await voucherBy('transfer_voucher', particulars);
        expect(voucher).toBeGreaterThan(0);
        vouchers.push(voucher);
        expect(await ledgerRows(voucher)).toBe(2);
    });
});

// ═════════════════════════════════════════════════════════════════════
// Read-only invoice link
// ═════════════════════════════════════════════════════════════════════
test.describe('Read-only invoice link', () => {
    let hash = '';
    const link = (auth: string, id = B.invoice) => toPath(`?query=readonly_invoice&trans_id=${id}&auth=${auth}`);

    test.beforeAll(async () => {
        hash = phpJson<{ hash: string }>(`pw_out( [ 'hash' => erp_acct_get_invoice_link_hash( ${B.invoice}, 'invoice' ) ] );`).hash;
        expect(hash).toMatch(/^[a-f0-9]{32,}$/);
    });

    test('the genuine link shows the invoice to a visitor and tells browsers and crawlers to keep nothing', TAGS('@guest'), async () => {
        const res = await (await ctx('guest')).get(link(hash));
        expect(res.status()).toBe(200);

        const headers = res.headers();
        expect(headers['x-robots-tag']).toContain('noindex');
        expect(headers['referrer-policy']).toBe('no-referrer');
        expect(headers['cache-control']).toMatch(/no-store|no-cache/);

        const body = await res.text();
        expect(body, 'the customer on the invoice is shown').toContain(S.tag.charAt(0).toUpperCase() + S.tag.slice(1));
    });

    test('a forged or mismatched link shows nothing of the invoice', TAGS('@guest'), async () => {
        const customer = S.tag.charAt(0).toUpperCase() + S.tag.slice(1);
        const forged = [
            link('0'.repeat(hash.length)),
            link(hash.slice(0, -1) + (hash.endsWith('a') ? 'b' : 'a')),
            // The legacy scheme: a hash anyone could work out from the voucher number.
            link('d41d8cd98f00b204e9800998ecf8427e'),
            // A genuine hash, for a different voucher.
            link(hash, B.invoiceToVoid),
        ];
        for (const url of forged) {
            const res = await (await ctx('guest')).get(url);
            const body = await res.text();
            expect(body, url).not.toContain(customer);
            expect(res.headers()['x-robots-tag'] ?? '', url).not.toContain('noindex, nofollow');
        }
    });
});
