-- ============================================================
-- LoanEventListener — Database Schema
-- Engine: MySQL / MariaDB  |  Charset: utf8mb4
-- Tables are also auto-created by ensureTablesExist() at runtime.
-- Run this script once on a fresh database to pre-create them.
-- ============================================================

CREATE TABLE IF NOT EXISTS event_logs (
    id         INT AUTO_INCREMENT PRIMARY KEY,
    event_type VARCHAR(100) NOT NULL,
    loan_id    INT NULL,
    payload    TEXT,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_event_type (event_type),
    INDEX idx_loan_id    (loan_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS sms_logs (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS follow_up_tasks (
    id           INT AUTO_INCREMENT PRIMARY KEY,
    loan_id      INT,
    task_type    VARCHAR(50),
    priority     ENUM('low','medium','high') DEFAULT 'medium',
    status       ENUM('pending','in_progress','completed','cancelled') DEFAULT 'pending',
    assigned_to  VARCHAR(100),
    notes        TEXT,
    created_at   DATETIME DEFAULT CURRENT_TIMESTAMP,
    completed_at DATETIME NULL,
    INDEX idx_loan_id (loan_id),
    INDEX idx_status  (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS reminder_tracking (
    id              INT AUTO_INCREMENT PRIMARY KEY,
    loan_id         INT         NOT NULL,
    reminder_type   VARCHAR(50) NOT NULL,
    last_sent_at    DATETIME,
    sent_count      INT DEFAULT 0,
    max_sends       INT DEFAULT 3,
    next_allowed_at DATETIME,
    created_at      DATETIME  DEFAULT CURRENT_TIMESTAMP,
    updated_at      TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY unique_loan_reminder (loan_id, reminder_type)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS escalations (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
