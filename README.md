# Dormitory

## Student registration and residency workflow

New student accounts are active immediately after registration. Identity verification is tracked separately in `users.registration_status` (`Pending`, `Approved`, or `Rejected`); an approved identity is displayed as Verified. `users.is_active` remains the account-access gate, so inactive or suspended accounts are not automatically reactivated. Identity review does not change account access.

Identity verification, booking approval, room assignment, and confirmed move-in remain separate administrator decisions. A selected room is only a preference until a booking is submitted and approved. Registered customers are not counted as active residents and do not receive monthly charges. The unauthenticated registration-status page is retired; account-specific status is available only in the authenticated Student Portal.

Email notifications use PHP's built-in `mail()` transport. Configure the following environment variables for the PHP/Apache process; do not put credentials in the repository:

- `DORMEASE_EMAIL_FROM`: a valid sender address authorized by your mail provider.
- `DORMEASE_APP_URL`: the absolute base URL for this DormEase installation, such as `https://dorm.example` (or `http://localhost/dormitorysystem` locally).
- Configure the PHP mail transport for your server (for XAMPP on Windows, set the SMTP host, port, and sender in the active `php.ini`; on hosted systems use the provider's configured mail transfer agent).

Email is best-effort: account registration and identity decisions remain saved if delivery is unavailable. Delivery failures are logged; Student Portal notifications work independently of email delivery.

## Incremental workflow migrations

Apply only migrations that are not already present in the database, in this order:

1. `database/migrations/20261201_open_ended_residency_statuses.sql` extends residency enums while retaining legacy values and rows.
2. `database/migrations/20261202_add_public_renter_registration_approval.sql` and `database/migrations/20261202_add_registration_room_context.sql` add identity-review and selected-room fields.
3. `database/migrations/20261203_add_registration_review_history.sql` adds the customer-facing rejection reason and identity decision history.
4. `database/migrations/20261203_add_admin_portal_notifications.sql` creates the separate, administrator-scoped notification store.
5. `database/migrations/20261204_add_student_portal_notifications.sql` adds Student Portal event notifications.
6. `database/migrations/20261205_add_portal_notification_center_and_rental_due_day.sql` adds notification read state, titles, deduplication, and a legacy optional rental due-day column. The stored column is retained for compatibility; new bill due dates use each resident's confirmed move-in date.

These are incremental schema changes; they do not reset or rewrite room, booking, rental, payment, account-access, or residency-history records. In particular, do not bulk-enable existing inactive accounts.

## Student Portal notifications

The shared Student Portal header includes a persistent, user-scoped notification bell. It polls the notification API every 30 seconds, refreshes when opened, and uses CSRF-protected actions for read state. Registration, identity, booking, room assignment, move-in, payment, monthly billing, and maintenance changes create in-app notices in the same transaction as the successful event.

The shared Warden header also includes an administrator-scoped notification bell for new student registrations, booking requests, submitted payments, and maintenance requests. Admin notification reads are owner-scoped and CSRF-protected.

For each active resident, the first billing period is due on the confirmed move-in date; later periods are due on the same calendar day. When a month is shorter, its last day is used without changing the resident's original day for following months. A billing period before the actual move-in month is not billed. Due dates and reminders use Asia/Manila time. Scheduled reminders are generated three days before the due date, on the due date, one day overdue, and every three days afterward while an outstanding balance remains. A payment awaiting administrator review pauses rent reminders until it is reviewed; payment rejection allows reminders to resume at a later scheduled interval. Reminder processing requires an active resident, an actual move-in date, a confirmed room and rental agreement, and a bill with an outstanding balance.

For reminders to be generated even when students are not signed in, schedule `C:\xampp\php\php.exe C:\xampp\htdocs\dormitorysystem\scripts\generate_rental_reminders.php` once daily shortly after midnight in Windows Task Scheduler. Student Portal polling also evaluates reminders for the currently signed-in resident. Notification creation is deduplicated, so the scheduled job can safely be retried. Task Scheduler must be configured on the host; documenting the command does not mean the job is already scheduled.