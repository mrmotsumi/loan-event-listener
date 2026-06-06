<?php
// classes/LoanEventListener.php
//
// Load environment variables from .env (or your framework's config loader).
// Required keys:
//   SMS_API_URL      – base URL of your SMS gateway  e.g. https://api.smsprovider.com/v1/sms
//   SMS_AUTH_KEY     – Basic-auth key (Base64 encoded user:pass)
//   SMS_SENDER_ID    – Alphanumeric sender name shown on handset  e.g. FinCorp
//
// Never commit real values. Add .env to .gitignore.

class LoanEventListener {

    private static ?mysqli $conn = null;

    // ------------------------------------------------------------------
    // Cooldown periods (hours)
    // ------------------------------------------------------------------
    private const COOLDOWN_DRAFT_REMINDER = 48;
    private const COOLDOWN_DUE_REMINDER   = 24;
    private const COOLDOWN_OVERDUE        = 72;
    private const MAX_OVERDUE_REMINDERS   = 5;

    // ------------------------------------------------------------------
    // INIT & REGISTRATION
    // ------------------------------------------------------------------

    public static function init(mysqli $databaseConnection): void {
        self::$conn = $databaseConnection;
        error_log("[LoanEventListener] Initialized with database connection");
    }

    public static function register(): void {
        static $registered = false;
        if ($registered) return;
        $registered = true;

        error_log("[LoanEventListener] Registering event listeners...");

        EventDispatcher::listen('loan.issued',           [self::class, 'onLoanIssued'],       100);
        EventDispatcher::listen('loan.extended',          [self::class, 'onLoanExtended'],      100);
        EventDispatcher::listen('loan.drafted',           [self::class, 'onLoanDrafted'],        50);
        EventDispatcher::listen('loan.approved',          [self::class, 'onLoanApproved'],      100);
        EventDispatcher::listen('loan.disbursed',         [self::class, 'onLoanDisbursed'],     100);
        EventDispatcher::listen('loan.overdue',           [self::class, 'onLoanOverdue'],        90);
        EventDispatcher::listen('loan.due_soon_3days',    [self::class, 'onLoanDueSoon'],        95);
        EventDispatcher::listen('loan.due_today',         [self::class, 'onLoanDueToday'],       95);
        EventDispatcher::listen('loan.payment_shortfall', [self::class, 'onPaymentShortfall'],   95);
        EventDispatcher::listen('loan.retro_auto_closed', [self::class, 'onRetroAutoClosed'],    95);

        // Wildcard audit listener (lowest priority — runs after all handlers)
        EventDispatcher::listen('*', [self::class, 'onAnyEvent'], -100);

        error_log("[LoanEventListener] Event listeners registered successfully");
    }

    // ------------------------------------------------------------------
    // EVENT HANDLERS
    // ------------------------------------------------------------------

    public static function onLoanIssued(array $payload): void {
        $phone          = $payload['phone']            ?? '';
        $firstName      = $payload['firstName']        ?? 'Customer';
        $loanRef        = $payload['loanRef']          ?? '';
        $amount         = $payload['amount']           ?? 0;
        $dueDate        = $payload['dueDate']          ?? '';
        $pawnType       = $payload['pawnType']         ?? '';
        $loanId         = $payload['loanId']           ?? null;
        $isCarryForward = $payload['is_carry_forward'] ?? false;

        self::logToDatabase('loan.issued', $loanId, $payload);

        if (empty($phone)) {
            error_log("[LoanEventListener] loan.issued: no phone number for loan {$loanRef}");
            return;
        }

        if ($isCarryForward) {
            $carryAmount = $payload['carry_amount']  ?? 0;
            $topUpAmount = $payload['top_up_amount'] ?? 0;
            $oldLoanRef  = $payload['old_loan_ref']  ?? '';

            $msg = sprintf(
                "🔄 *LOAN EXTENDED* 🔄\n\n"
                . "Hi %s,\n\n"
                . "Your loan has been EXTENDED/RENEWED!\n\n"
                . "📋 New Loan #: %s\n"
                . "📋 Original Loan: %s\n"
                . "💰 Carried Forward: P%s\n"
                . "💰 Top-up Amount: P%s\n"
                . "💰 Total Principal: P%s\n"
                . "📅 Due Date: %s\n\n"
                . "Thank you for continuing with %s!",
                $firstName, $loanRef, $oldLoanRef,
                number_format((float)$carryAmount, 2),
                number_format((float)$topUpAmount, 2),
                number_format((float)$amount, 2),
                date('d M Y', strtotime($dueDate)),
                self::getCompanyName()
            );
        } else {
            $typeLabel = self::getPawnTypeLabel($pawnType);

            $msg = sprintf(
                "🏦 *NEW LOAN APPLICATION* 🏦\n\n"
                . "Hi %s,\n\n"
                . "Your %s loan application has been submitted!\n\n"
                . "📋 Loan #: %s\n"
                . "💰 Amount: P%s\n"
                . "📅 Due Date: %s\n\n"
                . "✅ Status: Pending Approval\n\n"
                . "We will notify you once approved.\n\n"
                . "Thank you for choosing %s!",
                $firstName, $typeLabel, $loanRef,
                number_format((float)$amount, 2),
                date('d M Y', strtotime($dueDate)),
                self::getCompanyName()
            );
        }

        self::sendSmsWithRetry($phone, $msg, 2, $loanId);
        error_log("[LoanEventListener] loan.issued processed for {$loanRef}");
    }

    public static function onLoanDrafted(array $payload): void {
        $loanRef = $payload['loanRef'] ?? 'unknown';
        $loanId  = $payload['loanId'] ?? null;

        self::logToDatabase('loan.drafted', $loanId, $payload);

        if ($loanId && self::shouldSendReminder($loanId, 'draft_reminder')) {
            self::scheduleReminder($loanId, 24);
            self::updateReminderTracking($loanId, 'draft_reminder', true);
        }
    }

    public static function onLoanApproved(array $payload): void {
        $phone       = $payload['phone']        ?? '';
        $firstName   = $payload['firstName']    ?? 'Customer';
        $loanRef     = $payload['loanRef']      ?? '';
        $amount      = $payload['amount']       ?? 0;
        $loanId      = $payload['loanId']       ?? null;
        $isExtension = $payload['is_extension'] ?? false;

        self::logToDatabase('loan.approved', $loanId, $payload);

        if (empty($phone)) return;

        if ($isExtension) {
            $msg = sprintf(
                "✅ *EXTENSION APPROVED* ✅\n\n"
                . "Hi %s, your loan extension for %s has been APPROVED!\n\n"
                . "💰 Amount: P%s\n\n"
                . "Visit the branch to complete the process.\n\n- %s",
                $firstName, $loanRef,
                number_format((float)$amount, 2),
                self::getCompanyName()
            );
        } else {
            $msg = sprintf(
                "🎉 *LOAN APPROVED!* 🎉\n\n"
                . "Congratulations %s! Your loan %s of P%s has been APPROVED.\n\n"
                . "📍 Visit the branch for disbursement.\n"
                . "📞 Bring your ID and loan documents.\n\n- %s",
                $firstName, $loanRef,
                number_format((float)$amount, 2),
                self::getCompanyName()
            );
        }

        self::sendSmsWithRetry($phone, $msg, 2, $loanId);
    }

    public static function sendSmsPublic(string $phone, string $message): array {
        return self::sendSms($phone, $message);
    }

    public static function onLoanDisbursed(array $payload): void {
        $phone       = $payload['phone']        ?? '';
        $firstName   = $payload['firstName']    ?? 'Customer';
        $loanRef     = $payload['loanRef']      ?? '';
        $amount      = $payload['amount']       ?? 0;
        $loanId      = $payload['loanId']       ?? null;
        $isExtension = $payload['is_extension'] ?? false;

        self::logToDatabase('loan.disbursed', $loanId, $payload);

        if (empty($phone)) return;

        if ($isExtension) {
            $msg = sprintf(
                "💰 *EXTENSION DISBURSED* 💰\n\n"
                . "Hi %s, your loan extension for %s has been DISBURSED.\n\n"
                . "💰 Top-up Amount: P%s\n\n"
                . "Thank you for choosing %s.",
                $firstName, $loanRef,
                number_format((float)$amount, 2),
                self::getCompanyName()
            );
        } else {
            $msg = sprintf(
                "💵 *LOAN DISBURSED* 💵\n\n"
                . "Hi %s, your loan %s of P%s has been DISBURSED.\n\n"
                . "📅 First payment due: %s\n\n"
                . "Make payments on time to avoid penalties.\n- %s",
                $firstName, $loanRef,
                number_format((float)$amount, 2),
                date('d M Y', strtotime($payload['due_date'] ?? '+30 days')),
                self::getCompanyName()
            );
        }

        self::sendSmsWithRetry($phone, $msg, 2, $loanId);
    }

    public static function onLoanDueSoon(array $payload): void {
        $phone        = $payload['phone']        ?? '';
        $firstName    = $payload['firstName']    ?? 'Customer';
        $loanRef      = $payload['loanRef']      ?? '';
        $dueDate      = $payload['dueDate']      ?? '';
        $amountDue    = $payload['amountDue']    ?? 0;
        $daysUntilDue = $payload['daysUntilDue'] ?? 3;
        $loanId       = $payload['loanId']       ?? null;
        $pawnType     = $payload['pawnType']     ?? '';

        self::logToDatabase('loan.due_soon_3days', $loanId, $payload);

        if (empty($phone)) return;
        if (!self::shouldSendReminder($loanId, 'due_soon_reminder')) return;

        $consequences = self::getConsequenceLanguage($pawnType);
        $paymentRef   = ($pawnType === 'pawn_and_park')
            ? "💳 Make payment to Account (Ref Loan #: {$loanRef})."
            : "💳 Make payment to Account (Ref Registration Number).";

        $msg = sprintf(
            "⏰ *LOAN DUE IN %d DAYS* ⏰\n\n"
            . "Dear %s,\n\n"
            . "Your loan is due in %d days.\n\n"
            . "📋 Loan #: %s\n"
            . "💰 Amount Due: P%s\n"
            . "📅 Due Date: %s\n\n"
            . "⚠️ Pay before due date to avoid:\n%s\n\n"
            . "%s\n\n"
            . "- %s",
            $daysUntilDue, $firstName, $daysUntilDue, $loanRef,
            number_format((float)$amountDue, 2),
            date('d M Y', strtotime($dueDate)),
            $consequences, $paymentRef,
            self::getCompanyName()
        );

        $result = self::sendSmsWithRetry($phone, $msg, 2, $loanId);
        if ($result['success']) self::updateReminderTracking($loanId, 'due_soon_reminder', true);
    }

    public static function onLoanDueToday(array $payload): void {
        $phone     = $payload['phone']     ?? '';
        $firstName = $payload['firstName'] ?? 'Customer';
        $loanRef   = $payload['loanRef']   ?? '';
        $dueDate   = $payload['dueDate']   ?? '';
        $amountDue = $payload['amountDue'] ?? 0;
        $loanId    = $payload['loanId']    ?? null;
        $pawnType  = $payload['pawnType']  ?? '';

        self::logToDatabase('loan.due_today', $loanId, $payload);

        if (empty($phone)) return;
        if (!self::shouldSendReminder($loanId, 'due_today_reminder')) return;

        $consequences = self::getConsequenceLanguage($pawnType);
        $paymentRef   = ($pawnType === 'pawn_and_park')
            ? "💳 Make payment to Account (Ref Loan #: {$loanRef})."
            : "💳 Make payment to Account (Ref Registration Number).";
        $closingLine  = ($pawnType === 'pawn_and_park')
            ? "Don't lose your collateral! Pay today to prevent forfeiture."
            : "Don't lose your vehicle! Pay today to stop repossession.";

        $msg = sprintf(
            "🔔 *LOAN DUE TODAY* 🔔\n\n"
            . "URGENT: Dear %s, your loan %s is DUE TODAY!\n\n"
            . "💰 Amount Due: P%s\n"
            . "📅 Due Date: %s (TODAY)\n\n"
            . "⚠️ If not paid by close of business:\n%s\n\n"
            . "%s\n\n"
            . "📞 Call us immediately.\n\n"
            . "%s\n\n- %s Management",
            $firstName, $loanRef,
            number_format((float)$amountDue, 2),
            date('d M Y', strtotime($dueDate)),
            $consequences, $paymentRef, $closingLine,
            self::getCompanyName()
        );

        $result = self::sendSmsWithRetry($phone, $msg, 3, $loanId);
        if ($result['success']) {
            self::updateReminderTracking($loanId, 'due_today_reminder', true);
            self::createTask($loanId, 'due_today_followup', 'high',
                "Loan due today. Customer notified via SMS. Follow up if no payment by EOD.");
        }
    }

    public static function onLoanExtended(array $payload): void {
        $phone            = $payload['phone']             ?? '';
        $firstName        = $payload['firstName']         ?? 'Customer';
        $loanRef          = $payload['loanRef']           ?? '';
        $newDueDate       = $payload['new_due_date']      ?? '';
        $extensionFee     = $payload['extension_fee']     ?? 0;
        $remainingBalance = $payload['remaining_balance'] ?? 0;
        $extensionNumber  = $payload['extension_number']  ?? 1;
        $interestRate     = $payload['interest_rate']     ?? 15;
        $loanId           = $payload['loanId']            ?? null;
        $pawnType         = $payload['pawnType']          ?? '';

        self::logToDatabase('loan.extended', $loanId, $payload);

        if (empty($phone)) return;

        $msg = sprintf(
            "⏰ *LOAN EXTENSION CONFIRMED* ⏰\n\n"
            . "Hi %s, your loan %s has been EXTENDED!\n\n"
            . "🔢 Extension #: %d of 4\n"
            . "💰 Extension Fee: P%s\n"
            . "💰 Remaining Balance: P%s\n"
            . "📅 New Due Date: %s\n"
            . "📈 Interest Rate: %d%% per month\n\n"
            . "Thank you for your continued business with %s!",
            $firstName, $loanRef, $extensionNumber,
            number_format((float)$extensionFee, 2),
            number_format((float)$remainingBalance, 2),
            date('d M Y', strtotime($newDueDate)),
            $interestRate,
            self::getCompanyName()
        );

        self::sendSmsWithRetry($phone, $msg, 3, $loanId);

        if ($extensionNumber >= 3) {
            $escalationNote = ($pawnType === 'pawn_and_park')
                ? "Customer on extension #{$extensionNumber}. Final extension before collateral is listed for sale."
                : "Customer on extension #{$extensionNumber}. Final extension before repossession.";
            self::createTask($loanId, 'final_extension_reminder', 'high', $escalationNote);
        }
    }

    public static function onLoanOverdue(array $payload): void {
        $phone       = $payload['phone']       ?? '';
        $firstName   = $payload['firstName']   ?? 'Customer';
        $loanRef     = $payload['loanRef']     ?? '';
        $daysOverdue = $payload['daysOverdue'] ?? 0;
        $amountDue   = $payload['amountDue']   ?? 0;
        $loanId      = $payload['loanId']      ?? null;
        $pawnType    = $payload['pawnType']    ?? '';

        self::logToDatabase('loan.overdue', $loanId, $payload);

        if (empty($phone) || !$loanId) return;
        if (!self::shouldSendOverdueNotification($loanId, $daysOverdue)) return;

        $urgency         = $daysOverdue > 30 ? 'URGENT: ' : ($daysOverdue > 15 ? 'IMPORTANT: ' : '');
        $consequenceLine = self::getOverdueConsequenceLine($pawnType);

        $msg = sprintf(
            "%sDear %s, your loan %s is %d days overdue. Amount due: P%s. "
            . "%s "
            . "If you have already made payment, please disregard. - %s",
            $urgency, $firstName, $loanRef, $daysOverdue,
            number_format((float)$amountDue, 2),
            $consequenceLine,
            self::getCompanyName()
        );

        $result = self::sendSmsWithRetry($phone, $msg, 3, $loanId);

        if ($result['success']) {
            self::updateOverdueTracking($loanId);
            self::updateReminderTracking($loanId, 'overdue_reminder', true);

            if ($daysOverdue > 45 && !self::hasActiveTask($loanId, 'collection_call')) {
                self::createTask($loanId, 'collection_call', 'high', "Overdue by {$daysOverdue} days");
            }
            if ($daysOverdue > 60 && !self::hasActiveEscalation($loanId)) {
                self::escalateToManagement($loanId, $daysOverdue, $amountDue);
            }
        }
    }

    // ------------------------------------------------------------------
    // Payment monitor handlers
    // ------------------------------------------------------------------

    /**
     * Fired by cron / browser monitor when a loan falls below its expected
     * payment for the current 30-day cycle.
     *
     * Payload keys:
     *   phone, loanRef, customerName, branchName, loanType,
     *   cycleNumber, paidInCycle, expectedAmount, shortfallAmount,
     *   daysElapsed, loanId
     */
    public static function onPaymentShortfall(array $payload): void {
        $phone          = $payload['phone']           ?? '';
        $loanRef        = $payload['loanRef']         ?? '';
        $customerName   = $payload['customerName']    ?? 'Customer';
        $branchName     = $payload['branchName']      ?? '';
        $loanType       = $payload['loanType']        ?? '';
        $cycleNumber    = $payload['cycleNumber']     ?? 1;
        $paidInCycle    = $payload['paidInCycle']     ?? 0;
        $expectedAmount = $payload['expectedAmount']  ?? 0;
        $shortfall      = $payload['shortfallAmount'] ?? 0;
        $daysElapsed    = $payload['daysElapsed']     ?? 0;
        $loanId         = $payload['loanId']          ?? null;

        self::logToDatabase('loan.payment_shortfall', $loanId, $payload);

        if (empty($phone)) {
            error_log("[LoanEventListener] payment_shortfall: no manager phone for loan {$loanRef}");
            return;
        }

        $msg = sprintf(
            "⚠️ PAYMENT SHORTFALL\n\n"
            . "Loan: %s\n"
            . "Customer: %s\n"
            . "Branch: %s\n"
            . "Type: %s\n"
            . "Cycle: Month %d (Day %d)\n\n"
            . "Expected: P%s\n"
            . "Paid: P%s\n"
            . "Shortfall: P%s\n\n"
            . "Please follow up with the customer.",
            $loanRef, $customerName, $branchName, $loanType,
            $cycleNumber, $daysElapsed,
            number_format((float)$expectedAmount, 2),
            number_format((float)$paidInCycle, 2),
            number_format((float)$shortfall, 2)
        );

        $result = self::sendSmsWithRetry($phone, $msg, 2, $loanId);

        if ($result['success']) {
            error_log("[LoanEventListener] Shortfall SMS sent for loan {$loanRef} → {$phone}");
        } else {
            error_log("[LoanEventListener] Shortfall SMS FAILED for loan {$loanRef}: " . ($result['error'] ?? 'unknown'));
        }
    }

    /**
     * Fired by cron / browser monitor when a loan is auto-closed because
     * month-1 payments already covered the expected amount.
     *
     * Payload keys:
     *   phone, loanRef, customerName, branchName, loanType,
     *   daysElapsed, expectedAmount, paidCycle1, overpayment,
     *   refundAmount, prevStatus, loanId
     */
    public static function onRetroAutoClosed(array $payload): void {
        $phone          = $payload['phone']          ?? '';
        $loanRef        = $payload['loanRef']        ?? '';
        $customerName   = $payload['customerName']   ?? 'Customer';
        $branchName     = $payload['branchName']     ?? '';
        $loanType       = $payload['loanType']       ?? '';
        $daysElapsed    = $payload['daysElapsed']    ?? 0;
        $expectedAmount = $payload['expectedAmount'] ?? 0;
        $paidCycle1     = $payload['paidCycle1']     ?? 0;
        $overpayment    = $payload['overpayment']    ?? 0;
        $refundAmount   = $payload['refundAmount']   ?? 0;
        $prevStatus     = $payload['prevStatus']     ?? '';
        $loanId         = $payload['loanId']         ?? null;

        self::logToDatabase('loan.retro_auto_closed', $loanId, $payload);

        if (empty($phone)) {
            error_log("[LoanEventListener] retro_auto_closed: no manager phone for loan {$loanRef}");
            return;
        }

        $refundLine = $refundAmount > 0
            ? "\n💚 Refund queued: P" . number_format((float)$refundAmount, 2) . " (pending processing)"
            : '';

        $msg = sprintf(
            "✅ LOAN AUTO-CLOSED\n\n"
            . "Loan: %s\n"
            . "Customer: %s\n"
            . "Branch: %s\n"
            . "Type: %s\n"
            . "Was: %s (Day %d)\n\n"
            . "Month-1 expected: P%s\n"
            . "Paid in days 1–30: P%s\n"
            . "Status: CLOSED ✅\n"
            . "Collateral: Released ✅%s\n\n"
            . "No further action required.",
            $loanRef, $customerName, $branchName, $loanType,
            $prevStatus, $daysElapsed,
            number_format((float)$expectedAmount, 2),
            number_format((float)$paidCycle1, 2),
            $refundLine
        );

        $result = self::sendSmsWithRetry($phone, $msg, 2, $loanId);

        if ($result['success']) {
            error_log("[LoanEventListener] Auto-close SMS sent for loan {$loanRef} → {$phone}");
        } else {
            error_log("[LoanEventListener] Auto-close SMS FAILED for loan {$loanRef}: " . ($result['error'] ?? 'unknown'));
        }
    }

    // ------------------------------------------------------------------
    // Wildcard audit handler
    // ------------------------------------------------------------------

    public static function onAnyEvent(array $payload): void {
        static $eventCount = 0;
        $eventCount++;
        if ($eventCount % 100 === 0) {
            error_log("[LoanEventListener] Processed {$eventCount} total events");
        }
    }

    // ------------------------------------------------------------------
    // SMS HELPERS
    // ------------------------------------------------------------------

    private static function sendSmsWithRetry(string $phone, string $message, int $maxRetries, ?int $loanId = null): array {
        $attempt    = 0;
        $lastResult = ['success' => false, 'error' => 'No attempt made'];

        while ($attempt < $maxRetries) {
            $attempt++;
            $result = self::sendSms($phone, $message);
            self::logSmsAttempt($loanId, $phone, $message, $result, $attempt);
            if ($result['success']) return $result;
            $lastResult = $result;
            // Exponential back-off: 1s, 2s, 4s ...
            if ($attempt < $maxRetries) sleep(pow(2, $attempt - 1));
        }

        return $lastResult;
    }

    private static function sendSms(string $phone, string $message): array {
        // ------------------------------------------------------------------
        // Configuration — loaded from environment variables.
        // Set these in your .env file (never hard-code credentials here).
        //
        //   SMS_API_URL   = https://api.your-sms-provider.com/v1/sms
        //   SMS_AUTH_KEY  = your_base64_encoded_api_key
        //   SMS_SENDER_ID = YourBrand
        // ------------------------------------------------------------------
        $apiUrl   = getenv('SMS_API_URL')   ?: $_ENV['SMS_API_URL']   ?? '';
        $authKey  = getenv('SMS_AUTH_KEY')  ?: $_ENV['SMS_AUTH_KEY']  ?? '';
        $senderId = getenv('SMS_SENDER_ID') ?: $_ENV['SMS_SENDER_ID'] ?? 'LoanAlert';

        if (empty($apiUrl) || empty($authKey)) {
            error_log("[LoanEventListener] SMS not configured — SMS_API_URL or SMS_AUTH_KEY missing");
            return ['success' => false, 'error' => 'SMS gateway not configured'];
        }

        // Normalise phone number to E.164 format (+2677XXXXXXX for Botswana)
        $phone = preg_replace('/\s+/', '', $phone);
        if (strpos($phone, '0') === 0) {
            $phone = '+267' . substr($phone, 1);
        } elseif (strpos($phone, '267') === 0 && strpos($phone, '+') !== 0) {
            $phone = '+' . $phone;
        }

        $postData = [
            'source'      => $senderId,
            'destination' => $phone,
            'text'        => $message,
        ];

        $ch = curl_init($apiUrl);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => json_encode($postData),
            CURLOPT_HTTPHEADER     => [
                'accept: application/json',
                'authorization: Basic ' . $authKey,
                'content-type: application/json',
            ],
            CURLOPT_TIMEOUT        => 15,
            CURLOPT_SSL_VERIFYPEER => true,
        ]);

        $response  = curl_exec($ch);
        $httpCode  = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        $decoded = json_decode($response, true);
        $success = ($httpCode >= 200 && $httpCode < 300 && empty($decoded['error']));

        return [
            'success'    => $success,
            'error'      => $curlError ?: ($decoded['error'] ?? null),
            'response'   => $decoded,
            'message_id' => $decoded['message_id'] ?? null,
            'http_code'  => $httpCode,
        ];
    }

    // ------------------------------------------------------------------
    // REMINDER / OVERDUE TRACKING
    // ------------------------------------------------------------------

    private static function shouldSendReminder(int $loanId, string $reminderType): bool {
        if (!self::$conn) return true;

        $stmt = mysqli_prepare(self::$conn,
            "SELECT * FROM reminder_tracking WHERE loan_id = ? AND reminder_type = ?");
        mysqli_stmt_bind_param($stmt, "is", $loanId, $reminderType);
        mysqli_stmt_execute($stmt);
        $tracking = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
        mysqli_stmt_close($stmt);

        if (!$tracking) return true;
        if ($tracking['sent_count'] >= $tracking['max_sends']) return false;

        $cooldownHours = match($reminderType) {
            'draft_reminder'   => self::COOLDOWN_DRAFT_REMINDER,
            'due_reminder'     => self::COOLDOWN_DUE_REMINDER,
            'overdue_reminder' => self::COOLDOWN_OVERDUE,
            default            => 24,
        };

        $nextAllowed = $tracking['next_allowed_at'];
        return !$nextAllowed || strtotime($nextAllowed) <= time();
    }

    private static function updateReminderTracking(int $loanId, string $reminderType, bool $sent): void {
        if (!$sent || !self::$conn) return;

        $cooldownHours = match($reminderType) {
            'draft_reminder'   => self::COOLDOWN_DRAFT_REMINDER,
            'due_reminder'     => self::COOLDOWN_DUE_REMINDER,
            'overdue_reminder' => self::COOLDOWN_OVERDUE,
            default            => 24,
        };

        $nextAllowed = date('Y-m-d H:i:s', strtotime("+{$cooldownHours} hours"));
        $sql = "INSERT INTO reminder_tracking
                    (loan_id, reminder_type, last_sent_at, sent_count, next_allowed_at)
                VALUES (?, ?, NOW(), 1, ?)
                ON DUPLICATE KEY UPDATE
                    last_sent_at    = NOW(),
                    sent_count      = sent_count + 1,
                    next_allowed_at = ?";
        $stmt = mysqli_prepare(self::$conn, $sql);
        mysqli_stmt_bind_param($stmt, "isss", $loanId, $reminderType, $nextAllowed, $nextAllowed);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
    }

    private static function shouldSendOverdueNotification(int $loanId, int $daysOverdue): bool {
        if (!self::$conn) return true;

        $stmt = mysqli_prepare(self::$conn,
            "SELECT last_overdue_notification, overdue_notification_count FROM loan WHERE id = ?");
        mysqli_stmt_bind_param($stmt, "i", $loanId);
        mysqli_stmt_execute($stmt);
        $loan = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
        mysqli_stmt_close($stmt);

        if (!$loan) return true;
        if ($loan['overdue_notification_count'] >= self::MAX_OVERDUE_REMINDERS) return false;

        $lastSent = $loan['last_overdue_notification'];

        if ($daysOverdue <= 7)  return !$lastSent || strtotime($lastSent) < strtotime('-2 days');
        if ($daysOverdue <= 30) return !$lastSent || strtotime($lastSent) < strtotime('-7 days');
        return $loan['overdue_notification_count'] < 3;
    }

    private static function updateOverdueTracking(int $loanId): void {
        if (!self::$conn) return;
        $stmt = mysqli_prepare(self::$conn,
            "UPDATE loan
             SET last_overdue_notification      = NOW(),
                 overdue_notification_count     = overdue_notification_count + 1
             WHERE id = ?");
        mysqli_stmt_bind_param($stmt, "i", $loanId);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
    }

    // ------------------------------------------------------------------
    // TASKS & ESCALATIONS
    // ------------------------------------------------------------------

    private static function createTask(int $loanId, string $taskType, string $priority, ?string $notes = null): void {
        if (!self::$conn) return;
        self::ensureTablesExist();
        $stmt = mysqli_prepare(self::$conn,
            "INSERT INTO follow_up_tasks
                (loan_id, task_type, priority, notes, status, created_at)
             VALUES (?, ?, ?, ?, 'pending', NOW())");
        mysqli_stmt_bind_param($stmt, "isss", $loanId, $taskType, $priority, $notes);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
    }

    private static function hasActiveTask(int $loanId, string $taskType): bool {
        if (!self::$conn) return false;
        $stmt = mysqli_prepare(self::$conn,
            "SELECT id FROM follow_up_tasks
             WHERE loan_id = ? AND task_type = ? AND status IN ('pending','in_progress')
             LIMIT 1");
        mysqli_stmt_bind_param($stmt, "is", $loanId, $taskType);
        mysqli_stmt_execute($stmt);
        $exists = mysqli_num_rows(mysqli_stmt_get_result($stmt)) > 0;
        mysqli_stmt_close($stmt);
        return $exists;
    }

    private static function escalateToManagement(int $loanId, int $daysOverdue, float $amountDue): void {
        if (!self::$conn) return;
        self::ensureTablesExist();
        $reason = "Loan overdue by {$daysOverdue} days. Amount outstanding: P" . number_format($amountDue, 2);
        $stmt   = mysqli_prepare(self::$conn,
            "INSERT INTO escalations (loan_id, reason, severity, status, created_at)
             VALUES (?, ?, 'critical', 'pending', NOW())");
        mysqli_stmt_bind_param($stmt, "is", $loanId, $reason);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
    }

    private static function hasActiveEscalation(int $loanId): bool {
        if (!self::$conn) return false;
        $stmt = mysqli_prepare(self::$conn,
            "SELECT id FROM escalations WHERE loan_id = ? AND status = 'pending' LIMIT 1");
        mysqli_stmt_bind_param($stmt, "i", $loanId);
        mysqli_stmt_execute($stmt);
        $exists = mysqli_num_rows(mysqli_stmt_get_result($stmt)) > 0;
        mysqli_stmt_close($stmt);
        return $exists;
    }

    // ------------------------------------------------------------------
    // SCHEDULING
    // ------------------------------------------------------------------

    private static function scheduleReminder(int $loanId, int $delayHours): void {
        // In this implementation reminders are queued via the reminder_tracking
        // table and dispatched by the monitoring cron job.
        // Replace with a proper job queue (e.g. Laravel Queue, Beanstalkd)
        // for higher-volume deployments.
        error_log("[LoanEventListener] Reminder scheduled for loan {$loanId} in {$delayHours}h");
    }

    // ------------------------------------------------------------------
    // LOGGING
    // ------------------------------------------------------------------

    private static function logToDatabase(string $eventType, ?int $loanId, array $payload): void {
        if (!self::$conn) return;
        self::ensureTablesExist();
        $stmt = mysqli_prepare(self::$conn,
            "INSERT INTO event_logs (event_type, loan_id, payload, created_at)
             VALUES (?, ?, ?, NOW())");
        if (!$stmt) return;
        $payloadJson = json_encode($payload);
        mysqli_stmt_bind_param($stmt, "sis", $eventType, $loanId, $payloadJson);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
    }

    private static function logSmsAttempt(?int $loanId, string $phone, string $message, array $result, int $attempt): void {
        if (!self::$conn) return;
        self::ensureTablesExist();
        $stmt = mysqli_prepare(self::$conn,
            "INSERT INTO sms_logs
                (loan_id, phone, message, status, error, message_id, attempt, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, NOW())");
        if (!$stmt) return;
        $status    = $result['success'] ? 'sent' : 'failed';
        $error     = $result['error']      ?? null;
        $messageId = $result['message_id'] ?? null;
        mysqli_stmt_bind_param($stmt, "isssssi", $loanId, $phone, $message, $status, $error, $messageId, $attempt);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
    }

    // ------------------------------------------------------------------
    // UTILITIES
    // ------------------------------------------------------------------

    private static function getCompanyName(): string {
        return getenv('COMPANY_NAME') ?: $_ENV['COMPANY_NAME'] ?? 'FinCorp Lending';
    }

    private static function getPawnTypeLabel(string $pawnType): string {
        return match($pawnType) {
            'pawn_and_drive' => 'Pawn & Drive',
            'pawn_and_park'  => 'Pawn & Park',
            'pawn_and_hold'  => 'Pawn & Hold',
            default          => 'Pawn Loan',
        };
    }

    private static function getConsequenceLanguage(string $pawnType): string {
        if ($pawnType === 'pawn_and_park') {
            return "• 1% daily grace fee (first 7 days)\n"
                 . "• 30% penalty fee (after 7 days)\n"
                 . "• Collateral may be listed for sale";
        }
        return "• 1% daily grace fee (first 7 days)\n"
             . "• 30% penalty fee (after 7 days)\n"
             . "• Vehicle repossession";
    }

    private static function getOverdueConsequenceLine(string $pawnType): string {
        return ($pawnType === 'pawn_and_park')
            ? "Please contact us immediately to avoid collateral forfeiture."
            : "Please contact us immediately to avoid repossession.";
    }

    // ------------------------------------------------------------------
    // SCHEMA BOOTSTRAP
    // ------------------------------------------------------------------

    private static function ensureTablesExist(): void {
        if (!self::$conn) return;

        $tables = [
            "CREATE TABLE IF NOT EXISTS event_logs (
                id         INT AUTO_INCREMENT PRIMARY KEY,
                event_type VARCHAR(100) NOT NULL,
                loan_id    INT NULL,
                payload    TEXT,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_event_type (event_type),
                INDEX idx_loan_id    (loan_id)
            ) ENGINE=InnoDB",

            "CREATE TABLE IF NOT EXISTS sms_logs (
                id         INT AUTO_INCREMENT PRIMARY KEY,
                loan_id    INT NULL,
                phone      VARCHAR(20)  NOT NULL,
                message    TEXT,
                status     ENUM('sent','failed') DEFAULT 'sent',
                error      TEXT,
                message_id VARCHAR(100),
                attempt    INT DEFAULT 1,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_loan_id (loan_id)
            ) ENGINE=InnoDB",

            "CREATE TABLE IF NOT EXISTS follow_up_tasks (
                id          INT AUTO_INCREMENT PRIMARY KEY,
                loan_id     INT,
                task_type   VARCHAR(50),
                priority    ENUM('low','medium','high') DEFAULT 'medium',
                status      ENUM('pending','in_progress','completed','cancelled') DEFAULT 'pending',
                assigned_to VARCHAR(100),
                notes       TEXT,
                created_at  DATETIME DEFAULT CURRENT_TIMESTAMP,
                completed_at DATETIME NULL,
                INDEX idx_loan_id (loan_id),
                INDEX idx_status  (status)
            ) ENGINE=InnoDB",

            "CREATE TABLE IF NOT EXISTS reminder_tracking (
                id              INT AUTO_INCREMENT PRIMARY KEY,
                loan_id         INT          NOT NULL,
                reminder_type   VARCHAR(50)  NOT NULL,
                last_sent_at    DATETIME,
                sent_count      INT DEFAULT 0,
                max_sends       INT DEFAULT 3,
                next_allowed_at DATETIME,
                created_at      DATETIME  DEFAULT CURRENT_TIMESTAMP,
                updated_at      TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY unique_loan_reminder (loan_id, reminder_type)
            ) ENGINE=InnoDB",

            "CREATE TABLE IF NOT EXISTS escalations (
                id          INT AUTO_INCREMENT PRIMARY KEY,
                loan_id     INT NOT NULL,
                reason      TEXT,
                severity    ENUM('high','critical') DEFAULT 'high',
                status      ENUM('pending','resolved','ignored') DEFAULT 'pending',
                resolved_by VARCHAR(100),
                resolved_at DATETIME,
                created_at  DATETIME DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_loan_id (loan_id),
                INDEX idx_status  (status)
            ) ENGINE=InnoDB",
        ];

        foreach ($tables as $ddl) {
            if (!mysqli_query(self::$conn, $ddl)) {
                error_log("[LoanEventListener] Schema error: " . mysqli_error(self::$conn));
            }
        }
    }
}
