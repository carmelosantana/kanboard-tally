# Tally

Review recurring costs in Kanboard and decide which ones to keep. Tally stores your entries locally. It makes no bank connections, merchant requests or currency lookups.

## Install

Extract the Tally folder into `plugins/Tally` on Kanboard 1.2.47 or later with PHP 8.4 or later. Open Kanboard to install the SQLite, MariaDB or PostgreSQL tables. Open **Tally** from the account menu. Optional Harbor 2.8 adds the launcher and Switchboard 1.4 offers palette search.

## Review a renewal

1. Open **Add a recurring cost**. Enter the price per billing cycle and the next renewal date. For a free trial, use the price and date of the first paid charge.
2. Enter the number of calendar days of notice required. A May 20 charge with seven days of notice has a May 13 cancellation deadline. Zero days puts the deadline on May 20. Verify the provider's exact cutoff.
3. Find the next charge at the top of the list. When another cost has an earlier upcoming cancellation deadline, follow the link above the list. A dot and bold text mark deadlines within a week or already passed.
4. Tap **Keep** to move the next renewal forward. Tapped by mistake? **Undo** appears on the row right after and restores the previous date and billing day. **Cancel** removes the cost from estimates and reminders in Tally. **Contact the provider yourself to stop charges.** Restore or permanently delete stopped costs under **Cancelled**.

Tally keeps overdue rows until you decide. Keep advances at least one cycle, skipping dates through today. A January 31 bill goes to the last day of February and back to March 31. Changing the date or cycle sets a new billing day, so use **Undo** rather than editing the date back. Dates follow your Kanboard time zone with the instance zone as fallback and display in the instance date format.

## Optional review task

Open **Decide before it renews**, select an active project and choose **Create task**. The May 20 example gives you a task due May 12 at local noon. Requested on May 12 after noon, the task is due at the end of that day instead. Once the review day has passed, decide directly in Tally. You must have the standard member or manager role and permission to add tasks in the project's first column.

The task is assigned to you. Project participants can see the title “Review a renewal in Tally”, reference, assignee and due date. The cost name, amount and currency stay in your private list. Use the task number to match the reminder to the current renewal. Native Kanboard notifications and automations apply.

One request is possible per cost and renewal date. A task stays independent after creation. Close it or change its due date in Kanboard, including after edits or a cancellation. Deleting a project or task removes the link without deleting the cost. Tally finds the task by its random reference, so an automatic action that moves it on creation keeps the link. A moved or restricted task is linked only while you belong to its active project.

Tally saves the request before Kanboard creates the task, so notifications, webhooks and automatic actions run after Tally's own change is committed. If Kanboard creates no task, the cycle is free for another try. If the request stops before the task is linked, Tally finds the task by reference later. If it stops before the task exists, the row shows **Review requested · task unavailable**. Check the project for an existing task before arranging a manual reminder.

## Estimates

Prices accept up to nine whole digits, with a decimal point for fractions. Tally ignores spaces around the price and zeros past the currency's precision, so JPY 900.00 is 900. Commas are not accepted, as a decimal or thousands separator. The currency selector lists supported codes. JPY, KRW, CLP and VND use whole units, KWD uses three decimal places and the other listed codes use two. Tally stores integer minor units, so USD 9.99 is 999.

Estimates include active entries only. Weekly, monthly, quarterly and yearly prices count 52, 12, 4 and 1 times per year. The monthly figure divides each currency's annual total by 12 and rounds half up to a minor unit. These are averages. Actual charges vary by calendar month.

## Data for agents

| JSON-RPC method | Parameters | Returns | Excludes |
| --- | --- | --- | --- |
| `getMyRenewals` | None | Local `today`, `totals` by currency with `monthly` and `yearly` in minor units, and `renewals` including cancelled costs | Other accounts, inaccessible task IDs, revision and request keys, credentials |

Each row has `id`, `name`, `amount_minor`, `currency`, `cycle`, `renewal`, `notice` in days, `deadline`, `review_day`, `cancelled`, `review_requested` and nullable `task_id`. Calendar dates use YYYY-MM-DD. Use a personal token. An agent user sees only its own records. Tally rejects the application token and exposes no API writes.

## Storage

The signed-in owner controls up to 500 costs, including cancelled ones. A repeat add uses the same form key. Stale edits and decisions cannot apply twice. A second tap on a decision that already applied shows a neutral notice. When the cost changed while you were editing, Tally shows what you typed again so you can save it over the current version. User deletion removes the owner's rows from `tally_costs` and `tally_reviews`. Deleting a cost removes its review links. Native tasks follow Kanboard's own retention rules. Database administrators can access the underlying tables. Removing the plugin files leaves the tables in place.
