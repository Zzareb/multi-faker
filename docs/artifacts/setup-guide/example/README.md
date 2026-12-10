# Setup guide example

The files of the setup guide (`../index.html`), ready to run on your machine:

- `workspace/`: the apps, environment, scenario and fixtures. `make:connector` created the apps and the
  connections of the environment, then the apps were edited as the guide shows;
- `data/crm-schema.sql`: the `customer` table of the CRM database (SQLite);
- `mock/router.php`: one PHP file that plays the catalog API (API key), the
  orders API (bearer token) and the OAuth2 token server.

## Run it

From the root of the multi-faker checkout:

```sh
E=$PWD/docs/artifacts/setup-guide/example
sqlite3 $E/data/crm.sqlite < $E/data/crm-schema.sql
php -S 127.0.0.1:8099 $E/mock/router.php     # in a second terminal

cat > .env.local <<ENV
MULTI_FAKER_WORKSPACE=$E/workspace
MULTI_FAKER_ENV=local
CRM_DB_URL=sqlite:///$E/data/crm.sqlite
CATALOG_API_URL=http://127.0.0.1:8099/catalog
CATALOG_API_KEY=cat_test_123
ORDERS_API_URL=http://127.0.0.1:8099/orders/api
ORDERS_API_TOKEN_ENDPOINT=http://127.0.0.1:8099/oauth/token
ORDERS_API_CLIENT_ID=multi-faker
ORDERS_API_CLIENT_SECRET=orders-secret
ENV

bin/console mf:validate
bin/console mf:load shop
```

The practice server keeps its data in `mock/state.json`. Delete that file and
`data/crm.sqlite` to start over. Remove `.env.local` when you are done, because it
replaces the workspace and environment of the checkout.
