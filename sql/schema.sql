-- DGMH Medicine Stock and Dispensing Management System
-- The most important table is stock_movements. Rows are only ever added to it.
-- A stock balance is always SUM(quantity), so the stock card and the patient
-- dispensing record cannot disagree.

CREATE TABLE locations (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(12) NOT NULL UNIQUE,
    name VARCHAR(100) NOT NULL UNIQUE,
    kind ENUM('STORE','DISPENSARY','WARD','FACILITY') NOT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE users (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(40) NOT NULL UNIQUE,
    full_name VARCHAR(100) NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    role ENUM('PHARMACIST','STORES','DISPENSER','NURSE','RECEIVER','MANAGER','ADMIN') NOT NULL,
    location_id INT UNSIGNED NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    must_change_password TINYINT(1) NOT NULL DEFAULT 1,
    failed_logins INT NOT NULL DEFAULT 0,
    locked_until DATETIME NULL,
    FOREIGN KEY (location_id) REFERENCES locations(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE medicines (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(20) NOT NULL UNIQUE,
    name VARCHAR(120) NOT NULL,
    strength VARCHAR(40) NOT NULL DEFAULT '',
    form VARCHAR(40) NOT NULL,
    unit VARCHAR(20) NOT NULL,
    reorder_level INT UNSIGNED NOT NULL DEFAULT 0,
    min_months DECIMAL(4,1) NOT NULL DEFAULT 1.0,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    UNIQUE KEY unique_medicine (name, strength, form)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE batches (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    medicine_id INT UNSIGNED NOT NULL,
    number VARCHAR(40) NOT NULL,
    expiry_date DATE NOT NULL,
    supplier VARCHAR(120) NOT NULL,
    status ENUM('USABLE','BLOCKED') NOT NULL DEFAULT 'USABLE',
    block_reason VARCHAR(200) NOT NULL DEFAULT '',
    UNIQUE KEY unique_batch (medicine_id, number),
    FOREIGN KEY (medicine_id) REFERENCES medicines(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE vouchers (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    number VARCHAR(20) NOT NULL UNIQUE,
    paper_number VARCHAR(30) NOT NULL DEFAULT '',
    kind ENUM('RIV','RETURN') NOT NULL DEFAULT 'RIV',
    source_id INT UNSIGNED NOT NULL,
    destination_id INT UNSIGNED NOT NULL,
    status ENUM('REQUESTED','APPROVED','REJECTED','TRANSIT','RECEIVED','DISCREPANCY','CLOSED') NOT NULL DEFAULT 'REQUESTED',
    comments VARCHAR(250) NOT NULL DEFAULT '',
    requested_by INT UNSIGNED NOT NULL,
    requested_at DATETIME NOT NULL,
    approved_by INT UNSIGNED NULL,
    approved_at DATETIME NULL,
    decision_note VARCHAR(250) NOT NULL DEFAULT '',
    issued_by INT UNSIGNED NULL,
    issued_at DATETIME NULL,
    collected_by VARCHAR(100) NOT NULL DEFAULT '',
    received_by INT UNSIGNED NULL,
    received_at DATETIME NULL,
    KEY (status),
    FOREIGN KEY (source_id) REFERENCES locations(id),
    FOREIGN KEY (destination_id) REFERENCES locations(id),
    FOREIGN KEY (requested_by) REFERENCES users(id),
    FOREIGN KEY (approved_by) REFERENCES users(id),
    FOREIGN KEY (issued_by) REFERENCES users(id),
    FOREIGN KEY (received_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE voucher_lines (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    voucher_id INT UNSIGNED NOT NULL,
    medicine_id INT UNSIGNED NOT NULL,
    stock_balance INT NOT NULL DEFAULT 0,
    requested INT UNSIGNED NOT NULL,
    approved INT UNSIGNED NULL,
    UNIQUE KEY one_line_per_medicine (voucher_id, medicine_id),
    FOREIGN KEY (voucher_id) REFERENCES vouchers(id),
    FOREIGN KEY (medicine_id) REFERENCES medicines(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The part of a voucher line taken from one batch.
-- Outstanding quantity = issued - received - resolved.
CREATE TABLE voucher_allocations (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    line_id INT UNSIGNED NOT NULL,
    batch_id INT UNSIGNED NOT NULL,
    issued INT NOT NULL,
    received INT NULL,
    resolved INT NOT NULL DEFAULT 0,
    FOREIGN KEY (line_id) REFERENCES voucher_lines(id),
    FOREIGN KEY (batch_id) REFERENCES batches(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE discrepancy_resolutions (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    allocation_id INT UNSIGNED NOT NULL,
    outcome ENUM('FOUND','RETURNED','LOST','UNDER_ISSUED') NOT NULL,
    quantity INT UNSIGNED NOT NULL,
    note VARCHAR(250) NOT NULL,
    user_id INT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL,
    FOREIGN KEY (allocation_id) REFERENCES voucher_allocations(id),
    FOREIGN KEY (user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE patients (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    number VARCHAR(30) NOT NULL UNIQUE,
    name VARCHAR(120) NOT NULL,
    sex ENUM('F','M') NOT NULL,
    birth_year SMALLINT UNSIGNED NOT NULL,
    location_id INT UNSIGNED NOT NULL,
    registered_by INT UNSIGNED NOT NULL,
    client_ref CHAR(36) NULL UNIQUE,
    created_at DATETIME NOT NULL,
    KEY (name),
    FOREIGN KEY (location_id) REFERENCES locations(id),
    FOREIGN KEY (registered_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE prescriptions (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    number VARCHAR(20) NOT NULL UNIQUE,
    patient_id INT UNSIGNED NOT NULL,
    location_id INT UNSIGNED NOT NULL,
    prescriber VARCHAR(100) NOT NULL,
    written_on DATE NOT NULL,
    status ENUM('OPEN','COMPLETE','CLOSED') NOT NULL DEFAULT 'OPEN',
    entered_by INT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL,
    KEY (status),
    FOREIGN KEY (patient_id) REFERENCES patients(id),
    FOREIGN KEY (location_id) REFERENCES locations(id),
    FOREIGN KEY (entered_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE prescription_lines (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    prescription_id INT UNSIGNED NOT NULL,
    medicine_id INT UNSIGNED NOT NULL,
    quantity INT UNSIGNED NOT NULL,
    instructions VARCHAR(200) NOT NULL DEFAULT '',
    UNIQUE KEY one_prescription_line (prescription_id, medicine_id),
    FOREIGN KEY (prescription_id) REFERENCES prescriptions(id),
    FOREIGN KEY (medicine_id) REFERENCES medicines(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One occasion on which medicine was handed over. client_ref makes it safe to
-- send the same entry twice after a network failure.
CREATE TABLE handovers (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    client_ref CHAR(36) NOT NULL UNIQUE,
    prescription_id INT UNSIGNED NOT NULL,
    location_id INT UNSIGNED NOT NULL,
    user_id INT UNSIGNED NOT NULL,
    collected_by ENUM('PATIENT','GUARDIAN','WARD') NOT NULL,
    guardian_name VARCHAR(100) NOT NULL DEFAULT '',
    occurred_at DATETIME NOT NULL,
    posted_at DATETIME NOT NULL,
    was_offline TINYINT(1) NOT NULL DEFAULT 0,
    KEY (occurred_at),
    FOREIGN KEY (prescription_id) REFERENCES prescriptions(id),
    FOREIGN KEY (location_id) REFERENCES locations(id),
    FOREIGN KEY (user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE dispensings (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    handover_id INT UNSIGNED NOT NULL,
    line_id INT UNSIGNED NOT NULL,
    batch_id INT UNSIGNED NOT NULL,
    quantity INT UNSIGNED NOT NULL,
    FOREIGN KEY (handover_id) REFERENCES handovers(id),
    FOREIGN KEY (line_id) REFERENCES prescription_lines(id),
    FOREIGN KEY (batch_id) REFERENCES batches(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE unmet_requests (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    handover_id INT UNSIGNED NOT NULL,
    line_id INT UNSIGNED NOT NULL,
    location_id INT UNSIGNED NOT NULL,
    quantity INT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL,
    FOREIGN KEY (handover_id) REFERENCES handovers(id),
    FOREIGN KEY (line_id) REFERENCES prescription_lines(id),
    FOREIGN KEY (location_id) REFERENCES locations(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Medicine a patient brought back. It never goes back into usable stock.
CREATE TABLE patient_returns (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    dispensing_id INT UNSIGNED NOT NULL,
    quantity INT UNSIGNED NOT NULL,
    reason VARCHAR(250) NOT NULL,
    user_id INT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL,
    FOREIGN KEY (dispensing_id) REFERENCES dispensings(id),
    FOREIGN KEY (user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE stock_movements (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    medicine_id INT UNSIGNED NOT NULL,
    batch_id INT UNSIGNED NOT NULL,
    location_id INT UNSIGNED NOT NULL,
    kind ENUM('OPENING','RECEIPT','ISSUE','TRANSFER_IN','DISPENSE','RETURN_OUT','RETURN_IN','LOSS','COUNT') NOT NULL,
    quantity INT NOT NULL,
    reference VARCHAR(60) NOT NULL,
    reason VARCHAR(250) NOT NULL DEFAULT '',
    user_id INT UNSIGNED NOT NULL,
    occurred_at DATETIME NOT NULL,
    posted_at DATETIME NOT NULL,
    reverses_id INT UNSIGNED NULL UNIQUE,
    dispensing_id INT UNSIGNED NULL,
    allocation_id INT UNSIGNED NULL,
    CONSTRAINT movement_not_zero CHECK (quantity <> 0),
    KEY ledger_balance (location_id, medicine_id, batch_id),
    KEY (occurred_at),
    FOREIGN KEY (medicine_id) REFERENCES medicines(id),
    FOREIGN KEY (batch_id) REFERENCES batches(id),
    FOREIGN KEY (location_id) REFERENCES locations(id),
    FOREIGN KEY (user_id) REFERENCES users(id),
    FOREIGN KEY (reverses_id) REFERENCES stock_movements(id),
    FOREIGN KEY (dispensing_id) REFERENCES dispensings(id),
    FOREIGN KEY (allocation_id) REFERENCES voucher_allocations(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Physical counts and losses. A second person must approve them.
CREATE TABLE adjustments (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    number VARCHAR(20) NOT NULL UNIQUE,
    kind ENUM('COUNT','LOSS') NOT NULL,
    location_id INT UNSIGNED NOT NULL,
    batch_id INT UNSIGNED NOT NULL,
    system_quantity INT NOT NULL,
    counted INT UNSIGNED NULL,
    quantity INT NOT NULL,
    reason VARCHAR(250) NOT NULL,
    status ENUM('PENDING','APPROVED','REJECTED','MATCHED') NOT NULL DEFAULT 'PENDING',
    requested_by INT UNSIGNED NOT NULL,
    requested_at DATETIME NOT NULL,
    decided_by INT UNSIGNED NULL,
    decided_at DATETIME NULL,
    decision_note VARCHAR(250) NOT NULL DEFAULT '',
    KEY (status),
    FOREIGN KEY (location_id) REFERENCES locations(id),
    FOREIGN KEY (batch_id) REFERENCES batches(id),
    FOREIGN KEY (requested_by) REFERENCES users(id),
    FOREIGN KEY (decided_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Problems found when offline entries arrive. A pharmacist must look at them.
CREATE TABLE review_items (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    kind ENUM('NEGATIVE','OVER_SUPPLY','UNUSABLE') NOT NULL,
    location_id INT UNSIGNED NOT NULL,
    batch_id INT UNSIGNED NULL,
    detail VARCHAR(300) NOT NULL,
    created_at DATETIME NOT NULL,
    resolved_by INT UNSIGNED NULL,
    resolved_at DATETIME NULL,
    note VARCHAR(250) NOT NULL DEFAULT '',
    FOREIGN KEY (location_id) REFERENCES locations(id),
    FOREIGN KEY (batch_id) REFERENCES batches(id),
    FOREIGN KEY (resolved_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE audit_log (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id INT UNSIGNED NULL,
    action VARCHAR(40) NOT NULL,
    target VARCHAR(80) NOT NULL DEFAULT '',
    detail VARCHAR(400) NOT NULL DEFAULT '',
    created_at DATETIME NOT NULL,
    KEY (created_at),
    KEY (action),
    FOREIGN KEY (user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE sequences (
    name VARCHAR(10) PRIMARY KEY,
    value INT UNSIGNED NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The database itself refuses to change or delete permanent records.
CREATE TRIGGER movements_no_update BEFORE UPDATE ON stock_movements FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Posted stock movements cannot be changed';
CREATE TRIGGER movements_no_delete BEFORE DELETE ON stock_movements FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Posted stock movements cannot be deleted';
CREATE TRIGGER dispensings_no_update BEFORE UPDATE ON dispensings FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Dispensing records cannot be changed';
CREATE TRIGGER dispensings_no_delete BEFORE DELETE ON dispensings FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Dispensing records cannot be deleted';
CREATE TRIGGER handovers_no_update BEFORE UPDATE ON handovers FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Handover records cannot be changed';
CREATE TRIGGER handovers_no_delete BEFORE DELETE ON handovers FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Handover records cannot be deleted';
CREATE TRIGGER audit_no_update BEFORE UPDATE ON audit_log FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'The audit log cannot be changed';
CREATE TRIGGER audit_no_delete BEFORE DELETE ON audit_log FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'The audit log cannot be deleted';
