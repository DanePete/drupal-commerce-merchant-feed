# Commerce Merchant Feed

Publishes a Drupal Commerce catalog to Google Merchant Center and to ChatGPT
shopping: as feed files that Google and OpenAI fetch from a stable URL, and
through the Google Merchant API v1.

- Google Merchant Center XML (RSS 2.0 with the `g:` namespace), Google TSV and
  the OpenAI product feed (JSONL).
- Merchant API v1 push (`productInputs` insert and delete) with a service
  account key held by the Key module. Changed products are sent, unchanged
  ones are re-sent before Google's 30-day expiry, and products that leave the
  feed are deleted, but never more than a deletion limit per run, so a
  permission or pricing slip cannot empty Merchant Center. Saved products and
  Commerce Stock transactions are pushed on the next cron run.
- Prices come from Commerce's price resolvers for an anonymous customer, with
  the anonymous user as current user, in a request with an empty session. See
  "What the price guard cannot see" below for the cases this cannot cover.
- Built for big catalogs: feeds are generated in chunks by cron, the admin
  UI or Drush, in constant memory, and a feed file is replaced only when its
  run completes, and only if it does not leave out more products than the
  same deletion limit (Merchant Center removes products missing from a
  fetched file).
- A validation report lists every product left out or degraded, and why, with
  links to fix it, and shows Merchant Center's own verdict (approved, limited,
  disapproved, pending, with Google's issues) read back through the API.

For a full description, visit the
[project page](https://www.drupal.org/project/commerce_merchant_feed).

Submit bug reports and feature suggestions, or track changes, in the
[issue queue](https://www.drupal.org/project/issues/commerce_merchant_feed).


## Table of contents

- Requirements
- Compatibility
- Installation
- Configuration
- Usage
- Architecture
- API
- Troubleshooting
- FAQ
- Maintainers


## Requirements

- Drupal 11.3 or later, or Drupal 12, with PHP 8.3 or later and the
  `xmlwriter` and `openssl` extensions.
- [Commerce](https://www.drupal.org/project/commerce) 3.3 or later, or
  Commerce 4 (Product, Price and Store). Drupal 12 needs Commerce 4; until
  Commerce 4.0 is tagged, that means its development release.
- [Key](https://www.drupal.org/project/key), for the download token and the
  Merchant API service account key.
- [google/auth](https://github.com/googleapis/google-auth-library-php), for the
  service account token exchange (installed by Composer).

Optional:

- [Commerce Stock](https://www.drupal.org/project/commerce_stock), to report
  availability from stock levels.
- [Commerce Shipping](https://www.drupal.org/project/commerce_shipping), whose
  variation weight field maps to `shipping_weight`.
- Commerce Promotion, to publish promotions shown on product pages as sale
  prices (an option of the feed).
- A delivery promise module, to supply handling and transit times per
  variation through an event (see API). Nothing depends on one.


## Compatibility

- **Databases:** MySQL, MariaDB, PostgreSQL and SQLite. The module uses the
  database API only. Its tests run on SQLite and MariaDB; drupal.org CI adds
  PostgreSQL and SQLite to its default MySQL job.
- **Hosting:** nothing host-specific, and no environment variables. Feed files
  go to the public or private file system, or any other stream wrapper. On
  remote wrappers (S3 and the like) the file is assembled in `temporary://`
  and copied once at the end, as appending to an object rewrites it; that
  final copy is not atomic. A feed
  that only pushes to the Merchant API writes no files, so it also works where
  the file system is read-only. Cron or Drush runs the queue.
- **Themes:** the admin screens use core forms, tables and lists and are
  tested in Claro, Default Admin and Olivero, and right to left. Nothing is
  rendered on the storefront.
- **Languages, currencies and countries:** a feed is one store, one content
  language and one target country. A new feed starts with the site's default
  language and the default store's country and currency, so there are no
  English or US defaults to undo. A multilingual catalog gets one feed per
  language: each sends that translation, with links to the translated page.
  Any currency Commerce knows works, at that currency's precision (no decimals
  for yen; dinar's three in the API, two in files, which is all Google takes
  there); prices are never converted. Google's rules for
  the target country are applied as data, not code: prices include VAT or GST
  everywhere except the United States and Canada (the status report warns when
  the store does not enter prices with tax), and prices should be in the
  country's own currency (the status report warns otherwise, using CLDR's
  country data). Every interface string is translatable, and the report stores
  issue messages untranslated so each reader sees them in their own language.
- **Scale:** one feed with the defaults works for a small catalog; large ones
  are processed in batches by the queue, the Batch API or Drush, in constant
  memory (see the FAQ).


## Installation

```
composer require drupal/commerce_merchant_feed
drush en commerce_merchant_feed
```

See [Installing Drupal modules](https://www.drupal.org/docs/extending-drupal/installing-drupal-modules).

Configure a private file system (`$settings['file_private_path']`) if your
feeds will be token-protected: files in the public file system can be fetched
directly, around the token.


## Configuration

Go to **Commerce » Configuration » Merchant feeds**
(`/admin/commerce/config/merchant-feeds`) and add a feed. One feed covers one
store, one content language and one target country.

- **Feed:** the store, product types (none ticked means all), content language,
  target country, currency and the **site URL** (with the subdirectory, if
  Drupal is installed in one). Links and image URLs are built on the site
  URL, because cron and Drush do not know the public host name.
- **Feed files:** the formats, where the files are stored, an optional
  download token (a Key of type "Authentication"), how often cron regenerates
  them, the batch size and an image style.
- **Attributes:** where each Google attribute comes from: a variation or
  product field, a fixed value, or a computed source. Link, price,
  availability and handling times are always computed. Taxonomy references
  used for `google_product_category` and `product_type` are written as
  `Parent > Child` paths. Media references and image, file and link fields can
  feed image attributes.
- **Price:** whether a higher list price is published as the regular price
  (off by default: only if it is a price you actually charged; in the EU an
  announced reduction must refer to the lowest price of the previous 30 days),
  whether promotions shown on product pages are published as the sale price
  (with Commerce Promotion), and the price probe diagnostic (below).
- **Availability:** always in stock, a variation field (boolean, number, list
  or text, with a value map), or Commerce Stock when it is installed (the
  default then).
- **Brand:** a brand field when the form finds one, else the store's name,
  which is what Google expects for products a shop makes itself. Commerce
  product attributes named like color, size, material or pattern are mapped to
  those attributes, which Google uses to tell variants apart.
- **Shipping:** default handling and transit business days, and an optional
  shipping rate sent with every item (the only way Google accepts per-item
  transit times).
- **Merchant API:** the Merchant Center account ID, the API data source ID and
  the service account key (a Key of type "Google service account (Merchant
  API)"). **Check connection** reads the data source to confirm the settings.
  **Also push products soon after they are saved** (on by default) sends a
  saved variation or product, and a Commerce Stock transaction, on the next
  cron run. **Send unchanged products again after** (20 days by default, at
  most 29) keeps products from expiring: Google removes products not sent for
  30 days. The **deletion limit** (10 % of pushed products, and always at
  least 3) stops a push that would delete more, and says why; an admin can
  then push again allowing it. Deletions by the push on save count against
  the same limit until the next full push succeeds.
- **Deletion limit:** the limit also guards feed files, whether or not the
  API is used, so it has a section of its own: generated files that would
  leave out more products than the files published last are not published
  (Drush `generate --allow-mass-delete`, or the option on the Generate form,
  publishes them anyway).

Permissions:

- *Administer merchant feeds* (restricted): configure feeds, preview any feed
  file, start runs and purges.
- *View merchant feed reports*: read the validation reports.

### Google Merchant Center

For files: in Merchant Center add a data source with a scheduled fetch from
`https://YOUR-SITE/merchant-feed/FEED_ID/google.xml` (or `google.tsv`). For a
token-protected feed, enter any username and the token as the password:
Merchant Center sends them with HTTP Basic authentication, which keeps the
token out of URLs. A `?token=TOKEN` query string also works, but URLs end up
in web server, CDN and proxy access logs. If the site uses core's Basic Auth
module, each fetch also counts as a failed Drupal login for the fetcher's
address, so prefer the query string or a Bearer header there.

Large catalogs: Google accepts files up to 4 GB uncompressed and also
gzip-compressed responses; let the web server compress `google.xml` (for
example nginx `gzip_types application/xml`).

`native_commerce` (checkout eligibility) is the flag of Google's agentic
checkout, documented in its
[Universal Commerce Protocol guide](https://developers.google.com/merchant/ucp/guides/overview/merchant-center)
rather than the product data specification; it matters only to merchants
admitted to that program (United States, Canada and Australia).

For the Merchant API:

1. In Google Cloud, create a service account in a project with the Merchant
   API enabled, and download its JSON key.
2. In Merchant Center, add the service account's email address as a user with
   Admin access, and create an API data source. Note its ID.
3. In Drupal, add a Key of type "Google service account (Merchant API)" with
   the JSON as its value (prefer a file or environment key provider over the
   configuration provider), and fill in the feed's Merchant API settings.
4. Register the Cloud project with the account once, as Google requires:
   `drush commerce-merchant-feed:register-gcp FEED_ID you@example.test`
   (a person's address; Google refuses service accounts here).

### ChatGPT

In OpenAI's Business Hub, choose a hosted URL and enter
`https://YOUR-SITE/merchant-feed/FEED_ID/openai.jsonl`. The OpenAI format uses
OpenAI's own field names (`item_id`, `url`, `image_url`, `seller_name`,
`target_countries`...). A Google feed is not a drop-in replacement for it.


## Usage

- **Generate now**, **Validate**, **Push now**, **Read Google status** and
  **Delete from Merchant Center** are operations on the feed list. They run
  as batches with a progress bar; if Google asks the module to slow down, the
  run continues in the background on cron.
- Cron starts a generation, a push and a status read whenever the feed's
  interval has passed since the last run of each ended. The queue worker then
  works through the run one chunk at a time, within cron's time budget. When
  cron runs at the end of a logged-in visitor's request (automated cron), the
  worker waits for the next cron run instead: see the price guard below.
- One variation that cannot be built (a price service timing out, a
  subscriber throwing) is left out of that run with `build_failed` or
  `price_unavailable` and logged once; the run, the file and cron carry on.
  Through the API the product stays in Merchant Center. A file cannot keep
  it: it is missing from that file, and Merchant Center removes it at the
  next fetch, unless so many are left out that the deletion limit keeps the
  last files published.
- The **Report** tab shows the latest runs and every issue, filterable by
  outcome and by issue code, with links to the products.
- The status report has one entry per enabled feed, flagging broken settings,
  failed or stale runs, refused, disapproved and left-out products.

Drush:

| Command | Purpose |
|---|---|
| `commerce-merchant-feed:list` | Feeds and their latest runs (`--format=json` for scripts) |
| `commerce-merchant-feed:generate FEED` (`--all`, `--allow-mass-delete`) | Write the files now; `--allow-mass-delete` publishes files that leave out more products than the deletion limit |
| `commerce-merchant-feed:validate FEED` (`--fail-on=error\|warning\|none`, `--limit`) | Build and check everything, write nothing; exits non-zero for CI |
| `commerce-merchant-feed:push FEED` (`--all`, `--force`, `--allow-mass-delete`) | Send changes now; `--force` sends unchanged items again; `--allow-mass-delete` deletes beyond the deletion limit |
| `commerce-merchant-feed:google-status FEED` (`--limit`) | Read Merchant Center's verdict and list disapproved and limited products |
| `commerce-merchant-feed:purge FEED` | Delete everything the feed pushed |
| `commerce-merchant-feed:check-connection FEED` | Read the data source |
| `commerce-merchant-feed:register-gcp FEED EMAIL` | One-time Google Cloud registration |


## Architecture

**Items.** `ItemBuilder` turns a product variation into a `FeedItem` holding
Google attribute values, running as the anonymous user throughout: product
and variation access, availability and price are what an anonymous visitor
(and Google's crawler) sees on the landing page, so a variation an access
module hides from anonymous visitors is left out. Values come from the
configured sources through `ValueExtractor`; two events let other modules add
shipping times and alter or exclude items; then `ItemValidator` holds every
value to the limits of Google's product data specification (shortening titles
and descriptions, dropping invalid GTINs, URLs and keywords with a warning,
refusing items that lack a required value). An item with any error is left
out, and every issue is stored for the report.

**Prices and the guard.** `FeedPriceResolver` resolves the price through the
Commerce price resolver chain with an anonymous customer in the Context *and*
the anonymous user as the current user (by account switching), while
`ItemBuilder` puts a clean request on the request stack: an empty session, no
cookies, a neutral client address. So a resolver that wrongly reads the
current user, the session or a cookie cannot see a staff member's or a
dealer's price while an admin presses "Generate now". On Commerce 4 the
Context comes from `commerce_store.current_context`, as on the storefront, so
`ContextCreateEvent` subscribers add their data. Prices are rounded to the
currency, never converted, and must be positive. They are set once on the
item and cannot be changed by the item alter event; to change feed prices,
write a price resolver, which sees the feed ID in the Context. A resolver that
throws leaves the item out with `price_unavailable` for that run.

The optional probe resolves each price again while a synthetic logged-in
account is the current user and warns (`price_reads_current_user`) when the
price changes. The anonymous price is still the one published: the switch
already makes it right. The probe only tells you a resolver reads the current
user instead of the Context, which is worth fixing.

**What the price guard cannot see.** State a resolver keeps from earlier in
the same PHP process: a per-request cache keyed by product only (common in
resolvers that call an ERP per SKU), or a user captured in a service
constructor. If a logged-in dealer's page filled that cache, a feed built
later in the same process gets the dealer's price, and nothing in the price
says so. Also invisible: a resolver keyed on the main request's session
through the `session` service rather than the request stack, or on geolocation
data outside the request. And on a site with several stores, a resolver that
reads the store from the `commerce_store.current_store` service instead of
the Context gets the store of the request (usually the default store), not
the feed's, so a feed for another store publishes that store's price. The
rules for resolver authors: key any cache by the Context's customer (or skip
it when the Context carries `commerce_merchant_feed`), and read the customer
and the store from the Context. The module
reduces the exposure: the queue worker never builds items in a logged-in
visitor's request. On B2B stores with caching resolvers, also set the feed's
interval to manual and run `drush commerce-merchant-feed:generate --all` and
`push --all` from the system crontab, each in its own process.

**Runs.** `FeedRunner` runs five pipelines in chunks: generate, validate and
push walk variation IDs in ascending order, a batch at a time; purge walks the
stored sync rows, and status pages through Google's product list to read its
verdicts back. Only a cursor and counters stay in key-value storage between
chunks. The same chunk processor serves the queue (one item per run,
re-queued after each chunk), the Batch API and Drush, and memory stays flat
across a run (measured: see the scale test). A lock serializes chunks of one
feed and pipeline; starting a run supersedes any earlier one, whose chunks
then stop.

**Atomic files.** Generation writes each format to a hidden
`.FILE.RUN.part` file in the feed's directory, appends chunk by chunk, writes
the footer when the run completes, and renames it over the published file.
Within one local directory the rename is atomic, so a reader gets the old
complete file or the new one, never a partial one. An aborted run deletes its
temporary files and leaves the published file alone. So does a run whose
files would leave out more items than the deletion limit allows, compared
with the files published last: Merchant Center deletes products missing from
a fetched file, so an outage or a permission slip must not publish an empty
feed. The run is recorded as failed with the most frequent reasons.

Every value is cleaned of control characters and invalid UTF-8 on the way
out, including attributes added by subscribers and the channel title, since
one such byte would make Google reject the whole XML file. Prices are
written with at most two decimals, as Google takes them.

**Serving.** `/merchant-feed/{feed}/{file}` streams the last published file
with its Content-Type, `Last-Modified` (and 304 answers),
`X-Robots-Tag: noindex, nofollow` and `Cache-Control: no-cache` (private for
token feeds). The route is `no_cache` and the access result for tokens has
max-age 0, so neither the file nor a refusal is ever stored by the internal
page cache, which ignores max-age.
Wrong tokens are flood-limited per address.

**Merchant API.** `MerchantApiClient` builds every URL from Google's fixed host
and validated IDs, so nothing in configuration can redirect a request. Writes
go through the products batch endpoint (multipart/mixed, at most 100 calls per
request, as Google recommends); calls failing with 408, 429 or a 5xx are
retried with exponential backoff and jitter, honoring `Retry-After` and
`google.rpc.RetryInfo`, within a total wait budget; after that, or at once when
Google asks for a longer wait than the budget allows, the chunk is handed back
to the queue with Google's delay (`DelayedRequeueException`) and nothing is
lost. An exhausted daily quota waits until it resets at 12:00 UTC.
`AccessTokenProvider` exchanges the service account key for a token with
google/auth (whose token endpoint is fixed, never read from the key) and keeps
tokens in memory only. Only `service_account` keys are accepted: other
Google credential types can make a client call URLs named in the key itself.

**Sync state.** `commerce_merchant_feed_sync` holds, per feed and variation,
the productInput name, data source, a SHA-256 of the last accepted payload,
when it was sent and the last run that found it eligible. Unchanged payloads
are skipped until they are due a refresh (`PushPolicy`: the refresh age less
up to a week by variation ID, so a catalog pushed in one day is refreshed
over several days). After the items phase, a sweep deletes every row the run
did not see (unpublished, deleted, filtered out or now invalid) from Merchant
Center, unless that exceeds the deletion limit: then the run stops as failed,
names the most frequent reasons, and the status report shows an error. Items
that could not be built this time (`build_failed`, `price_unavailable`) count
as seen, so an outage never deletes products. Products whose offer ID, feed
label or language changed are deleted under the old name, and products of a
feed moved to another data source are deleted from the old one once the new
one has them; a failed delete is kept in `commerce_merchant_feed_orphan` and
retried by later pushes.

**One variation per item ID.** Google trims item IDs and collapses runs of
spaces in them, so SKUs that differ only in spacing are one product there.
Runs walk variation IDs in ascending order and record each item ID in
`commerce_merchant_feed_offer` as it is claimed, so the lowest variation keeps
it on every run; each later one is left out of the files and the push with
`duplicate_id`, and the report links to the variation that has the ID. The
change sync applies the same rule. As a backstop, a push never deletes an
offer that another variation it pushed still holds.

**Status pull.** The status pipeline pages through `accounts.products.list`
(1,000 per page), keeps products of the feed's data source, language and
label, matches each to its sync row by product input name, and stores a
status (disapproved if any issue disapproves, limited if any demotes, pending
while no country has approved it, else approved), Google's issues and
Google's expiry date. Pushed products the list no longer contains, and that were
sent before the read started, are marked "no longer listed", and the next push
sends them again. The status report
warns about products that expire within a week. Nothing is written to
Merchant Center.

**Change sync.** Saving a variation or product writes a mark per feed that
pushes on save (`commerce_merchant_feed_dirty`, written with a merge so
concurrent saves never lose one) and, at most once per feed, a queue item.
The save itself never talks to Google; `ChangeTracker`, the only service the
save hooks build, holds no HTTP client. On cron, `ChangeSync` takes the push
lock, sends what changed, deletes what is no longer eligible (within the same
deletion limit, counted across every batch since the last successful full
push), and clears only marks that were not renewed meanwhile.
Commerce Stock transactions do not save the variation; the module subscribes
to Commerce Stock's `commerce_stock_local.stock_transaction.insert` event by
name and marks the variation, so a sell-out reaches Google on the next cron
run. Other stock systems can call `ChangeTracker::markChanged()`.

**Storage.** Config entity `commerce_merchant_feed` (store by UUID, so config
deploys across environments); tables `commerce_merchant_feed_issue`,
`commerce_merchant_feed_sync`, `commerce_merchant_feed_orphan`,
`commerce_merchant_feed_dirty` and `commerce_merchant_feed_offer`; key-value
collections for run state and summaries; one queue. Deleting a feed removes
its files and stored state (but not products already in Merchant Center: use
the purge first). Deleting the last product type a feed covers, or the field
its availability comes from, or uninstalling the module it comes from
(Commerce Stock), disables the feed (and logs why) rather than let it publish
every product type, call every product in stock or delete the feed.
Uninstalling removes everything.


## API

Events (subscribe with the string names to avoid depending on this module):

- `commerce_merchant_feed.shipping_times` (`ShippingTimesEvent`): set handling
  and transit business days per variation. The event knows the availability,
  so a promise module can add backorder lead time.
- `commerce_merchant_feed.item_alter` (`FeedItemEvent`): change attributes, add
  attributes the module does not know (written to XML and sent as custom
  attributes), or exclude the item with a reason for the report.

Plugins:

- Feed formats (`#[MerchantFeedFormat]`, `FeedFormatInterface`): stateless
  header, item and footer serializers.
- Availability sources (`#[AvailabilitySource]`,
  `AvailabilitySourceInterface`), with a `requires` list of modules.

Services: `commerce_merchant_feed.runner` (start, enqueue, run now),
`commerce_merchant_feed.change_tracker` (mark variations for an early push,
for importers that write without saving entities),
`commerce_merchant_feed.item_builder`, `commerce_merchant_feed.price_resolver`,
`commerce_merchant_feed.api_client`. See `commerce_merchant_feed.api.php`.


## Troubleshooting

- **Links or images point at `http://default`:** set the feed's site URL.
- **Every product is left out with `access_denied`:** anonymous users need the
  "View products" permission; Google's crawler is anonymous.
- **`price_reads_current_user` warning:** a price resolver reads the current
  user instead of the Context's customer. The anonymous price was published;
  fix the resolver (use `$context->getCustomer()`).
- **`price_unavailable` or `build_failed`:** a price resolver, availability
  source or subscriber threw for that variation; the site log names the
  exception class. The product stays in Merchant Center meanwhile.
- **A generation stopped with "Refused to publish":** the new files would
  leave out more products than the deletion limit allows, compared with the
  files published last; the old files are still served. The report shows
  why. Fix the cause, or generate again allowing it (Drush
  `--allow-mass-delete`).
- **A feed was disabled by itself:** the last product type it covered, or
  its availability field or module, was removed; the site log says which.
  Check its settings and enable it again.
- **A push stopped with "Refused to delete":** more products left the feed
  than the deletion limit allows. The report shows why (often
  `access_denied` after a permission change). Fix the cause, or push again
  with "Allow deleting more products" (Drush `--allow-mass-delete`).
- **Products expire or are "no longer listed":** pushes must run at least
  every few days; check that cron runs and the feed's interval is not manual.
- **Feed price higher than the product page:** a promotion lowers the page
  price; tick "Apply promotions" in the feed's price settings.
- **`duplicate_id`:** two variations have the same item ID once spaces are
  trimmed and collapsed (often SKUs typed with a double space). Only the
  lower variation ID is sent; give the other its own SKU.
- **`price_currency`:** the variation is priced in another currency than the
  feed's. Use one feed per currency.
- **Merchant API 401/403:** the service account is not a Merchant Center user,
  or the Cloud project is not registered (`register-gcp`).
- **Data source refuses products:** an API data source with a fixed feed label
  and language accepts only that combination; match the feed label.
- **Feeds not regenerating:** cron must run; check the status report.


## FAQ

**Does it publish logged-in or B2B prices?** It publishes the price an
anonymous customer gets, resolved as the anonymous user in a clean request,
which keeps out prices that depend on the logged-in user, the session or a
cookie. It cannot see prices a resolver remembers from earlier in the same
process; see "What the price guard cannot see".

**Does it add VAT?** No. Google expects tax-inclusive prices outside the US
and Canada; the status report warns when the store does not enter prices with
tax included.

**Why does the TSV have only some columns?** Columns are fixed from the feed's
configuration, so all chunks of a run agree. Attributes added only by event
subscribers appear in the XML feed and the API, not in the TSV, and not in the
OpenAI JSONL feed, whose fields are OpenAI's own.

**How large can a catalog be?** Generation runs in constant memory (a scale
test asserts it). Measured in ddev on a laptop with MariaDB, under load from
other test runs: 20,000 variations written to all three formats in 77
seconds (3.9 ms per variation, price probe on), at most 0.72 seconds per
batch of 100 at the 95th percentile, with 0.02 MB of memory growth from the
first batch to the last. Google accepts feed files up to 4 GB.

**Can I push and serve files at the same time?** The pipelines are
independent, but do not send the same products to one Merchant Center account
both as a file and through the API with the same feed label and language:
each data source would claim the same offers. Use the files for ChatGPT and
the API for Google, or give the two different feed labels.

**What happens to products that leave the feed?** In a file feed they are
simply absent, and Merchant Center removes products missing from the latest
fetch; more than the deletion limit at once keeps the last files published.
Through the API, the sweep at the end of each push deletes them, up to the
deletion limit.

**Do unchanged products stay in Merchant Center?** Yes: Google expires
products not sent for 30 days, so pushes re-send each unchanged product after
the refresh age (20 days by default). Keep pushes running at least daily.


## Maintainers

- Dane Petersen - [deadnorth](https://www.drupal.org/u/deadnorth)
