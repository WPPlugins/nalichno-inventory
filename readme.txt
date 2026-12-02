=== Nalichno Inventory for WooCommerce ===
Tags: inventory, warehouse, woocommerce, locations
Requires at least: 6.5
Tested up to: 7.1
Requires PHP: 8.1
Requires Plugins: woocommerce
Stable tag: 1.1.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Local warehouse setup for WooCommerce, independent of shipping and cloud accounts.

== Description ==

Nalichno provides local database setup, permissions, an internationalized
admin interface, workbook location setup, manual opening stock,
receiving, allocation, bin transfers and movement history. Select existing
WooCommerce products and exact variations; the catalogue is not duplicated.
Reviewed XLSX opening allocations, native product quantities/bin views and
order picking lists are included. Explicitly enrolled products additionally use
local online availability, checkout holds, order reservations, confirmed picking,
staff-confirmed dispatch and inspected returns. Enrollment is never automatic.
Purchase orders and direct deliveries track expected and received units, with
explicit receipt confirmation and optional bin allocation. External warehouse
quantities remain separate from locally held inventory. Enrolled products
without local availability can be ordered for transfer from a verified public
external warehouse, with its lead time shown at checkout.

The daily workbench adds searchable, paginated inventory and order queues,
separate WooCommerce and warehouse states, confirmed bins and shortage review.
Optional native account connection remains a later milestone.

No remote services, telemetry, credentials or subscriptions are required.
The existing Izprati shipping plugin can remain independently installed.
WooCommerce 8.2+ and MySQL 8.0.16+ or MariaDB 10.6+ with InnoDB are required.
The default SQLite database in WordPress Playground cannot run the plugin.
Activate per site; network-wide activation is deliberately unsupported. XLSX
import requires the PHP ZipArchive and SimpleXML extensions.

== Source code ==

The plugin ZIP includes the editable PHP, JavaScript and CSS in `src/` and the
bootstrap files at its root. The plugin uses these assets directly, with no
JavaScript or CSS build step. To reproduce the ZIP from its source, run
`php scripts/build.php.txt` from the plugin directory with the PHP ZIP extension.
The `.txt` extension keeps the CLI build source readable and non-executable over HTTP.

== Installation ==

1. Back up your WordPress database and test on a staging site.
2. Install the ZIP with Plugins > Add New > Upload Plugin.
3. Activate WooCommerce, then Nalichno Inventory.
4. Open Налично.БГ > Locations to configure your warehouse.

Activation creates only site-prefixed Nalichno storage and administrator/shop
manager permissions. It does not change product quantities or existing orders.

== Frequently Asked Questions ==

= Is inventory processing active? =
Manual warehouse counts and allocation are active. Online availability and order
handling require explicit product enrollment after a reconciled cutover. Products
not enrolled retain standard WooCommerce stock behavior.

= How do I add stock? =
Create a purchase order for an expected delivery or use Receive delivery for
goods without a prior order. Enter verified quantities, review and confirm the
receipt, then allocate them to bins. Saving a draft does not change stock.

= Does creating a shipping label deduct stock? =
No. Staff must explicitly confirm dispatch in Nalichno. Shipping labels remain
the responsibility of your shipping plugin.

= What happens if I delete the plugin? =
Warehouse tables and data are retained. Include them in backups.

== Screenshots ==

1. Incoming stock and the standalone Nalichno warehouse menu, shown with sample data.
2. A purchase order and receiving workspace with sample products.
3. Inventory workbench with sample products, quantities and allocation status.

== Changelog ==

= 1.1.1 =
* Show suggested warehouse rooms, bins, and quantities for reserved items on the order screen and printable picking list. The recorded location appears after staff confirm the pick.

= 1.1.0 =
* Let customers order enrolled products for an external warehouse transfer when local sellable stock is zero.
* Show transfer lead time in the cart, checkout and order, and record the source for staff.
* Deduct verified external units atomically when an order is placed. Local stock, holds and picking stay separate.

= 1.0.4 - 2026-11-14 =
* Added a clear first-setup store registration choice with automatic delivery after consent; continuing without optional reporting remains available.

= 1.0.3 - 2026-11-13 =
* Corrected the optional installation reporting privacy link to the published Изпрати.БГ privacy policy.

= 1.0.2 - 2026-11-13 =
* Added optional, explicit-consent installation reporting to AccountPortal with durable retry, withdrawal and clone isolation. Local inventory continues to work without reporting or an account.

= 1.0.1 =
* Enqueue admin and picking assets and tighten validation of warehouse form input.
* Scope setup and dependency messages to the relevant screens.
* Document the bundled source and use WordPress.org translation delivery.

= 1.0.0 =
* Standalone Nalichno workspace, local purchase orders and receiving, stock allocation, reservations, dispatch and inspected returns.

= 0.3.0 =
* Reviewed XLSX opening allocations with atomic receipts, product/variation
  warehouse views and protected HPOS/traditional order picking lists.

= 0.2.0 =
* Room to Bin hierarchy preserving existing bins, structural history and
  configurable local bin caps.

= 0.1.0 =
* Local foundation, workbook location setup, manual stock allocation, transactional
  movement history, permissions and BG/EN administration.

== Optional installation reporting ==

Settings > Nalichno reporting provides an optional, unchecked installation-reporting choice. No report is sent before an administrator opts in. All local features remain available without reporting.

On the first Plugins/setup-screen visit, administrators can register and share store details or continue without reporting. No contact email is preselected. This choice is remembered per site, and a copied site must make a fresh choice. When enabled, the plugin sends the site URL, store name, an optional administrator-supplied contact email, software versions (plugin, WordPress, WooCommerce and PHP), locale, store country/currency, connection state, consent version/time, and event identifiers/times to https://account.tagontrack.app/api/v1/wordpress-installations. It reports after opt-in, on connection/version changes, and approximately daily when WordPress cron runs. No orders, products, credentials for shipping, passwords or customer records are included.

AccountPortal records an unverified site observation and may notify internal staff through n8n. Reporting does not create a login, subscription, marketing consent, or access to an existing customer account. Account creation is a separate explicit flow. Disabling stops observations, removes queued reports and the local contact email, and attempts a minimal withdrawal notice. A silent site cannot be confirmed as uninstalled. Existing observations are subject to the service privacy policy.

Service: https://account.tagontrack.app/
Privacy: https://izprati.bg/privacy-policy/
Terms: https://tagontrack.app/terms
