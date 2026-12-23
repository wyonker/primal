-- Version 1.00.00
-- 2026-12-23
-- Database step 18: config.conf_value holds 256 characters instead of 64 (PRIMAL 6.00.00).  The setup page keeps
-- its answers there (setup_name, setup_ad_...) until primal_setup finish applies them; an AD base DN or a list of
-- domain controllers can be longer than 64.

alter table config modify conf_value varchar(256) not null default '0';
