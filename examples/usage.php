<?php
// examples/usage.php
// Demonstrates how to bootstrap and fire events.

require_once __DIR__ . '/../classes/EventDispatcher.php';
require_once __DIR__ . '/../classes/LoanEventListener.php';

// 1. Connect to your database
$conn = new mysqli('localhost', 'db_user', 'db_pass', 'loan_db');

// 2. Initialise and register all listeners once at app bootstrap
LoanEventListener::init($conn);
LoanEventListener::register();

// ── Fire: loan issued ─────────────────────────────────────────────────
EventDispatcher::fire('loan.issued', [
    'loanId'    => 1001,
    'loanRef'   => 'LN-2024-001',
    'phone'     => '+26771234567',
    'firstName' => 'Kefilwe',
    'amount'    => 5000.00,
    'dueDate'   => '2024-08-01',
    'pawnType'  => 'pawn_and_drive',
]);

// ── Fire: payment shortfall (manager alert) ───────────────────────────
EventDispatcher::fire('loan.payment_shortfall', [
    'loanId'         => 1001,
    'loanRef'        => 'LN-2024-001',
    'phone'          => '+26777000001',   // branch manager phone
    'customerName'   => 'Kefilwe Sithole',
    'branchName'     => 'Branch A',
    'loanType'       => 'Pawn & Drive',
    'cycleNumber'    => 1,
    'paidInCycle'    => 1200.00,
    'expectedAmount' => 2500.00,
    'shortfallAmount'=> 1300.00,
    'daysElapsed'    => 20,
]);

// ── Fire: overdue ─────────────────────────────────────────────────────
EventDispatcher::fire('loan.overdue', [
    'loanId'     => 1001,
    'loanRef'    => 'LN-2024-001',
    'phone'      => '+26771234567',
    'firstName'  => 'Kefilwe',
    'daysOverdue'=> 10,
    'amountDue'  => 5750.00,
    'pawnType'   => 'pawn_and_drive',
]);
