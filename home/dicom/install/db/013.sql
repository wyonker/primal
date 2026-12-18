-- Version 1.00.00
-- 2026-12-18
-- Database step 13: login passwords are stored hashed (password_hash, functions.php fPasswordHash) instead of
-- base64.  The column gets room for longer hashes; old base64 passwords keep working and are stored again
-- hashed at each user's next login (login2.php).  The install's primal account, if its password is still the
-- default (primal), has to change it at the next login (active = -1).

alter table user modify password varchar(255) not null;
update user set active = -1 where loginid = 'primal' and password = 'cHJpbWFs' and active = 1;
