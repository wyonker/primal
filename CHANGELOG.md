# PRIMAL changelog

Each commit has its own PRIMAL version, `etc/primal/primal.version`.  The RPMs take their version
from that file, so `dnf upgrade` can tell each build is newer.

## How versions and upgrades work

**Version on every commit.** The pre-commit hook (`.githooks/pre-commit`) raises the last part of
the version by one (3.72.00 → 3.72.01) unless the commit changes the version itself.  For a bigger
release, set the version by hand (3.72.05 → 3.73.00).  Turn the hook on once in each clone:

    git config core.hooksPath .githooks

**A section here for every version.** List what changed.  Also list anything an upgrade needs, under
two headings:

- *Database* – the database step this version adds, if any (see below).
- *Upgrade notes* – anything to do by hand on an existing server, such as editing primal.db or
  running newsetup.php.  If there is nothing, leave it out.

**Database changes.** The database's layout has a version, DBVER: a whole number in the `config`
table.  `primal_db upgrade` (run by install.bash) only changes the database when its DBVER is older
than the new PRIMAL's, and then only by the missing steps.  To change the layout:

1. Change `home/dicom/install/install.sql` (the complete layout for new installs) and raise its DBVER
   by one.
2. Add `home/dicom/install/db/NNN.sql`, named for the new DBVER in three digits.  It should hold the
   statements (ALTER TABLE, CREATE TABLE, UPDATE) that make the same change to an existing database.
   Write each one so it does no harm if run twice:
   - `ADD COLUMN IF NOT EXISTS`
   - `MODIFY` to the final definition
   - `CREATE TABLE IF NOT EXISTS`
   - `ADD KEY IF NOT EXISTS`

   `primal_db` runs the file with `primal` as the current database; name other databases in full
   (`mirth_primal.rec`).
3. Raise `PRIMAL_DBVER` in `var/www/html/primal/functions.php` to match.  Until the database is
   upgraded, the web pages show an error page saying to run `primal_db upgrade`.
4. Note the step under *Database* in this file.

Leave the steps that are already in the repository as they are: servers that have already run them
will not run them again.  A database too old to have a DBVER (before DBVER 2) is upgraded with
`primal_db rebuild`, the old reload-everything way; `primal_db upgrade` does that by itself when it
finds one.

## 3.72.02 (2026-12-08)

- Study grouping, for senders that send each series of a study in its own association, each of which
  arrives as its own PRIMAL ID.
  - prim_server 4.05.02 puts a new receive in the group of another receive of the same study when:
    - it has the same organization and Study Instance UID, and the same receiver
    - it arrives while that receive is still going, or within `study_group_minutes` minutes of its
      end
  - `study_group_minutes` is a setting in Setup DB: 10 by default, 0 for no grouping.
  - Processing and sending are unchanged: each receive is still processed and sent on its own.
- The study list (index.php) shows one line per study and destination:
  - first start, last end, total images and all modalities
  - "N parts" linking to a page that lists the study's receives one by one, with every send
  - "x of y parts" sent per destination
  - for each part, only the latest send to each destination (resends replace earlier ones); the
    group's page lists every send
  - paging and the count are by study
  - the PRIMAL ID filter finds the whole study the ID belongs to

- prim_server: a send to a destination with a send type other than 1 (DICOM) or 4 (archive) is now
  marked failed.  Before, it was marked sent, and the study was moved to sent_dir, although nothing
  was sent.  This covered types 2 (SCP) and 3 (FTP), which are not implemented, and `dicom`, the
  install.sql default.

**Database:** DBVER 3 → 4, step `db/004.sql`:
- adds `receive.group_puid` and the indexes `group_puid` and `studyID`
- adds the `study_group_minutes` setting (10)
- groups the receives already recorded the same way, with 10 minutes
- destinations' `send_type` defaults to 1 (DICOM), and any destination still set to `dicom` is
  changed to 1

## 3.72.01 (2026-12-08)

- Database upgrades are now done step by step with ALTER TABLE instead of reloading the databases.
  `primal_db upgrade` does nothing when the database is already current.  It backs up first, unless
  given `--no-backup`, and the backup is never restored automatically.  The old reload is
  `primal_db rebuild`.
- The web pages' expected DBVER is now in functions.php (`PRIMAL_DBVER`), not in
  /etc/primal/primal.db, which a package upgrade never updates.  index.php checks it.
- error.php: the database version messages showed a blank page (a variable-name typo).  They now say
  to run `primal_db upgrade`.  The "Recreate Database" instructions, which would have erased all the
  data, are gone.
- Version bump hook and this changelog.
- Users: new "AD User" field, shown on setup_user.php and set on update_user.php.
- Options: Refresh Delay (seconds) per user, 10 by default, 0 to turn it off.  The refresh toggle
  button is gone from index.php.
- setup_restart.php: a table of the storescp processes running compared with the receivers that
  should be running.
- setup_db.php: the rule tester's `test_rule_*` settings are hidden.
- setup.php and setup_test.php: the rule tables no longer stretch to the full window width.

**Database:** DBVER 2 → 3, step `db/003.sql`.  It brings any DBVER 2 database to the current layout:
- new columns `user.ad_user`, `study.sClientID`, `send.slocation`, `conf_proc.proc_action_value` and
  `conf_send.send_arc_dir`, if missing
- `user.refresh_delay` defaults to 10
- PRIMAL IDs (puid) widened to 32 characters, and patient names and IDs widened
- the `server` table, if missing
- receiver folder defaults under /var/opt/primal (existing rows are not changed)
- a unique config name
- `mirth_primal` and `primpsg`, if missing

**Upgrade notes:** the `DBVER=` line in /etc/primal/primal.db is no longer used and can be deleted.

## 3.72.00

The version before this changelog was started: the /opt/primal layout, the RPM packages, and
prim_server.

## Older history (from changelog.txt)

```
20220715
* Everything

This is a major update.  I have probably broken the install on CentOS/RHEL 7
in an effort to update for RHEL 8.  I still need to test on Alma Linux 9 as
that will be my CentOS replacement platform.

Most everything works now excep the -ac option in the storescp.  The
tcpwrapper lib has gone away and the DCMTK team has opted to use the
hosts.deny file instead.

20191203
* storescp.cc
  will now record the calling as well as the called AET in the database
* install.sql
  Added callingAET to receive table
* list.php
  Added this file to the API directory.  Will list studies received according to filter.
* functions.php
  Added Sanatize_Input
```
