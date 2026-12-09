# Salesforce Connect + MySQL (read-only OData 4.0 service)

A small PHP service that exposes a MySQL table as an **OData 4.0** feed, so Salesforce
can show it as an **external object** with Salesforce Connect. The rows stay in MySQL.
Salesforce reads them live when a user, query, or report asks.

```
Salesforce report / SOQL → Color__x external object → HTTPS → OData service (PHP) → MySQL
```

See [docs/CODE_WALKTHROUGH.md](docs/CODE_WALKTHROUGH.md) for how the code works and
[docs/writeup.html](docs/writeup.html) for the project write-up.

## What's here

| Path | What it is |
|---|---|
| `service/index.php` | The whole OData service: auth, metadata, queries, `$filter` parser |
| `service/.env.example` | The settings the service reads |
| `sql/setup.sql` | Creates the `sf_odata_sample` database and `colors` table |
| `sql/seed.sql` | Loads 1,200 made-up colors |
| `scripts/setup.sh` | Runs both SQL files, creates a `SELECT`-only MySQL user, writes `service/.env` |
| `tests/test.php` | 32 checks against a running service |

## Requirements

- PHP with `pdo_mysql`: 8.1 or newer for the service, 8.4 or newer to run `tests/test.php`
  (both only tested on 8.6)
- MySQL or MariaDB running locally, with a client login that can create databases and users
- A Salesforce org that offers **Salesforce Connect: OData 4.0** as an external data source type
  (a free Developer Edition org does)
- A way to give the service a public HTTPS address, such as a Cloudflare tunnel

## Quick start

```bash
./scripts/setup.sh                 # creates the database, user, and service/.env
cd service && php -S 127.0.0.1:8765 index.php
```

In a second terminal:

```bash
php tests/test.php                 # expect: all passed
```

Try it with the password from `service/.env`:

```bash
curl -u salesforce:YOUR_ODATA_PASS 'http://127.0.0.1:8765/Colors?$top=3&$count=true'
```

## Connecting Salesforce

1. Give the service a public HTTPS address. For a quick test:

   ```bash
   cloudflared tunnel --url http://127.0.0.1:8765
   ```

   The address changes every time the tunnel starts. Close the tunnel when you're done.
2. In Salesforce, go to **Setup → External Data Sources → New External Data Source**.
   - Type: **Salesforce Connect: OData 4.0**
   - URL: your tunnel address
   - Authentication: the username and password from `service/.env`
     (a Named Credential works too)
3. Click **Validate and Sync**, select `Colors`, and sync. Salesforce creates `Color__x`.
4. Query it in the Developer Console:

   ```sql
   SELECT ExternalId, Name__c, Hex__c, Sku__c FROM Color__x LIMIT 10
   ```
5. For reports, tick **Allow Reports** on the external object (Setup → External Objects),
   create a custom report type on it, then build a report.

Object and field names (`Color__x`, `Name__c`) come from the service's metadata. If yours
differ, check what the sync created.

## Security

- HTTP Basic authentication is required on every request. Without it the service returns 401.
- Only `GET` and `HEAD` are accepted.
- The MySQL user can only `SELECT` from one table.
- Column names come from a fixed allowlist, and every value in a query is a bound parameter.
  Unsupported `$filter` syntax returns 400.
- Keep `service/.env` out of git. The included `.gitignore` already does.
- A tunnel puts the service on the public internet. Use test data and close it when you're done.

## Limits

- Every Salesforce view or report is a live call, so speed depends on your database and service.
- If the service or tunnel is down, queries on the external object fail.
- Triggers and some reporting features don't work on external objects.
- Free quick tunnels aren't meant for production. Host the service properly for real use.
- In a production org, Salesforce lists Salesforce Connect as a paid add-on. Check
  [Salesforce's add-on pricing](https://www.salesforce.com/platform/pricing-add-ons/)
  before relying on it.

## Using your own table

The service is written for one table. To expose a different one, change in `service/index.php`:
the `FIELDS` list, the table name `colors` in the three SQL strings, the entity set name
`Colors`, the key `ColorId`, and the route pattern that matches `/Colors`. The walkthrough
lists each place.
