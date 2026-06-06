# LoanEventListener

> Production event-driven SMS notification system for a regulated multi-branch lending platform.  
> Built in PHP 8.1 — handles the full loan lifecycle from application to overdue escalation.

---

## What This Is

This is a real production component extracted from a loan management platform serving multiple branches under financial services regulation. It processes every significant loan lifecycle event and fires the appropriate SMS notification to customers or branch managers — with deduplication, cooldown enforcement, retry logic, and automatic escalation.

It is not a tutorial project. It runs on live financial data.

---

## Architecture

![Architecture](docs/loan_event_listener_architecture.png)

```


Application Layer
      │
      ▼
EventDispatcher::fire('loan.issued', $payload)
      │
      ▼
┌─────────────────────────────────────────────────┐
│              LoanEventListener                  │
│                                                 │
│  ┌─────────────────┐   ┌──────────────────────┐ │
│  │  Event Handlers │   │  Reminder Tracking   │ │
│  │  ─────────────  │   │  ──────────────────  │ │
│  │  onLoanIssued   │   │  Cooldown periods    │ │
│  │  onLoanApproved │   │  Max send limits     │ │
│  │  onLoanDisbursed│   │  next_allowed_at     │ │
│  │  onLoanDueSoon  │   └──────────────────────┘ │
│  │  onLoanDueToday │                            │
│  │  onLoanOverdue  │   ┌──────────────────────┐ │
│  │  onLoanExtended │   │  Task & Escalation   │ │
│  │  onShortfall    │   │  ──────────────────  │ │
│  │  onAutoClosed   │   │  follow_up_tasks     │ │
│  └─────────────────┘   │  escalations table   │ │
│                         └──────────────────────┘ │
│                                                 │
│  ┌─────────────────────────────────────────────┐ │
│  │  sendSmsWithRetry()                         │ │
│  │  ── Exponential back-off (1s → 2s → 4s)    │ │
│  │  ── Logs every attempt to sms_logs          │ │
│  │  ── Returns success/failure with message_id │ │
│  └─────────────────────────────────────────────┘ │
└─────────────────────────────────────────────────┘
      │
      ▼
SMS Gateway API (HTTP/JSON)
```

---

## Events Handled

| Event | Recipient | Trigger |
|-------|-----------|---------|
| `loan.issued` | Customer | New loan submitted or carry-forward renewed |
| `loan.approved` | Customer | Loan or extension approved by officer |
| `loan.disbursed` | Customer | Cash disbursed at branch |
| `loan.due_soon_3days` | Customer | 3 days before due date |
| `loan.due_today` | Customer | Due date — urgent with consequence language |
| `loan.extended` | Customer | Extension confirmed, escalates at 3rd extension |
| `loan.overdue` | Customer | Tiered by days overdue (7 / 15 / 30 / 45 / 60+) |
| `loan.payment_shortfall` | Branch Manager | Customer below expected cycle payment |
| `loan.retro_auto_closed` | Branch Manager | System auto-closed a fully-paid loan |
| `*` (wildcard) | Internal | Audit counter — logs every 100 events |

---

## Key Design Decisions

### 1. Cooldown Enforcement
Prevents SMS spam. Each reminder type has a minimum gap before it can fire again:

```php
private const COOLDOWN_DRAFT_REMINDER = 48; // hours
private const COOLDOWN_DUE_REMINDER   = 24;
private const COOLDOWN_OVERDUE        = 72;
private const MAX_OVERDUE_REMINDERS   = 5;
```

The `reminder_tracking` table stores `sent_count`, `last_sent_at`, and `next_allowed_at` per loan per reminder type. `shouldSendReminder()` checks all three before allowing a send.

### 2. Tiered Overdue Frequency
Overdue reminders do not fire at a fixed interval — frequency increases with urgency:

```
Days 1–7   overdue → remind every 2 days
Days 8–30  overdue → remind every 7 days
Days 30+   overdue → max 3 total reminders
Days 45+   → auto-create collection_call task
Days 60+   → escalate to management (escalations table)
```

### 3. Exponential Back-off Retry
Failed SMS sends retry with increasing delays — avoids hammering a temporarily unavailable gateway:

```php
sleep(pow(2, $attempt - 1));  // 1s, 2s, 4s
```

Every attempt (success or failure) is written to `sms_logs` with the gateway's `message_id` for reconciliation.

### 4. Loan Type Branching
The platform supports two collateral models with different legal consequences. Consequence language in SMS messages branches on `pawnType`:

- `pawn_and_drive` → warns of **vehicle repossession**
- `pawn_and_park`  → warns of **collateral forfeiture**

This ensures customers always receive legally accurate consequence language.

### 5. Wildcard Audit Listener
A `*` listener runs at priority `-100` (after all handlers) and counts total events processed. Logs every 100 events for operational visibility.

### 6. Self-Bootstrapping Schema
`ensureTablesExist()` creates all required tables if they do not exist — useful for new branch deployments or fresh test environments with no manual DB setup required.

---

## Database Tables

| Table | Purpose |
|-------|---------|
| `event_logs` | Full audit trail of every fired event and its payload |
| `sms_logs` | Every SMS attempt — status, error, gateway message_id, retry count |
| `reminder_tracking` | Per-loan per-type cooldown state |
| `follow_up_tasks` | Auto-created tasks for branch staff (collection calls etc.) |
| `escalations` | Management escalation records for 60+ day overdue loans |

See [`schema/schema.sql`](schema/schema.sql) for full DDL.

---

## Setup

### 1. Clone and configure

```bash
git clone https://github.com/mrmotsumi/loan-event-listener.git
cd loan-event-listener
cp .env.example .env
```

Edit `.env`:

```env
SMS_API_URL=https://api.your-sms-provider.com/v1/sms
SMS_AUTH_KEY=your_base64_encoded_key
SMS_SENDER_ID=YourBrand
COMPANY_NAME=Your Company Name
```

### 2. Create database tables

```bash
mysql -u youruser -p yourdb < schema/schema.sql
```

Or let the system auto-create them on first run via `ensureTablesExist()`.

### 3. Bootstrap in your application

```php
require_once 'classes/EventDispatcher.php';
require_once 'classes/LoanEventListener.php';

// Once at application startup
LoanEventListener::init($mysqlConnection);
LoanEventListener::register();
```

### 4. Fire events from your business logic

```php
// When a loan is issued
EventDispatcher::fire('loan.issued', [
    'loanId'    => $loan->id,
    'loanRef'   => $loan->reference,
    'phone'     => $customer->phone,
    'firstName' => $customer->first_name,
    'amount'    => $loan->principal,
    'dueDate'   => $loan->due_date,
    'pawnType'  => $loan->type,
]);
```

See [`examples/usage.php`](examples/usage.php) for all event payloads.

---

## AWS-Equivalent Architecture

This system was built on shared hosting with cron jobs. The cloud-native equivalent on AWS:

```
Loan Application  ──►  SNS Topic (loan-events)
                              │
                    ┌─────────┴──────────┐
                    ▼                    ▼
             SQS Queue             SQS Queue
          (customer-sms)        (manager-alerts)
                    │                    │
                    ▼                    ▼
              Lambda Fn            Lambda Fn
           (send customer       (send manager
               SMS)                 SMS)
                    │
                    ▼
             DynamoDB Table
          (reminder_tracking)

EventBridge Scheduler ──► Lambda (overdue cron)
CloudWatch Alarms     ──► SNS   (escalation alerts)
```

Key mapping:
- `EventDispatcher` → **Amazon SNS**
- `reminder_tracking` table → **DynamoDB** (TTL-based cooldown)
- Cron jobs → **EventBridge Scheduler**
- `sms_logs` table → **CloudWatch Logs + DynamoDB**
- `escalations` table → **SNS → Email/PagerDuty**

---

## Requirements

- PHP 8.1+
- MySQL 5.7+ / MariaDB 10.3+
- cURL extension enabled
- Any SMS gateway with a REST/JSON API

---

## License

MIT — free to use, adapt, and build on.

---

*Extracted and anonymised from a production lending platform. Company names, API credentials, and branch data have been removed. Core business logic and architecture are unchanged.*
