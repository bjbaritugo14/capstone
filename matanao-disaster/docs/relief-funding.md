# DSWD Budget Allocation

DSWD officers can open **Budget Allocation** below **Relief Recommendations** and select **Manage budgets** to configure funding periods, funding amounts, reserves and priority weights. The preview includes eligible validated cases at every priority and weights them by affected families. The default priority weights are High 3, Medium 2 and Low 1.

The backend calculates in integer centavos. It caps each share at outstanding verified need, redistributes the excess to other eligible cases and assigns any leftover centavos by largest remainder. Ties on the last centavo use the report ID. A justified amount override fixes the amount for that case and the backend recalculates the shares of the other eligible cases. Unused money stays available.

The dashboard uses the decision-tree result and the saved Ollama refinement when one exists. The existing MDRRMO Decision Support page generates the underlying relief recommendation. Funding previews use those stored recommendations and a local decision-tree fallback. The funding review separates severity from relief priority and records the original advice and the officer's justification for any correction.

## Setup

From the Laravel project directory:

```powershell
composer install
php artisan migrate
php artisan test --compact
```

The additive migration is `2026_12_17_000002_create_relief_funding_tables.php`. It creates the budget, review, preview, allocation, transaction and database lock tables. It leaves historical recommendations and relief distributions in their existing tables. The feature uses the existing application database and AI configuration. It introduces no environment variables.

For Vercel, run `php artisan migrate --force` against the authorized environment before serving the updated routes. Use the same shared database for all application instances. The migration uses Laravel's schema builder and the funding workflow keeps concurrency control in the database.

## Manual checks by role

1. **DSWD officer.** Open **Budget Allocation → Manage budgets**. Create a budget with active dates, a funding source, total funds and a reserve. Use ₱10,000 total and a ₱1,000 reserve to verify the ₱9,000 available balance when there are no prior movements. Enter any reconciled commitments and releases outside the ledger. Try a reserve over the budget and a reduction below current commitments. Both should be refused. Use **Adjust protected reserve** with a justification.
2. **MDRRMO.** Validate disaster reports and generate their existing relief recommendations in **Decision Support**. Open **Funding Status** to review the case list and funding statuses. Budget changes, approvals, releases and financial exports remain restricted to their configured roles.
3. **DSWD officer.** Open the new page, select a budget, and use **Review case** to verify a cost and enter its assessment reference. Exercise a mix of High, Medium and Low cases. Confirm that a missing cost or possible duplicate is flagged. Generate the distribution and review the event rows, allocation percentages, barangay breakdown and balance. Enter a justified adjustment and regenerate. Verify that a cost cap or the protected reserve prevents an excessive amount.
4. **DSWD officer.** Approve a reviewed preview and check the approved ledger and transaction history. Try submitting the same preview again. Open a second preview before an approval, then attempt to approve it after the first. Verify the second preview is stale and must be regenerated. Record a release with a reference and verify that the committed total decreases, the released total increases and the available balance stays the same. Cancel a different unreleased allocation and check that the available balance increases. Download the CSV report.
5. **Field officer or validator.** Sign in and verify that the budget URL denies access. Continue using the existing reporting or validation workflow.
6. **Administrator or super administrator.** Open **Audit Trail** and verify that the DSWD officer's reserve adjustment was recorded. The funding dashboard and CSV reports are available for review.

## Operating details

- A funding case uses a validated, unarchived disaster report. The current schema has no link from reports to a shared disaster-event identifier. The selected period includes incident dates within its bounds and earlier cases with verified outstanding need. A case can receive a new authorization from a later budget for any unmet need.
- The most recent relief recommendation is used per report. The funding calculation counts repeated household records with matching name and phone once. Reports with the same complete household set, barangay, incident type and day are flagged for review. DSWD officers can link separate submissions for the same assistance need to a primary report or confirm that a flagged match represents distinct needs. The duplicate review depends on existing household details and officer reconciliation.
- Legacy relief distributions record statuses without monetary amounts. A DSWD officer must reconcile any relevant prior assistance before approving an affected case. The officer also records any existing budget-wide commitments or releases outside the new ledger.
- An authorization covers a single allocation per case and budget. The officer can record its full release or cancel it before release. The remaining need stays visible for future planning. The release action records a payment made separately.
- The dashboard provides budget warnings and a CSV usable in a spreadsheet. The current deployment uses its existing dashboard and session setup.

## Implementation files

| Area | Files |
| --- | --- |
| Routes and navigation | `routes/web.php`, `resources/views/layouts/app.blade.php` |
| Controllers | `app/Http/Controllers/ReliefFundingBudgetController.php`, `app/Http/Controllers/ReliefFundingController.php` |
| Calculation and workflow | `app/Services/ProportionalBudgetAllocator.php`, `app/Services/ReliefFundingAssessments.php`, `app/Services/ReliefFundingService.php`, `app/Support/FundingMoney.php` |
| Persistence | `database/migrations/2026_12_17_000002_create_relief_funding_tables.php`, `app/Models/ReliefFundingBudget.php`, `app/Models/ReliefFundingReview.php`, `app/Models/ReliefFundingBatch.php`, `app/Models/ReliefFundingAllocation.php` |
| Interface | `resources/views/dswd/relief-funding-budgets.blade.php`, `resources/views/dswd/budget-allocation.blade.php`, `resources/views/dswd/budget-allocation-case.blade.php`, `resources/views/dswd/relief-funding/errors.blade.php`, `resources/views/dswd/relief-funding/pagination.blade.php`, `resources/views/dswd/relief-funding/preview.blade.php`, `resources/views/dswd/relief-funding/history.blade.php`, `public/css/relief-funding.css` |
| Tests | `tests/Feature/ReliefFundingTest.php`, `tests/Feature/ConcurrentReliefFundingTest.php`, `tests/Unit/ProportionalBudgetAllocatorTest.php`, `tests/ReliefFundingFixtures.php`, `tests/Support/approve-relief-funding.php` |
