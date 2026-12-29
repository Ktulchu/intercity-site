-- READ ONLY. Prepared during audit; not executed.
-- Run with a metadata/SELECT-only account on the intended database.
-- No personal rows, credentials, dumps, DDL or mutations.
-- Target MySQL 5.7.13; record actual version, never infer it from Doctrine config.
-- Scope: individual bookings only, no online payments or group transfer.
-- Existing CRM tables/data are never changed. payments is for read-only statements.
SELECT VERSION() AS server_version,
       DATABASE() AS database_name,
       @@sql_mode AS sql_mode,
       @@session.time_zone AS session_timezone,
       @@global.time_zone AS global_timezone,
       @@character_set_database AS database_charset,
       @@collation_database AS database_collation;

SELECT TABLE_NAME, ENGINE, TABLE_COLLATION
FROM information_schema.TABLES
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME IN (
    'user', 'company', 'leeches', 'pasengers', 'orders', 'payments',
    'category', 'content', 'alias', 'settings', 'config', 'widgets', 'wcontents',
    'images', 'rubrics', 'article', 'article_seo', 'cities', 'regions', 'basstop',
    'price', 'price_type', 'service', 'payment_types',
    'requisites', 'attire', 'attire_booking', 'driver', 'garage', 'black_list',
    'doctrine_migration_versions'
  )
ORDER BY TABLE_NAME;

-- The metadata queries below inventory the existing schema, including tables
-- excluded from the site. Their presence does not imply a migration requirement.
-- No bank invoice/provider schema or group schedule is required for this scope.

-- Column defaults intentionally omitted: settings may contain sensitive literals.
SELECT TABLE_NAME, ORDINAL_POSITION, COLUMN_NAME, COLUMN_TYPE,
       IS_NULLABLE, EXTRA, CHARACTER_SET_NAME, COLLATION_NAME
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE()
ORDER BY TABLE_NAME, ORDINAL_POSITION;

SELECT TABLE_NAME, INDEX_NAME, NON_UNIQUE, SEQ_IN_INDEX,
       COLUMN_NAME, SUB_PART, INDEX_TYPE
FROM information_schema.STATISTICS
WHERE TABLE_SCHEMA = DATABASE()
ORDER BY TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX;

SELECT TABLE_NAME, CONSTRAINT_NAME, COLUMN_NAME,
       REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME
FROM information_schema.KEY_COLUMN_USAGE
WHERE TABLE_SCHEMA = DATABASE()
ORDER BY TABLE_NAME, CONSTRAINT_NAME, ORDINAL_POSITION;

-- Names/timing only, no bodies which can embed secrets.
SELECT TRIGGER_NAME, EVENT_OBJECT_TABLE, ACTION_TIMING, EVENT_MANIPULATION
FROM information_schema.TRIGGERS
WHERE TRIGGER_SCHEMA = DATABASE()
ORDER BY EVENT_OBJECT_TABLE, TRIGGER_NAME;

-- After confirming existence and column names above, inspect only migration IDs:
-- SELECT version FROM doctrine_migration_versions ORDER BY version;
-- Inspect SHOW CREATE TABLE for required tables separately in a secure channel;
-- review defaults privately and redact secrets before saving any evidence.
-- Compare: orders.phone/status and submitting a booking without payment;
-- pasengers.user_id length >= encrypted payload; leeches.payment/datetime4;
-- rubrics.image absence; engines of all tables participating in transactions.
