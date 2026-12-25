# Demo data management

The platform administrator can import, restore, delete and schedule a clearly marked demo dataset from **System → Demo Data Management**. It is designed for demos and training without risking genuine business records.

## What gets created

The default demo batch creates exactly **five records** in each applicable category, with valid relationships between them:

- Members and attendance
- Fee payments and ledger entries
- Vendors and expenses
- Training schedules, batches and batch members
- Enquiries
- Belt exam applications
- Pending admissions

Every demo row carries `isDemo = 1` and a unique `demoBatchId`, and belongs to the selected organisation. Demo batches and recent runs are recorded separately in `demo_data_batches` and `demo_data_runs`.

## Actions

| Action | Effect |
| --- | --- |
| **Import Demo Data** | Replaces the active demo batch with a fresh one. |
| **Restore Default Demo Data** | Recreates the default dataset immediately. |
| **Run Restoration Now** | Runs the same idempotent restoration used by the hourly scheduler. |
| **Delete Demo Data** | Deletes only rows marked as demo for the current organisation. |
| **Save Demo Settings** | Enables or disables automatic hourly restoration. |

Deletion is scoped to `isDemo = 1` and the active batch/organisation, and runs in a transaction in dependency-safe order (memberships before batches and members, expenses before vendors, linked records before parents). Genuine records, users, configuration and production data are never modified.

## Automatic hourly restoration

When enabled, a short-lived database lock prevents two runs from overlapping. The scheduler runs through:

- `php api/cron.php` from the hosting cron (recommended hourly).
- `GET/POST /api/cron/demo-restore` with the `X-Cron-Secret` header, CLI, or an authenticated administrator session.
- The manual **Run Restoration Now** button.

A scheduled run only recreates the demo batch when it is due, so running the cron more often than once per hour does not duplicate records. Results, timestamps, errors and the next scheduled run are shown in the status cards and recent-runs table.

> [!NOTE]
> Automatic restoration applies to organisations with an active demo batch and the setting enabled. If no demo batch exists, the scheduler skips the run rather than creating demo data unexpectedly.
