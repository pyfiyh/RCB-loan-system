<?php
/**
 * api/process_loan.php
 *
 * Single JSON endpoint consumed by the dashboard via fetch()/AJAX.
 * Dispatches on `action` and always returns { success, message, data? }.
 * Every POST (state-changing) action requires a valid csrf_token field,
 * matching the token embedded in index.php via csrfToken().
 */

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../config/session.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../classes/LoanWorkflow.php';
require_once __DIR__ . '/../classes/DocumentService.php';
require_once __DIR__ . '/../classes/NotificationService.php';
require_once __DIR__ . '/../classes/AmortizationCalculator.php';
require_once __DIR__ . '/../classes/RepaymentService.php';

function respond(bool $success, string $message, array $data = [], int $httpCode = 200): void
{
    http_response_code($httpCode);
    echo json_encode(array_merge(
        ['success' => $success, 'message' => $message],
        $data ? ['data' => $data] : []
    ));
    exit;
}

$action = $_REQUEST['action'] ?? '';

// Every write goes through this single endpoint over POST; verify CSRF
// once, up front, rather than repeating the check in every case.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrf($_POST['csrf_token'] ?? null);
}

$workflow = new LoanWorkflow();
$repayments = new RepaymentService();

try {
    switch ($action) {

        // -----------------------------------------------------------
        // Read: the current user's role-specific dashboard queue (paginated)
        // -----------------------------------------------------------
        case 'get_queue': {
            $user = requireLogin();
            $page = max(1, (int) ($_GET['page'] ?? 1));
            $result = $workflow->getQueueForRole($user['role'], $user['branch_name'] ?? null, $page, 10);
            respond(true, 'Queue loaded.', $result + ['role' => $user['role']]);
        }

        // -----------------------------------------------------------
        // Read: full loan detail + audit trail + documents for the modal
        // -----------------------------------------------------------
        case 'get_loan_detail': {
            requireLogin();
            $loanId = (int) ($_GET['loan_id'] ?? 0);
            if ($loanId <= 0) {
                respond(false, 'A valid loan_id is required.', [], 422);
            }
            $loan = $workflow->getLoanById($loanId);
            $trail = $workflow->getAuditTrail($loanId);
            $documents = $workflow->getLoanDocuments($loanId);
            $repaymentData = $loan['disbursed_at'] !== null ? $repayments->getScheduleForLoan($loanId) : null;
            respond(true, 'Loan detail loaded.', [
                'loan' => $loan, 'audit_trail' => $trail, 'documents' => $documents,
                'repayments' => $repaymentData,
            ]);
        }

        // -----------------------------------------------------------
        // Read: customer picklist for the "New Loan" form (BCO only)
        // -----------------------------------------------------------
        case 'get_customers': {
            requireRole(['BRANCH_CREDIT_OFFICER']);
            $stmt = Database::getConnection()->query(
                'SELECT id, customer_code, full_name, ghana_card_pin, phone_number, monthly_income, employment_status
                 FROM customers ORDER BY full_name ASC'
            );
            respond(true, 'Customers loaded.', ['customers' => $stmt->fetchAll()]);
        }

        // -----------------------------------------------------------
        // Write: KYC customer intake (BCO only)
        // -----------------------------------------------------------
        case 'create_customer': {
            $user = requireRole(['BRANCH_CREDIT_OFFICER']);
            $db = Database::getConnection();

            $required = ['full_name', 'ghana_card_pin', 'phone_number', 'residential_address'];
            foreach ($required as $field) {
                if (empty($_POST[$field])) {
                    respond(false, "Field '{$field}' is required.", [], 422);
                }
            }

            $ghanaCard = trim($_POST['ghana_card_pin']);
            if (!preg_match('/^GHA-\d{9}-\d$/', $ghanaCard)) {
                respond(false, 'Ghana Card PIN must look like GHA-123456789-0.', [], 422);
            }

            // Optional at intake as of v3 - can be completed later. Validate format only if provided.
            $dob = trim($_POST['date_of_birth'] ?? '') ?: null;
            $gender = trim($_POST['gender'] ?? '') ?: null;
            $ghanaPost = trim($_POST['ghana_post_address'] ?? '');
            if ($ghanaPost !== '') {
                $ghanaPost = strtoupper($ghanaPost);
                if (!preg_match('/^[A-Z]{2}-\d{3}-\d{4}$/', $ghanaPost)) {
                    respond(false, 'Ghana Post Digital Address must look like CC-123-4567.', [], 422);
                }
            } else {
                $ghanaPost = null;
            }

            $exists = $db->prepare('SELECT id FROM customers WHERE ghana_card_pin = :pin');
            $exists->execute(['pin' => $ghanaCard]);
            if ($exists->fetch()) {
                respond(false, 'A customer with this Ghana Card PIN already exists.', [], 422);
            }

            $customerCode = generateCustomerCode($db);

            $stmt = $db->prepare(
                'INSERT INTO customers
                    (customer_code, full_name, date_of_birth, gender, ghana_card_pin, ghana_post_address,
                     phone_number, email, residential_address, occupation, monthly_income,
                     next_of_kin_name, next_of_kin_phone, branch_name, created_by)
                 VALUES
                    (:code, :name, :dob, :gender, :card, :post, :phone, :email, :address,
                     :occupation, :income, :nok_name, :nok_phone, :branch, :created_by)'
            );
            $stmt->execute([
                'code'        => $customerCode,
                'name'        => trim($_POST['full_name']),
                'dob'         => $dob,
                'gender'      => $gender,
                'card'        => $ghanaCard,
                'post'        => $ghanaPost,
                'phone'       => trim($_POST['phone_number']),
                'email'       => trim($_POST['email'] ?? '') ?: null,
                'address'     => trim($_POST['residential_address']),
                'occupation'  => trim($_POST['occupation'] ?? '') ?: null,
                'income'      => $_POST['monthly_income'] !== '' ? (float) ($_POST['monthly_income'] ?? 0) : null,
                'nok_name'    => trim($_POST['next_of_kin_name'] ?? '') ?: null,
                'nok_phone'   => trim($_POST['next_of_kin_phone'] ?? '') ?: null,
                'branch'      => $user['branch_name'],
                'created_by'  => $user['id'],
            ]);

            $customerId = (int) $db->lastInsertId();
            $customer = $db->query("SELECT * FROM customers WHERE id = {$customerId}")->fetch();

            respond(true, "Customer {$customerCode} created.", ['customer' => $customer]);
        }

        // -----------------------------------------------------------
        // Write: bulk customer CSV import (BCO / SYSTEM_ADMIN)
        // -----------------------------------------------------------
        case 'import_customers_csv': {
            $user = requireRole(['BRANCH_CREDIT_OFFICER', 'SYSTEM_ADMIN']);

            if (empty($_FILES['csv_file']) || ($_FILES['csv_file']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                respond(false, 'Please choose a CSV file to upload.', [], 422);
            }
            if ($_FILES['csv_file']['size'] > 5 * 1024 * 1024) {
                respond(false, 'CSV file exceeds the 5 MB limit.', [], 422);
            }

            $summary = importCustomersFromCsv($_FILES['csv_file']['tmp_name'], (int) $user['id'], $user['branch_name'] ?? 'Head Office');
            respond(true, "Import complete: {$summary['imported']} imported, {$summary['skipped']} skipped.", $summary);
        }

        // -----------------------------------------------------------
        // Read: customer directory (for the Customers page)
        // -----------------------------------------------------------
        case 'list_customers': {
            requireLogin();
            $stmt = Database::getConnection()->query(
                'SELECT id, customer_code, full_name, ghana_card_pin, phone_number, branch_name, created_at
                 FROM customers ORDER BY created_at DESC LIMIT 500'
            );
            respond(true, 'Customers loaded.', ['customers' => $stmt->fetchAll()]);
        }

        // -----------------------------------------------------------
        // Write: originate a new loan application (BCO only)
        // -----------------------------------------------------------
        case 'submit_loan': {
            $user = requireRole(['BRANCH_CREDIT_OFFICER']);

            // interest_rate is checked separately below: empty() would wrongly reject
            // a legitimate 0%-interest loan since PHP treats the string "0" as empty.
            $required = ['customer_id', 'principal_amount', 'duration_months', 'loan_purpose'];
            foreach ($required as $field) {
                if (empty($_POST[$field])) {
                    respond(false, "Field '{$field}' is required.", [], 422);
                }
            }
            if (!isset($_POST['interest_rate']) || !is_numeric($_POST['interest_rate'])) {
                respond(false, "Field 'interest_rate' is required.", [], 422);
            }

            $loan = $workflow->submitNewLoan([
                'customer_id'             => (int) $_POST['customer_id'],
                'principal_amount'        => (float) $_POST['principal_amount'],
                'interest_rate'           => (float) $_POST['interest_rate'],
                'duration_months'         => (int) $_POST['duration_months'],
                'loan_purpose'            => trim($_POST['loan_purpose']),
                'collateral_description'  => trim($_POST['collateral_description'] ?? ''),
                'branch_name'             => $user['branch_name'],
            ], (int) $user['id'], $_POST['comments'] ?? 'New loan application submitted.');

            respond(true, "Loan {$loan['loan_reference']} submitted to Branch Manager.", ['loan' => $loan]);
        }

        // -----------------------------------------------------------
        // Write: approve at whatever stage the acting user's role sits
        // -----------------------------------------------------------
        case 'approve_loan': {
            $user = requireRole([
                'BRANCH_MANAGER', 'HO_CREDIT_OFFICER', 'RISK_COMPLIANCE', 'CEO', 'BOARD_OF_DIRECTORS',
            ]);
            [$loanId, $comments] = extractLoanAction();
            $loan = $workflow->approve($loanId, (int) $user['id'], $user['role'], $comments);
            respond(true, 'Loan approved and forwarded.', ['loan' => $loan]);
        }

        case 'return_loan': {
            $user = requireRole([
                'BRANCH_MANAGER', 'HO_CREDIT_OFFICER', 'RISK_COMPLIANCE', 'CEO', 'BOARD_OF_DIRECTORS',
            ]);
            [$loanId, $comments] = extractLoanAction();
            $loan = $workflow->returnLoan($loanId, (int) $user['id'], $user['role'], $comments);
            respond(true, 'Loan returned to the previous reviewer.', ['loan' => $loan]);
        }

        case 'reject_loan': {
            $user = requireRole([
                'BRANCH_MANAGER', 'HO_CREDIT_OFFICER', 'RISK_COMPLIANCE', 'CEO', 'BOARD_OF_DIRECTORS',
            ]);
            [$loanId, $comments] = extractLoanAction();
            $loan = $workflow->reject($loanId, (int) $user['id'], $user['role'], $comments);
            respond(true, 'Loan rejected.', ['loan' => $loan]);
        }

        case 'resubmit_loan': {
            $user = requireRole(['BRANCH_CREDIT_OFFICER']);
            [$loanId, $comments] = extractLoanAction();
            $loan = $workflow->resubmit($loanId, (int) $user['id'], $comments);
            respond(true, 'Loan resubmitted to Branch Manager.', ['loan' => $loan]);
        }

        // -----------------------------------------------------------
        // Write: record disbursement, generating the repayment schedule
        // -----------------------------------------------------------
        case 'disburse_loan': {
            $user = requireRole(['BRANCH_CREDIT_OFFICER', 'BRANCH_MANAGER', 'SYSTEM_ADMIN']);
            [$loanId, $comments] = extractLoanAction();
            $loanForScopeCheck = $workflow->getLoanById($loanId);
            assertBranchScope($user, $loanForScopeCheck['branch_name']);
            $repaymentData = $repayments->disburse($loanId, (int) $user['id'], $comments);
            respond(true, 'Disbursement recorded and repayment schedule generated.', ['repayments' => $repaymentData]);
        }

        // -----------------------------------------------------------
        // Read: repayment schedule for a disbursed loan
        // -----------------------------------------------------------
        case 'get_repayment_schedule': {
            requireLogin();
            $loanId = (int) ($_GET['loan_id'] ?? 0);
            if ($loanId <= 0) {
                respond(false, 'A valid loan_id is required.', [], 422);
            }
            respond(true, 'Repayment schedule loaded.', ['repayments' => $repayments->getScheduleForLoan($loanId)]);
        }

        // -----------------------------------------------------------
        // Write: record a payment against one installment
        // -----------------------------------------------------------
        case 'record_payment': {
            $user = requireRole([
                'BRANCH_CREDIT_OFFICER', 'BRANCH_MANAGER', 'HO_CREDIT_OFFICER', 'SYSTEM_ADMIN',
            ]);
            $repaymentId = (int) ($_POST['repayment_id'] ?? 0);
            $amountPaid = (float) ($_POST['amount_paid'] ?? 0);
            $paidDate = trim($_POST['paid_date'] ?? '') ?: date('Y-m-d');
            if ($repaymentId <= 0) {
                respond(false, 'A valid repayment_id is required.', [], 422);
            }

            $branchStmt = Database::getConnection()->prepare(
                'SELECT l.branch_name FROM loan_repayments r JOIN loans l ON l.id = r.loan_id WHERE r.id = :id'
            );
            $branchStmt->execute(['id' => $repaymentId]);
            $loanBranch = $branchStmt->fetchColumn();
            if ($loanBranch === false) {
                respond(false, 'Repayment installment not found.', [], 404);
            }
            assertBranchScope($user, $loanBranch);

            $idempotencyKey = trim($_POST['idempotency_key'] ?? '') ?: null;
            $repaymentData = $repayments->recordPayment($repaymentId, $amountPaid, $paidDate, (int) $user['id'], $idempotencyKey);
            $message = !empty($repaymentData['duplicate'])
                ? 'This payment was already recorded — no changes made.'
                : 'Payment recorded.';
            respond(true, $message, ['repayments' => $repaymentData]);
        }

        // -----------------------------------------------------------
        // Write: upload a supporting document for a loan or customer
        // -----------------------------------------------------------
        case 'upload_document': {
            $user = requireLogin();

            $ownerType = strtoupper(trim($_POST['owner_type'] ?? ''));
            $ownerId = (int) ($_POST['owner_id'] ?? 0);
            $docType = trim($_POST['doc_type'] ?? 'OTHER');

            if ($ownerId <= 0 || !in_array($ownerType, ['LOAN', 'CUSTOMER'], true)) {
                respond(false, 'A valid owner_type and owner_id are required.', [], 422);
            }
            if (empty($_FILES['file'])) {
                respond(false, 'No file was uploaded.', [], 422);
            }

            $docs = new DocumentService();
            $document = $docs->store($_FILES['file'], $ownerType, $ownerId, (int) $user['id'], $docType);
            respond(true, 'Document uploaded.', ['document' => $document]);
        }

        // -----------------------------------------------------------
        // Read: notification inbox for the current user
        // -----------------------------------------------------------
        case 'get_notifications': {
            $user = requireLogin();
            $db = Database::getConnection();
            $stmt = $db->prepare(
                'SELECT id, loan_id, channel, subject, message, is_read, created_at
                 FROM notifications WHERE user_id = :uid ORDER BY created_at DESC LIMIT 50'
            );
            $stmt->execute(['uid' => $user['id']]);
            $notifications = $stmt->fetchAll();

            $unreadStmt = $db->prepare('SELECT COUNT(*) FROM notifications WHERE user_id = :uid AND is_read = 0');
            $unreadStmt->execute(['uid' => $user['id']]);

            respond(true, 'Notifications loaded.', [
                'notifications' => $notifications,
                'unread_count'  => (int) $unreadStmt->fetchColumn(),
            ]);
        }

        case 'mark_notifications_read': {
            $user = requireLogin();
            Database::getConnection()
                ->prepare('UPDATE notifications SET is_read = 1 WHERE user_id = :uid AND is_read = 0')
                ->execute(['uid' => $user['id']]);
            respond(true, 'Notifications marked as read.');
        }

        // -----------------------------------------------------------
        // Pure calculation: reducing-balance amortization schedule.
        // No DB write - safe for live-as-you-type AJAX calls.
        // -----------------------------------------------------------
        case 'calculate_amortization': {
            requireLogin();

            $principal = (float) ($_POST['principal'] ?? 0);
            $annualRate = (float) ($_POST['annual_rate'] ?? 0);
            $months = (int) ($_POST['duration_months'] ?? 0);

            if ($principal <= 0 || $annualRate < 0 || $months <= 0) {
                respond(false, 'Principal, rate and duration must be valid positive numbers.', [], 422);
            }

            $schedule = AmortizationCalculator::schedule($principal, $annualRate, $months);
            respond(true, 'Schedule calculated.', ['schedule' => $schedule]);
        }

        default:
            respond(false, 'Unknown action.', [], 400);
    }
} catch (LoanWorkflowException | DocumentUploadException | RepaymentServiceException | RuntimeException $e) {
    respond(false, $e->getMessage(), [], 422);
} catch (Throwable $e) {
    error_log('process_loan.php error: ' . $e->getMessage());
    respond(false, 'An unexpected server error occurred.', [], 500);
}

// =========================================================================
// Local helpers
// =========================================================================

/**
 * Branch-level roles (BCO/BM) may only disburse or record payments on
 * loans belonging to their own branch. Head-office roles (HO Credit
 * Officer, System Admin) are unrestricted by branch - matches the same
 * scoping already applied to the review queue in LoanWorkflow::getQueueForRole().
 */
function assertBranchScope(array $user, string $loanBranchName): void
{
    $branchScopedRoles = ['BRANCH_CREDIT_OFFICER', 'BRANCH_MANAGER'];
    if (in_array($user['role'], $branchScopedRoles, true) && ($user['branch_name'] ?? null) !== $loanBranchName) {
        respond(false, 'You can only action loans belonging to your own branch.', [], 403);
    }
}

/**
 * @return array{0:int,1:string} [loanId, comments]
 */
function extractLoanAction(): array
{
    $loanId = (int) ($_POST['loan_id'] ?? 0);
    $comments = trim($_POST['comments'] ?? '');
    if ($loanId <= 0) {
        respond(false, 'A valid loan_id is required.', [], 422);
    }
    return [$loanId, $comments];
}

function generateCustomerCode(PDO $db): string
{
    $count = (int) $db->query('SELECT COUNT(*) FROM customers')->fetchColumn();
    return 'CUST-' . str_pad((string) ($count + 1), 4, '0', STR_PAD_LEFT);
}

/**
 * Parses an uploaded CSV of legacy customers and inserts the valid,
 * non-duplicate rows. Expected columns (header row, order-independent,
 * matched case/spacing-insensitively): Full Name, Phone, Ghana Card / ID,
 * Address, Employment Status, Net Monthly Income.
 */
function importCustomersFromCsv(string $tmpPath, int $userId, string $branchName): array
{
    $db = Database::getConnection();
    $handle = fopen($tmpPath, 'r');
    if ($handle === false) {
        throw new RuntimeException('Could not read the uploaded file.');
    }

    $normalize = fn(string $s): string => strtolower(preg_replace('/[^a-z0-9]/i', '', $s));
    $columnAliases = [
        'fullname'            => 'full_name',
        'phone'               => 'phone_number',
        'phonenumber'         => 'phone_number',
        'ghanacardid'         => 'ghana_card_pin',
        'ghanacard'           => 'ghana_card_pin',
        'id'                  => 'ghana_card_pin',
        'address'             => 'residential_address',
        'employmentstatus'    => 'employment_status',
        'netmonthlyincome'    => 'monthly_income',
        'monthlyincome'       => 'monthly_income',
    ];

    $header = fgetcsv($handle);
    if ($header === false) {
        fclose($handle);
        throw new RuntimeException('The CSV file appears to be empty.');
    }

    $columnMap = []; // position => our field name
    foreach ($header as $i => $rawCol) {
        $key = $normalize($rawCol);
        if (isset($columnAliases[$key])) {
            $columnMap[$i] = $columnAliases[$key];
        }
    }
    if (!in_array('full_name', $columnMap, true) || !in_array('ghana_card_pin', $columnMap, true)) {
        fclose($handle);
        throw new RuntimeException('CSV must include at minimum a "Full Name" and "Ghana Card / ID" column.');
    }

    $imported = 0;
    $skipped = 0;
    $errors = [];
    $seenIds = [];
    $rowNumber = 1; // header was row 1

    $dupeCheck = $db->prepare('SELECT id FROM customers WHERE ghana_card_pin = :pin');
    $insert = $db->prepare(
        'INSERT INTO customers
            (customer_code, full_name, ghana_card_pin, phone_number, residential_address,
             employment_status, monthly_income, branch_name, created_by)
         VALUES (:code, :name, :pin, :phone, :address, :employment, :income, :branch, :created_by)'
    );

    while (($row = fgetcsv($handle)) !== false) {
        $rowNumber++;
        if (count(array_filter($row, fn($v) => trim((string) $v) !== '')) === 0) {
            continue; // skip blank lines
        }

        $data = [];
        foreach ($columnMap as $pos => $field) {
            $data[$field] = trim((string) ($row[$pos] ?? ''));
        }

        $fullName = $data['full_name'] ?? '';
        $ghanaCardPin = $data['ghana_card_pin'] ?? '';
        $phone = $data['phone_number'] ?? '';
        $address = $data['residential_address'] ?? '';

        if ($fullName === '' || $ghanaCardPin === '' || $phone === '' || $address === '') {
            $skipped++;
            $errors[] = "Row {$rowNumber}: missing required field (name, ID, phone, or address).";
            continue;
        }
        if (isset($seenIds[$ghanaCardPin])) {
            $skipped++;
            $errors[] = "Row {$rowNumber}: duplicate Ghana Card / ID within this file ({$ghanaCardPin}).";
            continue;
        }
        $dupeCheck->execute(['pin' => $ghanaCardPin]);
        if ($dupeCheck->fetch()) {
            $skipped++;
            $errors[] = "Row {$rowNumber}: Ghana Card / ID already exists in the system ({$ghanaCardPin}).";
            continue;
        }

        $income = $data['monthly_income'] ?? '';
        $income = $income !== '' && is_numeric(str_replace(',', '', $income)) ? (float) str_replace(',', '', $income) : null;

        $insert->execute([
            'code'       => generateCustomerCode($db),
            'name'       => $fullName,
            'pin'        => $ghanaCardPin,
            'phone'      => $phone,
            'address'    => $address,
            'employment' => $data['employment_status'] ?? null,
            'income'     => $income,
            'branch'     => $branchName,
            'created_by' => $userId,
        ]);

        $seenIds[$ghanaCardPin] = true;
        $imported++;

        if ($rowNumber > 5001) { // header + 5000 data rows
            $errors[] = 'Import stopped at 5,000 rows - split larger files.';
            break;
        }
    }

    fclose($handle);

    return [
        'imported' => $imported,
        'skipped'  => $skipped,
        'errors'   => array_slice($errors, 0, 50), // cap what we send back
    ];
}
