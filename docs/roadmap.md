# Roadmap

Done:

- Workspace model, value language, planner, runner, CLI (`load`, `plan`, `validate`), Docker demo stack, CI.
- Handlers: DBAL (PostgreSQL, MySQL/MariaDB, SQLite), REST with OIDC, GraphQL. Multi-step entities.
- Scenario parameters (`%name%`, `--param`) and fixture templates (`(template)`, `(extends a, b)`).
- Deferred fields (`!deferred`) to break cycles and reference random fixtures of the same entity.
- Lookups of existing data: `@crm.customer[email=ops@acme.test]` and `lookup()`.
- Disk-backed reference store (`reference_store: sqlite`, `--store=sqlite`) for runs in the millions.
- Run ledger in the tool database: history (`mf:runs`, `/runs`), `mf:resume`, `mf:teardown`.
- Live progress in the web UI through Mercure and Turbo Streams.
- `make:connector` to create an app and add its connection to the environments.

Next, roughly by priority:

1. **Faster bulk paths**: PostgreSQL `COPY` and `INSERT … ON CONFLICT` upserts, MySQL `LOAD DATA`, and
   independent entities written in parallel.
2. **More handlers**: MongoDB, Elasticsearch/OpenSearch, Kafka/RabbitMQ events, SOAP. Implement
   `HandlerFactoryInterface` and add tests next to the existing ones.
3. **Ledger size**: the ledger stores every written record as JSON. For runs in the millions, store only the
   identifier and the fields that teardown and resume need, and prune old runs (`mf:runs --prune`).
4. **Teardown with self references on MySQL**: MySQL checks foreign keys row by row, so deleting rows that
   reference each other in one statement can fail. Clear deferred fields before deleting.
5. **Per-scenario overrides of app mappings** (another table or endpoint for one scenario).
6. **Packaging**: a standalone PHAR or Docker image, with the engine extracted as a bundle.
