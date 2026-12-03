<?php
/**
 * export_loans_csv.php
 * Direct-download CSV export (not part of the JSON API since browsers
 * need a real Content-Disposition response, not a fetch() blob in this
 * simple build). Auth-gated like everything else.
 */

declare(strict_types=1);

require_once __DIR__ . '/config/session.php';
require_once __DIR__ . '/classes/LoanWorkflow.php';

$user = requireLoginOrRedirect();

function requireLoginOrRedirect(): array
{
    $user = currentUser();
    if (!$user) {
        header('Location: login.php');
        exit;
    }
    return $user;
}

$workflow = new LoanWorkflow();

$filters = [];
if (!empty($_GET['status'])) {
    $filters['status'] = $_GET['status'];
}

// Branch-level officers only ever export their own branch's book.
if (in_array($user['role'], ['BRANCH_CREDIT_OFFICER', 'BRANCH_MANAGER'], true)) {
    $filters['branch_name'] = $user['branch_name'];
} elseif (!empty($_GET['branch_name'])) {
    $filters['branch_name'] = $_GET['branch_name'];
}

$loans = $workflow->getLoansForReport($filters);

header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="rcb_loan_portfolio_' . date('Ymd_His') . '.csv"');

$out = fopen('php://output', 'w');
fputcsv($out, [
    'Loan Reference', 'Customer', 'Ghana Card PIN', 'Principal (GHS)', 'Interest Rate (%)',
    'Duration (Months)', 'Status', 'Current Stage', 'Board Approval Required', 'Branch', 'Submitted On',
]);

foreach ($loans as $loan) {
    fputcsv($out, [
        $loan['loan_reference'],
        $loan['customer_name'],
        $loan['ghana_card_pin'],
        number_format((float) $loan['principal_amount'], 2, '.', ''),
        $loan['interest_rate'],
        $loan['duration_months'],
        $loan['status'],
        $loan['current_stage_role'],
        $loan['requires_board_approval'] ? 'Yes' : 'No',
        $loan['branch_name'],
        $loan['created_at'],
    ]);
}

fclose($out);
exit;
