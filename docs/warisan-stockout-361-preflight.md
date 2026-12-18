# Warisan Stock Out 361: read-only production preflight

The initial preflight below only inspects data. Run it **only after production access is authorized**. The later deployment and correction procedure is provided for review and requires separate authorization. The target is Stock Out `361`, `SOUT-20261216-0001`, sales order `SO-20261215-0002` and Stock In `221`, `SIN-20261216-0004`.

The administrator needs the SQL file [warisan-stockout-361-preflight.sql](warisan-stockout-361-preflight.sql), the verified production database name, and a MySQL account restricted to `SELECT` on the relevant SIO tables and visibility of their metadata in `information_schema`. Use the organization's approved secure connection and credential process. The examples below assume a preconfigured MySQL client login path named `sio-production-readonly`; substitute the actual login path and database name. Do not put passwords or tokens in command lines, tickets, or chat.

First independently check the destination. From a shell with the approved connection:

```sh
mysql --login-path=sio-production-readonly --database=PRODUCTION_DATABASE --table \
  --execute="SELECT DATABASE() AS database_name, @@hostname AS server_name, VERSION() AS mysql_version"
```

Compare all three values with the administrator's authoritative production inventory. Stop if the server, database or account is unexpected. Then, from the repository root or a directory containing the SQL file:

```sh
mysql --login-path=sio-production-readonly --database=PRODUCTION_DATABASE \
  --table --show-warnings < docs/warisan-stockout-361-preflight.sql
```

The SQL opens a `REPEATABLE READ`, read-only transaction with a consistent snapshot and commits that read-only transaction after the queries. It makes no application data changes. Do not use `--force`: a missing table, column, permission, or unsupported server setting must stop the inspection and be investigated. The database account's restricted privileges provide an additional boundary. Metadata may not be covered by the same snapshot, and results can become stale immediately after the transaction ends; recheck before any later correction.

Review the output with an authorized inventory administrator:

1. Confirm the server identity, database, MySQL version, and that each listed transaction table uses InnoDB. Confirm the document, customer, sales order, their statuses, and that the order and document reference the same customer.
2. Confirm the single ZTPW line has recorded gross quantity 1, reversed quantity 0, settled quantity 0, and historical dispatch `ZY2636A01344`, which has since been returned. Confirm the existing stored quantity-minus-reversals total is 10; this is not the net active total after accounting for the return. Inspect all other lines. The correction refuses unexpected states.
3. Confirm the exact five serial numbers, item IDs, product and original receipt links, QC results, availability, all Stock Out links and chronological movement histories. Confirm the existing return 53, line 67 and CUSTOMER_RETURN movement 3146; check that `1344` has no later movement, repairs or open missing-item report. Confirm `1386` and `1384` belong to the specified receipt and are in stock, available, QC-passed and not actively dispatched or under missing-item investigation. Record the state of `1419` and `1382` for comparison.
4. Inspect the exchange trace for sales order 264 and exchange line 1271. Match its `customer_return_line_id` to the returned stock item and original Stock Out; do not infer a serial match from product ID alone. For sale line 1246, compare fulfilled quantity with its active dispatch lines and inspect order capacity, settlements, customer returns and exchanges. The original correction command does not handle the reported in-stock state and must not be run. If any record conflicts with the assumptions, stop; do not adjust the order or exchange to make the correction pass.
5. Capture the ZTPW balance, status counts, and relevant audit rows securely. Check for non-serialized ZTPW movements or unresolved shortages before interpreting balances. Empty related-record results are not proof that a query ran successfully: check the client exit status and the complete output.

## Verified relationship and proposed allocation

The user reports that `GET /api/customer-returns/53` verified return line 67, original Stock Out 361 and line 1068, stock item 830, reason `EXCHANGE_ITEM`, and `RESTOCK`. Exchange 3 and exchange line 3 are pending for one unit of product 11, linked to return line 67 and sales order line 1271, with no replacement Stock Out. Verify these facts again at execution time; they may have changed since the GET response.

The correction assigns `1386` to SALE 1246 and `1384` to EXCHANGE 1271 using separate lines in Stock Out 361. It retains the original item and return movement, links the original dispatch to its return using the local migration, and marks exchange 3 dispatched. The API expresses two active ZTPW units across two lines; its active line totals sum to 11. A special guard refuses reversal of the same-document exchange line until a dedicated reconciliation workflow is available; the SALE line remains reversible.

## Proposed deployment and execution procedure - approval required

This is a review procedure only. No production access, deployment, migration or execution is authorized by this document.

### Release manifest

The backend release needs these files together, relative to the backend repository root:

- `app/Application/ExceptionsReturns/CustomerReturns/UseCases/CancelCustomerReturnUseCase.php`
- `app/Application/QcOutbound/StockOut/UseCases/ReverseStockOutExtrasUseCase.php`
- `app/Application/QcOutbound/StockOut/UseCases/ReverseStockOutUseCase.php`
- `app/Application/QcOutbound/StockOut/UseCases/SettleStockOutExtrasUseCase.php`
- `app/Application/QcOutbound/StockOut/UseCases/CorrectWarisanReturnedDispatchUseCase.php`
- `app/Console/Commands/CorrectWarisanReturnedDispatch.php`
- `app/Http/Controllers/Api/QcOutbound/StockOutController.php`
- `app/Http/Controllers/Api/ReportingAudit/ReportPackController.php`
- `app/Http/Resources/Api/QcOutbound/StockOutResource.php`
- `app/Models/SaleOrderLine.php` and `app/Models/StockOutLineItem.php`
- `database/migrations/2026_12_17_000000_link_returned_stock_out_items.php`

The frontend release needs `src/features/stock-out/api/stockOutApi.js`, `src/features/stock-out/components/StockOutsTable.jsx`, `src/features/stock-out/pages/StockOutDetailsPage.jsx`, and `src/features/stock-out/stockOutSummary.js`. The focused test `src/features/stock-out/stockOutSummary.test.js` is for verification, not the served bundle. Do not include the unrelated staged `.env.development` change.

Exclude the earlier `CorrectWarisanStockOutUseCase.php`, `CorrectWarisanStockOut.php`, `PrototypeWarisanReturnedItemCorrection.php`, and `PrototypeWarisanSplitDispatchCorrection.php` from the production release. They are not dependencies of the new command. The local legacy correction test suite still references some excluded classes and needs those local test fixtures; it is not itself a deployable release manifest. Keep this runbook and its SQL preflight available to operators.

The frontend `HEAD` baseline `621c69859441ea0224a88d9654f889aab0474fb4` and current working tree were linted with the same installed dependencies and unchanged ESLint configuration: both produced the identical 17 errors and four warnings, with no added or removed findings. Changed Stock Out files pass targeted lint. Treat the existing full-lint failures as a release gate for the owner to accept or resolve separately.

1. Review and release the backend changes together: the return-link migration, Stock Out resource and report changes, model and return-cancellation protections, reversal guard, [correction implementation](../app/Application/QcOutbound/StockOut/UseCases/CorrectWarisanReturnedDispatchUseCase.php), and [new command](../app/Console/Commands/CorrectWarisanReturnedDispatch.php). Do not deploy the earlier `inventory:correct-warisan-stock-out` command as the execution mechanism: it assumes a different historical state. Review the separate frontend changes that consume `active_qty` and returned-item markers and group the display by product without combining reversal actions. The corrected document should show a single ZTPW summary of two units and the two target serials.
2. Arrange a maintenance window, verified backup and tested restore plan. Pause relevant Stock Out, return and exchange writes. After release approval, build the frontend from its production checkout using `npm ci` followed by `npm run build:production`, with the verified production build configuration; publish its `dist` directory through the existing hosting release procedure. This repository does not specify a hosting destination or publish command, so obtain those from the operator rather than guessing. Deploy the reviewed backend release without serving it until its required schema is present. From the backend release directory, after independently verifying the production connection, apply only the reviewed migration:

   ```sh
   php artisan migrate --path=database/migrations/2026_12_17_000000_link_returned_stock_out_items.php --force
   ```

   Verify the migration and activate the coordinated backend and frontend releases through the normal deployment process. MySQL DDL is not transactional. The migration cannot be rolled back while return links exist; restoring a database backup can discard unrelated later work, so do not improvise a rollback. Full frontend lint currently has unrelated errors; resolve or explicitly accept that release gate before deployment.
3. Use the read-only preflight above with independent production inventory to verify the **database name and server hostname**, transactional table engines, current records, user identity, and snapshots. Recheck especially return 53 and exchange 3, the other lines and the two target serials. Stop for any discrepancy. Preserve the output securely. The corrected operation also checks the database and hostname supplied by the operator, exact historical records and quantities, required MySQL table engines, and locks relevant records.
4. With production configuration and an authorized active staff/admin audit user, perform the rollback-only dry run from a trusted application host (replace all placeholders with independently verified values):

   ```sh
   php artisan inventory:correct-warisan-returned-dispatch --performed-by=USER_ID --expected-database=DATABASE_NAME --expected-server=MYSQL_HOSTNAME
   ```

   This dry run executes transactional writes and rolls them back; MySQL auto-increment values may still be consumed. It can lock records and is not a read-only query. Do not proceed if it fails or if the target identity is unexpected. Check logs without exposing credentials.
5. After separate explicit production-execution approval, while writes remain paused and preconditions remain valid, run the same command with `--apply` from an interactive terminal and answer its confirmation. The transaction revalidates conditions; a second run must refuse. Do not bypass a refusal by editing records.

   ```sh
   php artisan inventory:correct-warisan-returned-dispatch --performed-by=USER_ID --expected-database=DATABASE_NAME --expected-server=MYSQL_HOSTNAME --apply
   ```

6. Before reopening writes, inspect `GET /api/stock-outs/361`, `GET /api/customer-returns/53`, the sale order, exact serials, movement references, balance and audit log. Confirm active ZTPW sum 2 and document active sum 11; exactly one new outbound movement for each target serial; SALE 1246 fulfilled 2, EXCHANGE 1271 fulfilled 1, exchange 3 `DISPATCHED` and linked to 361 and its exchange line; `1344` and its return and pre-existing movements unchanged. Verify unrelated lines and serials against the preflight snapshot. Escalate discrepancies; do not blindly rerun or reverse the return.

**Current status:** local preparation only. The production environment and final release combination have not been tested or approved. Production execution remains a separate decision.

### Rollback and recovery

- Before the migration or correction, abandon the release or redeploy the last approved application and frontend artifacts using the organization's established rollback process.
- If the migration has run but the correction has not, stop writes and have the database owner verify that no `returned_customer_return_line_id` links exist. Prefer leaving the additive nullable column in place if the prior application is compatible; coordinate any schema rollback separately. MySQL DDL is not transactional.
- If the correction transaction fails or its dry run finishes, its database changes are rolled back; auto-increment values may still have gaps. Investigate before retrying.
- Once the correction commits, do not run migration rollback, manually delete links, reverse serial 1344, or rerun the command. The migration explicitly refuses to drop populated links, and there is no tested automatic compensating command for this correction. Keep writes paused and involve the inventory and database owners to review the audit and movement history and choose an authorized, tested, case-specific recovery. A full backup restore is a last resort requiring impact assessment for all changes after that backup.
