USE db_pmmachine;

-- Normalized PM schema based on Excel master plan:
-- 1 machine -> many PM programs -> many program months -> many yearly schedules -> many records

CREATE TABLE IF NOT EXISTS machines (
  machine_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  legacy_machine_order INT UNSIGNED NULL,
  source_row_no INT UNSIGNED NULL,
  machine_code VARCHAR(50) NOT NULL,
  machine_name VARCHAR(255) NOT NULL,
  area VARCHAR(100) NOT NULL,
  rank_code VARCHAR(20) NULL,
  pm_team VARCHAR(150) NULL,
  work_instruction_code VARCHAR(100) NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (machine_id),
  UNIQUE KEY uq_machines_machine_code (machine_code),
  KEY idx_machines_area (area),
  KEY idx_machines_rank (rank_code),
  KEY idx_machines_active (is_active)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS pm_programs (
  program_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  machine_id BIGINT UNSIGNED NOT NULL,
  cycle_code ENUM('1M','3M','6M','1Y') NOT NULL,
  interval_months TINYINT UNSIGNED NOT NULL,
  program_label VARCHAR(50) NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (program_id),
  UNIQUE KEY uq_program_machine_cycle (machine_id, cycle_code),
  KEY idx_programs_machine (machine_id),
  KEY idx_programs_cycle (cycle_code),
  CONSTRAINT fk_programs_machine
    FOREIGN KEY (machine_id) REFERENCES machines(machine_id)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT chk_program_interval
    CHECK (
      (cycle_code = '1M' AND interval_months = 1) OR
      (cycle_code = '3M' AND interval_months = 3) OR
      (cycle_code = '6M' AND interval_months = 6) OR
      (cycle_code = '1Y' AND interval_months = 12)
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS pm_program_months (
  program_month_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  program_id BIGINT UNSIGNED NOT NULL,
  plan_month TINYINT UNSIGNED NOT NULL,
  due_day TINYINT UNSIGNED NOT NULL DEFAULT 15,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (program_month_id),
  UNIQUE KEY uq_program_month (program_id, plan_month),
  KEY idx_program_months_program (program_id),
  CONSTRAINT fk_program_months_program
    FOREIGN KEY (program_id) REFERENCES pm_programs(program_id)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT chk_program_month
    CHECK (plan_month BETWEEN 1 AND 12),
  CONSTRAINT chk_due_day
    CHECK (due_day BETWEEN 1 AND 28)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS pm_schedules (
  schedule_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  program_id BIGINT UNSIGNED NOT NULL,
  plan_year SMALLINT NOT NULL,
  plan_month TINYINT UNSIGNED NOT NULL,
  due_date DATE NOT NULL,
  schedule_status ENUM('PLANNED','DONE','DELAY','CANCEL') NOT NULL DEFAULT 'PLANNED',
  source_type ENUM('MANUAL','EXCEL_IMPORT','SYSTEM_GENERATED') NOT NULL DEFAULT 'MANUAL',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (schedule_id),
  UNIQUE KEY uq_schedule_program_period (program_id, plan_year, plan_month),
  KEY idx_schedules_period (plan_year, plan_month),
  KEY idx_schedules_status (schedule_status),
  CONSTRAINT fk_schedules_program
    FOREIGN KEY (program_id) REFERENCES pm_programs(program_id)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT chk_schedule_month
    CHECK (plan_month BETWEEN 1 AND 12)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS pm_records_v2 (
  record_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  schedule_id BIGINT UNSIGNED NOT NULL,
  performed_date DATE NOT NULL,
  technician VARCHAR(150) NULL,
  action_status ENUM('PENDING','DONE','DELAY','CANCEL') NOT NULL DEFAULT 'PENDING',
  work_state ENUM('OPEN','IN_PROGRESS','CLOSED') NOT NULL DEFAULT 'OPEN',
  checklist_json JSON NULL,
  work_detail TEXT NULL,
  issue_detail TEXT NULL,
  created_by VARCHAR(100) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (record_id),
  KEY idx_records_schedule (schedule_id),
  KEY idx_records_performed_date (performed_date),
  KEY idx_records_action_status (action_status),
  CONSTRAINT fk_records_v2_schedule
    FOREIGN KEY (schedule_id) REFERENCES pm_schedules(schedule_id)
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
