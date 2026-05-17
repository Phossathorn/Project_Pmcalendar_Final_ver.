USE db_pmmachine;

START TRANSACTION;

INSERT INTO pm_records_v2
(
  schedule_id,
  performed_date,
  technician,
  action_status,
  work_state,
  checklist_json,
  work_detail,
  issue_detail,
  created_by
)
SELECT
  s.schedule_id,
  s.due_date AS performed_date,
  NULLIF(TRIM(m.pm_team), '') AS technician,
  'DONE' AS action_status,
  'CLOSED' AS work_state,
  JSON_ARRAY() AS checklist_json,
  'Backfilled from imported PM schedule' AS work_detail,
  NULL AS issue_detail,
  'system_backfill' AS created_by
FROM pm_schedules s
JOIN pm_programs pg
  ON pg.program_id = s.program_id
JOIN machines m
  ON m.machine_id = pg.machine_id
LEFT JOIN pm_records_v2 r
  ON r.schedule_id = s.schedule_id
WHERE r.record_id IS NULL;

UPDATE pm_schedules
SET schedule_status = 'DONE'
WHERE EXISTS (
  SELECT 1
  FROM pm_records_v2 r
  WHERE r.schedule_id = pm_schedules.schedule_id
    AND r.action_status = 'DONE'
);

COMMIT;
