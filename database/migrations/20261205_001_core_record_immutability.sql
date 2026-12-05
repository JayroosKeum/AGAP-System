-- AGAP database-level core record immutability.
-- Idempotent: safe to re-run on MySQL 8 / Azure Database for MySQL.
-- Apply with a deployment/migration account that has TRIGGER privilege.

DROP TRIGGER IF EXISTS trg_complaints_no_delete;
DROP TRIGGER IF EXISTS trg_cases_no_delete;
DROP TRIGGER IF EXISTS trg_audit_trails_no_update;
DROP TRIGGER IF EXISTS trg_audit_trails_no_delete;

CREATE TRIGGER trg_complaints_no_delete
BEFORE DELETE ON complaints
FOR EACH ROW
SIGNAL SQLSTATE '45000'
    SET MESSAGE_TEXT = 'Hard deletion of complaint/case records is prohibited. Use soft-archive instead.';

CREATE TRIGGER trg_cases_no_delete
BEFORE DELETE ON cases
FOR EACH ROW
SIGNAL SQLSTATE '45000'
    SET MESSAGE_TEXT = 'Hard deletion of complaint/case records is prohibited. Use soft-archive instead.';

CREATE TRIGGER trg_audit_trails_no_update
BEFORE UPDATE ON audit_trails
FOR EACH ROW
SIGNAL SQLSTATE '45000'
    SET MESSAGE_TEXT = 'Audit trail records are immutable. UPDATE is prohibited.';

CREATE TRIGGER trg_audit_trails_no_delete
BEFORE DELETE ON audit_trails
FOR EACH ROW
SIGNAL SQLSTATE '45000'
    SET MESSAGE_TEXT = 'Audit trail records are immutable. DELETE is prohibited.';
