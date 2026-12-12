# DormEase — Dormitory Management System

![PHP 8.0](https://img.shields.io/badge/PHP-8.0-777BB4)
![MariaDB 10.4](https://img.shields.io/badge/MariaDB-10.4-003545)
![Apache 2.0 license](https://img.shields.io/badge/License-Apache%202.0-green)

## Table of Contents

- [Project Overview](#project-overview)
- [System Objectives](#system-objectives)
- [User Roles](#user-roles)
- [Core System Features](#core-system-features)
- [Technologies Used](#technologies-used)
- [System Requirements](#system-requirements)
- [Installation and Setup](#installation-and-setup)
- [Project Directory Structure](#project-directory-structure)
- [System Workflow](#system-workflow)
- [Database Management](#database-management)
- [Security Features](#security-features)
- [System Testing](#system-testing)
- [System Screenshots](#system-screenshots)
- [Troubleshooting](#troubleshooting)
- [Project Contributors](#project-contributors)
- [Project Status](#project-status)

## Project Overview

DormEase helps a dormitory manage rooms, student accounts, reservations, residency, rent, and maintenance in one application. A public website publishes accommodation, availability, and contact information. Separate Admin and Student portals let staff review transactions and let students track their own requests and balances. The system distinguishes a reservation from an occupied bed so an approved booking does not activate rent before actual move-in.

## System Objectives

- Keep room availability, reservations, and actual occupancy consistent across the public and authenticated sites.
- Give staff traceable workflows for identity review, booking decisions, residency changes, and payment verification.
- Calculate rental balances from confirmed occupancy and agreed rates, while preserving prior bills and payment history.
- Give students a single place to view their room, pay rent, submit maintenance requests, and follow notifications.

## User Roles

### Administrator

| Module | Capabilities |
| --- | --- |
| Dashboard | Review room occupancy, registered student accounts, pending requests, and payment summaries. |
| Student Records and Identity Verification | Create student accounts, review profile and identity information, resolve account conflicts, and manage residency and rental agreements. |
| Room Management | Manage room details, capacity, rental rates, availability, and room photos. Inspect discrepancies between occupancy and reservations. |
| Booking Management | Review and approve or reject a request, reschedule move-in with a reason, review an occupancy agreement, release a reservation, and confirm actual move-in. |
| Residency | Confirm room assignments, record actual move-in or a room transfer, and record actual move-out through Student Records. |
| Payment Management | Record walk-in cash payments, review GCash receipts, verify or reject transactions, review balances, and reconcile legacy payments with unassigned billing months. |
| Maintenance Requests | Review the request and optional photo, update status, and provide remarks. |
| Notifications and Settings | Review notifications linked to their records. Manage dormitory information, the administrator account, and official payment details, including the optional GCash QR code. Room Settings displays the fixed rental due date. |

### Student

| Module | Capabilities |
| --- | --- |
| Account access | Create a student account or sign in with an administrator-issued account. Students can access the portal while identity verification is pending. |
| Dashboard and My Room | Review residency, room assignment, occupancy, agreed rent, and billing information. |
| My Bookings | Explore rooms while signed in, submit a request when eligible, and track booking decisions and schedules. |
| My Payments | Check balances and payment history, read walk-in cash instructions, and upload a GCash receipt for verification. |
| Maintenance Requests | Submit a request as an eligible active resident, optionally attach a photo, and track the request and staff remarks. |
| Notifications, My Profile, and Settings | Open notifications for associated records, maintain personal and academic information, and change the account password. |

## Core System Features

- **Account creation and verification.** Students can register from the sign-in page. Administrators can also create or link accounts. Self-registered students can sign in immediately, and an administrator verifies their identity before they can request a room. Booking approval remains a separate step.
- **Room inventory and reservations.** The supplied room inventory has 10 rooms and 17 configured bed spaces. Public and Student room listings use the database for availability and rates. One-bed rooms support private occupancy. Two-bed rooms can support private occupancy at the full room rate or shared occupancy at half the full room rate per student, subject to capacity and booking checks. Uploaded room photos take precedence over the [illustrative assets](public/images/rooms/README.md).
- **Actual residency and rent.** Booking approval reserves capacity. Confirming actual move-in activates residency and rent. The first bill is due on the actual move-in date. The calculation divides the agreed monthly rent by the number of calendar days in that month, multiplies by the calendar days remaining including move-in day, then rounds once to two decimal places. Moving in on the 1st incurs the full rate. Later months are due on the **1st**. Confirmed move-out stops new regular charges while issued balances and history remain available.
- **Cash and GCash.** Staff record cash received in person. Students transfer through GCash manually, then submit the reference and a receipt. The amount remains pending until Admin verification. The system accepts advance, on-time, and overdue payments within applicable billing rules, and guards against duplicate references and overpayment. The official account name and number are required to enable GCash. A QR code is optional.
- **Maintenance.** Eligible active residents submit an issue for their assigned room. The lifecycle supports Pending, In Progress, Completed, and Rejected. Older Resolved records display as Completed.
- **Notifications and display.** Portal bells show unread counts and link to the associated record when available. Supported portal components include light and dark styling. Public pages use a sliding navigation indicator and content motion that respects reduced-motion preferences.

## Technologies Used

| Layer | Technology |
| --- | --- |
| Application | PHP with server-rendered templates, sessions, and PDO prepared statements |
| Database | MariaDB using a MySQL-compatible connection and InnoDB |
| Frontend | HTML, CSS, and vanilla JavaScript |
| Local environment | XAMPP with Apache, PHP, MariaDB, and phpMyAdmin on Windows |
| Source control | Git and [GitHub](https://github.com/Polyn00/Dormitory) |

## System Requirements

- Tested setup target is **XAMPP with PHP 8.0.30 and MariaDB 10.4.32**. Use PHP 8 with `pdo_mysql`, `mbstring`, and `fileinfo` enabled. Apache needs access to the project and write access to the appropriate upload directories.
- Use MariaDB 10.4 for the documented migration path. The application connects through PDO's MySQL driver, but the full migration chain has not been verified on Oracle MySQL. Several migrations use MariaDB-compatible conditional DDL.
- Use a current browser for the shared date pickers, image previews, and notification controls. No Composer or npm installation is required. Node.js is optional for JavaScript syntax checks.
- The system uses Asia/Manila for application dates and billing. To support 2 MB attachments, configure PHP's `upload_max_filesize` to at least `2M` and set `post_max_size` higher than the upload limit.

## Installation and Setup

### 1. Install XAMPP and obtain the project

1. Install XAMPP on Windows. The examples use `C:\xampp`. Adjust the paths if your installation differs.
2. Clone the DormEase feature branch into XAMPP's document root. If the branch is behind the team's local working copy, obtain the current sanitized project handoff before proceeding.

   ```powershell
   Set-Location C:\xampp\htdocs
   git clone --branch feature/dormease-improvements https://github.com/Polyn00/Dormitory.git dormitorysystem
   Set-Location .\dormitorysystem
   ```

3. Start **Apache** and **MySQL** in the XAMPP Control Panel. The MySQL service in this setup runs MariaDB.
4. Open `http://localhost/phpmyadmin/`. Create an empty database named `dormitory_db` using `utf8mb4_general_ci`. For an existing installation, follow [Database Management](#database-management) instead.

### 2. Import the base schema and room inventory

Select **dormitory_db → Import** in phpMyAdmin and import [dormitory_db.sql](dormitory_db.sql) from the project root. This clean-install seed contains the base schema and room inventory. It does not import user accounts, student records, bookings, payments, or maintenance requests.

Use the seed only for a new empty database. Keep backups outside `htdocs` and Git.

### 3. Apply the migrations in order

With `dormitory_db` selected in phpMyAdmin, import the files below from [database/migrations](database/migrations/) one at a time, in this order. Wait for each to succeed before continuing. The profile-picture migration requires `students.date_of_birth` from the residency migration. Restore Room 109 before running the room expansion.

```text
20261120_add_rejected_booking_status.sql
20261121_add_student_identity_reviews.sql
20261122_add_dormitory_settings.sql
20261127_add_monthly_payment_billing.sql
20261127_add_payment_submission_review.sql
20261127_add_unique_user_email.sql
20261130_add_payment_reconciliation_audit.sql
20261130_add_student_portal_support.sql
20261130_add_student_residency_occupancy.sql
20261130_add_student_profile_picture.sql
20261130_add_student_room_assignment_history.sql
20261201_open_ended_residency_statuses.sql
20261202_add_public_renter_registration_approval.sql
20261202_add_public_room_details_and_contacts.sql
20261202_add_public_room_details_and_contacts_2.sql
20261202_add_registration_room_context.sql
20261203_add_admin_portal_notifications.sql
20261203_add_registration_review_history.sql
20261204_add_student_portal_notifications.sql
20261205_add_portal_notification_center_and_rental_due_day.sql
20261206_add_actual_booking_and_maintenance_dates.sql
20261206_add_booking_occupancy_reviews.sql
20261206_add_booking_schedule_history.sql
20261206_add_maintenance_request_details.sql
20261206_add_manual_payment_configuration_and_receipts.sql
20261206_add_rental_bill_terms.sql
20261206_add_student_education_level.sql
20261206_restore_verified_room_109.sql
20261206_expand_room_inventory.sql
20261206_add_manual_password_recovery.sql
```

Before creating any accounts on a fresh install, run these read-only checks from phpMyAdmin's SQL tab. Expect 10 rooms, 17 bed spaces, and zero users and students.

```sql
SELECT COUNT(*) AS rooms, SUM(capacity) AS beds FROM rooms;
SELECT COUNT(*) AS users FROM users;
SELECT COUNT(*) AS students FROM students;
```

### 4. Configure the connection and create the first administrator

1. Edit [settings/database.php](settings/database.php) locally. Set `DB_HOST`, `DB_NAME`, `DB_USER`, and `DB_PASS` to match your MariaDB installation. Keep the database credentials local. On shared or hosted installations, use a dedicated database account scoped to DormEase.
2. Run the following from the project root on the newly installed database. It prompts for a username and masks password input. It uses a prepared statement, stores only the password hash, and clears the temporary process variables afterward.

   ```powershell
   $env:DORMEASE_SETUP_USERNAME = Read-Host 'Administrator username'
   $secret = Read-Host 'Administrator password (12 to 72 bytes)' -AsSecureString
   $env:DORMEASE_SETUP_PASSWORD = [PSCredential]::new('local-setup', $secret).GetNetworkCredential().Password
   try {
       $bootstrap = @'
   <?php
   require 'models/database.php';

   $username = trim((string) getenv('DORMEASE_SETUP_USERNAME'));
   $password = (string) getenv('DORMEASE_SETUP_PASSWORD');

   if (!preg_match('/\A[A-Za-z0-9_.-]{3,50}\z/', $username)
       || strlen($password) < 12 || strlen($password) > 72) {
       fwrite(STDERR, "Use a valid username and a password of 12 to 72 bytes.\n");
       exit(1);
   }

   $db = Database::connect();
   if ((int) $db->query("SELECT COUNT(*) FROM users WHERE role = 'admin'")->fetchColumn() !== 0) {
       fwrite(STDERR, "An administrator already exists. Use the existing account.\n");
       exit(1);
   }

   $insert = $db->prepare(
       "INSERT INTO users (username, password_hash, role, is_active)
        VALUES (?, ?, 'admin', 1)"
   );
   $insert->execute([$username, password_hash($password, PASSWORD_DEFAULT)]);
   echo "Administrator created.\n";
   '@
       $bootstrap | & C:\xampp\php\php.exe
       if ($LASTEXITCODE -ne 0) { throw 'Administrator setup failed.' }
   } finally {
       Remove-Item Env:DORMEASE_SETUP_USERNAME, Env:DORMEASE_SETUP_PASSWORD -ErrorAction SilentlyContinue
   }
   ```

3. Open `http://localhost/dormitorysystem/` and choose **Sign in**, or open `http://localhost/dormitorysystem/access/login.php` directly. After signing in, configure dormitory information and payment details in Admin Settings. Create a student from **Admin → Student Records** to test the Student Portal.

### 5. Administrator-assisted password recovery

**Forgot password** displays the official email and optional phone number from **Admin → Settings → Dormitory Information**. These are contact details for requesting help. Password recovery works without a mail provider or external credentials.

1. In **Admin → Student Records**, open the correct student and select **Reset Password**.
2. Verify the student's identity and confirm the reset. DormEase generates a temporary password and shows it once. Share it privately with the verified student.
3. The student signs in with that password and must choose a new one before accessing the portal. Existing student sessions are revoked, and the reset audit records who performed it and when.

For an existing installation, back up the database and apply the new migration from the project directory:

```powershell
Get-Content -Raw .\database\migrations\20261206_add_manual_password_recovery.sql |
    & C:\xampp\mysql\bin\mysql.exe -u root -p dormitory_db
```

Omit `-p` only if the local database account has no password. The migration adds the required-change flag and reset history. If the earlier OTP migration was applied, preserve its tables. A manual reset invalidates any outstanding challenge for that student, and the earlier OTP migration is optional for new installations. Student sessions created before the password fingerprint was introduced will require a fresh sign-in after this update.

### 6. Scheduled reminders

The Student Portal can evaluate rental reminders when it refreshes notifications. To process reminders while students are offline, configure Windows Task Scheduler to run the following once daily shortly after midnight Manila time. This creates in-app notices and can create eligible rent bills. The command does not set up the scheduled task by itself.

```powershell
& C:\xampp\php\php.exe C:\xampp\htdocs\dormitorysystem\scripts\generate_rental_reminders.php
```

Reminders are eligible three days before the due date, on the due date, one day overdue, and every three days thereafter while a payable balance remains. Pending payments suppress reminder notices until reviewed. Deduplication protects against repeat processing of the same reminder.

## Project Directory Structure

```text
dormitorysystem/
├── index.php              Public landing page
├── access/                Sign-in, sign-out, recovery, and protected maintenance photos
├── database/migrations/   Incremental schema and room inventory changes
├── models/                Database access and business rules
├── partials/              Shared layouts, form fields, icons, and navigation
├── public/                Public pages, CSS, JavaScript, and room illustrations
├── scripts/               CLI rental reminder runner
├── settings/              Local database connection and menu configuration
├── storage/private/       Protected runtime uploads
├── students/              Student Portal, notifications, and payment image access
├── warden/                Admin Portal and administrator notification API
├── dormitory_db.sql       Clean-install schema and room inventory
├── LICENSE                Apache License 2.0
└── README.md              Installation, operations, and verification guide
```

## System Workflow

1. **Create and verify the account.** The student registers from Sign in → Create Account, or Admin creates their account. Admin reviews pending identity verification in Student Records.
2. **Request accommodation.** The student signs in, selects a room and a permitted occupancy type, and requests a scheduled move-in date. The booking starts as Pending.
3. **Review the reservation.** Admin reviews identity, availability, and capacity before approval. Rescheduling records the prior date and a reason and notifies the student.
4. **Confirm arrival.** When the student actually arrives, Admin records the actual move-in. The booking retains its separate scheduled date. Room assignment and occupancy update, and the prorated first bill becomes available.
5. **Manage the stay.** The student views bills, pays cash in person or submits a GCash receipt, and submits maintenance requests when eligible. Admin verifies payments and updates maintenance statuses.
6. **Record move-out.** Admin records the actual date in Student Records. The room is released through the residency workflow, future regular billing stops, and the student can review and settle eligible issued balances.

## Database Management

The schema links accounts in `users` to profiles in `students`. `rooms`, `bookings`, and the residency and assignment history tables record accommodation and dates. `student_monthly_bills` stores a bill per student and billing month. `payments` records transactions and verification, and `payment_receipts` stores protected receipt references. Separate tables hold maintenance requests, notifications, room photos, and settings.

For upgrades, first take a tested SQL backup and separately back up uploaded files to protected storage. Compare the schema with the migrations already applied, then apply only missing migrations in the documented dependency order on an isolated copy before upgrading the working installation. Some older migrations are one-time alterations or normalize existing values, including room capacity and academic year values. If an import fails, inspect the resulting schema before retrying, since MariaDB DDL can commit independently.

The most recent billing migration, [20261206_add_rental_bill_terms.sql](database/migrations/20261206_add_rental_bill_terms.sql), adds `due_date` and `is_prorated` to bill snapshots. It preserves existing amounts and payment records. The legacy rental due-day setting remains in the schema for compatibility.

## Security Features

- Portal routes check session role and active account status. Sign-in and successful password changes regenerate the session ID. Logout clears the session and invalidates its cookie.
- Password changes verify the current password and hash the replacement. Configure new installations with hashed credentials and review any inherited account data.
- State-changing forms and notification actions use CSRF tokens. Booking, maintenance, and payment operations validate eligibility on the server.
- Prepared queries bind user input. Booking and payment mutations use transactions and locking where capacity and balances can change concurrently.
- Student records, notifications, maintenance photos, and payment receipts use ownership checks. Private upload directories are blocked from direct Apache access, and authorized endpoints serve attachments after checking the requester. Preserve the Apache access rules if you deploy outside the supplied configuration.
- File validation checks permitted image types, size, and contents. Keep database backups, student uploads, receipts, QR images, and local credentials outside shared source and documentation.

## System Testing

There is no repository-wide automated test runner in the inspected working copy. Run syntax checks from the project root and use a sanitized database with test accounts for workflow checks.

```powershell
$php = 'C:\xampp\php\php.exe'
Get-ChildItem access,models,partials,public,scripts,settings,students,warden -Recurse -Filter '*.php' |
    ForEach-Object { & $php -l $_.FullName; if ($LASTEXITCODE) { throw "PHP lint failed for $($_.Name)" } }
& $php -l .\index.php

# Requires Node.js only for this optional syntax check.
Get-ChildItem public,students,warden -Recurse -Filter '*.js' |
    ForEach-Object { node --check $_.FullName; if ($LASTEXITCODE) { throw "JavaScript lint failed for $($_.Name)" } }
git diff --check
```

| Manual test | Expected behavior |
| --- | --- |
| Authentication | Admin and Student accounts reach their own portals. Logout returns to the landing page and protected pages require a fresh sign-in. |
| Public rooms and student browsing | Both views use the same room inventory and rates. Full or maintenance rooms cannot be requested, and Student Portal navigation retains the session. |
| Identity and booking | An unverified request cannot be approved. Verification leaves the original booking pending. Separate approval reserves capacity without activating billing. |
| Residency and billing | Confirm actual move-in on a date different from the schedule. Verify proration, the first due date, the next month's normal rent, and billing across February and the December-to-January boundary. Confirm move-out and check that issued balances remain visible. |
| Payments | Record cash in Admin, submit GCash with a test receipt, and verify or reject it. Check balance changes, duplicate-reference rejection, and the overpayment limit. |
| Maintenance and notifications | Submit as an active resident, update the request in Admin, and open the resulting notification as the owner. Verify another student cannot access the request or attachment. |
| Settings and presentation | Save an Admin settings change, verify the read-only rental deadline, and test Student password validation and Clear. Check the supported light and dark displays at desktop and mobile widths. |

## System Screenshots

Add screenshots captured with synthetic accounts and non-sensitive settings.

| Screen | Placeholder |
| --- | --- |
| Public Landing Page | *Add a screenshot of the landing page.* |
| Login and Registration | *Add sign-in and student registration screenshots.* |
| Admin Dashboard | *Add the dashboard using test occupancy figures.* |
| Student Dashboard | *Add a dashboard for a synthetic student.* |
| Room Management | *Add a view of the inventory and a room edit screen.* |
| Booking Management | *Add booking details and the actual move-in form.* |
| Payment Management | *Add a synthetic monthly balance and verification view.* |
| Maintenance Requests | *Add the Student form and the Admin request list.* |
| System Settings | *Add Room Settings and the Student Change Password card.* |

## Troubleshooting

| Symptom | What to check |
| --- | --- |
| Connection refused or access denied | Confirm XAMPP's MySQL service is running and verify the host, database name, and account in `settings/database.php`. Confirm `pdo_mysql` is enabled. |
| Unknown table or column | Verify phpMyAdmin is using the correct database, then compare its schema against the ordered migration list. The profile-picture migration requires the residency migration first. |
| Apache will not start | Check the Apache error log and port conflicts in XAMPP. If Apache uses a different port, include it in the URL and optional email base URL. |
| Missing assets or broken links | Confirm the project directory is named `dormitorysystem` under `htdocs`. Several portal URLs use that base path. |
| Sign-in rejected or session lost | Use a local hashed account with the correct role and active access. Allow cookies and use a consistent host. After logout, sign in again before opening a portal link. |
| GCash form unavailable | Check the official account settings, confirmed move-in, and whether the selected month has a payable balance. Pending payments can reserve the remaining amount. |
| Upload rejected or inaccessible | Verify the format, size limit, directory permissions, and access through the authenticated portal. For 2 MB uploads, make sure PHP's POST limit exceeds the file limit. |

## Project Contributors

The reachable project Git history lists **Jasmine Arrabis**, **Paulen**, and **Polyn00**. The project is distributed under the [Apache License 2.0](LICENSE).

## Project Status

The public site and both portals are implemented in the current working copy. The sanitized clean-install schema and ordered migrations were checked on MariaDB 10.4.32, yielding 10 rooms, 17 configured beds, and zero imported accounts or students. The documented bootstrap then created one active administrator with a hashed password in the isolated database. Separate isolated workflow tests during development covered identity review, booking and move-in, proration, Cash and GCash verification, maintenance, and password changes. The checklist above is for a fresh regression run before a handoff or release.

The current installer contains only the base schema and public room inventory. Earlier repository revisions contained a legacy data export. A clean seed does not remove historical copies. Coordinate any history or credential remediation with the repository maintainers. No production deployment URL or live reminder schedule has been verified.
