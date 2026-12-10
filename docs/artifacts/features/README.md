# multi-faker: one fixture set for the whole information system

*This is the Markdown version of [index.html](index.html), for reading on GitHub. Open index.html in a browser for the full layout.*

Fixtures that reference each other across applications. The engine finds the write order, writes through SQL, REST or GraphQL, captures generated ids, and remembers every run so it can resume or undo it.

- **3** handlers: DBAL, REST + OIDC, GraphQL
- **~2 s** to evaluate 200k fixtures
- **114** tests, PHPStan max

![The demo scenario: seven entities in three applications, written in the numbered order. Arrows point to the fixture a field reads. A deferred field and a lookup of existing data are highlighted.](diagram-1.svg)

*The demo scenario (`workspace/scenarios/demo.yaml`). Numbers are the write order the planner derives; arrows point to what a field reads. Yellow marks two features of this release: a field set after every entity is written, and a lookup of rows that already exist.*

**Contents**

- [Values](#values)
- [Handlers](#handlers)
- [Order](#order)
- [Deferred fields](#deferred)
- [Existing data](#lookups)
- [Templates](#reuse)
- [Runs](#runs)
- [Live progress](#live)
- [Scale](#scale)
- [Safety](#safety)
- [CLI](#cli)

<a id="values"></a>

## A value language for references

A fixture field can hold a literal, a reference to another fixture, a Faker call or an expression. References name the app, the entity and the fixture key, so one app can read another app's generated ids.

The engine captures generated values from the target: `RETURNING`, `lastInsertId`, a JSONPath in a response, or a header. A reference always points to the real id, whatever the id strategy of the app.

**fixtures/billing.yaml (example)**

```yaml
billing.account:
  account_{1..50}:
    number: 'ACC-{current}'
    crm_customer_id: '@crm.customer.customer_{current}'
    billing_email: '@crm.customer.customer_{current}.email'
    created_by: '@iam.user.*'      # random, stable for a seed
    note: 'Opened by <firstName()> on <date()>'
    limit: '=current() * 1000'
```

| Syntax | Meaning |
| --- | --- |
| `@app.entity.key` | identifier of another fixture |
| `@app.entity.key.field` | any field, nested paths too |
| `@app.entity.*` | a random matching fixture |
| `<email()>` | Faker; the type is kept when it is the whole value |
| `=ref('crm.customer', 'c_' ~ current()).email` | ExpressionLanguage, with `ref`, `lookup`, `uuid`, `env`, `self` |
| `_as: some.user` | fields starting with `_` are never written; `_as` drives impersonation |

<a id="handlers"></a>

## Three handlers, one contract

Each app declares connections and maps its entities to tables, endpoints or mutations. Environments say where each connection points and with which credentials, so one dataset loads into local, CI or staging.

An entity can have several steps: the CRM agent is first created in Keycloak, then inserted in PostgreSQL with the captured Keycloak id.

A new target implements `HandlerFactoryInterface` and `ConnectionHandlerInterface`: `write`, `find`, `update`, `delete`.

| Handler | Writes with | Captures with |
| --- | --- | --- |
| **dbal**<br>PostgreSQL, MySQL, MariaDB, SQLite | multi-row `INSERT` under the bind-parameter limit | `RETURNING`, select back by natural key, `lastInsertId` |
| **rest**<br>JSON APIs | concurrent requests, envelope, `{field}` endpoints | JSONPath or `header:Location \| basename` |
| **graphql** new | one mutation per fixture; `errors` fail the write | JSONPath relative to `result_path` |

REST and GraphQL share the authentication: OIDC `client_credentials`, `password`, token exchange (impersonation per fixture), bearer or API key. Tokens are cached until 30 s before expiry, and a `401` refreshes them once.

**apps/shop.yaml**

```yaml
entities:
  product:
    natural_key: [sku]
    connection: api              # type: graphql
    mutation: 'mutation($input: ProductInput!) { createProduct(input: $input) { product { id } } }'
    result_path: '$.data.createProduct.product'
    lookup: { query: 'query($sku: String!) { product(sku: $sku) { id } }', result_path: '$.data.product' }
```

<a id="order"></a>

## The write order comes from the references

The planner builds the dependency graph per entity, not per fixture, so `@crm.customer.*` from 100k accounts is one edge. Entities are sorted topologically, with declaration order breaking ties. A cycle is reported with its path.

Fixtures of one entity may reference each other with explicit keys, like a category tree. They are written in waves: roots first, then their children.

**bin/console mf:plan demo**

```
 #  Entity           Fixtures  Mode     Depends on
 1  iam.user         10        insert
 2  crm.category     4         insert   itself
 3  crm.customer     51        insert   crm.category, iam.user
 4  crm.contact      101       insert   crm.customer
 5  crm.agent        3         insert
 6  billing.account  51        insert   crm.customer
 7  billing.invoice  200       insert   billing.account, crm.agent

 Deferred fields        crm.customer.referred_by_id
 Looked up in targets   billing.currency
```

<a id="deferred"></a>

## Deferred fields break cycles

A `!deferred` field is written as `null`, then updated once every entity of the run exists. It adds no edge to the graph. Two entities can then reference each other, and a fixture can point to a random fixture of its own entity, which the planner refuses otherwise.

Records that already existed in the target (`upsert`, `skip_existing`) are not updated. DBAL locates rows by the identifier, or by `match_by`; REST uses `patch`, GraphQL uses `update`.

**fixtures/org.yaml**

```yaml
crm.employee:
  ceo:
    email: ceo@acme.test
    manager_id: null
  employee_{1..500}:
    email: 'employee{current}@acme.test'
    manager_id: !deferred '@crm.employee.*'
```

**Same in PHP**

```
'manager_id' => $f->deferred('@crm.employee.*'),
```

<a id="lookups"></a>

## Existing data is looked up, not loaded

Reference data (currencies, countries) and shared staging data have no fixture. `@app.entity[field=value]` asks the handler of that entity to find exactly one record, and reads its identifier or any field. No match, or several, fail the fixture with a clear message.

DBAL selects by columns, REST and GraphQL use the step's `lookup`. Results are cached for the run. When the scenario also loads the entity, it is written first, so lookups see those rows.

**Fields of a PHP fixture (example)**

```
'currency_id' => '@billing.currency[code=EUR]',
'owner_id'    => '@crm.customer[email=ops@acme.test, region=EU]',
'company'     => '@crm.customer[email=ops@acme.test].company',
'vat_id'      => "=lookup('crm.customer', {email: self.email}).vat",
```

<a id="reuse"></a>

## Templates and parameters

A key ending in `(template)` is not loaded. `(extends a, b)` copies the fields of those templates, and the fixture's own fields win. Templates can extend templates and are shared by every later file of the scenario.

`%name%` reads a scenario parameter, in keys and values. A value that is only `%name%` keeps the parameter's type. `--param customers=100000` overrides it from the command line.

**fixtures/customers.yaml (example)**

```yaml
crm.customer:
  customer (template):
    company: '<company()>'
    category_id: '@crm.category.smb'
  vip (template, extends customer):
    category_id: '@crm.category.enterprise'
  customer_{1..%customers%} (extends customer):
    email: '<unique().companyEmail()>'
  acme (extends vip):
    email: contact@acme.test
```

<a id="runs"></a>

## Every run is recorded, so it can resume or be undone

The ledger lives in the tool's own database (SQLite in `var/` by default, PostgreSQL in Docker). It keeps the request, the status of each entity, and each fixture written with its captured values and whether it already existed.

- **Resume** runs a failed run again with the same scenario, target, seed and parameters. Completed entities are restored from the ledger and not written again. The failed entity is written again in `skip_existing` mode when it has a natural key, because API calls are not rolled back.
- **Teardown** deletes what a run created, in reverse write order. Records the run only found are kept.
- Dry runs are not recorded.

![Run states: running ends as completed or failed; a failed run resumes to running; a completed or failed run can be torn down.](diagram-2.svg)

**Terminal**

```
bin/console mf:load demo -t ci
bin/console mf:runs                   # history
bin/console mf:runs 0193…             # entities of one run
bin/console mf:resume 0193…
bin/console mf:teardown 0193… --force
```

<a id="live"></a>

## Live progress in the web UI

The UI lists scenarios, shows their plan and queues runs on a Messenger worker. A run gets its id before it is queued, so its page subscribes right away.

A listener turns runner events into Turbo Streams on the Mercure topic `runs/<id>`, at most twice a second. Without a hub, the run goes on and a warning is logged once. The run page also has Resume and Tear down buttons; the history is at `/runs`.

| # | Entity | Status | Written |
| --- | --- | --- | --- |
| 1 | `iam.user` | completed | 10 / 10 |
| 2 | `crm.category` | completed | 4 / 4 |
| 3 | `crm.customer` | **running** | 32 / 51 |
| 4 | `crm.contact` | pending | 0 / 101 |

The progress table of a run page, mid-run (sample values).

<a id="scale"></a>

## Built for 100k rows and more

Fixtures are expanded lazily. The planner computes which fields references read, and the reference store keeps only those, about 0.5 KB per fixture. `reference_store: sqlite` (or `--store=sqlite`) moves them to a temporary file for runs in the millions.

Each fixture gets its own Faker seed, `crc32(seed|app.entity.key)`: the same seed gives the same data, and adding fixtures does not change the others.

**Terminal**

```
bin/console mf:load load-test --dry-run \
  --param customers=1000000 --store=sqlite
```

The `load-test` scenario writes 100k customers and 100k billing accounts. A dry run of 200k fixtures took about 2 s and 190 MB on a laptop.

<a id="safety"></a>

## Safe re-runs, guarded targets

Write modes are `insert`, `upsert` and `skip_existing`, by natural key. The command line wins over the entity, which wins over the scenario. Truncation runs in reverse dependency order.

- An environment must declare `production`; `true` is always refused.
- Every target host must match `allowed_hosts`, checked after connecting, OIDC issuers included.
- Truncation needs `allow_truncate: true`.
- Secrets come from `${ENV_VARS}`, never from the workspace.
- Each entity commits per database connection, and an error stops the run.

<a id="cli"></a>

## Command line

All commands have an `mf:` alias. `--target` / `-t` selects the environment, because Symfony keeps `--env`.

| Command | Does |
| --- | --- |
| `mf:load <scenario>` | `--dry-run --dump`, `--seed`, `--mode`, `--[no-]truncate`, `--batch-size`, `--param`, `--store` |
| `mf:plan <scenario>` | write order, dependencies, kept fields, deferred fields, lookups |
| `mf:validate` | the whole workspace, with a CI exit code |
| `mf:runs [run]` | recent runs, or the entities of one run |
| `mf:resume <run>` | continue a failed run where it stopped |
| `mf:teardown <run>` | delete what a run created |

PHP 8.4+, Symfony 8.2 (Console, HttpClient, Messenger, ExpressionLanguage, JsonPath, Mercure, UX Turbo), Doctrine DBAL 4, FakerPHP. Next on the roadmap: PostgreSQL `COPY` and `ON CONFLICT`, MongoDB and Kafka handlers, ledger pruning, PHAR packaging.
