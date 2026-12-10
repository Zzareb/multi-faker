# Glossary

The terms of multi-faker, in alphabetical order. This page assumes that you know YAML, SQL, REST and
OAuth2. [workspace.md](workspace.md) has the full syntax, and [architecture.md](architecture.md) explains
how a run works.

**`allowed_hosts`**: The list of host patterns in an environment file, such as `[localhost, '*.ci.internal']`. Before a run
writes anything, every host it will contact must match one pattern: database hosts, API hosts, and the
token endpoint or issuer of OAuth2 connections. A run that would contact another host is refused.

**App**: One application of the information system, such as `crm` or `billing`. An app is described in
`apps/<app>.yaml`: its connections and its entities. The file name is the app name.

**Batch**: A group of fixtures of one entity that are written together: one multi-row `INSERT`, or a set of
concurrent HTTP requests. `batch_size` sets its size (500 by default).

**Capture**: A value that the target generates and that multi-faker reads back after a write: an id from
`RETURNING` or `lastInsertId()`, a field of a JSON response, or the end of a `Location` header. Captured
values can then be referenced by other fixtures.

**Connection**: A way to reach one system of an app, such as `crm.db` or `orders.api`. The app file gives only its type
(`dbal`, `rest` or `graphql`). The environment file says where it points and how it authenticates.

**Connector**: The app file and the environment entries that `make:connector` creates for a new connection.

**Deferred field**: A field marked `!deferred`. It is written as `null` with its fixture, then updated once every entity is
written. A deferred field breaks a cycle between entities, or points to a random fixture of the same
entity.

**Dry run**: A run with `--dry-run`: the fixtures are evaluated and the plan is followed, but nothing is written and
no target is contacted.

**Entity**: A kind of record in an app, such as `crm.customer`. Its mapping says where its fixtures go: a table, an
API endpoint or a GraphQL mutation, in one step or several.

**Environment**: A set of target systems, described in `environments/<env>.yaml`: `local`, `ci`, `staging`... It gives
the options of each connection (URLs, credentials through environment variables), `allowed_hosts`,
and whether truncation is allowed. A run loads one scenario into one environment.

**Existing record**: A record that a run found in the target instead of creating it: with `upsert` or `skip_existing`, by
its natural key. Teardown never deletes an existing record.

**Fixture**: One record to write, such as `crm.customer.alice`. Its fields are literal values, Faker calls,
expressions or references.

**Fixture file**: A YAML or PHP file in `fixtures/` that declares fixtures, grouped by entity. A scenario lists its
fixture files with glob patterns.

**Fixture key**: The name of a fixture inside its entity: `alice` in `crm.customer.alice`. A key may contain a range.

**Handler**: The code that writes to one type of target: `dbal` (PostgreSQL, MySQL/MariaDB, SQLite), `rest` and
`graphql`. A new handler adds a new connection type.

**Identifier**: The field that a bare reference such as `@crm.customer.alice` resolves to. It is `id` by default, and
`identifier` changes it. If the fixtures do not set it, the handler captures it after the write.

**Impersonation**: With `token_exchange` authentication, a fixture field `_as: some.user` sends that fixture's request on
behalf of that user (RFC 8693).

**Ledger**: The record of every run in the tool's own database (`DATABASE_URL`, SQLite by default): its request,
the status of each entity, and every fixture written. Resume, teardown and the run history read it.

**Lookup**: A reference to a record that no fixture created, found in the target by field values:
`@billing.currency[code=EUR]` or `lookup()`. Use it for reference data, or for shared data on a staging
environment.

**Natural key**: The fields that identify a record in the target independently of its generated id, such as `[email]`.
`upsert` and `skip_existing` use it to find existing records.

**Parameter**: A scenario value read in fixtures as `%name%`, such as the number of customers to create.
`--param name=value` overrides it for one run.

**Plan**: The load order of a scenario: its entities in dependency order, with their write mode, connections and
the fields kept for references. `mf:plan` shows it without connecting to anything.

**Production guard**: An environment with `production: true` is always refused. Every environment file must set
`production` explicitly.

**Range**: A part of a fixture key that creates several fixtures: `customer_{1..1000}` (numbers) or
`user_{alice, bob}` (a list). `{current}` is the value of the range for each fixture.

**Reference**: A value that reads another fixture: `@crm.customer.alice` (its identifier), `@crm.customer.alice.email`
(one of its fields), or `@crm.customer.*` (a random fixture of the entity, the same for a given seed).
References decide the order in which entities are written.

**Reference store**: Where a run keeps the fields that other fixtures reference: in memory (`memory`, the default) or in a
temporary SQLite file (`sqlite`), for runs in the millions.

**Resume**: Continuing a failed run where it stopped, with `mf:resume <run>` or from the run page. Completed
entities are not written again, and the failed entity is written in `skip_existing` mode when it has a
natural key.

**Run**: One load of a scenario into an environment. Each run gets an id, which `mf:runs`, `mf:resume` and
`mf:teardown` use.

**Scenario**: A dataset to load, described in `scenarios/<name>.yaml`: its fixture files, seed, parameters, write
mode, batch size and truncation.

**Seed**: The number that makes generated data repeatable: the same seed gives the same data. Each fixture is
seeded on its own, so adding fixtures does not change the others.

**Step**: One write of an entity to one connection. An entity that spans several systems has several steps: for
example, create a user in the identity provider, then insert its profile row with the captured id.

**Target**: The environment that a command loads into, given with `--target` or `-t`. `MULTI_FAKER_ENV` sets the
default.

**Teardown**: Deleting what one run created, with `mf:teardown <run>` or from the run page. It reads the ledger and
deletes in reverse dependency order. Existing records and looked-up records stay.

**Template**: A fixture key that ends with `(template)`. It is not loaded. Fixtures copy its fields with
`(extends name)`, and their own fields win.

**Token cache**: The cache pool `multi_faker.token_cache`, which keeps OAuth2 access tokens until shortly before they
expire. Runs, workers and commands share the tokens instead of requesting new ones.

**Truncation**: Emptying the tables of a scenario's entities before a run (`truncate:` in the scenario, or
`--truncate`). The environment must set `allow_truncate: true`.

**Wave**: A subset of the fixtures of one entity that is written before the next subset. An entity has several
waves when its fixtures reference each other, as in a tree: roots first, then their children.

**Workspace**: The folder with `apps/`, `environments/`, `scenarios/` and `fixtures/`. `MULTI_FAKER_WORKSPACE`
gives its path.

**Write mode**: What a run does with each fixture: `insert` always creates the record; `upsert` updates the record
found by natural key, or creates it; `skip_existing` keeps the record found by natural key, or creates it.
