# Workspace reference

A workspace describes the information system (apps), where it runs (environments) and the datasets
(scenarios and fixtures). The default is `workspace/`; set `MULTI_FAKER_WORKSPACE` to use another
directory, for example a separate Git repository shared by several teams. [glossary.md](glossary.md) defines
the terms.

## Apps: `apps/<app>.yaml`

An app has **connections** and **entities**. A connection is only typed here; where it points is set per
environment.

```yaml
description: Customer relationship management     # optional
connections:
  db:  { type: dbal }
  sso: { type: rest }

entities:
  customer:
    identifier: id          # field that "@crm.customer.alice" resolves to (default: id): id, uuid, label...
    natural_key: [email]    # identifies an existing record (upsert / skip_existing / fast MySQL capture)
    mode: upsert            # optional, overrides the scenario mode for this entity
    connection: db          # single step: connection + handler options
    table: customer
```

The app name is the file name (or `name:`). App, connection and entity names start with a letter and use
letters, digits and `_`.

### Create an app with `make:connector`

```sh
bin/console make:connector                                  # asks for each value
bin/console make:connector catalog rest --auth=api_key --entity=product --no-interaction
```

The command writes two things:

- `apps/<app>.yaml`, with one connection and an entity skeleton for each `--entity`. Check the table, endpoint
  or mutation of each entity.
- the connection in each environment (all of them, or those given with `--target/-t`). Its values come from
  environment variables named `<APP>_<CONNECTION>_*`, for example `CATALOG_API_URL` and `CATALOG_API_KEY`.
  The comments and layout of the environment file are kept. When a file cannot be edited safely, for example
  when its `connections` map is written inline, the command prints the entry to add.

It then lists the variables to set in `.env.local`. Until they are set, the environments that read them cannot
be used. Add the hosts of the connection to `allowed_hosts` too.

| Option | Default | |
| --- | --- | --- |
| `--connection` | `db` for `dbal`, `api` otherwise | connection name |
| `--auth` | `none` | `rest` and `graphql` only: `bearer`, `api_key`, `client_credentials`, `password`, `token_exchange` |
| `--entity` | none | repeat the option, or separate names with commas |
| `--target`, `-t` | every environment | repeat the option |
| `--description` | none | |
| `--header` | none | `rest` and `graphql` only: `"Name: value"`, sent with every request; repeat the option |
| `--issuer` | off | OAuth2: write `issuer` (OIDC discovery) instead of `token_endpoint` |
| `--scope` | none | OAuth2: scope of the token |
| `--client-auth` | `post` | OAuth2: `basic` sends the client id and secret in an `Authorization` header |

For example, a client that gets an Okta token with the password grant, behind a gateway that needs its own
header:

```sh
bin/console make:connector orders rest --auth=password --issuer --scope=openid --client-auth=basic \
  --header='x-custom-header: custom-value' --entity=order --no-interaction
```

The command refuses an app that already exists.

### Multi-step entities

When an entity spans several systems, list `steps`. They run in order for every batch. Fields captured by a
step are available to the next ones and to references.

```yaml
  agent:
    natural_key: [email]
    steps:
      - connection: sso                              # 1. create the Keycloak user
        endpoint: /admin/realms/demo/users
        fields: [username, email, firstName, lastName, enabled]
        capture: { sso_id: 'header:Location | basename' }
      - connection: db                               # 2. insert the CRM row
        table: agent
        fields: [sso_id, username, email]
        returning: { id: id }
```

### Identifier

Every entity has an identifier field, set with `identifier` (`id` by default). It is what a bare reference
(`@crm.customer.alice`) resolves to, and it is available to endpoint placeholders (`/customers/{uuid}`).

- If the fixtures set it (`label: blue-plan`, `uuid: '<uuid()>'`), it is used as is and nothing is captured.
- Otherwise the handler captures it after the write. `dbal` reads the column with the same name, or the one
  set in `columns`/`returning`. `rest` reads `$.<identifier>` from the response, or `identifier_path` when
  the API returns it elsewhere:

```yaml
  plan:
    identifier: uuid
    connection: api
    endpoint: /plans
    identifier_path: '$.data.attributes.uuid'      # or 'header:Location | basename'
    lookup:
      endpoint: /plans?code={code}
      items_path: '$.data[*]'
      identifier_path: '$.attributes.uuid'         # default: $.uuid
```

`fields` selects what a step sends. By default a step sends every fixture field whose name does not start
with `_`.

### `dbal` handler (PostgreSQL, MySQL/MariaDB, SQLite)

| Step option | Default | |
| --- | --- | --- |
| `table` | required | may be schema-qualified (`billing.account`) |
| `columns` | `{}` | field ⇒ column when names differ |
| `returning` | identifier, if fixtures do not set it | field ⇒ column captured after the write |
| `match_by` | the identifier | field that locates a row for deferred updates and teardown |

Connection option: `url` (`postgresql://`, `mysql://`, `mariadb://`, `sqlite:///path`), set in the environment.

How generated values are captured:

- PostgreSQL uses `INSERT … RETURNING`, in batches.
- MySQL and SQLite with a `natural_key` do a batch insert, then select the rows back by natural key.
- Without a natural key, MySQL and SQLite insert one row at a time (`lastInsertId()` / `RETURNING`). Declare a
  natural key to keep large MySQL loads fast.

### `rest` handler

| Step option | Default | |
| --- | --- | --- |
| `endpoint` | required | `{field}` placeholders take record values (URL-encoded) |
| `method` | `POST` | `POST`, `PUT`, `PATCH` |
| `envelope` | none | `data` sends `{"data": {...}}` |
| `headers` | `{}` | extra request headers |
| `identifier_path` | `$.<identifier>` | where the identifier is in the create response |
| `capture` | none | other fields to capture, field ⇒ capture spec |
| `expected_status` | any 2xx | list of accepted status codes |
| `lookup` | none | `{endpoint, items_path: '$[*]', identifier_path, capture}`; needed by `upsert`/`skip_existing` and by lookups of existing data |
| `update` | none | `{endpoint, method: PUT}`; needed by `upsert` |
| `patch` | `update` | `{endpoint, method: PATCH}`; sends deferred fields |
| `delete` | none | `{endpoint, method: DELETE}`; needed by teardown (`404` counts as deleted) |

The identifier is captured only when fixtures do not set it. A step with a `capture` map but no
`identifier_path` does not capture the identifier; this is how the first step of a multi-step entity
captures an external id (`sso_id`) while a later step produces the identifier.

A capture spec is a JSONPath on the response body (`$.id`, `$.data.attributes.number`) or a header
(`header:Location`). Filters can follow: `| basename`, `| int`, `| trim`.

`lookup` reads the items at `items_path` and keeps the first one whose natural key fields equal the
fixture's (case-insensitive).

Connection options, set in the environment:

```yaml
base_uri: https://crm.internal/api
concurrency: 8          # parallel requests within a batch
timeout: 30             # seconds without data before a request fails
connect_timeout: 3      # seconds for DNS, TCP and TLS (default: no limit)
retries: 2              # retries of GET, HEAD, OPTIONS, PUT and DELETE after a network error or HTTP 502, 503, 504
verify_peer: true
headers: { Accept-Language: en }
auth:
  type: client_credentials        # none | bearer | api_key | client_credentials | password | token_exchange
  issuer: https://sso/realms/x    # OIDC discovery, or token_endpoint: ...
  client_id: multi-faker
  client_secret: '${SECRET}'
  scope: openid                   # optional; audience: ... too
  client_auth: post               # or basic
  # password: username, password
  # token_exchange: requested_subject (default user), subject_token (default: client_credentials token)
  # bearer: token        api_key: header (X-Api-Key), key
```

Tokens are cached until 30 s before they expire, in memory and in the `multi_faker.token_cache` pool
(`config/packages/cache.yaml`), so that other runs and workers reuse them. The pool holds access tokens only:
its keys are HMACs of the credentials keyed by `APP_SECRET`, so client secrets and passwords are not stored.
The default pool writes the tokens to `var/cache`. A `401` response removes the token from both caches and
retries the request once. With `token_exchange`, a fixture field `_as: some.user` makes that fixture's request
on behalf of that user (RFC 8693 `requested_subject`, as in Keycloak impersonation).

### `graphql` handler

One operation per fixture, `concurrency` operations at a time. A response with `errors` fails the write, even
with HTTP 200.

| Step option | Default | |
| --- | --- | --- |
| `mutation` | required | the create mutation |
| `input` | `input` | variable that receives the payload; `null` sends each field as its own variable |
| `result_path` | `$.data.*` | the created object (default: the first field of `data`) |
| `identifier_path` | `$.<identifier>` | relative to the result |
| `capture` | none | other fields, relative to the result |
| `lookup` | none | `{query, result_path, identifier_path, capture}`; variables are the natural key fields (or the lookup criteria) |
| `update` | none | `{mutation, input}`; variables are the identifier and the input. Used by `upsert` and deferred fields |
| `delete` | none | `{mutation}`; variables are the identifier. Used by teardown |

```yaml
# apps/shop.yaml
connections:
  api: { type: graphql }
entities:
  product:
    natural_key: [sku]
    connection: api
    mutation: 'mutation($input: ProductInput!) { createProduct(input: $input) { product { id } } }'
    result_path: '$.data.createProduct.product'
    lookup: { query: 'query($sku: String!) { product(sku: $sku) { id } }', result_path: '$.data.product' }
```

Connection options are those of `rest`, with `endpoint` (the GraphQL URL) instead of `base_uri`, and without
`retries`: every GraphQL request is a `POST`, which is never retried.

## Environments: `environments/<env>.yaml`

```yaml
production: false                       # required; true is always refused
allowed_hosts: [localhost, '*.ci.internal']   # required; every target host must match one (fnmatch)
allow_truncate: true                    # default false
connections:
  crm.db:  { url: '${CRM_DATABASE_URL:-postgresql://crm:crm@127.0.0.1:5433/crm}' }
  crm.sso: { base_uri: '${KEYCLOAK_URL}', auth: { ... } }
```

`${NAME}` and `${NAME:-default}` read environment variables. Use `$${` for a literal `${`. Keep secrets in
environment variables or `.env.local`, never in the workspace.

## Scenarios: `scenarios/<name>.yaml`

```yaml
description: A small connected dataset
seed: 2026                  # same seed ⇒ same data
locale: fr_FR               # Faker locale
fixtures:                   # glob patterns, relative to the workspace root
  - fixtures/demo/*.yaml
  - fixtures/demo/*.php
mode: insert                # insert | upsert | skip_existing
batch_size: 500
truncate: [crm.customer]    # or true (every loaded entity) / false
parameters:                 # %name% in fixture keys and values; --param name=value overrides
  customers: 50
reference_store: memory     # or sqlite: keeps referenced fields on disk, for millions of fixtures
```

Truncation runs in reverse dependency order. On PostgreSQL it is `TRUNCATE … RESTART IDENTITY CASCADE`, so it
also empties every table with a foreign key to a truncated table, including tables that the scenario does not
load. On MySQL, foreign key checks are turned off during the truncation, and rows of other tables that pointed to
the deleted rows stay.

Precedence of write modes: `--mode` on the command line, then the entity's `mode`, then the scenario's `mode`.
A scenario-level `upsert`/`skip_existing` falls back to `insert` for entities without a natural key. An
explicit request for such an entity fails instead.

## Fixtures

```yaml
<app>.<entity>:
  <key>:
    <field>: <value>
```

Keys use letters, digits, `_` and `-`, and may contain one range: `customer_{1..1000}` (numeric) or
`user_{alice, bob}` (list). Inside a range, `{current}` is the range value.

### Parameters and templates

`%name%` reads a scenario parameter, in keys and in values. A value that is only `%name%` keeps the type of the
parameter. Write `%%` for a literal `%`. `--param name=value` overrides a parameter (the value is read as YAML,
so `10` is an integer).

A key that ends with `(template)` declares a template: it is not loaded. `(extends a, b)` copies the fields of
the templates `a` then `b`, and the fixture's own fields win. Templates can extend other templates, and are
shared by every file of the scenario that comes after them.

```yaml
crm.customer:
  customer (template):
    country: FR
    category_id: '@crm.category.smb'
  vip (template, extends customer):
    category_id: '@crm.category.vip'
  customer_{1..%customers%} (extends customer):
    email: '<unique().safeEmail()>'
  acme (extends vip):
    email: contact@acme.test
```

### Values

| Syntax | Meaning |
| --- | --- |
| `alice@example.com`, `42`, `null`, maps, lists | literal; `{current}` is replaced in strings |
| `@crm.customer.alice` | identifier of another fixture (captured from the target if generated) |
| `@crm.customer.alice.email` | any field of another fixture; nested: `@crm.customer.alice.address.city` |
| `@crm.customer.customer_{current}` | follow a range |
| `@crm.customer.*`, `@crm.customer.vip_*` | a random matching fixture (stable for a seed) |
| `<email()>`, `<numberBetween(1, 10)>`, `<unique().safeEmail()>` | Faker; the type is kept when it is the whole value |
| `Dear <firstName()> <lastName()>` | interpolation |
| `<current()>`, `<uuid()>`, `<self.email>`, `<env('TENANT')>` | built-ins inside `<…>` |
| `=current() * 10` | an [ExpressionLanguage](https://symfony.com/doc/current/reference/formats/expression_language.html) expression |
| `=ref('crm.customer', 'c_' ~ current()).email` | `ref(entity, key)`; the entity must be a literal |
| `@billing.currency[code=EUR]` | identifier of an **existing** record of the target, found by field values |
| `@crm.customer[email=ops@acme.test, region=EU].company` | a field of it; criteria may contain `{current}` |
| `=lookup('crm.customer', {email: self.email}).id()` | the same in an expression |
| `!deferred '@crm.employee.*'` | written as `null`, then updated once every entity is written |
| `\@`, `\=`, `\<` at the start / inside | escapes |

Expressions have the variables `faker` and `self` (fields of the fixture evaluated so far, in declaration
order). They also have the functions `ref()`, `current()`, `uuid()` (UUID v5 derived from the seed and the
fixture), `env(name, default)`, and those of any service implementing
`Symfony\Component\ExpressionLanguage\ExpressionFunctionProviderInterface`. Inside `<…>`, write comparisons in
parentheses, or use an `=` expression.

Fields starting with `_` are evaluated and can be referenced, but are never written (`_as` drives
impersonation).

### Existing data

`@app.entity[field=value]` and `lookup()` read a record that no fixture of the scenario created: reference
data such as currencies or countries, or shared data on a staging environment. The entity needs a mapping
in its app, but no fixture. The handler of the entity's first step finds the record: DBAL selects by
columns, REST and GraphQL use the step's `lookup`. Results are cached for the run. No match, or several
matches, fail the fixture. When the scenario also loads that entity, it is loaded first.

### Deferred fields

`!deferred` (or `$f->deferred('@…')` in PHP) sets a field after every entity is written. The field is first
written as `null`, so the column must accept `null`. Then one update per fixture sets the value. With
`skip_existing`, rows that already existed keep their value; with `upsert`, they get the new value. A deferred
reference adds no ordering constraint, so it breaks cycles between entities (`a.b_id` and `b.a_id`), and it
can point to a random fixture of the same entity:

```yaml
crm.employee:
  employee_{1..500}:
    email: 'employee{current}@acme.test'
    manager_id: !deferred '@crm.employee.*'
```

Records that already existed in the target (`upsert`, `skip_existing`) are not updated. REST steps need
`patch` or `update`, GraphQL steps need `update`.

### Ordering

The engine builds the dependency graph per **entity** from the references, so `@crm.customer.*` from 100k
accounts is a single edge. Entities are written in topological order, with declaration order breaking ties. A
cycle between entities is reported with its path: make one of its references `!deferred` to break it.

Fixtures of the same entity may reference each other with explicit keys (trees such as
`parent_id: '@crm.category.root'`). They are written in waves: roots first, then their children.

### PHP fixtures

```php
<?php // fixtures/demo/40-invoices.php
use App\Core\Fixture\FixtureBuilder;
use App\Core\Value\ExpressionContext;

return static function (FixtureBuilder $f): void {
    $f->entity('billing.invoice')
        ->dependsOn('crm.agent')                      // closures below call $ctx->ref('crm.agent', ...)
        ->add('invoice_{1..200}', [
            'account_id' => '@billing.account.*',     // YAML syntax works too
            'number' => static fn (ExpressionContext $ctx): string => sprintf('INV-%05d', $ctx->current()),
            'agent' => static fn (ExpressionContext $ctx): string => $ctx->ref('crm.agent', 'agent_*')->username,
        ]);
};
```

`ExpressionContext` offers `faker()`, `current()`, `ref($entity, $key)`, `lookup($entity, $criteria)`, `self()`
and `uuid()`. In PHP files, `->template($name, $fields)`, `->add($key, $fields, extends: [...])`,
`$f->param('name')` and `$f->deferred('@…')` do what the YAML syntax does.

## Extending

- **Faker formatters**: a service implementing `App\Core\Runtime\FakerProvider` adds its public methods as
  formatters (`<siret()>`).
- **Expression functions**: a service implementing `ExpressionFunctionProviderInterface`.
- **Hooks**: listen to `App\Core\Event\BeforeWrite`, whose records are mutable (hash passwords, compute
  columns), or to `AfterWrite`, `EntityStarted`, `EntityCompleted`, `DeferredWritten`, `RunStarted`,
  `RunCompleted` and `RunFailed`.
- **New targets** (MongoDB, Kafka…): implement `App\Core\Handler\HandlerFactoryInterface` (options, captured
  fields, connect) and `ConnectionHandlerInterface`: `write` a batch and return the captures (add
  `ConnectionHandlerInterface::EXISTED => true` for items found in the target), `find` one record by field
  values, `update` deferred fields and `delete` for teardown. It is then available as a connection `type`.
