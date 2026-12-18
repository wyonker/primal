-- Version 1.00.00
-- 2026-12-18
-- Database step 15: user.session_timeout, the minutes without activity after which the web pages log the user
-- out (functions.php).  5 by default; 0 never logs them out (a screen that shows the study list all day).
-- Set on Add User and Edit User.

alter table user add column session_timeout int not null default 5;
