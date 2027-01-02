# pricerules

[![CI](https://github.com/jkanie/pricerules/actions/workflows/ci.yml/badge.svg)](https://github.com/jkanie/pricerules/actions/workflows/ci.yml)

A pricing and discount rule engine with an HTTP API, built on Laravel. You store products and rules, send a cart, and get back the price of every line plus the reason each rule applied or was skipped.

## What it does

- Keeps products and pricing rules in the database. All money is in whole cents. A price, a cost or a rule amount is at most 100,000,000,000 cents ($1,000,000,000.00), such that every sum in a cart of 500 lines of 10,000 units fits.
- Supports 6 rule types:
  - `percent_off`: a share of each matching line, in basis points (1,000 = 10%).
  - `amount_off`: a fixed amount off each matching unit, or off each matching line.
  - `buy_x_get_y`: for every complete group of buy + get units of 1 item, the get units are free (or a share off, in basis points).
  - `tiered`: a share off a line whose quantity reaches a tier. The best tier reached counts.
  - `bundle`: a set of items together costs a set price. `skus` takes 1 of each listed item. `items` gives a quantity per item, such as 1 teapot and 2 mugs, or 3 mugs alone for a multi-buy. A cart holds as many bundles as its scarcest item allows: 3 teapots and 4 mugs hold 2 bundles of 1 teapot and 2 mugs. Units left over keep their price.
  - `order_amount_off`: a fixed amount off the whole cart once the cart reaches a minimum.
- Lets each rule target SKUs, categories or both (empty means every item). A bundle lists its own SKUs, and an order discount covers the whole cart.
- Limits a rule by date window, customer group or coupon code. A coupon code can carry a usage limit.
- Runs rules by priority. A rule is stacking (the default) or exclusive.
- Never takes a line below its floor: the product's cost times the quantity when a cost is stored, otherwise 0.
- Explains every rule on every quote: applied, with the amount, or skipped, with the reason.
- Prices a cart with no side effects (`POST /api/quotes`), or prices it and stores it as an order, which spends 1 use of each coupon that applied (`POST /api/orders`).
- Locks the coupon rules while an order is priced. 2 orders can therefore never both take the last use of a coupon.
- Asks for an API token before any change (see [Tokens](#tokens)). A staff token can add and change products and add or remove rules. It can also place orders. A shop token can only place orders. Reading and quoting need no token.

## Who it is for

Shops and agencies that need discount rules they can read, test and explain to a customer, outside any 1 e-commerce platform. A typical case is a buy-2-get-1 offer, a trade discount, a coupon in the same cart. The customer then asks why the total came out as it did, and the quote answers.

## Built with

- PHP 8.4.27. `composer.json` requires PHP 8.4.27 or later in 8.4, or 8.5.12 or later. Those are the first releases with the fixes for CVE-2026-109618 and CVE-2026-109619. The locked Symfony 8 packages need PHP 8.4 in any case.
- Laravel 13.50.0, started from the laravel/laravel 13.11.0 skeleton, run with Composer 2.8.12.
- Tokens: Laravel Sanctum 4.3.3.
- Tests: PHPUnit 12.5.43 through `php artisan test`. Style: Laravel Pint 1.33.0.
- Databases: SQLite 3.45.1 (the default, and the test database) and PostgreSQL 16.15. The full test suite passes on both.

## Set-up

You need PHP 8.4.27 or later (or 8.5.12 or later) with the `pdo_sqlite` extension (or `pdo_pgsql` for PostgreSQL) and Composer.

```sh
composer install
cp .env.example .env
php artisan key:generate
touch database/database.sqlite
php artisan migrate --seed
php artisan serve
```

The seed step adds a small sample shop: 4 products and 5 rules. The API then answers at `http://localhost:8000/api`.

For PostgreSQL, set `DB_CONNECTION=pgsql` and the `DB_` lines in `.env` before you run `php artisan migrate --seed`.

To add products or rules, or to place orders, make a token first (see [Tokens](#tokens)).

## Tokens

Every change needs a token, sent in the `Authorization` header as `Bearer <token>`. A token has 1 of 2 roles:

| Role | What it can do |
|---|---|
| `staff` | Add and change products. Add and remove rules. Place orders. |
| `shop` | Place orders. |

Every `GET` in the [API](#api) table works without a token, and so does pricing a cart with `POST /api/quotes`.

Make a token with `token:create`. Give a name for the client that will hold it, such as a till, and its role:

```sh
php artisan token:create till-1 --role=shop
```

```text
2|made-up-token-for-this-example-0000000000000000
Token made for till-1 with the role shop. It is shown only now: store it in a safe place.
```

The first line is the token. The database keeps only a SHA-256 hash of the part after the `|`, so a lost token cannot be shown again. Make a new one and revoke the old one. A name keeps the role it was first given: `token:create till-1 --role=staff` now fails, while `token:create till-1 --role=shop` gives till-1 a second token.

Send the token with each change:

```sh
TOKEN='2|made-up-token-for-this-example-0000000000000000'
curl -H 'Accept: application/json' -H 'Content-Type: application/json' \
  -H "Authorization: Bearer $TOKEN" \
  -d '{"items": [{"sku": "TEA-01", "quantity": 1}]}' \
  http://localhost:8000/api/orders
```

A change is refused in 2 ways:

- 401 with the message `Unauthenticated.` when the token is missing. An unknown token and a revoked token get the same answer.
- 403 with the message `Invalid ability provided.` when a shop token tries to change a product or a rule. With `APP_DEBUG=true`, as in `.env.example`, this answer also carries the exception and a stack trace.

List the tokens (without their secrets) and revoke one by its ID:

```sh
php artisan token:list
php artisan token:revoke 2
```

```text
+----+--------+-------+---------------------+---------------------+
| ID | Client | Role  | Made                | Last used           |
+----+--------+-------+---------------------+---------------------+
| 1  | ann    | staff | 2026-11-09 15:51:43 | 2026-11-09 15:51:43 |
| 2  | till-1 | shop  | 2026-11-09 15:51:43 | 2026-11-09 15:51:43 |
+----+--------+-------+---------------------+---------------------+
```

```text
Token 2 is revoked.
```

The times are in UTC. A revoked token fails on the next request: the order request above then answers 401.

## Rules at the command line

`rules:list` lists the rules by priority, as `GET /api/rules` does, with why each one cannot be used now. `Now` is `usable`, or the 1st check that fails in the order a quote makes them: `off`, `not_started`, `ended`, `used_up`. As with `GET /api/coupons/{code}`, the cart and the customer group are not checked. `--in-force` keeps only the rules that are turned on and inside their dates, the same rules as `GET /api/rules?in_force=1`, so a coupon with no uses left is still listed. `--type=amount_off` keeps 1 type, and `--coupon` keeps the rules that need a coupon code, the same rules as `?type=` and `?coupon=1`. The options can be combined. An unknown type stops the command with exit status 2 and lists the types.

`rules:show ID` prints every field of 1 rule: type, params as JSON, priority, dates in UTC, customer groups, coupon, uses so far against the limit, then `Now` as `rules:list` gives it. An id with no rule stops the command with exit status 1.

On the sample data of `migrate --seed`, every rule is in force:

```sh
php artisan rules:list --in-force
```

```text
+----+------------------------+------------------+----------+-----------+-----------+--------+
| ID | Name                   | Type             | Priority | Coupon    | Uses left | Now    |
+----+------------------------+------------------+----------+-----------+-----------+--------+
| 1  | Tea: buy 2, get 1 free | buy_x_get_y      | 20       |           | no limit  | usable |
| 2  | Teapot and mug for $80 | bundle           | 15       |           | no limit  | usable |
| 3  | Cups by the case       | tiered           | 10       |           | no limit  | usable |
| 4  | Trade 5%               | percent_off      | 5        |           | no limit  | usable |
| 5  | WELCOME10: $10 off $50 | order_amount_off | 0        | WELCOME10 | 100       | usable |
+----+------------------------+------------------+----------+-----------+-----------+--------+
```

These outputs come from a real run against the sample shop, with the token replaced by a made-up one. The real token was made on a test database that has since been deleted.

## Products at the command line

`products:list` lists the products by SKU, as `GET /api/products` does, with the list price and the cost in cents. A product with no category shows `none`, and a product with no cost shows `not set`. `--category=kitchen` keeps 1 category, matched exactly as `?category=kitchen` matches it, case included. `--search=mug` keeps the products whose SKU or name holds the text, as `?q=mug` does: the case of A to Z does not matter, and `%` and `_` are plain characters. Both options can be given together.

On the sample data of `migrate --seed`:

```sh
php artisan products:list --category=kitchen
```

```text
+--------+------------------+----------+---------------+--------------+
| SKU    | Name             | Category | Price (cents) | Cost (cents) |
+--------+------------------+----------+---------------+--------------+
| MUG-01 | Stoneware mug    | kitchen  | 1800          | 700          |
| POT-01 | Cast iron teapot | kitchen  | 6400          | 3100         |
+--------+------------------+----------+---------------+--------------+
```

This output comes from a real run against the sample shop.

## Tests

```sh
php artisan test
vendor/bin/pint --test
```

To run the same tests on PostgreSQL, point them at an empty database:

```sh
DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_DATABASE=pricerules_test \
  DB_USERNAME=pricerules DB_PASSWORD=secret php artisan test
```

On every push and pull request, GitHub Actions runs `vendor/bin/pint --test` with PHP 8.4. It also runs `php artisan test` with PHP 8.4 and 8.5, once on SQLite and once on a PostgreSQL 16 service (see [.github/workflows/ci.yml](.github/workflows/ci.yml)). A 3rd job runs the [Set-up](#set-up) steps as this README gives them, then sends the request in [Sample quote](#sample-quote) and fails unless the answer equals the one shown there. `scripts/readme_check.py` reads both from this file, such that a README step that stops working fails CI.

Besides pushes and pull requests, GitHub Actions runs the CI work-flow every Monday at 09:41 UTC. A break that comes from a new release of a tool, a package, the runner image then shows within a week, with no push needed.

64 tests with 33,083 assertions:

- The oracle test prices 500 seeded random carts against seeded random rule sets 2 ways: with the engine, and with a slow reference pricer in `tests/Support/ReferencePricer.php`. The reference is written from the rules in this README, without the engine's code. It counts free units 1 at a time, builds bundles 1 set at a time, hands out leftover cents 1 at a time. Half of the random bundles list SKUs, the other half list items with 1 to 3 units each. Every total, every discount on every line and every applied rule must match.
- The same test checks the rules every quote must keep: no line below its floor or below 0, lines that add up to the total, a reason for every rule, an exclusive rule that applies alone.
- Another test shuffles the rules of 100 scenarios and requires the same quote, which proves that the order the rules come in does not matter.
- A database test stores 60 of the scenarios, prices them through `POST /api/quotes`, and compares the answer with the reference.
- Unit tests pin each rule type, the rounding, the floors, the date window bounds, coupon limits, money steps whose products pass the 64-bit range, 20,000 random checks of that exact arithmetic.
- API tests cover validation, the cap on money amounts, a bundle of 2 lines of $500,000,000.00, coupon spending, a coupon running out (409), unknown coupons, pricing at another time, rule and order ids that are not whole numbers (404), a search for a name with letters past A to Z, such as Éclair, the order of SKUs and names with hyphens and spaces. They send a staff token.
- Token tests cover changes with no token (401), a shop token on changes (403), quotes and orders with a shop token, changes with a staff token, revoked tokens (401), the 3 token commands.
- Rule command tests cover `rules:list` with each reason a rule cannot be used, `rules:show` with every field, and check that `--in-force`, `--type`, `--coupon` keep the same rules as the filters of `GET /api/rules`.
- Product command tests cover `products:list` with a product that has no category and no cost, and check that `--category` keeps the same products as `GET /api/products?category=`, case included, and `--search` the same as `?q=`, with `%` as a plain character.

## How pricing decides

1. Each rule is checked first. It is skipped in these cases:
   - It is turned off.
   - The time is before its `starts_at`, or at or after its `ends_at`.
   - It names customer groups, and the cart's group is not 1 of them.
   - It needs a coupon code that the cart did not give, or that has no uses left. Coupon codes ignore case and spaces at either end.
2. The rules that pass run in priority order, highest first. Rules with the same priority run in id order.
3. Each rule works on what is left of each line after the rules before it. A 10% rule after a $1 rule takes 10% of the price less $1.
4. A discount that would take a line below its floor is cut to the floor. A rule whose whole discount is cut away counts as skipped.
5. An exclusive rule runs only when no rule has applied yet. Once it applies, every later rule is skipped.
6. Rounding: every share is rounded half up to the nearest cent, once per line per rule. A cart-wide amount (a bundle or an order discount) is split across its lines in proportion to what is left of each. Each line first gets its whole cents, and the cents left over go 1 each to the lines with the largest remainders (ties to the earlier line). The parts always add up to the amount. A product of 2 amounts in these steps can pass the 64-bit range of a PHP int while the answer fits, so each step works it out exactly without forming it.

## API

All requests and answers are JSON. Send `Accept: application/json`. A rule or order `{id}` that is not a whole number of 1 or more, or is past the largest bigint, gets 404, on SQLite and on PostgreSQL alike.

| Method | Path | Token | What it does |
|---|---|---|---|
| GET | `/api/products` | none | Lists the products by SKU, in code point order (`A-2`, `A1`, `A_3`, `a0`) on SQLite and on PostgreSQL alike, whatever the database's collation. `?category=kitchen` keeps 1 category (an exact match), and `?category=` with no value keeps the products that have no category. `?q=mug` keeps the products whose SKU or name holds the text, ignoring the case of A to Z only, on SQLite and on PostgreSQL alike: `?q=Éclair` finds the name Éclair, and `?q=éclair` does not. `%` and `_` in the text are plain characters. `?min_price_cents=500&max_price_cents=2000` keeps the products whose list price is in that range, both ends included. `?sort=price_cents` lists the cheapest 1st and `?sort=-price_cents` the dearest 1st, with equal prices by SKU. `?sort=-sku` reverses the SKU order. `?sort=name` lists by name A to Z, ignoring the case of A to Z, and `?sort=-name` Z to A, with equal names by SKU. `?limit=20&offset=40` returns 1 page (limit 1 to 500), and the `X-Total-Count` header gives the count of the whole filtered list. |
| GET | `/api/categories` | none | Lists the categories in use, A to Z by byte order, each with its count of products (`{"category": "kitchen", "products": 3}`). The products with no category come last, as category `null`. |
| POST | `/api/products` | `staff` | Adds a product: `sku`, `name`, `price_cents`, `cost_cents` (optional), `category` (optional). |
| GET | `/api/products/{sku}` | none | Shows 1 product. |
| PATCH | `/api/products/{sku}` | `staff` | Changes any of `name`, `price_cents`, `cost_cents`, `category`. The SKU cannot change because carts and bundle rules name products by SKU. Stored orders keep the prices they were priced with. |
| GET | `/api/rules` | none | Lists the rules by priority. `?type=percent_off` keeps 1 type. `?in_force=1` keeps the rules that are turned on and inside their dates now (from `starts_at`, up to but not at `ends_at`), the checks that a quote makes before customer groups and coupon codes. `?in_force=0` keeps the rest. `?coupon=1` keeps the rules that need a coupon code, `?coupon=0` the rules that apply without 1. `?q=sale` keeps the rules whose name holds the text, matched as `?q` matches products. |
| POST | `/api/rules` | `staff` | Adds a rule: `name`, `type`, `params`, plus `priority`, `exclusive`, `active`, `starts_at`, `ends_at`, `customer_groups`, `coupon_code`, `usage_limit` (all optional). A bundle's `params` hold `price_cents` plus either `skus` (2 to 20 SKUs) or `items` (1 to 20 `{"sku", "quantity"}` entries, at least 2 units in total). |
| GET | `/api/rules/{id}` | none | Shows 1 rule. Each rule, here and in the list, has `uses_left`: its `usage_limit` less `times_used`, never below 0, or `null` when it has no usage limit. |
| GET | `/api/coupons/{code}` | none | Whether a coupon code can be used now, such as for a checkout that checks a code as it is typed. The code is read in any case. Gives `code`, `usable`, `reason` (`null`, or the 1st check that fails, in a quote's order: `off`, `not_started`, `ended`, `used_up`), `rule`. The cart and the customer group are not checked: a quote still decides those. An unknown code gives 404. |
| DELETE | `/api/rules/{id}` | `staff` | Removes 1 rule. |
| POST | `/api/quotes` | none | Prices a cart: `items` (each a `sku` and a `quantity`), `customer_group`, `coupon_codes`, `at` (optional, to price at another time). Stores nothing. |
| POST | `/api/orders` | `shop` or `staff` | Prices a cart at the current time, stores it, spends the coupon uses. Answers 409 when a coupon has no uses left, 422 for an unknown coupon code. |
| GET | `/api/orders/{id}` | none | Shows a stored order with its full quote. |

## Sample quote

This request and answer are pasted from a real run against the sample shop (`php artisan migrate --seed`). The trade rule is skipped because the cart names no customer group, and the cups rule is skipped because the cart has no cups.

```text
POST /api/quotes
{
  "items": [
    {"sku": "TEA-01", "quantity": 3},
    {"sku": "POT-01", "quantity": 1},
    {"sku": "MUG-01", "quantity": 1}
  ],
  "coupon_codes": ["welcome10"],
  "at": "2026-11-08T22:00:00Z"
}
```

```json
{
  "priced_at": "2026-11-08T22:00:00+00:00",
  "customer_group": null,
  "coupon_codes": [
    "WELCOME10"
  ],
  "lines": [
    {
      "sku": "TEA-01",
      "name": "Green tea, 100 g",
      "quantity": 3,
      "unit_price_cents": 1250,
      "subtotal_cents": 3750,
      "discount_cents": 1488,
      "total_cents": 2262,
      "floor_cents": 1500,
      "discounts": [
        {
          "rule_id": 1,
          "name": "Tea: buy 2, get 1 free",
          "amount_cents": 1250
        },
        {
          "rule_id": 5,
          "name": "WELCOME10: $10 off $50",
          "amount_cents": 238
        }
      ]
    },
    {
      "sku": "POT-01",
      "name": "Cast iron teapot",
      "quantity": 1,
      "unit_price_cents": 6400,
      "subtotal_cents": 6400,
      "discount_cents": 751,
      "total_cents": 5649,
      "floor_cents": 3100,
      "discounts": [
        {
          "rule_id": 2,
          "name": "Teapot and mug for $80",
          "amount_cents": 156
        },
        {
          "rule_id": 5,
          "name": "WELCOME10: $10 off $50",
          "amount_cents": 595
        }
      ]
    },
    {
      "sku": "MUG-01",
      "name": "Stoneware mug",
      "quantity": 1,
      "unit_price_cents": 1800,
      "subtotal_cents": 1800,
      "discount_cents": 211,
      "total_cents": 1589,
      "floor_cents": 700,
      "discounts": [
        {
          "rule_id": 2,
          "name": "Teapot and mug for $80",
          "amount_cents": 44
        },
        {
          "rule_id": 5,
          "name": "WELCOME10: $10 off $50",
          "amount_cents": 167
        }
      ]
    }
  ],
  "subtotal_cents": 11950,
  "discount_cents": 2450,
  "total_cents": 9500,
  "rules": [
    {
      "rule_id": 1,
      "name": "Tea: buy 2, get 1 free",
      "type": "buy_x_get_y",
      "priority": 20,
      "exclusive": false,
      "result": "applied",
      "reason": "applied",
      "amount_cents": 1250
    },
    {
      "rule_id": 2,
      "name": "Teapot and mug for $80",
      "type": "bundle",
      "priority": 15,
      "exclusive": false,
      "result": "applied",
      "reason": "1 bundle(s)",
      "amount_cents": 200
    },
    {
      "rule_id": 3,
      "name": "Cups by the case",
      "type": "tiered",
      "priority": 10,
      "exclusive": false,
      "result": "skipped",
      "reason": "no item in the cart matches this rule",
      "amount_cents": 0
    },
    {
      "rule_id": 4,
      "name": "Trade 5%",
      "type": "percent_off",
      "priority": 5,
      "exclusive": false,
      "result": "skipped",
      "reason": "the rule is for customer groups trade",
      "amount_cents": 0
    },
    {
      "rule_id": 5,
      "name": "WELCOME10: $10 off $50",
      "type": "order_amount_off",
      "priority": 0,
      "exclusive": false,
      "result": "applied",
      "reason": "applied",
      "amount_cents": 1000
    }
  ],
  "unknown_coupon_codes": []
}
```

## Limits today

- Tokens do not expire. A token works until `token:revoke` removes it.
- Reading needs no token. Anyone who knows an order ID can therefore read that order with `GET /api/orders/{id}`, and order IDs count up from 1, so they are easy to guess.
- There is no endpoint to remove a product. `PATCH /api/products/{sku}` changes 1.
- A cart-wide discount that a floor cuts on 1 line is not moved to the other lines.
- Prices have 1 currency, and taxes are not handled.
- It has been built and tested on Linux only.

## Licence

MIT Licence. See [LICENSE](LICENSE).
