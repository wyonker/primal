-- Version 1.00.00
-- 2026-12-18
-- Database step 14: login lockout (login2.php, functions.php fLockMinutes).  failed_logins counts wrong
-- passwords in a row; after 5 the account is locked until locked_until, and lockouts (how many lockouts in a
-- row, without a good login between them) makes each lockout twice as long as the one before.

alter table user add column failed_logins int not null default 0;
alter table user add column lockouts int not null default 0;
alter table user add column locked_until datetime null default null;
