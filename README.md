<p align="center">
  <img src="public/assets/img/mooncrater-icon-v2.png" alt="MoonCrater logo" width="220">
</p>

<h1 align="center">MoonCrater</h1>

<p align="center">
  <strong>Infrastructure Control Plane Patching</strong><br>
  A PHP and PostgreSQL portal for correlating Linux inventories from External, Red Hat Satellite,
  and Zabbix.
</p>

<p align="center">
  <a href="https://www.gnu.org/licenses/agpl-3.0.html"><img src="https://img.shields.io/badge/License-AGPL_v3_or_later-blue.svg" alt="License: AGPL v3 or later"></a>
  <img src="https://img.shields.io/badge/PHP-8%2B-777BB4.svg" alt="PHP 8+">
  <img src="https://img.shields.io/badge/PostgreSQL-16%2B-4169E1.svg" alt="PostgreSQL 16+">
</p>

<p align="center">
  English · <a href="docs/README.it.md">Italiano</a>
</p>

MoonCrater provides a unified operational view of Linux patching inventories. It highlights
missing and unhealthy hosts, tracks RHEL migration progress over time, keeps Satellite and Capsule
infrastructure visible, and supports migration planning notes without replacing the source systems.

Current application version: **1.56**.

## Features

- Unified External and Red Hat Satellite inventory.
- Host states: `active`, `unhealthy`, `missing`, and `excluded`.
- Dedicated management for Satellite and Capsule infrastructure hosts.
- Guided **Satellite Server Onboarding** with live Hammer prechecks and simulation. Register up to 100 hosts per request in batches of 20, with up to five hosts running concurrently.
- Choose a Satellite activation key and see its Content View, lifecycle environment, and assigned collections, or use the automatic key and enter a custom Host Collection.
- **Onboarding History** includes per-host consoles, Quiet mode, completion totals, and recovery of interrupted Host Collection assignments.
- **Satellite Host Collections** displays monitored memberships, member check-in status, and filtered exports.
- **DNS Anomalies** tracks precheck findings per IP and exports PTR evidence as CSV. Approve an SSH IP and canonical name in the precheck when DNS is inconsistent.
- **Satellite Inventory Management** supports scheduled or on-demand daily CSV generation and import, live inventory comparison, and selective synchronization. The dashboard shows timestamped Satellite and MoonCrater counts.
- **Satellite Server Cleaning** for live-verified removal of stale hosts, with automatic local reconciliation and a persistent removal log.
- Configurable Satellite and multiple Capsule roles in Settings, collapsible infrastructure cards, and improved health and anomaly counters.
- RHEL 7, 8, 9, and 10 inventory and kernel statistics.
- Historical Satellite imports with migration charts and per-release differences.
- Dedicated External/Satellite Diff Inventory View grouped by Linux family and release.
- RHEL anomaly verification report with email copy, CSV, and styled Excel-compatible export.
- Zabbix inventory and migration progress.
- Patching notes and planned migration dates.
- Administrator and read-only user roles.
- Configurable customer name and logo.
- CSRF protection, hardened sessions, authorization checks, and audit events.

## Project layout

Apache must expose only the `public/` directory.

```text
app/          Application bootstrap, configuration, security, and domain code
bin/          CLI migration, administration, and import commands
docs/         Architecture, installation, and translated documentation
migrations/   Ordered PostgreSQL migrations
public/       PHP web endpoints and static assets — the Apache DocumentRoot
setup/        Installer, preflight checks, and Apache examples
tests/        Static security and domain tests
var/          Local runtime data, ignored by Git
```

See [Architecture](docs/ARCHITECTURE.md) for more detail.

## Requirements

- Apache HTTP Server
- PHP 8 or later with PDO PostgreSQL support
- PostgreSQL
- `psql` for installation checks
- HTTPS for production deployments

No container runtime is required.

## Installation

### RPM on RHEL 10.3

For a fresh installation, obtain `mooncrater-1.56-1.el10.noarch.rpm` and its SHA-256 checksum from the
[MoonCrater 1.56 release](https://github.com/markhawks/MoonCrater/releases/tag/v1.56) or build them locally.
With the RHEL package repositories enabled, run:

```bash
sha256sum -c mooncrater-1.56-1.el10.noarch.rpm.sha256
sudo dnf install ./mooncrater-1.56-1.el10.noarch.rpm
sudo mooncrater-setup
```

The setup command prompts for the database and administrator passwords and configures the portal
under `/opt/mooncrater`. The RPM is unsigned. Use the existing updater for installations managed by
the Git-based installer. See the [RHEL installation guide](setup/rhel10/README.md) for details.

Clone the repository and run the installer as root:

```bash
git clone https://github.com/markhawks/MoonCrater.git
cd MoonCrater
sudo ./setup/install.sh
```

The default installation path is `/opt/mooncrater`. It can be changed with
`MOONCRATER_INSTALL_DIR`.

Create a PostgreSQL database owned by a dedicated application user. Configure the variables shown
in `.env.example`, then run:

```bash
php bin/migrate.php
php bin/create-admin.php admin
./setup/check.sh
```

Install and adapt `setup/apache/mooncrater.conf.example`, validate the Apache configuration, and
reload the service:

```bash
apachectl configtest
sudo systemctl reload httpd
```

For the complete procedure, see [Installation](docs/INSTALL.md).
For Hammer, registration, cleaning, daily export and CSV import, see the
[Satellite installation and configuration how-to](docs/SATELLITE_SETUP.md).

On a RHEL 10 host installed with the dedicated installer, update from the original Git clone. The
updater backs up PostgreSQL and preserves users, application data and credentials:

```bash
git pull --ff-only origin main
sudo ./setup/rhel10/update.sh
```

## Configuration

Required environment variables:

| Variable | Description |
|---|---|
| `DB_USER` | Dedicated PostgreSQL user |
| `DB_PASS` | PostgreSQL password |

Optional variables:

| Variable | Default |
|---|---|
| `DB_HOST` | `localhost` |
| `DB_PORT` | `5432` |
| `DB_NAME` | `patching` |
| `APP_TIMEZONE` | `Europe/Rome` |
| `APP_NAME` | `MoonCrater` |
| `APP_SUBTITLE` | `Infrastructure Control Plane Patching` |
| `CUSTOMER_NAME` | `Acme Corporation` |
| `CUSTOMER_LOGO` | `assets/img/customer-default.svg` |

Never commit real credentials, customer inventories, database dumps, or production configuration.

## Database migrations

`bin/migrate.php` applies migrations in filename order and records their SHA-256 checksums in
`schema_migrations`. Migration `000_initial_schema.sql` supports installation on an empty database.

Run migrations with a database account that owns the MoonCrater schema:

```bash
php bin/migrate.php
```

Do not edit a migration after it has been published. Add a new numbered migration instead.

## Satellite inventory rules

The current Satellite CSV represents the current source state:

- an `excluded` host remains excluded;
- a present host with a check-in no older than 30 days becomes `active`;
- a present host with an old, missing, or invalid check-in becomes `unhealthy`;
- a previously known host absent from the new CSV becomes `missing`;
- hosts assigned the `satellite` or `capsule` role are preserved by normal reconciliation.

Administrators can import finalized exports from Satellite or upload a CSV in **Satellite Inventory Management**. CLI usage is also available:

```bash
php public/import_satellite.php /path/to/satellite-inventory.csv
```

External CSV files can also be imported from **Satellite Inventory Management** or CLI. Existing `excluded` and
`decommissioned` states are preserved, and hosts absent from a new External file are left unchanged:

```bash
php public/import_external.php /path/to/external.csv
```

Older finalized exports selected in **Satellite Inventory Management** are imported as historical
snapshots. The Migration Trends page also accepts historical CSV uploads. Historical imports
create snapshots without altering the current operational inventory.

Snapshot dates can be inferred from filenames containing `DDMMYYYY`, `YYYY-MM-DD`, or `YYYYMMDD`.
The chart positions points proportionally along the real time axis. The page also supports folder
upload and an inventory-safe history reset. To rebuild history from a directory already stored on
the server, run:

```bash
sudo php bin/import-satellite-history-dir.php /path/to/satellite-exports
```

For unattended operation, Satellite can send timestamped exports by SCP to
`satellite-import-csv/`. MoonCrater checks the inbox every five minutes, imports all new files in
timestamp order, uses the newest one for the current inventory, and uses older files for Migration
Trends. See [Automatic Satellite feed](setup/satellite/README.md) for SSH-key setup, the export
script, scheduling, logs, and manual execution.

The RHEL 10 installer and updater automatically create the dedicated `mooncrater-import` account,
its home and protected `.ssh` directory, the writable inbox, and the systemd timer. The separate
Satellite installer generates the source key; only that public key must then be authorized on
MoonCrater with `configure-satellite-ingest.sh`.

## Diff Inventory View

The dashboard links to a read-only comparison page that loads the newest timestamped CSV from
`external-import-csv/` and `satellite-import-csv/`. It correlates normalized hostnames and groups the
result into Red Hat Enterprise Linux, Oracle Linux, SUSE Linux, Ubuntu, CentOS, Retired, and Unknown
sections. Each section shows separate External and Satellite totals, release counters, sortable source
hostname/OS columns, and fluorescent-yellow rows for Satellite check-ins older than 30 days relative
to the Satellite snapshot date.

Source CSV files remain local and are excluded from Git. If an External export has no Scan Date
column, the view uses the extraction date encoded in its filename. The RHEL 10 updater preserves
both CSV inbox directories.

## Zabbix import

The Zabbix import is intentionally CLI-only:

```bash
php bin/import_zabbix.php /path/to/zabbix-hosts.csv
```

## Backups

The dashboard backup action creates timestamped snapshot tables inside the same PostgreSQL
database. These snapshots are convenient for short-term operational recovery, but they are not a
complete backup. Use `pg_dump` and store copies on a separate system for disaster recovery.

## Development and verification

Run the complete preflight suite from the repository root:

```bash
./setup/check.sh
```

It validates PHP syntax, required extensions, security invariants, domain helpers, and the expected
public web surface.

See [Contributing](CONTRIBUTING.md) before submitting a change. Security issues should follow the
[Security Policy](SECURITY.md).

## License

Copyright © 2026 MoonCrater contributors.

MoonCrater is licensed under the **GNU Affero General Public License, version 3 or later**
(`AGPL-3.0-or-later`). Modified versions distributed or made available to users over a network must
comply with the license's copyleft and corresponding-source requirements. See [LICENSE](LICENSE) and
[NOTICE](NOTICE) for the complete terms and notice.
