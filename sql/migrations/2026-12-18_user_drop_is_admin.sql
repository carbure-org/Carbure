-- Drop users.is_admin (#632): the role is the reference since 2026-11-28_user_role
-- (admin replaces is_admin = 1) and every client reads it. The API still returns is_admin,
-- derived from the role, and still accepts it (deprecated) in POST and PUT /user.
-- applied-if: SELECT COUNT(*) = 0 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'is_admin'

UPDATE `users` SET `role` = 'admin' WHERE `is_admin` = 1;

ALTER TABLE `users`
  MODIFY COLUMN `role` varchar(10) NOT NULL DEFAULT 'member' COMMENT 'admin, member or viewer (read-only)',
  DROP COLUMN `is_admin`;
