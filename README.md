# Monica – Contact CSV Import Assignment

This repository contains the implementation of a background CSV contact import system for Monica.

The implementation provides:

- CSV upload and validation
- Asynchronous background processing
- Import progress tracking
- Per-row validation and error isolation
- Retry-safe processing
- Duplicate protection for successfully processed rows
- Import status tracking
- Automated feature tests

---

# Setup Instructions

Here are the steps that we suggest you to follow:

1. Install PHP and a web server like Nginx. If you are on macOS, we recommend [Valet](https://laravel.com/docs/9.x/valet).

2. Install [SQLite](https://formulae.brew.sh/formula/sqlite) or MySQL.

3. Install PHP dependencies:

```bash
composer install --no-progress --no-interaction --prefer-dist --optimize-autoloader
```

4. Install frontend dependencies:

```bash
yarn install --frozen-lockfile
```

5. Copy the environment file and configure the `.env` file:

```bash
cp .env.example .env
```

Then configure the required database and application settings.

Generate the application key:

```bash
php artisan key:generate --no-interaction
```

If you use SQLite:

```bash
touch monica.db
```

Then configure the SQLite database path in `.env`:

```env
DB_DATABASE=/absolute/path/to/monica.db
```

6. Run the Monica setup command:

```bash
php artisan monica:setup --force -vvv
```

7. Optional: generate dummy data:

```bash
php artisan monica:dummy --force -vvv
```

8. Optional: make the search work:
   1. Install and run [Meilisearch](https://www.meilisearch.com/) locally.
   2. Configure and run a queue:

```bash
php artisan queue:listen --queue=high,low,default
```

9. Build the JavaScript and CSS assets:

```bash
yarn build
```

10. Start the Laravel development server:

```bash
php artisan serve --host=127.0.0.1 --port=8000
```

Then open:

```text
http://127.0.0.1:8000
```

> The Laravel development server is used instead of `yarn dev` for this setup.

---

# Queue Worker

The CSV import is processed asynchronously using a Laravel queued job.

To process queued imports, run:

```bash
php artisan queue:listen --queue=high,low,default
```

Alternatively, for development:

```bash
php artisan queue:work
```

The HTTP request only creates the import record and dispatches the job. Contact processing happens in the background worker.

---

# Existing Flow Analysis

The existing application provides a domain-based Laravel architecture.

The CSV import functionality was implemented using the following flow:

```text
HTTP Request
     |
     v
ImportController
     |
     v
ImportContactRequest
     |
     v
Store CSV File
     |
     v
Create ImportJob
     |
     v
Dispatch ProcessContactImport
     |
     v
Queue Worker
     |
     v
ImportContactService
     |
     v
Read CSV
     |
     v
Validate Rows
     |
     +-------------------+
     |                   |
   Valid               Invalid
     |                   |
     v                   v
CreateContact        ImportRow FAILED
     |
     v
ImportRow COMPLETED
     |
     v
Update ImportJob Progress
     |
     v
ImportJob COMPLETED
```

The implementation keeps the HTTP layer lightweight and delegates the potentially long-running CSV processing to a queue job.

---

# Implementation Approach

## Import Controller

The import endpoint is handled by:

```text
App\Domains\Import\ManageImport\Api\Controllers\ImportController
```

The controller is responsible for:

1. Authorizing the request.
2. Validating the uploaded CSV.
3. Storing the uploaded file.
4. Creating an `ImportJob`.
5. Dispatching `ProcessContactImport`.
6. Returning the import information to the client.

The controller does **not** process contacts directly.

This prevents the HTTP request from being blocked while a large CSV file is being processed.

---

## Request Validation

The request is handled by:

```text
App\Http\Requests\ImportContactRequest
```

The following validations are applied:

### File

```text
required
file
mimes:csv
max:51200
```

The uploaded file must be a CSV and cannot exceed 50 MB.

### Vault

```text
required
uuid
exists:vaults,id
```

The provided vault must exist.

---

# Background Job

The queued job is:

```text
App\Domains\Import\ManageImport\Jobs\ProcessContactImport
```

The job receives the `ImportJob` ID rather than the entire model.

When executed, it:

1. Loads the import record.
2. Checks whether the import is already completed.
3. Delegates processing to `ImportContactService`.

The job is configured with retry support:

```php
public int $tries = 3;
```

and:

```php
public int $timeout = 300;
```

If the job permanently fails, the `failed()` method updates the import status to `failed` and stores the failure message.

---

# Import Service

The main processing logic is contained in:

```text
App\Domains\Import\ManageImport\Services\ImportContactService
```

The service is responsible for the complete CSV processing lifecycle.

## Processing Steps

### 1. Mark Import as Processing

The import status changes from:

```text
pending
```

to:

```text
processing
```

The `started_at` timestamp is also recorded.

---

### 2. Check the File

The service checks whether the stored CSV file exists.

If the file cannot be found, the import is marked as failed.

---

### 3. Open CSV as a Stream

The CSV is opened using the configured Laravel storage disk.

Streaming avoids loading the entire CSV file into memory.

---

### 4. Validate CSV Header

The CSV must contain these required columns:

```text
first_name
last_name
email
```

Header names are normalized using lowercase and trimming.

If a required column is missing, the import is marked as failed.

---

# Chunked Processing

Rows are processed in chunks of 50:

```php
private const CHUNK_SIZE = 50;
```

Instead of loading the complete CSV into memory, the service reads a limited number of rows at a time.

This makes the import process more suitable for larger CSV files.

---

# Per-Row Processing

Every CSV row creates or retrieves an `ImportRow`.

The row lifecycle is:

```text
PENDING
   |
   v
PROCESSING
   |
   +----------------+
   |                |
   v                v
COMPLETED          FAILED
```

Each row is independently validated.

The validation rules include:

```text
first_name → required, string, max 255
last_name  → nullable, string, max 255
email      → required, valid email, max 255
```

---

# Per-Row Error Isolation

A validation failure on one row does not stop the entire import.

For example:

```text
Row 2 → valid email     → COMPLETED
Row 3 → invalid email   → FAILED
Row 4 → valid email     → COMPLETED
```

The invalid row is recorded with an error message, while the remaining valid rows continue processing.

This provides isolation between individual CSV records.

---

# Contact Creation

Valid rows are passed to the existing:

```text
CreateContact
```

service.

The following information is used when creating a contact:

```text
account_id
vault_id
author_id
first_name
last_name
listed
```

The email field is validated during import, while contact creation follows the existing application's contact creation flow.

---

# Transaction Safety

Contact creation and the corresponding import-row update are performed inside a database transaction.

The import row is locked using:

```php
lockForUpdate()
```

The row is marked as `COMPLETED` only after the contact has been successfully created.

This protects the system from inconsistent states such as:

```text
Contact created
but
ImportRow still pending
```

or the reverse.

---

# Progress Tracking

The `ImportJob` maintains:

```text
total_rows
processed_rows
failed_rows
```

The progress percentage is calculated from the import progress information.

Successfully imported rows increase `processed_rows`.

Failed rows increase both:

```text
processed_rows
failed_rows
```

because a failed row has still been processed.

---

# Final Import Status

After all rows are processed, the import is evaluated.

Possible final outcomes include:

```text
COMPLETED
FAILED
```

If no rows can be successfully processed, the import is marked as failed.

If at least one contact is successfully imported, the import can complete successfully even when some individual rows failed.

This allows partial-success imports.

---

# Retry Safety

Retry safety is one of the important parts of this implementation.

The system checks whether an import row has already been successfully completed:

```php
if ($importRow->status === ImportRow::STATUS_COMPLETED) {
    return;
}
```

There is also a second check inside the database transaction after locking the row.

This protects against duplicate processing when a queue job is retried.

## Example

Suppose an import contains:

```text
Row 2 → COMPLETED
Row 3 → PENDING
Row 4 → PENDING
```

The job fails after Row 2.

When the job is retried:

```text
Row 2 → skipped
Row 3 → processed
Row 4 → processed
```

Row 2 is not imported again.

The final result becomes:

```text
processed_rows = 3
failed_rows = 0
```

and the import reaches:

```text
COMPLETED
```

This ensures that already committed rows remain protected during retries.

---

# Assumptions

The implementation makes the following assumptions:

- The uploaded file is a CSV file.
- The CSV contains `first_name`, `last_name`, and `email` columns.
- A valid `vault_id` is provided.
- The referenced vault exists.
- A queue worker is running.
- The configured storage disk is available to the queue worker.
- The existing `CreateContact` service is responsible for contact creation according to the application's existing business rules.

---

# Technical Questions

## 1. How would you detect that an import has remained in processing for an unusually long time?

Monitor imports where:

```text
status = processing
```

and:

```text
started_at < current_time - configured_threshold
```

For example, a scheduled command could check for imports that have been processing for more than 30 minutes.

These imports could then be logged and alerted as potentially stalled.

---

## 2. How would you allow a user to cancel a running import?

Add a cancellation endpoint such as:

```text
POST /imports/{import}/cancel
```

The import would receive a `cancelled` status.

The processing service would check the import status between chunks/rows.

If the status becomes `cancelled`, processing would stop.

Already committed contacts would remain committed unless the product explicitly requires transactional rollback of the entire import.

---

## 3. How would you handle two uploads of the same file?

Calculate a SHA-256 hash of the uploaded file and store it with the import record.

For example:

```text
file_hash = SHA256(uploaded_file)
```

Before creating a new import, check whether the same account/vault already has an active or recently completed import with the same hash.

Depending on the product requirements, the system could:

- Reject the duplicate upload.
- Return the existing import.
- Allow it with an explicit duplicate warning.

For a CRM import system, rejecting or reusing an active identical import would help prevent accidental duplicate contacts.

---

## 4. What metrics would you monitor for this import system?

### Import Metrics

- Total imports
- Successful imports
- Failed imports
- Cancelled imports
- Average import duration
- Maximum import duration
- Rows processed
- Rows failed
- Row failure rate
- Average rows per import

### Queue Metrics

- Queue depth
- Job processing time
- Failed jobs
- Retry count
- Job throughput
- Long-running jobs

### Application Metrics

- CSV upload failures
- Storage failures
- Database failures
- Contact creation failures
- Validation failure rate

### Alerts

I would create alerts for:

- Imports stuck in processing
- Increasing queue depth
- High job failure rates
- Excessive retries
- Storage failures
- Database failures

---

# Automated Tests

The import implementation includes automated feature tests covering the required assignment scenarios.

Test files:

```text
tests/Feature/Import/
├── ImportInitiationTest.php
├── ImportProcessingTest.php
├── ImportErrorIsolationTest.php
└── ImportRetryTest.php
```

---

# Test Coverage

## 1. Import Initiation

`ImportInitiationTest.php` verifies:

- Valid CSV upload
- Invalid/non-CSV file rejection
- Required field validation
- Import record creation
- Queue job dispatch
- Contacts are not processed during the HTTP request

---

## 2. Background Processing and Progress

`ImportProcessingTest.php` verifies:

- Valid rows are imported
- Contacts are created
- Import rows are completed
- Processed counts are updated
- Failed counts are updated
- Progress reaches the expected value
- Import reaches the correct final status

---

## 3. Per-Row Error Isolation

`ImportErrorIsolationTest.php` verifies:

- An invalid row is recorded as failed
- Valid rows continue processing
- One invalid row does not stop the import
- Final processed count is correct
- Final failed count is correct

Example:

```text
Valid row       → COMPLETED
Invalid row     → FAILED
Valid row       → COMPLETED
```

---

## 4. Retry and Duplicate Protection

`ImportRetryTest.php` verifies:

- A partially processed job can be retried
- Completed rows are skipped during retry
- Successfully committed contacts are not duplicated
- Remaining rows are processed
- Progress counters remain consistent

---

# Running Automated Tests

Run the complete test suite with:

```bash
php artisan test
```

This is the single documented command for running the project's automated tests.

Import-specific tests can also be run with:

```bash
php artisan test tests/Feature/Import
```

The current import test suite passes:

```text
Tests:    6 passed
Assertions: 43
```

All required import test areas are covered:

```text
Import Initiation              ✓
Background Processing          ✓
Per-Row Error Isolation        ✓
Retry & Duplicate Protection   ✓
```

---

# Import API

## Start Import

```text
POST /api/import
```

### Required Parameters

```text
file
vault_id
```

The endpoint validates the request, stores the CSV file, creates an import record, and dispatches the background processing job.

It does not synchronously create contacts.

---

## Check Import Status

```text
GET /api/import/{importJob}
```

The status response contains information such as:

```text
id
filename
total_rows
processed_rows
failed_rows
status
progress_pct
started_at
completed_at
```

This allows the client to monitor the progress of a running import.

---

# Project Structure

The main import-related files are organized as follows:

```text
app/
├── Domains/
│   └── Import/
│       └── ManageImport/
│           ├── Api/
│           │   └── Controllers/
│           │       └── ImportController.php
│           │
│           ├── Jobs/
│           │   └── ProcessContactImport.php
│           │
│           └── Services/
│               └── ImportContactService.php
│
├── Http/
│   └── Requests/
│       └── ImportContactRequest.php
│
tests/
└── Feature/
    └── Import/
        ├── ImportInitiationTest.php
        ├── ImportProcessingTest.php
        ├── ImportErrorIsolationTest.php
        └── ImportRetryTest.php
```

---

# Production Flow Summary

The complete production flow is:

```text
Client
  |
  | POST /api/import
  v
ImportController
  |
  | Validate
  v
ImportContactRequest
  |
  | Store CSV
  v
ImportJob (PENDING)
  |
  | Dispatch
  v
ProcessContactImport
  |
  | Queue Worker
  v
ImportContactService
  |
  | Read CSV in chunks
  v
ImportRow
  |
  +-------------------+
  |                   |
  | Valid             | Invalid
  v                   v
CreateContact       FAILED
  |
  v
COMPLETED
  |
  v
Update Progress
  |
  v
ImportJob COMPLETED
```

This design keeps the API responsive, isolates row-level failures, supports retry-safe processing, and provides visibility into import progress.
