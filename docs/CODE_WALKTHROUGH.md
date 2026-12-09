# Code walkthrough

There are four pieces of code. Most of the logic is in `service/index.php`, about 240 lines.

| File | Job |
|---|---|
| `service/index.php` | The OData service |
| `tests/test.php` | Checks the running service |
| `sql/setup.sql`, `sql/seed.sql` | Table and sample data |
| `scripts/setup.sh` | One-step local setup |

## 1. The service: `service/index.php`

### How it runs

You start it with `php -S 127.0.0.1:8765 index.php`. Passing the file as a **router script** makes
PHP send every request to it, and nothing else on disk (such as `.env`) is served directly.
The service binds to `127.0.0.1`, so only the tunnel can reach it from outside.

### What Salesforce asks for

Salesforce Connect uses a small set of OData requests:

| Request | What the service returns |
|---|---|
| `GET /` | A JSON service document listing the `Colors` entity set |
| `GET /$metadata` | XML describing the fields, with `ColorId` as the key. Salesforce uses it to build the external object |
| `GET /Colors?...` | Rows as `{"value":[...]}`, honoring `$filter`, `$select`, `$orderby`, `$top`, `$skip`, `$count` |
| `GET /Colors(38)` | One row by key |
| `GET /Colors/$count` | A plain-text row count |

Any other `$` option, such as `$expand`, gets a 501 instead of being quietly ignored.

### The field allowlist

```php
const FIELDS = [
    'ColorId' => ['id',   'Edm.Int32'],
    'Name'    => ['name', 'Edm.String'],
    // ...
];
```

This is the one place that maps an OData property to a database column and a type. The
metadata document, `$select`, `$orderby` and `$filter` all use it. A property name that isn't
in the list never reaches SQL, which is the main defense against injection through names.

### Authentication

`handle()` first compares the HTTP Basic username and password with `ODATA_USER` and
`ODATA_PASS` using `hash_equals`, which avoids timing differences. An empty password in
`.env` refuses every request. Wrong credentials get `401` with a `WWW-Authenticate` header, and
anything other than `GET` or `HEAD` gets `405`.

### The `$filter` parser (class `Filter`)

Salesforce sends `$filter` when it looks up rows, searches, and filters reports. If the service
ignored it, Salesforce would show wrong rows with no error, so I wrote a small parser.

1. **Tokenizing.** One regular expression splits the text into string literals, dates, numbers,
   names and punctuation. Any character it can't match is rejected.
2. **Recursive descent.** `orExpr` calls `andExpr`, which calls `unary`, so `and` binds tighter
   than `or`, as in OData. `unary` handles `not`, parentheses, the text functions, and
   comparisons.
3. **Output.** It builds a SQL `WHERE` fragment containing only `?` placeholders and collects the
   values in `$params`. No value from the request is ever pasted into the SQL.

Details that are easy to get wrong:

- `contains`, `startswith` and `endswith` become `LIKE`. The value is escaped with
  `addcslashes` so a `%` or `_` typed by a user is matched literally.
- `not` is wrapped as `NOT COALESCE(x, FALSE)`. Without that, rows where the column is NULL
  would drop out of both the condition and its negation.
- `ne` uses `NOT (col <=> ?)` (NULL-safe equals), so rows with NULL count as "not equal".
- `eq null` and `ne null` become `IS NULL` and `IS NOT NULL`.
- Dates are parsed with `DateTimeImmutable` and converted to UTC.
- A value that doesn't fit the property's type, such as text compared to a number, is an error.
- Nesting is capped at 50 and the filter text at 4,000 characters, so a hostile request can't
  exhaust the parser.

Everything the parser doesn't support throws `ODataError`, which becomes a `400` response.

### Building the response

- **Types.** `entity()` turns values into the right JSON types: integers as numbers, SQL
  timestamps as ISO 8601 with a `Z`, and NULL as `null`. The connection sets
  `time_zone = '+00:00'` so those timestamps really are UTC.
- **Ordering.** Any `$orderby` is checked against the allowlist, and `id ASC` is always added
  last, so paging is stable.
- **Paging.** Salesforce may ask for more rows than I want to send in one response. The service
  returns at most 500 per request. It asks the database for 501 rows, and a 501st row means
  there is more, so it adds an `@odata.nextLink` with the next `$skip`. `$top` is reduced by the
  rows already sent.
- **Counts.** `$count=true` adds `@odata.count`, using the same `WHERE` clause.
- **Links.** The `@odata.context` and next links are built from the request's `Host` header and
  the `X-Forwarded-Proto` header, so they are correct behind the Cloudflare tunnel.

### Errors and logging

Unexpected errors go to `service/error.log` and the client only sees a generic `500`. Each
request's status, method and URL are appended to `service/requests.log`. That log is how I
found out what Salesforce actually sends during **Validate and Sync**. It can contain filter text
from users, so keep it out of git (the `.gitignore` already does).

### Places that are specific to the `colors` table

If you reuse this for another table, change: `FIELDS`; the table name `colors` in the three SQL
strings (key lookup, count, and list); the entity set name `Colors` in the service document,
the route pattern and the `@odata.context` values; the key name `ColorId` in the metadata; and the
`EntityType` name.

## 2. The tests: `tests/test.php`

A plain PHP script that sends real HTTP requests to the running service and prints `ok` or
`FAIL` for 32 checks:

- **Access:** 401 with no credentials (on data and on `$metadata`), 405 for writes, and `/.env`
  not served.
- **Discovery:** the service document, and `$metadata` that parses as XML and names the key.
- **Data:** `$count`, `$top`, `$skip`, `$select`, `$orderby desc`, key lookup, a 404 for a
  missing key, and server paging at 500 rows.
- **Filters:** equality, `contains`, `startswith`, `and`, `or`, `not`, parentheses, null checks,
  quote escaping, dates, and a check that `%` is treated as a literal.
- **Hostile input:** SQL-injection-shaped filters, an unknown property, a function call, an
  incomplete filter and 200 nested parentheses. Each must return `400` and the response must
  not mention SQL.

Two checks are worth noting. The null tests assert that rows with `Hex eq null` plus rows with
`Hex ne null` equal the total, and that a filter and its `not` also add up to the total. Those
catch NULL-handling mistakes that a quick manual test would miss.

The script reads `ODATA_ENV_FILE` and `ODATA_BASE` if set, so it can test another instance.

## 3. The database: `sql/` and `scripts/setup.sh`

- `setup.sql` creates `sf_odata_sample.colors` with an integer primary key, which Salesforce
  needs to identify rows.
- `seed.sql` makes 1,200 rows with a cross join of a ten-row digit table, so it works on both
  MySQL and MariaDB without recursive queries. About half the rows have no hex code and a third
  have a SKU, so NULL handling gets exercised. It uses `INSERT IGNORE`, so running it twice
  doesn't duplicate rows.
- `setup.sh` runs both files, creates a MySQL user with `SELECT` on that one table and nothing
  else, and writes `service/.env` with random passwords (permissions `600`). It refuses to
  overwrite an existing `.env` and only accepts plain names for the database and user, because
  they are placed into SQL.

## 4. A bug found while verifying

While checking this repo from a fresh database, setup failed: the first version of `seed.sql`
created its temporary table without selecting a database, and MySQL answered `No database
selected`. A `USE` line at the top of the seed file fixed it. After that, all 32 checks passed
against a brand-new scratch database, which I then removed.

## Not covered

- **Write support.** Salesforce can write to external objects through OData, but this service
  refuses every write by design.
- **`$search`, `$expand`, and functions such as `tolower`.** Not implemented. They return an
  error rather than wrong data.
- **Production hosting.** I only ran it locally behind a Cloudflare quick tunnel. Real use
  needs a stable host, TLS you control, and probably rate limiting.
