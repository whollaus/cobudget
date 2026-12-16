# CoBudget

**English** · [Deutsch](docs/readme.de.md) · [Français](docs/readme.fr.md) · [Español](docs/readme.es.md)

CoBudget combines a personal household budget with shared areas in Nextcloud.
You record income and expenses and, for shared payments, specify who paid and
how the amount is divided. Your personal overview includes your share; the shared
area shows the full payment and what members owe each other.

On phones and tablets, use the calculator beside the amount field to add up a payment as you enter it.

CoBudget does not connect to bank accounts. Its reports are based on the payments
you record.

[How payments and shares work](docs/concept.md).

## Features

- **Payments:** income, expenses, two-level categories and payment partners, labels and tags. Selected labels prioritize matching categories and payment partners.
  In payment and report filters, searching for a child shows its parent directly above the matching entries.
- Under **Settings → Areas and workspaces**, choose which areas appear in new
  payments. After **Without area**, the form shows the areas you used most
  often in the past six months first.
- **Planning:** recurring payments, budget goals, reports, comparisons and forecasts.
  Nextcloud books due repetitions in the background and CoBudget restores missing jobs at scheduler startup.
- **Shared areas** let you set each member’s percentage to two decimal places
  and settle outstanding balances. Record a repayment as an **Internal payment**
  to adjust the members’ balances without counting the expense twice.
- **Receipts and reminders:** store receipts in Nextcloud Files and manage independent
  or payment-linked reminders, including completion and an archive.
- **Notifications:** Nextcloud, a private CoBudget Talk chat and optional
  email, with separate choices for supported events. Reminders can also sync with
  a calendar; private calendar edits sync back to CoBudget.
- **[Payment imports](docs/payment-imports.md):** optionally import JSON payments manually with a preview or automatically from a Nextcloud folder.
- **Exports and backups:** print reports, export CSV, copy tables to a spreadsheet and create personal exports or administrator backups.
- **Workspaces and appearance:** separate data pools with workspaces, use desktop or mobile
  layouts and choose a light, dark or system appearance.
- **Interface languages:** English, German, French and Spanish.
- **Settings:** personal, area, budget goal and administration settings organized by topic, with a topic list on phones.
- **External API (Beta)** lets integrations use a single workspace with separate permissions for personal payments and each area. A Nextcloud administrator enables access for the instance before users can create keys in CoBudget Settings. [API setup and reference](docs/api.md)

[Features](FEATURES.md) explains the workflows and limits;
[report calculations](docs/reports.md) explains amounts, forecasts and exports.

## Screenshots

CoBudget 1.0 with fictional sample data. Select an image to enlarge.

<table>
<tr>
<td width="50%" align="center" valign="top">
<strong>Payments and personal shares</strong><br>
<a href="screenshots/screenshot-v1.0.0-payments.jpg"><img src="screenshots/screenshot-v1.0.0-payments.jpg" alt="Payments and personal shares" width="600"></a>
</td>
<td width="50%" align="center" valign="top">
<strong>Shared expenses and repayments</strong><br>
<a href="screenshots/screenshot-v1.0.0-shared.jpg"><img src="screenshots/screenshot-v1.0.0-shared.jpg" alt="Shared expenses and repayments" width="600"></a>
</td>
</tr>
<tr>
<td width="50%" align="center" valign="top">
<strong>Reports</strong><br>
<a href="screenshots/screenshot-v1.0.0-reports.jpg"><img src="screenshots/screenshot-v1.0.0-reports.jpg" alt="Reports" width="600"></a>
</td>
<td width="50%" align="center" valign="top">
<strong>Mobile payment entry</strong><br>
<a href="screenshots/screenshot-v1.0.0-mobile-payments.jpg"><img src="screenshots/screenshot-v1.0.0-mobile-payments.jpg" alt="Payments on mobile" width="180"></a>
<a href="screenshots/screenshot-v1.0.0-mobile-entry.jpg"><img src="screenshots/screenshot-v1.0.0-mobile-entry.jpg" alt="Mobile payment entry" width="180"></a>
</td>
</tr>
</table>

## Requirements

CoBudget requires **Nextcloud 34 or newer**.

Use the PHP version supported by your Nextcloud release (8.2 or newer for 34,
8.3 or newer for 35), a modern browser and working Nextcloud background jobs.
Talk, calendar synchronization and email are optional; email uses the address in
your Nextcloud account and requires configured outgoing mail on the server.

## Install or update

Install CoBudget through Nextcloud's Apps administration from the
[App Store](https://apps.nextcloud.com/apps/cobudget), or use `occ app:install cobudget`.
For manual installation:

1. Download the signed `cobudget.tar.gz` from [GitHub Releases](https://github.com/whollaus/cobudget/releases).
2. Extract it into Nextcloud's `apps/` or `custom_apps/` directory as `cobudget`.
3. Enable the app and complete any pending update.

GitHub's automatic source archives are not installable app packages. Back up your
data before updating. Configure system cron to run Nextcloud's `cron.php` every
five minutes as the web server user. See [Operating CoBudget](docs/operations.md)
for jobs, notifications and recovery.

CoBudget checks for updates once every 24 hours in open tabs. When
**CoBudget update available** appears at the top right, save your changes,
then expand the notice to see the new version and select **Reload now**. The
notice stays visible until you reload. Tabs opened before this feature was
installed need one manual reload to start checking for updates.

## What a backup contains

A **personal export** preserves your financial perspective and can be imported
only into an empty CoBudget user state. Shared amounts become independent personal
payments. An **administrator full backup** preserves all CoBudget financial data
and portable user settings; restoring it replaces the app's current data.

Open **Settings → Reset** to preview deleting your personal CoBudget data and
restoring the default settings.

**Back up receipt files with your Nextcloud Files backup.** CoBudget archives store receipt references. After moving a file or restoring an older archive or one from another instance, you may need to attach the receipt again. Keep a complete Nextcloud backup for server recovery.
CoBudget temporarily blocks app access during backup and
restore. If an operation is already running, retry once it has finished. Reload open
CoBudget tabs after a restore. See the
[recovery procedure](docs/operations.md#backup-and-recovery).

## Feedback and support

Open **Settings → About CoBudget** in Nextcloud for your current app version,
release notes, documentation, bug reporting and ways to support development.

Bug reports and test results help improve CoBudget. CoBudget is
primarily maintained by one person; please discuss code contributions first.
See [CONTRIBUTING.md](CONTRIBUTING.md), [GitHub Issues](https://github.com/whollaus/cobudget/issues)
and the [changelog](CHANGELOG.md). Report suspected vulnerabilities using
[SECURITY.md](SECURITY.md).

Support development through [GitHub Sponsors](https://github.com/sponsors/whollaus)
or [Stripe](https://donate.stripe.com/aFaeVdfARbPNe897bu5J600).

## Development

- [Development guide](docs/development.md): builds and local tests.
- [Architecture](docs/architecture.md): data, permissions, backups and migrations.
- [Design system](docs/design-system.md): UI conventions and verification.
- [Release process](RELEASING.md): packaging and signing.

## License

GNU Affero General Public License v3.0 or later. See [LICENSE](LICENSE).
