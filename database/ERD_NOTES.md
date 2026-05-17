# ERD Notes (db_pmmachine)

Updated: 2026-04-26

## 1) Scope for ER Diagram

### Core flow (recommended for main ERD)
- `machines`
- `pm_programs`
- `pm_program_months`
- `pm_schedules`
- `pm_records_v2`
- `pm_checklist_items` (master checklist; currently no FK to records)
- `activity_logs` (audit log; currently no FK)

### Legacy/parallel flow (optional separate ERD page)
- `pmcalenda`
- `pm_calendar_schedule`

---

## 2) Relationships (Cardinality)

### Core flow
1. `machines (1) -> (N) pm_programs`
2. `pm_programs (1) -> (N) pm_program_months`
3. `pm_programs (1) -> (N) pm_schedules`
4. `pm_schedules (1) -> (N) pm_records_v2`

### Legacy/parallel flow
1. `pmcalenda (1) -> (N) pm_calendar_schedule`

---

## 3) Table Details (for drawing entities)

## `machines`
- PK: `machine_id` (bigint unsigned, auto increment)
- Unique: `machine_code`
- Main columns:
  - `legacy_machine_order` int unsigned (nullable)
  - `source_row_no` int unsigned (nullable)
  - `machine_code` varchar(50) not null
  - `machine_name` varchar(255) not null
  - `area` varchar(100) not null
  - `rank_code` varchar(20) nullable
  - `pm_team` varchar(150) nullable
  - `work_instruction_code` varchar(100) nullable
  - `is_active` tinyint(1) default 1
  - `created_at`, `updated_at`

## `pm_programs`
- PK: `program_id` (bigint unsigned, auto increment)
- FK: `machine_id` -> `machines.machine_id` (ON DELETE CASCADE, ON UPDATE CASCADE)
- Unique: (`machine_id`, `cycle_code`)
- Main columns:
  - `cycle_code` enum('1M','3M','6M','1Y')
  - `interval_months` tinyint unsigned
  - `program_label` varchar(50) nullable
  - `is_active` tinyint(1) default 1
  - `created_at`, `updated_at`
- Check constraint:
  - `cycle_code` must match `interval_months` (1M=1, 3M=3, 6M=6, 1Y=12)

## `pm_program_months`
- PK: `program_month_id` (bigint unsigned, auto increment)
- FK: `program_id` -> `pm_programs.program_id` (ON DELETE CASCADE, ON UPDATE CASCADE)
- Unique: (`program_id`, `plan_month`)
- Main columns:
  - `plan_month` tinyint unsigned (1..12)
  - `due_day` tinyint unsigned (1..28, default 15)
  - `created_at`

## `pm_schedules`
- PK: `schedule_id` (bigint unsigned, auto increment)
- FK: `program_id` -> `pm_programs.program_id` (ON DELETE CASCADE, ON UPDATE CASCADE)
- Unique: (`program_id`, `plan_year`, `plan_month`)
- Main columns:
  - `plan_year` smallint
  - `plan_month` tinyint unsigned (1..12)
  - `due_date` date
  - `schedule_status` enum('PLANNED','PENDING','DONE','DELAY','CANCEL_REQUESTED','CANCEL')
  - `source_type` enum('MANUAL','EXCEL_IMPORT','SYSTEM_GENERATED')
  - `created_at`, `updated_at`

## `pm_records_v2`
- PK: `record_id` (bigint unsigned, auto increment)
- FK: `schedule_id` -> `pm_schedules.schedule_id` (ON DELETE CASCADE, ON UPDATE CASCADE)
- Main columns:
  - `performed_date` date
  - `technician` varchar(150) nullable
  - `action_status` enum('PENDING','DONE','DELAY','CANCEL_REQUESTED','CANCEL')
  - `work_state` enum('OPEN','IN_PROGRESS','CLOSED')
  - `checklist_json` longtext (JSON-valid, nullable)
  - `work_detail` text nullable
  - `issue_detail` text nullable
  - `created_by` varchar(100) nullable
  - `created_at`, `updated_at`

## `pm_checklist_items`
- PK: `checklist_id` (bigint unsigned, auto increment)
- Main columns:
  - `title` varchar(150)
  - `sort_order` int default 0
  - `is_active` tinyint(1) default 1
  - `created_at`, `updated_at`
- Note:
  - No FK from `pm_records_v2`; checklist items are stored as JSON snapshot in `pm_records_v2.checklist_json`.

## `activity_logs`
- PK: `log_id` (bigint unsigned, auto increment)
- Main columns:
  - `event_type`, `status`, `action_title`
  - `username`, `display_name`
  - `machine_code`, `machine_name`
  - `schedule_id` nullable, `record_id` nullable (no FK constraints)
  - `detail_summary` nullable
  - `created_at`

## `pmcalenda` (legacy/parallel)
- PK: `machine_order` (int unsigned, auto increment)
- Unique: `machine_code`
- Main columns:
  - `machine_name`
  - `area` enum('Area A','Area B','Area C')
  - `technician`
  - `priority_level` enum('AA','A','B')
  - `maintenance_cycle` enum('1Y','6M','3M','1M')
  - `last_maintenance_date`, `next_due_date`
  - `created_at`, `updated_at`

## `pm_calendar_schedule` (legacy/parallel)
- PK: `schedule_id` (bigint unsigned, auto increment)
- FK: `machine_order` -> `pmcalenda.machine_order` (ON DELETE CASCADE, ON UPDATE CASCADE)
- Unique: (`machine_order`, `plan_year`, `plan_month`)
- Main columns:
  - `plan_year` smallint
  - `plan_month` tinyint
  - `planned_cycle` enum('1M','3M','6M','1Y')
  - `due_date` date
  - `status` enum('PLANNED','DONE','DELAY','CANCEL')
  - `created_at`, `updated_at`

---

## 4) Suggested Draw.io / Workbench Layout

1. Put core entities in one line:
`machines -> pm_programs -> pm_schedules -> pm_records_v2`
2. Place `pm_program_months` below `pm_programs`.
3. Place `pm_checklist_items` near `pm_records_v2` with dotted note:
`stored as JSON snapshot (no FK)`.
4. Place `activity_logs` to the side as audit table with dotted links to:
`pm_schedules` and `pm_records_v2` (logical link only, no FK).
5. Put `pmcalenda` + `pm_calendar_schedule` in a separate group named `Legacy/Trial Calendar`.

---

## 5) FK SQL (reference)

```sql
SELECT
  table_name,
  column_name,
  referenced_table_name,
  referenced_column_name,
  constraint_name
FROM information_schema.key_column_usage
WHERE table_schema = DATABASE()
  AND referenced_table_name IS NOT NULL
ORDER BY table_name, constraint_name;
```

