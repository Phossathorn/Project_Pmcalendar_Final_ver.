USE db_pmmachine;

ALTER TABLE pmcalenda
  ADD COLUMN plan_year SMALLINT NULL AFTER maintenance_cycle,
  ADD COLUMN plan_month TINYINT NULL AFTER plan_year,
  ADD COLUMN plan_status ENUM('PENDING','DONE') NOT NULL DEFAULT 'PENDING' AFTER plan_month;

CREATE INDEX idx_plan_period ON pmcalenda (plan_year, plan_month, priority_level, area);

-- Optional: initialize plan period from next_due_date for existing records
UPDATE pmcalenda
SET
  plan_year = YEAR(next_due_date),
  plan_month = MONTH(next_due_date)
WHERE next_due_date IS NOT NULL
  AND (plan_year IS NULL OR plan_month IS NULL);
