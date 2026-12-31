# PHPUnit integration tests

These tests run WP ERP inside the WordPress test library, against a real database, with the HR,
CRM and Accounting modules active. They cover the permission checks, input handling and data
rules behind the REST routes and AJAX handlers, one company situation per test.

| File | Area |
|---|---|
| `HrAccessTest.php` | employee search, HR-only actions, colleague directory, reviews |
| `CoreHelpersTest.php` | query fragment, people lookup and output helpers |
| `CrmAccessTest.php` | contact ownership for agents, attachments |
| `CrmEmailThreadTest.php` | signed thread ids on inbound email |
| `CrmPublicFormsTest.php` | sign-up form, Contact Form 7 / Ninja Forms intake, widget |
| `AccountingAccessTest.php` | who may use accounting, voucher edit/void rules, ledgers, transfers, journals |
| `McpOAuthTest.php` | MCP tokens, scopes, registration and the authorize endpoint |

## Running

From `tests/pw`, with wp-env started (`npm run start:env`):

```
npm run test:php
npm run test:php -- --filter AccountingAccessTest
```

The command runs `vendor/bin/phpunit` in wp-env's `tests-cli` container, so the dev Composer
packages must be installed in the plugin (`composer install`, without `--no-dev`).

Outside wp-env, point `WP_TESTS_DIR` at a WordPress test library and run `vendor/bin/phpunit`
from the plugin root.

## Writing a test

Extend `ErpTestCase`. It rolls the database back after every test and gives you:

- `make_user( [ 'subscriber', 'erp_crm_agent' ] )`, `make_employee()`, `make_contact()`
- `act_as_role()` to sign in as a role
- `rest( 'POST', '/erp/v1/…', [ … ] )` to call a route as the current user
- `ajax( 'action-name', [ … ], 'nonce-action' )` with `assertAjaxRefused()` / `assertAjaxSucceeded()`
- `$this->mails` — every mail WordPress was asked to send (nothing leaves the container)

Assert both halves of a rule: the request that must be refused changes nothing, and the person
who is allowed still gets the job done.

The browser and HTTP versions of the same checks live in `tests/pw/tests/e2e/regression` and
`tests/pw/tests/api/security`.
