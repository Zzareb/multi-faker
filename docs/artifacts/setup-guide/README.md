# Set up fixtures for a database, an API-key API and an OAuth API

*This is the Markdown version of [index.html](index.html), for reading on GitHub. Open index.html in a browser for the full layout.*

From an empty folder to 55 connected records in three systems, with one command per system to declare it: customers in SQL, products in a catalog API protected by an API key, and orders in an API behind OAuth2 client credentials. Every file is shown in full, and every output below is real.

![Three targets: the crm SQL database, the catalog API with an API key, and the orders API with OAuth2 client credentials. Orders read the customer id from the database and the product id and price from the catalog. Under each target, the files that configure it.](diagram-1.svg)

*What you build in this guide. `make:connector` creates the three app files and their entries in the environment. One scenario file, `scenarios/shop.yaml`, ties the three together, and one command loads it: `mf:load shop`. The planner reads the references in the fixtures and writes customers and products before orders. Outputs were captured on 10 December 2026 against practice versions of the two APIs (see the appendix); paths are shortened to `/Users/you`.*

**Contents**

- [1 Install](#install)
- [2 Workspace](#layout)
- [3 .env.local](#point)
- [4 Environment](#environment)
- [5 SQL app](#sql)
- [6 API-key app](#apikey)
- [7 OAuth app](#oauth)
- [8 Secrets](#secrets)
- [9 Scenario](#scenario)
- [10 Fixtures](#fixtures)
- [11 Validate](#check)
- [12 Dry run](#dry)
- [13 Load](#load)
- [14 Re-run](#rerun)
- [15 Teardown](#history)
- [16 Resume](#resume)
- [17 Web UI](#ui)
- [Okta client](#okta)
- [make:connector](#make)
- [Troubleshooting](#trouble)
- [Real systems](#real)
- [Practice APIs](#practice)

<a id="install"></a>

## 1. Install multi-faker

You need PHP 8.4.1 or later, Composer, and the PDO driver of your database: `pdo_pgsql`, `pdo_mysql` or `pdo_sqlite`.

Run the commands from your checkout of the multi-faker repository. The tool and your fixtures stay in separate folders: the fixtures are plain files you keep in their own Git repository.

**Terminal, in the multi-faker checkout**

```text
php -v                      # 8.4.1 or later
php -m | grep -i pdo        # pdo_pgsql, pdo_mysql or pdo_sqlite
composer install
bin/console list multi-faker
bin/console make:connector --help
```

<a id="layout"></a>

## 2. Create the workspace

A workspace is a folder with four sub-folders. **apps** describe each system and its entities. **environments** say where each connection points. **scenarios** choose which fixtures to load and how. **fixtures** hold the data.

Create it anywhere. The next step tells multi-faker where it is.

**Terminal**

```text
mkdir -p ~/acme-fixtures/{apps,environments,scenarios,fixtures/shop}
```

**The finished workspace**

```
acme-fixtures/
  apps/
    crm.yaml              SQL database                          make:connector
    catalog.yaml          REST API, API key                     make:connector
    orders.yaml           REST API, OAuth2 client credentials   make:connector
  environments/
    local.yaml            where each connection points          step 4, then make:connector
  scenarios/
    shop.yaml             which fixtures, seed, mode
  fixtures/shop/
    10-customers.yaml
    20-products.yaml
    30-orders.yaml
```

<a id="point"></a>

## 3. Point multi-faker at the workspace

Create `.env.local` at the root of the multi-faker checkout. Git ignores it. Two lines are enough to start:

- `MULTI_FAKER_WORKSPACE`: the folder from step 2.
- `MULTI_FAKER_ENV`: the environment used when you don't pass `-t`.

Step 8 adds the URLs and secrets of the three systems to this file.

**.env.local (multi-faker checkout)**

```dotenv
MULTI_FAKER_WORKSPACE=/Users/you/acme-fixtures
MULTI_FAKER_ENV=local
```

<a id="environment"></a>

## 4. Start the environment file

An environment is a place you load into: `local`, `ci`, `staging`. It says where each connection points. Create it with its safety settings and no connection yet: `make:connector` adds them in the next steps.

- `production: false` is required. `true` is always refused.
- Every host the run connects to must match `allowed_hosts`, the token server included. Wildcards work: `'*.staging.acme.internal'`.
- `allow_truncate` lets a scenario empty tables before loading.

**acme-fixtures/environments/local.yaml**

```yaml
# Where each connection points on my machine. Secrets come from environment variables (.env.local).
production: false
allowed_hosts: [localhost, 127.0.0.1]   # every target host must match, or the run is refused
allow_truncate: true

connections: {}   # make:connector adds each connection here
```

<a id="sql"></a>

## 5. The SQL app: crm

multi-faker writes into existing tables: it never creates them. Create the table first, as your application's migrations would.

Then run `make:connector`. It creates `apps/crm.yaml`, adds `crm.db` to every environment, and prints the variables the environment reads. [The reference](#make) lists its options.

Edit the generated file where it says so:

- `natural_key` tells multi-faker how to recognise a row that already exists. It is needed to re-run safely (step 14).
- `columns` maps fixture fields to columns when the names differ.

The table generates `id`. multi-faker reads it back after the insert (`RETURNING`, or a select by natural key on MySQL and SQLite), so other fixtures can reference it.

**crm schema (SQLite, as used here)**

```
CREATE TABLE customer (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    email VARCHAR(180) NOT NULL UNIQUE,
    first_name VARCHAR(100) NOT NULL,
    last_name VARCHAR(100) NOT NULL,
    city VARCHAR(100),
    created_at DATETIME NOT NULL
);
```

**Terminal**

```text
mkdir -p ~/acme-data
sqlite3 ~/acme-data/crm.sqlite < crm-schema.sql
```

**Terminal**

```text
$ bin/console make:connector crm dbal --entity=customer --description='Customer database (SQL)' -n
 [OK] Created apps/crm.yaml with connection "crm.db" (dbal).

 * Added "crm.db" to environments/local.yaml

Set these variables in .env.local
---------------------------------

CRM_DB_URL=postgresql://user:password@127.0.0.1:5432/crm?serverVersion=16&charset=utf8

 Until they are set, the environments that read them cannot be used.

Next steps
----------

 * Add the host of the connection to "allowed_hosts" in each environment.
 * Check the table of each entity in apps/crm.yaml.
 * Write fixtures for crm.customer, and list their files in a scenario.
 * Run bin/console mf:validate.
```

**apps/crm.yaml, as generated**

```yaml
# Where "crm.db" points is set in environments/<env>.yaml.
description: 'Customer database (SQL)'
connections:
  db: { type: dbal }

entities:
  customer:
    connection: db
    table: customer
    # A field that identifies an existing row, needed by --mode=skip_existing and upsert:
    # natural_key: [email]
    # Fixture field => column, when the names differ:
    # columns: { firstName: first_name }
```

**acme-fixtures/apps/crm.yaml, after editing**

```yaml
# Where "crm.db" points is set in environments/<env>.yaml.
description: 'Customer database (SQL)'
connections:
  db: { type: dbal }

entities:
  customer:
    connection: db
    table: customer
    # A field that identifies an existing row, needed by --mode=skip_existing and upsert:
    natural_key: [email]
    # Fixture field => column, when the names differ:
    columns: { firstName: first_name, lastName: last_name }
```

<a id="apikey"></a>

## 6. The API-key app: catalog

`type: rest` sends one JSON request per fixture. `--auth=api_key` writes the key into the environment, not into the app file, because each environment has its own key.

Edit the generated entity for this API:

- `endpoint` is relative to the connection's `base_uri`.
- `identifier_path` is a JSONPath to the new id in the response.
- `capture` keeps other response values, here the currency the API adds.
- `lookup` finds an existing product by its natural key. `{sku}` takes the fixture's value.
- `delete` is used by teardown (step 15).

**Terminal**

```text
$ bin/console make:connector catalog rest --auth=api_key --entity=product --description='Product catalog (REST, API key)' -n
 [OK] Created apps/catalog.yaml with connection "catalog.api" (rest).

 * Added "catalog.api" to environments/local.yaml

Set these variables in .env.local
---------------------------------

CATALOG_API_URL=https://catalog.example.com/api
CATALOG_API_KEY=

 Until they are set, the environments that read them cannot be used.

…   (next steps, as for crm)
```

**What the catalog API returns for POST /products**

```
{
  "id": "prd_0002",
  "sku": "SKU-2",
  "name": "Oak lamp",
  "price": 155.58,
  "currency": "EUR"
}
```

**apps/catalog.yaml, as generated**

```yaml
# Where "catalog.api" points is set in environments/<env>.yaml.
description: 'Product catalog (REST, API key)'
connections:
  api: { type: rest }

entities:
  product:
    connection: api
    endpoint: /product   # POST <base_uri>/product with the fixture as JSON
    # Where the new id is in the response (default: $.id):
    # identifier_path: '$.id'
    # A field that identifies an existing record, and how to find it, needed by --mode=skip_existing and upsert:
    # natural_key: [code]
    # lookup: { endpoint: '/product?code={code}', items_path: '$[*]' }
    # Needed by mf:teardown:
    # delete: { endpoint: '/product/{id}' }
```

**acme-fixtures/apps/catalog.yaml, after editing**

```yaml
# Where "catalog.api" points is set in environments/<env>.yaml.
description: 'Product catalog (REST, API key)'
connections:
  api: { type: rest }

entities:
  product:
    connection: api
    endpoint: /products   # POST <base_uri>/products with the fixture as JSON
    # The API answers {"id": "prd_0001", "currency": "EUR", ...}: keep the id, and the currency it sets.
    identifier_path: '$.id'
    capture: { currency: '$.currency' }
    # A field that identifies an existing record, and how to find it, needed by --mode=skip_existing and upsert:
    natural_key: [sku]
    lookup: { endpoint: '/products?sku={sku}', items_path: '$.items[*]' }
    # Needed by mf:teardown:
    delete: { endpoint: '/products/{id}' }
```

<a id="oauth"></a>

## 7. The OAuth app: orders

`--auth=client_credentials` writes an OAuth2 client into the environment: a token endpoint, a client id and a client secret.

This API answers `201 Created` with an empty body and the new order's URL in the `Location` header. `header:Location | basename` reads the header and keeps its last path segment: `ord_0006`.

multi-faker asks the token endpoint for a token and keeps it until 30 s before it expires, also between runs ([token cache](#okta)). After a `401`, it asks for a new token and sends the request again, once.

**Terminal**

```text
$ bin/console make:connector orders rest --auth=client_credentials --entity=order --description='Order management (REST, OAuth2 client credentials)' -n
 [OK] Created apps/orders.yaml with connection "orders.api" (rest).

 * Added "orders.api" to environments/local.yaml

Set these variables in .env.local
---------------------------------

ORDERS_API_URL=https://orders.example.com/api
ORDERS_API_TOKEN_ENDPOINT=https://sso.example.com/oauth/token
ORDERS_API_CLIENT_ID=multi-faker
ORDERS_API_CLIENT_SECRET=

 Until they are set, the environments that read them cannot be used.

…   (next steps, as for crm)
```

**What the orders API returns for POST /orders**

```
HTTP/1.1 201 Created
Location: /orders/api/orders/ord_0006
Content-Type: application/json

{"status":"created"}
```

**apps/orders.yaml, as generated**

```yaml
# Where "orders.api" points is set in environments/<env>.yaml.
description: 'Order management (REST, OAuth2 client credentials)'
connections:
  api: { type: rest }

entities:
  order:
    connection: api
    endpoint: /order   # POST <base_uri>/order with the fixture as JSON
    # Where the new id is in the response (default: $.id):
    # identifier_path: '$.id'
    # A field that identifies an existing record, and how to find it, needed by --mode=skip_existing and upsert:
    # natural_key: [code]
    # lookup: { endpoint: '/order?code={code}', items_path: '$[*]' }
    # Needed by mf:teardown:
    # delete: { endpoint: '/order/{id}' }
```

**acme-fixtures/apps/orders.yaml, after editing**

```yaml
# Where "orders.api" points is set in environments/<env>.yaml.
description: 'Order management (REST, OAuth2 client credentials)'
connections:
  api: { type: rest }

entities:
  order:
    connection: api
    endpoint: /orders   # POST <base_uri>/orders with the fixture as JSON
    # The API answers 201 with an empty body and "Location: /orders/api/orders/ord_0007".
    identifier_path: 'header:Location | basename'
    # A field that identifies an existing record, and how to find it, needed by --mode=skip_existing and upsert:
    natural_key: [reference]
    lookup: { endpoint: '/orders?reference={reference}', items_path: '$[*]' }
    # Needed by mf:teardown:
    delete: { endpoint: '/orders/{id}' }
```

<a id="secrets"></a>

## 8. Check the environment, then set the secrets

The three commands added one entry each to `environments/local.yaml`. The comments of the file are kept. Nothing to edit here for this guide.

- `type: api_key` sends `key` in the `header` you name.
- `type: client_credentials` needs `token_endpoint`, or `issuer` to discover it. Add `scope` or `audience` if your server asks for them, and `client_auth: basic` if it wants the credentials in an `Authorization` header.

Each value is a `${VARIABLE}`, so no secret is committed with the fixtures. Add the variables that `make:connector` printed to `.env.local`. Until they are set, the environment cannot be used.

> A SQLite URL has four slashes before an absolute path: `sqlite:///` plus `/Users/…`. The values here point at the practice APIs from the appendix. [Pointing at real systems](#real) shows the PostgreSQL, MySQL and OIDC variants.

**acme-fixtures/environments/local.yaml, after the three commands**

```yaml
# Where each connection points on my machine. Secrets come from environment variables (.env.local).
production: false
allowed_hosts: [localhost, 127.0.0.1]   # every target host must match, or the run is refused
allow_truncate: true

connections: # make:connector adds each connection here
  crm.db:
    url: '${CRM_DB_URL}'
  catalog.api:
    base_uri: '${CATALOG_API_URL}'
    auth: { type: api_key, header: X-Api-Key, key: '${CATALOG_API_KEY}' }
  orders.api:
    base_uri: '${ORDERS_API_URL}'
    auth:
      type: client_credentials
      token_endpoint: '${ORDERS_API_TOKEN_ENDPOINT}'   # or issuer: <url>, to use OIDC discovery
      client_id: '${ORDERS_API_CLIENT_ID}'
      client_secret: '${ORDERS_API_CLIENT_SECRET}'
```

**.env.local (multi-faker checkout)**

```dotenv
MULTI_FAKER_WORKSPACE=/Users/you/acme-fixtures
MULTI_FAKER_ENV=local

# Printed by make:connector, values for the practice APIs:
CRM_DB_URL=sqlite:////Users/you/acme-data/crm.sqlite
CATALOG_API_URL=http://127.0.0.1:8099/catalog
CATALOG_API_KEY=cat_test_123
ORDERS_API_URL=http://127.0.0.1:8099/orders/api
ORDERS_API_TOKEN_ENDPOINT=http://127.0.0.1:8099/oauth/token
ORDERS_API_CLIENT_ID=multi-faker
ORDERS_API_CLIENT_SECRET=orders-secret
```

<a id="scenario"></a>

## 9. The scenario

A scenario is what you run. It lists the fixture files, fixes the seed (the same seed gives the same data), and sets defaults you can override on the command line.

`truncate` empties tables before loading, in reverse dependency order. It needs `allow_truncate: true` in the environment. APIs cannot be emptied, so only the CRM table is listed.

**acme-fixtures/scenarios/shop.yaml**

```yaml
description: Customers in the CRM, products in the catalog, orders that reference both.
seed: 42                    # same seed => same data on every run
locale: fr_FR               # Faker locale for names, addresses...
fixtures:
  - fixtures/shop/*.yaml
parameters:
  customers: 20             # override with --param customers=500
mode: insert
truncate: [crm.customer]    # empty the CRM table first (APIs cannot be truncated)
```

<a id="fixtures"></a>

## 10. The fixtures

Each file maps `<app>.<entity>` to fixtures. A key with a range, `customer_{1..20}`, makes one fixture per value; `{current}` is that value.

- `%customers%` reads the scenario parameter.
- `<safeEmail()>` calls Faker. `unique()` avoids duplicates.
- `@crm.customer.*` is the id of a random customer. The same seed always picks the same one.
- A field starting with `_` is computed but never sent. Here `_product` picks one product, so that the order's `product_id` and `unit_price` come from the same product.
- `ref("catalog.product", key)` returns that fixture: `.id()` is its identifier, `.price` any of its fields.

File names only set the reading order. The write order comes from the references.

**acme-fixtures/fixtures/shop/10-customers.yaml**

```yaml
crm.customer:
  customer_{1..%customers%}:
    email: '<unique().safeEmail()>'
    firstName: '<firstName()>'
    lastName: '<lastName()>'
    city: '<city()>'
    created_at: '<dateTimeBetween("-1 year")>'
```

**acme-fixtures/fixtures/shop/20-products.yaml**

```yaml
catalog.product:
  product_{1..5}:
    sku: 'SKU-{current}'
    name: '<randomElement(["Oak", "Walnut", "Steel", "Linen"])> <randomElement(["chair", "desk", "lamp", "shelf"])>'
    price: '<randomFloat(2, 20, 400)>'
```

**acme-fixtures/fixtures/shop/30-orders.yaml**

```yaml
orders.order:
  order_{1..30}:
    reference: 'ORD-{current}'
    # Ids generated by two other systems:
    customer_id: '@crm.customer.*'                       # a random customer row id (SQL)
    _product: '=(current() % 5) + 1'                     # "_" fields are computed, never sent
    product_id: '=ref("catalog.product", "product_" ~ self._product).id()'
    unit_price: '=ref("catalog.product", "product_" ~ self._product).price'
    quantity: '<numberBetween(1, 4)>'
    ordered_at: '<dateTimeBetween("-6 months")>'
```

<a id="check"></a>

## 11. Validate, then read the plan

`mf:validate` checks every file, without connecting to anything. Run it in CI: it exits with an error code when something is wrong.

`mf:plan` shows the write order the planner found. Orders come last because they reference both other entities. **Kept for references** lists the fields held in memory for other fixtures to read.

**Terminal**

```text
$ bin/console mf:validate
Workspace /Users/you/acme-fixtures
==================================

Apps
----

 ----------------- ------------- -------------
  Entity            Connections   Natural key
 ----------------- ------------- -------------
  catalog.product   catalog.api   sku
  crm.customer      crm.db        email
  orders.order      orders.api    reference
 ----------------- ------------- -------------

Environments
------------

 ✔ local

Scenarios (against "local")
---------------------------

 ✔ shop: 55 fixtures, 3 entities

 [OK] Workspace is valid.
```

**Terminal**

```text
$ bin/console mf:plan shop
Scenario "shop" → environment "local"
=====================================

 Customers in the CRM, products in the catalog, orders that reference both.
 --- ----------------- ---------- ------------------ ------------- ------------------------------- ---------------------
  #   Entity            Fixtures   Mode               Connections   Depends on                      Kept for references
 --- ----------------- ---------- ------------------ ------------- ------------------------------- ---------------------
  1   crm.customer      20         insert +truncate   crm.db                                        id
  2   catalog.product   5          insert             catalog.api                                   all
  3   orders.order      30         insert             orders.api    crm.customer, catalog.product   id
 --- ----------------- ---------- ------------------ ------------- ------------------------------- ---------------------

 ---------------------- ---------------------------------
  Seed                   42
  Batch size             500
  Total fixtures         55
  Connections            crm.db, catalog.api, orders.api
  Deferred fields        none
  Looked up in targets   none
 ---------------------- ---------------------------------
```

<a id="dry"></a>

## 12. Dry run

`--dry-run` evaluates every fixture and resolves every reference without writing anything. `--dump` prints the first records. Values that only the target can produce show as `dry-run:…`.

Note `_product` in the order: it is computed, and it is not sent to the API.

> A dry run does not connect to anything. Wrong credentials and hosts that `allowed_hosts` refuses only show up on a real run.

**Terminal**

```text
$ bin/console mf:load shop --dry-run --dump
 crm.customer (insert)
 20/20 [▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓] 100% < 1 ms 26.0 MiB
   crm.customer.customer_1 {"email":"olaine@example.org","firstName":"Henri","lastName":"Letellier","city":"Dumont","created_at":"2026-05-10T17:14:18+00:00","id":"dry-run:crm.customer.customer_1.id"}
   crm.customer.customer_2 {"email":"jacques.klein@example.net","firstName":"Arthur","lastName":"Dias","city":"Martins","created_at":"2026-12-09T10:15:38+00:00","id":"dry-run:crm.customer.customer_2.id"}
   crm.customer.customer_3 {"email":"delattre.audrey@example.net","firstName":"Clémence","lastName":"Michel","city":"Descamps","created_at":"2026-03-12T09:49:20+00:00","id":"dry-run:crm.customer.customer_3.id"}
 catalog.product (insert)
 5/5 [▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓] 100% < 1 ms 26.0 MiB
   catalog.product.product_1 {"sku":"SKU-1","name":"Walnut chair","price":257.93,"currency":"dry-run:catalog.product.product_1.currency","id":"dry-run:catalog.product.product_1.id"}
   catalog.product.product_2 {"sku":"SKU-2","name":"Oak lamp","price":155.58,"currency":"dry-run:catalog.product.product_2.currency","id":"dry-run:catalog.product.product_2.id"}
   catalog.product.product_3 {"sku":"SKU-3","name":"Walnut shelf","price":74.29,"currency":"dry-run:catalog.product.product_3.currency","id":"dry-run:catalog.product.product_3.id"}
 orders.order (insert)
 30/30 [▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓] 100% < 1 ms 26.0 MiB
   orders.order.order_1 {"reference":"ORD-1","customer_id":"dry-run:crm.customer.customer_20.id","_product":2,"product_id":"dry-run:catalog.product.product_2.id","unit_price":155.58,"quantity":2,"ordered_at":"2026-06-15T20:16:25+00:00","id":"dry-run:orders.order.order_1.id"}
   orders.order.order_2 {"reference":"ORD-2","customer_id":"dry-run:crm.customer.customer_1.id","_product":3,"product_id":"dry-run:catalog.product.product_3.id","unit_price":74.29,"quantity":3,"ordered_at":"2026-10-17T16:37:05+00:00","id":"dry-run:orders.order.order_2.id"}
   orders.order.order_3 {"reference":"ORD-3","customer_id":"dry-run:crm.customer.customer_14.id","_product":4,"product_id":"dry-run:catalog.product.product_4.id","unit_price":156.51,"quantity":3,"ordered_at":"2026-08-01T03:27:39+00:00","id":"dry-run:orders.order.order_3.id"}

 [OK] Evaluated (dry run) 55 fixtures of "shop" into "local" in 0.0s (seed 42).
```

<a id="load"></a>

## 13. Load, then check each system

The run writes entity by entity, in batches, and prints a run id at the end. Keep it: teardown and history use it.

The order holds ids that two other systems generated: customer `20` from the SQL table, product `prd_0002` from the catalog, and its price copied from that product.

**Terminal**

```text
$ bin/console mf:load shop
 crm.customer (insert)
 20/20 [▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓] 100% < 1 ms 28.0 MiB
 catalog.product (insert)
 5/5 [▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓] 100% < 1 ms 28.0 MiB
 orders.order (insert)
 30/30 [▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓] 100% < 1 ms 28.0 MiB
 [OK] Loaded 55 fixtures of "shop" into "local" in 0.1s (seed 42).

 Run 01a2601a-eff4-7a9d-a36e-11776ad00ac3: bin/console mf:teardown 01a2601a-eff4-7a9d-a36e-11776ad00ac3 deletes what it created.
```

**Terminal**

```text
$ sqlite3 -header -column ~/acme-data/crm.sqlite "SELECT id, email, first_name, last_name, city FROM customer LIMIT 4"
id  email                         first_name  last_name  city
--  ----------------------------  ----------  ---------  --------
1   olaine@example.org            Henri       Letellier  Dumont
2   jacques.klein@example.net     Arthur      Dias       Martins
3   delattre.audrey@example.net   Clémence    Michel     Descamps
4   briand.josephine@example.net  Guillaume   Couturier  Hamon
```

**Terminal**

```text
$ curl -H 'X-Api-Key: cat_test_123' 'http://127.0.0.1:8099/catalog/products?sku=SKU-2'
{"items":[{"id":"prd_0002","sku":"SKU-2","name":"Oak lamp","price":155.58,"currency":"EUR"}],"count":1}
```

**The first order, as the orders API stored it**

```
{
  "id": "ord_0006",
  "reference": "ORD-1",
  "customer_id": 20,
  "product_id": "prd_0002",
  "unit_price": 155.58,
  "quantity": 2,
  "ordered_at": "2026-06-15T20:16:25+00:00"
}
```

<a id="rerun"></a>

## 14. Run it again

The same command a second time fails. The CRM table is truncated and refilled, but the catalog refuses product SKUs that already exist, and APIs cannot be truncated.

To re-run safely, use `--mode=skip_existing`. Each record is looked up by its natural key: found records are kept and their ids captured, and missing ones are created. Add `--no-truncate` so the CRM rows keep their ids.

To start again from nothing instead, tear the first run down (step 15), then load.

**Terminal**

```text
$ bin/console mf:load shop   # a second time
 crm.customer (insert)
 20/20 [▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓] 100% < 1 ms 26.0 MiB
 catalog.product (insert)

 [ERROR] catalog.product.product_1: POST /products returned HTTP 409: {"error":"sku already exists"}
```

**Terminal**

```text
$ bin/console mf:load shop --mode=skip_existing --no-truncate
 crm.customer (skip_existing)
 20/20 [▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓] 100% < 1 ms 26.0 MiB
 catalog.product (skip_existing)
 5/5 [▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓] 100% < 1 ms 28.0 MiB
 orders.order (skip_existing)
 30/30 [▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓] 100% < 1 ms 28.0 MiB
 [OK] Loaded 55 fixtures of "shop" into "local" in 0.0s (seed 42), 55 already existed.

 Run 01a2601a-f144-7eec-8a9f-548f3f95785b: bin/console mf:teardown 01a2601a-f144-7eec-8a9f-548f3f95785b deletes what it created.
```

<a id="history"></a>

## 15. History and teardown

Every run except dry runs is recorded in the tool's own database, a SQLite file in the checkout's `var/` folder. `mf:runs` lists the runs; with a run id, it shows each entity.

`mf:teardown` deletes what a run created, in reverse order: orders, then products, then customers. It never deletes records the run only found. The second run above found everything, so its teardown would delete nothing. Without `--force`, it asks for confirmation.

REST entities need a `delete` endpoint (step 6). A `404` counts as already deleted.

**Terminal**

```text
$ bin/console mf:runs
 -------------------------------------- ---------- -------- ----------- ---------- ---------------------
  Run                                    Scenario   Target   Status      Fixtures   Started
 -------------------------------------- ---------- -------- ----------- ---------- ---------------------
  01a2601a-f144-7eec-8a9f-548f3f95785b   shop       local    completed   55         2026-12-10 13:18:28
  01a2601a-eff4-7a9d-a36e-11776ad00ac3   shop       local    completed   55         2026-12-10 13:18:27
 -------------------------------------- ---------- -------- ----------- ---------- ---------------------
```

**Terminal**

```text
$ bin/console mf:runs 01a2601a-eff4-…
Run 01a2601a-eff4-7a9d-a36e-11776ad00ac3: shop into local (seed 42), completed
==============================================================================

 ----------------- ----------- -------- --------- ----------
  Entity            Status      Mode     Written   Fixtures
 ----------------- ----------- -------- --------- ----------
  crm.customer      completed   insert   20        20
  catalog.product   completed   insert   5         5
  orders.order      completed   insert   30        30
 ----------------- ----------- -------- --------- ----------
```

**Terminal**

```text
$ bin/console mf:teardown 01a2601a-eff4-… --force
 orders.order: 30 deleted
 catalog.product: 5 deleted
 crm.customer: 20 deleted

 [OK] Deleted 55 fixtures of run 01a2601a-eff4-7a9d-a36e-11776ad00ac3.
```

**Afterwards, in the three systems**

```text
0 products 0 orders
0 customers
```

<a id="resume"></a>

## 16. When a run fails: fix, then resume

Here the orders client secret was wrong. Customers and products were written and committed; orders failed on the token request. `mf:runs <id>` shows where the run stopped.

1. Fix the cause: here, `ORDERS_API_CLIENT_SECRET` in `.env.local`.
2. Run `mf:resume <id>`. It reuses the scenario, target, seed and parameters of the failed run.

Completed entities are not written again: their ids come back from the history, so orders still reference the right customers and products. The failed entity is written in `skip_existing` mode, because an API may have accepted part of a batch before the error.

**Terminal**

```text
$ bin/console mf:load shop   # wrong ORDERS_API_CLIENT_SECRET
 crm.customer (insert)
 20/20 [▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓] 100% < 1 ms 26.0 MiB
 catalog.product (insert)
 5/5 [▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓] 100% < 1 ms 28.0 MiB
 orders.order (insert)

 [ERROR] OIDC client_credentials token request to http://127.0.0.1:8099/oauth/token failed (HTTP 401):
         {"error":"invalid_client"}
```

**Terminal**

```text
$ bin/console mf:runs 01a2601a-f393-…
Run 01a2601a-f393-7a81-bbee-3fed85312f6e: shop into local (seed 42), failed
===========================================================================

 ----------------- ----------- -------- --------- ----------
  Entity            Status      Mode     Written   Fixtures
 ----------------- ----------- -------- --------- ----------
  crm.customer      completed   insert   20        20
  catalog.product   completed   insert   5         5
  orders.order      failed      insert   0         30
 ----------------- ----------- -------- --------- ----------

 [ERROR] OIDC client_credentials token request to http://127.0.0.1:8099/oauth/token failed (HTTP 401):
         {"error":"invalid_client"}
```

**Terminal**

```text
$ bin/console mf:resume 01a2601a-f393-…   # secret fixed
 crm.customer (20 restored from the ledger)
 catalog.product (5 restored from the ledger)
 orders.order (skip_existing)
 30/30 [▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓] 100% < 1 ms 26.0 MiB
 [OK] Loaded 30 fixtures of "shop" into "local" in 0.0s (seed 42), 25 restored from the failed run.

 Run 01a2601a-f393-7a81-bbee-3fed85312f6e: bin/console mf:teardown 01a2601a-f393-7a81-bbee-3fed85312f6e deletes what it created.
```

<a id="ui"></a>

## 17. The web UI

The UI reads the same workspace and `.env.local`. Start it with Docker (`make up`, then `http://localhost:8080`) or with PHP's built-in server.

- **Scenario page**: the plan for the chosen target, and a form that queues a run.
- **Runs**: the same history as `mf:runs`.
- **Run page**: progress per entity, updated live while a worker runs it, with Resume and Tear down buttons.

Runs launched from the UI are processed by a worker: `bin/console messenger:consume async` (the `worker` container in Docker). Live progress needs the Mercure hub from `compose.yaml`. Without it, reload the page to see progress.

**Terminal, without Docker**

```text
php -S 127.0.0.1:8000 -t public public/index.php
bin/console messenger:consume async    # in a second terminal
```

![Scenario page for shop: target local, 55 fixtures, seed 42, a table with crm.customer, catalog.product and orders.order in write order, and a Load into local button.](shots/scenario.png)

*/scenarios/shop: the plan, and the form that queues a run.*

![Runs page listing three runs of shop into local, two completed and one torn down.](shots/runs.png)

*/runs: the first run is torn down, the resumed run completed.*

![Run page of the resumed run: three entities completed, orders.order in skip_existing mode, and a Tear down button.](shots/run.png)

*/runs/<id>: the resumed run. Orders were written in skip_existing mode.*

<a id="okta"></a>

## Another OAuth2 client: Okta password grant behind a gateway

Any OAuth2 or OpenID Connect client is one of the generic `auth` types: no provider needs its own type. Here is a client as another application configures it with Guzzle: an Okta token from the password grant, sent to an API behind a gateway that wants its own headers, with a connect timeout and retries.

| In the Guzzle client | In the environment |
| --- | --- |
| Okta client id, secret, username, password | `auth: { type: password, … }` |
| Okta authorization server | `issuer`: the token endpoint comes from its OIDC discovery document |
| Client credentials in an `Authorization: Basic` header | `client_auth: basic` (the default, `post`, sends them as form fields) |
| Scope | `scope: openid` |
| `$defaultHeaders`: `x-custom-header`, `user-agent`… | `headers`, sent with every request |
| `timeout`, `connect_timeout` | `timeout` (default 30), `connect_timeout` (seconds for DNS, TCP and TLS) |
| Retries of idempotent requests | `retries`: GET, HEAD, OPTIONS, PUT and DELETE after a network error or HTTP 502, 503, 504. A POST is never sent twice. |
| Token kept between calls | Always on: see the token cache below |

### The token cache

Tokens are kept in memory and in the `multi_faker.token_cache` pool until 30 s before they expire, so the next runs and the workers reuse them instead of asking Okta again. The pool holds access tokens only: its keys are hashes of the credentials, so client secrets and passwords are not stored. A `401` removes the token from both caches.

**Terminal: forget every cached token**

```text
bin/console cache:pool:clear multi_faker.token_cache
```

> The connection's `headers` are also sent to the token server. The pool uses the filesystem of the machine that runs multi-faker: in Docker, the `php` and `worker` containers each keep their own tokens.

**Terminal**

```text
$ bin/console make:connector   # interactive; each answer follows its >
 App name (letters, digits and "_"):
 > invoices

 Connection type:
  [0] dbal
  [1] rest
  [2] graphql
 > rest

 Connection name [api]:
 >
 Authentication [none]:
  [0] none
  [1] bearer
  [2] api_key
  [3] client_credentials
  [4] password
  [5] token_exchange
 > password
 Header sent with every request, as "Name: value" (empty to finish):
 > x-custom-header: custom-value
 Header sent with every request, as "Name: value" (empty to finish):
 > user-agent: acme-fixtures
 Header sent with every request, as "Name: value" (empty to finish):
 >
 Find the token endpoint with the OpenID Connect discovery of an issuer URL? (yes/no) [no]:
 > yes
 Scope (empty for none):
 > openid
 How the client authenticates to the token endpoint: post (form fields) or basic (Authorization header) [post]:
  [0] post
  [1] basic
 > basic
 Entities to declare, separated by commas (empty for none):
 > invoice
 Environments to add the connection to (separate several with commas) [local]:
  [0] local
 > local

 [OK] Created apps/invoices.yaml with connection "invoices.api" (rest).

 * Added "invoices.api" to environments/local.yaml

Set these variables in .env.local
---------------------------------

INVOICES_API_URL=https://invoices.example.com/api
INVOICES_API_ISSUER=https://sso.example.com/oauth2/default
INVOICES_API_CLIENT_ID=multi-faker
INVOICES_API_CLIENT_SECRET=
INVOICES_API_USERNAME=
INVOICES_API_PASSWORD=

 Until they are set, the environments that read them cannot be used.
```

**environments/local.yaml, the entry make:connector added**

```yaml
  invoices.api:
    base_uri: '${INVOICES_API_URL}'
    headers: { x-custom-header: custom-value, user-agent: acme-fixtures }
    auth:
      type: password
      issuer: '${INVOICES_API_ISSUER}'
      client_id: '${INVOICES_API_CLIENT_ID}'
      client_secret: '${INVOICES_API_CLIENT_SECRET}'
      username: '${INVOICES_API_USERNAME}'
      password: '${INVOICES_API_PASSWORD}'
      scope: openid
      client_auth: basic
```

**The same entry, with a connect timeout and retries added by hand**

```
  invoices.api:
    base_uri: '${INVOICES_API_URL}'
    connect_timeout: 3      # seconds for DNS, TCP and TLS
    retries: 2              # GET, HEAD, OPTIONS, PUT, DELETE after a network error or HTTP 502, 503, 504
    headers: { x-custom-header: custom-value, user-agent: acme-fixtures }
    auth:
      type: password
      issuer: '${INVOICES_API_ISSUER}'
      client_id: '${INVOICES_API_CLIENT_ID}'
      client_secret: '${INVOICES_API_CLIENT_SECRET}'
      username: '${INVOICES_API_USERNAME}'
      password: '${INVOICES_API_PASSWORD}'
      scope: openid
      client_auth: basic
```

**The same, without questions**

```text
bin/console make:connector invoices rest --entity=invoice \
  --auth=password --issuer --scope=openid --client-auth=basic \
  --header='x-custom-header: custom-value' --header='user-agent: acme-fixtures' \
  --no-interaction
```

<a id="make"></a>

## make:connector reference

`bin/console make:connector [options] [--] <app> <type>` creates the app file of one database or API and adds its connection to the environments. Without arguments, it asks for each value. With `--no-interaction`, it uses the defaults below for what the options do not say.

| Argument or option | Default | What it does |
| --- | --- | --- |
| `app` | required | The app name and file: `apps/<app>.yaml`. Letters, digits and `_`, starting with a letter. The command refuses an app that exists. |
| `type` | required | `dbal` (PostgreSQL, MySQL, MariaDB, SQLite), `rest` or `graphql`. |
| `--connection` | `db` for dbal, `api` otherwise | The connection name. Environments name it `<app>.<connection>`. |
| `--auth` | `none` | rest and graphql: `bearer`, `api_key`, `client_credentials`, `password` or `token_exchange`. |
| `--issuer` | off | OAuth2: write `issuer` (OIDC discovery) instead of `token_endpoint`. |
| `--scope` | none | OAuth2: the scope of the token. |
| `--client-auth` | `post` | OAuth2: `basic` sends the client id and secret in an `Authorization` header. |
| `--header` | none | rest and graphql: `"Name: value"`, sent with every request. Repeat the option. |
| `--entity` | none | An entity skeleton: a table, an endpoint or a mutation, and the options to fill in as comments. Repeat the option, or separate names with commas. |
| `--target`, `-t` | every environment | The environments that get the connection. Repeat the option. |
| `--description` | none | The description of the app. |

### Environment variables

The URL and the credentials of the connection are variables named `<APP>_<CONNECTION>_…`. Headers, scope and client auth are written as they are. The command prints the variables, with an example value, at the end of its output.

| Connection | Variables |
| --- | --- |
| dbal | `CRM_DB_URL`: the database URL (app `crm`, connection `db`) |
| rest, graphql | `ORDERS_API_URL`: the `base_uri`, or the GraphQL `endpoint` (app `orders`, connection `api`) |
| `--auth=bearer` | `ORDERS_API_TOKEN` |
| `--auth=api_key` | `ORDERS_API_KEY` |
| `client_credentials`, `token_exchange` | `ORDERS_API_TOKEN_ENDPOINT` (or `_ISSUER` with `--issuer`), `_CLIENT_ID`, `_CLIENT_SECRET` |
| `password` | The same, plus `_USERNAME` and `_PASSWORD` |

### What it checks

- It computes every change before writing. If the workspace does not load with the new app, it writes nothing.
- It adds the connection at the end of `connections`, with the indentation of the file, and keeps comments and anchors. It skips an environment that already has the connection.
- When it cannot edit a file safely, for example a `connections` map written on one line, it leaves the file as it is and prints the entry to add.
- It does not add hosts to `allowed_hosts`: do it for each environment.

<a id="trouble"></a>

## Troubleshooting

Real messages from this walkthrough, and what fixes them.

| Message | Cause and fix |
| --- | --- |
| `invalid expression "faker.ucfirst(word())": The function "word" does not exist` | Inside `<…>`, only the outer call goes to Faker. Nested calls are not prefixed with `faker.`. Write `<word()>` alone, or a full expression: `=faker.word()`. |
| `invalid expression "sprintf("ORD-%04d", current())": The function "sprintf" does not exist` | Expressions use Symfony ExpressionLanguage, not PHP. Use `ORD-{current}`, the `~` concatenation operator, or a PHP fixture file with a closure. |
| `catalog.product.product_1: POST /products returned HTTP 409: {"error":"sku already exists"}` | The record already exists and the API refuses duplicates. Re-run with `--mode=skip_existing` (step 14), or tear down the previous run first (step 15). |
| `catalog.product.product_1: GET /products?sku=SKU-1 returned HTTP 401: {"error":"invalid or missing X-Api-Key"}` | Wrong or missing API key. Check `CATALOG_API_KEY` and the `header` name in the environment file. |
| `OIDC client_credentials token request to http://127.0.0.1:8099/oauth/token failed (HTTP 401): {"error":"invalid_client"}` | The token server refused the client. Check `ORDERS_API_CLIENT_ID` and `ORDERS_API_CLIENT_SECRET`; try `client_auth: basic` if the server wants an `Authorization` header. Then `mf:resume` (step 16). |
| `Connection "catalog.api" targets host "localhost.example.com", which environment "local" does not allow (allowed_hosts: localhost, 127.0.0.1).` | The URL points at a host the environment does not allow. Fix the URL, or add the host to `allowed_hosts`. Checked on real runs only. |
| `/Users/you/acme-fixtures/environments/local.yaml: environment variable "ORDERS_API_CLIENT_SECRET" is not set (use "${ORDERS_API_CLIENT_SECRET:-default}" to provide a default).` | A `${NAME}` in the environment file has no value. Add it to `.env.local`, or give a default: `${NAME:-value}`. |

<a id="real"></a>

## Pointing at real systems

Only `.env.local` and `allowed_hosts` change. Make one environment file per place (`ci.yaml`, `staging.yaml`) and pick it with `-t`: `bin/console mf:load shop -t staging`.

- PostgreSQL: `postgresql://user:pass@db.acme.internal:5432/crm?serverVersion=16&charset=utf8`
- MySQL: `mysql://user:pass@db.acme.internal:3306/crm?serverVersion=8.4&charset=utf8mb4`
- OIDC provider (Keycloak, Entra ID, Auth0): use `issuer` instead of `token_endpoint`. The token endpoint is found through `/.well-known/openid-configuration`.
- Add every host to `allowed_hosts`: database, APIs and identity provider.
- For an app that exists, add its connection to the new file by hand, or create the file before running `make:connector`: it adds the connection to every environment.
- Over a slow or busy network, set `connect_timeout` and `retries` ([see the Okta client](#okta)).

> The PostgreSQL and MySQL tables and environment below were not run in this walkthrough. The SQL is the same table as in step 5.

**crm schema, PostgreSQL**

```
CREATE TABLE customer (
    id SERIAL PRIMARY KEY,
    email VARCHAR(180) NOT NULL UNIQUE,
    first_name VARCHAR(100) NOT NULL,
    last_name VARCHAR(100) NOT NULL,
    city VARCHAR(100),
    created_at TIMESTAMP NOT NULL
);
```

**acme-fixtures/environments/staging.yaml**

```yaml
production: false
allowed_hosts: ['*.staging.acme.internal', sso.acme.com]
allow_truncate: false              # shared data: re-run with --mode=skip_existing instead

connections:
  crm.db:
    url: '${STAGING_CRM_DATABASE_URL}'
  catalog.api:
    base_uri: https://catalog.staging.acme.internal
    auth: { type: api_key, header: X-Api-Key, key: '${STAGING_CATALOG_API_KEY}' }
  orders.api:
    base_uri: https://orders.staging.acme.internal/api
    connect_timeout: 3
    retries: 2
    auth:
      type: client_credentials
      issuer: https://sso.acme.com/realms/staging
      client_id: multi-faker
      client_secret: '${STAGING_ORDERS_CLIENT_SECRET}'
      scope: orders:write
```

<a id="practice"></a>

## Appendix: the practice APIs

The outputs above were produced against this single PHP file, which plays both APIs and the token server. Use it to try the guide before touching a real system.

- Catalog: `/catalog/products`, API key `cat_test_123`.
- Token server: `/oauth/token`, client `multi-faker` / `orders-secret`.
- Orders: `/orders/api/orders`, bearer token.

Data is kept in `state.json` next to the file. Delete it to start over.

**Terminal**

```text
php -S 127.0.0.1:8099 router.php
```

**router.php**

```php
<?php

declare(strict_types=1);
// Practice targets for the multi-faker guide: a catalog API (API key) and an orders API (OAuth2
// client credentials), one PHP built-in server. Run: php -S 127.0.0.1:8099 router.php
// State is kept in state.json next to this file; delete it to start over.

const API_KEY = 'cat_test_123';
const CLIENT_ID = 'multi-faker';
const CLIENT_SECRET = 'orders-secret';

$file = __DIR__.'/state.json';
$state = is_file($file) ? json_decode(file_get_contents($file), true) : ['products' => [], 'orders' => [], 'tokens' => [], 'seq' => 0];
$save = static function () use (&$state, $file): void { file_put_contents($file, json_encode($state, \JSON_PRETTY_PRINT)); };
$json = static function (int $status, mixed $body, array $headers = []): bool {
    http_response_code($status);
    header('Content-Type: application/json');
    foreach ($headers as $name => $value) {
        header("$name: $value");
    }
    echo null === $body ? '' : json_encode($body);

    return true;
};

$method = $_SERVER['REQUEST_METHOD'];
$path = parse_url($_SERVER['REQUEST_URI'], \PHP_URL_PATH);
parse_str((string) parse_url($_SERVER['REQUEST_URI'], \PHP_URL_QUERY), $query);
$input = json_decode(file_get_contents('php://input') ?: '[]', true) ?: [];
$headers = array_change_key_case(getallheaders());

// ---- OAuth2 token endpoint (client credentials) ----
if ('POST' === $method && '/oauth/token' === $path) {
    $ok = 'client_credentials' === ($_POST['grant_type'] ?? '') && CLIENT_ID === ($_POST['client_id'] ?? '') && CLIENT_SECRET === ($_POST['client_secret'] ?? '');
    if (!$ok) {
        return $json(401, ['error' => 'invalid_client']);
    }
    $token = 'tok_'.bin2hex(random_bytes(8));
    $state['tokens'][] = $token;
    $save();

    return $json(200, ['access_token' => $token, 'token_type' => 'Bearer', 'expires_in' => 300]);
}

// ---- Catalog API: X-Api-Key ----
if (str_starts_with($path, '/catalog/')) {
    if (API_KEY !== ($headers['x-api-key'] ?? null)) {
        return $json(401, ['error' => 'invalid or missing X-Api-Key']);
    }
    if ('POST' === $method && '/catalog/products' === $path) {
        foreach (['sku', 'name', 'price'] as $field) {
            if (!isset($input[$field])) {
                return $json(422, ['error' => "$field is required"]);
            }
        }
        foreach ($state['products'] as $p) {
            if ($p['sku'] === $input['sku']) {
                return $json(409, ['error' => 'sku already exists']);
            }
        }
        $product = ['id' => sprintf('prd_%04d', ++$state['seq']), 'sku' => $input['sku'], 'name' => $input['name'], 'price' => $input['price'], 'currency' => $input['currency'] ?? 'EUR'];
        $state['products'][$product['id']] = $product;
        $save();

        return $json(201, $product);
    }
    if ('GET' === $method && '/catalog/products' === $path) {
        $items = array_values(array_filter($state['products'], static fn (array $p): bool => !isset($query['sku']) || $p['sku'] === $query['sku']));

        return $json(200, ['items' => $items, 'count' => count($items)]);
    }
    if ('DELETE' === $method && preg_match('#^/catalog/products/([\w-]+)$#', $path, $m)) {
        $found = isset($state['products'][$m[1]]);
        unset($state['products'][$m[1]]);
        $save();

        return $json($found ? 204 : 404, null);
    }

    return $json(404, ['error' => 'not found']);
}

// ---- Orders API: Bearer token from /oauth/token ----
if (str_starts_with($path, '/orders/')) {
    $token = preg_replace('/^Bearer\s+/i', '', $headers['authorization'] ?? '');
    if (!in_array($token, $state['tokens'], true)) {
        return $json(401, ['error' => 'invalid token']);
    }
    if ('POST' === $method && '/orders/api/orders' === $path) {
        foreach (['reference', 'customer_id', 'product_id', 'quantity', 'unit_price'] as $field) {
            if (!isset($input[$field])) {
                return $json(422, ['error' => "$field is required"]);
            }
        }
        $id = sprintf('ord_%04d', ++$state['seq']);
        $state['orders'][$id] = ['id' => $id] + $input;
        $save();

        return $json(201, ['status' => 'created'], ['Location' => "/orders/api/orders/$id"]);
    }
    if ('GET' === $method && '/orders/api/orders' === $path) {
        $items = array_values(array_filter($state['orders'], static fn (array $o): bool => !isset($query['reference']) || $o['reference'] === $query['reference']));

        return $json(200, $items);
    }
    if ('DELETE' === $method && preg_match('#^/orders/api/orders/([\w-]+)$#', $path, $m)) {
        $found = isset($state['orders'][$m[1]]);
        unset($state['orders'][$m[1]]);
        $save();

        return $json($found ? 204 : 404, null);
    }

    return $json(404, ['error' => 'not found']);
}

return $json(404, ['error' => 'not found']);
```

Full syntax: `docs/workspace.md` in the multi-faker repository. Every command also has `--help`.
