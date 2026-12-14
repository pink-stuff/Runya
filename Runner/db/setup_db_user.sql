-- ============================================================
-- Runya: database account used by the PHP app (Runner/includes/db.php)
-- Run ONCE as root, before or after importing solrunnerdb.sql:
--
--   mysql -u root -p < Runner/db/setup_db_user.sql
--
-- Least privilege: the app can read and write its own data and create/alter its own
-- tables (some features add their tables and columns automatically the first time they
-- are used). It cannot DROP tables, read other databases, manage users or touch files.
-- If you change the password here, change it in Runner/includes/db.php as well.
-- ============================================================
CREATE USER IF NOT EXISTS 'user'@'localhost' IDENTIFIED BY 'User1234';
ALTER USER 'user'@'localhost' IDENTIFIED BY 'User1234';

-- data access
GRANT SELECT, INSERT, UPDATE, DELETE ON solrunnerdb.* TO 'user'@'localhost';
-- lazy migrations: CREATE TABLE IF NOT EXISTS, ALTER TABLE ... ADD COLUMN / INDEX
GRANT CREATE, ALTER, INDEX, REFERENCES ON solrunnerdb.* TO 'user'@'localhost';

FLUSH PRIVILEGES;

-- check:  SHOW GRANTS FOR 'user'@'localhost';
