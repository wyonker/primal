-- Version 1.00.00
-- 2026-12-15
-- Database step 12: the study list's page size (user.page_size, rows per page) defaults to 30, the figure the
-- pages already used for a user with none.  Users with none, or one outside 10 to 100 (which the pages treated
-- as 30), get 30, so their settings show what is really used.

alter table user modify page_size int(4) default 30;
update user set page_size = 30 where page_size is null or page_size < 10 or page_size > 100;
