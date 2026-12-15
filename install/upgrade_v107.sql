-- v107: the Super Admin - the one login that runs the platform (every shop on
-- this software). Adds only.
ALTER TABLE users ADD COLUMN is_super TINYINT(1) NOT NULL DEFAULT 0;
