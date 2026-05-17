USE db_pmmachine;

-- 1) แผน PM รายเดือน/รายปี (ไม่แตะ master)
CREATE TABLE IF NOT EXISTS pm_plan (
  plan_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  machine_order INT UNSIGNED NOT NULL,
  plan_year SMALLINT NOT NULL,
  plan_month TINYINT NOT NULL,
  planned_cycle ENUM('1M','3M','6M','1Y') NOT NULL,
  plan_status ENUM('PENDING','DONE','DELAY','CANCEL') NOT NULL DEFAULT 'PENDING',
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (plan_id),
  UNIQUE KEY uq_machine_period (machine_order, plan_year, plan_month),
  KEY idx_plan_period (plan_year, plan_month),
  CONSTRAINT fk_pm_plan_machine
    FOREIGN KEY (machine_order) REFERENCES pmcalenda(machine_order)
    ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB;

-- 2) ผลการทำจริง (execution log)
CREATE TABLE IF NOT EXISTS pm_execution (
  execution_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  plan_id BIGINT UNSIGNED NOT NULL,
  maintenance_date DATE NULL COMMENT 'วันที่ทำล่าสุดของงวดแผน',
  next_due_date DATE NULL COMMENT 'วันครบกำหนดถัดไป',
  result_status ENUM('PENDING','DONE','DELAY','CANCEL') NOT NULL DEFAULT 'PENDING',
  technician VARCHAR(100) NULL,
  note VARCHAR(255) NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (execution_id),
  KEY idx_exec_plan_date (plan_id, maintenance_date),
  CONSTRAINT fk_pm_exec_plan
    FOREIGN KEY (plan_id) REFERENCES pm_plan(plan_id)
    ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB;

-- 3) ย้ายข้อมูลตั้งต้นจาก pmcalenda เข้า pm_plan (ถ้ามีอยู่แล้วจะ update)
INSERT INTO pm_plan (machine_order, plan_year, plan_month, planned_cycle, plan_status)
SELECT
  p.machine_order,
  COALESCE(p.plan_year, YEAR(p.next_due_date), YEAR(CURDATE())) AS plan_year,
  COALESCE(p.plan_month, MONTH(p.next_due_date), MONTH(CURDATE())) AS plan_month,
  p.maintenance_cycle AS planned_cycle,
  CASE WHEN p.last_maintenance_date IS NULL THEN 'PENDING' ELSE 'DONE' END AS plan_status
FROM pmcalenda p
ON DUPLICATE KEY UPDATE
  planned_cycle = VALUES(planned_cycle),
  plan_status = VALUES(plan_status);

-- 4) ย้ายวันที่ทำล่าสุด/ครบกำหนด ไป pm_execution (กัน insert ซ้ำ)
INSERT INTO pm_execution (plan_id, maintenance_date, next_due_date, result_status, technician, note)
SELECT
  pp.plan_id,
  p.last_maintenance_date,
  p.next_due_date,
  CASE WHEN p.last_maintenance_date IS NULL THEN 'PENDING' ELSE 'DONE' END AS result_status,
  p.technician,
  'Migrated from pmcalenda'
FROM pmcalenda p
JOIN pm_plan pp
  ON pp.machine_order = p.machine_order
 AND pp.plan_year = COALESCE(p.plan_year, YEAR(p.next_due_date), YEAR(CURDATE()))
 AND pp.plan_month = COALESCE(p.plan_month, MONTH(p.next_due_date), MONTH(CURDATE()))
LEFT JOIN pm_execution pe
  ON pe.plan_id = pp.plan_id
 AND pe.maintenance_date <=> p.last_maintenance_date
 AND pe.next_due_date <=> p.next_due_date
WHERE pe.execution_id IS NULL;
