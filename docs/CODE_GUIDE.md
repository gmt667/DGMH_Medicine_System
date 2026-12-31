# Code guide

Read this before your defence. It shows where each idea in the proposal is in the code.

| Idea | File and function |
|---|---|
| Database design | `sql/schema.sql` |
| First Expiry, First Out | `includes/services.php`, `fefo()` |
| Dispensing transaction, steps 1 to 5 | `includes/services.php`, `dispense()` |
| Stock balance from the ledger | `includes/services.php`, `balance()` and `post_movement()` |
| Request, approve, issue, receive | `request_medicine()`, `approve_voucher()`, `issue_voucher()`, `receive_voucher()` |
| Unexplained difference | `includes/reports.php`, `reconciliation()` |
| Monthly consumption without stock-out days | `includes/reports.php`, `consumption()` and `days_in_stock()` |
| Dashboards for the seven roles | `index.php`, one function for each role; figures and charts in `includes/dashboard.php` |
| Batch trace to patients | `includes/reports.php`, `trace_batch()` |
| Offline entry on the device | `assets/offline.js`, `assets/store.js`, `sw.js` |
| Offline entry on the server | `includes/services.php`, `post_offline_entry()` |
| Sign-in, sessions and form protection | `includes/web.php` |

## Five questions to practise

1. **Why is there no "balance" column?** A stored balance can become wrong. The system adds up `stock_movements` each time, so the balance always agrees with its history.
2. **How do the patient record and stock stay together?** `dispense()` saves both in one transaction. If one part fails, the database undoes everything.
3. **What happens if two people take the last tablets?** `lock_location()` makes the second person wait. The balance is then read again, and the second entry is refused. A test starts eight processes at once to prove it.
4. **How is an offline entry not counted twice?** Each entry has a random `client_ref`, and that column is UNIQUE in the database.
5. **How is SQL injection prevented?** Every value goes through a prepared statement in `includes/db.php`, function `q()`. Text shown on a page goes through `e()`, which prevents cross-site scripting.

## Try it yourself

Remove the line `lock_location($place);` inside `dispense()`, run the tests, and see which test fails. Then put it back.
