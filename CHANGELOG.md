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
  config.php.  If there is nothing, leave it out.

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

## 6.01.00 (2026-12-23)

Receiver access is always given on purpose, for primal too, studies of deleted receivers are looked after, and each study
has a status that shows where it stopped.

- Study status: a new Status column in the study list, and a line on the study page (receive.status).
  - r received, p processed, s sent to at least one destination.  It is written when the step is finished, before the
    study is moved to the next folder.  So a study whose move failed (a full disk, say) can be told from one whose
    step failed: it is shown in red, with the reason on its page.
  - Try again on its page moves it and carries on from there, without processing it a second time.  Nothing retries by
    itself.  Before, these studies stayed where they were for good.  The 5.05.00 cleanup that moved studies whose
    sends had failed out of outbound every few minutes is gone too: the button does it.
  - x purged, a purged with an archive copy, m missing.  They all behave the same.  d (deleted) is reserved.
  - The folder a study was in stays on record when its files are removed.
- A study whose files should be on the disk but aren't is marked missing when someone opens it, or by prim_server
  within minutes.  Its page says so.
- prim_server doesn't start when a folder an active receiver needs is missing (receive, processing, outbound, sent,
  error, or the archive folder of an active destination).  primal.log and Server Overview (overview.php 1.01.02) list
  the missing folders.  It doesn't try again by itself: click Start on Server Overview (or `systemctl start
  prim_server`) once they are there.  It makes a receiver's folders only once, when the receiver is new.
  Before, it made missing folders again, which could put studies on the wrong disk.
- The retention routine works from the database (receive and image) instead of looking through the sent folders.
  Folders PRIMAL has no record of are no longer removed.
- "ALL" receiver access is gone.  Only the primal account was created with it, and no page could set it.  Every
  user, primal included, sees studies and HL7 messages only of the receivers ticked for them under Receiver Access
  on Edit User (functions.php 1.00.37, resend.php 1.05.04, tagedit.php 1.02.02, hl7.php 1.00.02).  A new receiver
  has to be ticked for each user who needs it.
- Deleted receivers:
  - Only primal sees their studies and HL7 messages, whoever had access before, and the same goes for those with
    receiver 0 (receiver not known).
  - They are grey in the study list and the HL7 list, and on their own pages, and marked "deleted receiver".  The
    receiver's number is the first part of the PRIMAL ID.
  - prim_server (4.17.00) now removes their studies once they are older than the !Global! receiver's retention
    period, or early when the disk reaches disk_prune_pct.  Before, they stayed on the disk for good.  Studies that
    were never sent, and archive copies, are not removed.
- The study page and an HL7 message's page show the receiver's number and name.
- New Documentation page (docs.php 1.00.00), linked from Setup (setup.php 1.02.03).  It starts with receiver access,
  deleted receivers and how long studies are kept.
- Edit User (update_user.php 1.01.09) says how receiver access works.  Changing your own access counts at once;
  other users get it at their next login.  README.rpm 1.01.01 mentions it too.
- The study list says so when a user has no receivers (index.php 1.04.07).
- The setup page's last step says to tick the first receiver for primal (newsetup.php 2.00.01).

*Database* – step 19 (`db/019.sql`): clears "ALL" from users who had it; receive.status, move_error and move_retry (status
worked out for the studies there are); process.dests; conf_rec.new_dirs; server.start_error; the Status column.

*Upgrade notes*

- **PRIMAL may not start after the upgrade until you make a folder.**  Older versions made some folders only when first
  needed, so a receiver none of whose studies ever failed may have no error folder.  Server Overview and primal.log
  give the `mkdir` command for all that are missing.  Mount the storage first, if that is why.  Then start PRIMAL.
- After the upgrade primal sees no studies until its receivers are ticked: Setup, Edit User, primal, Receiver
  Access.  The same goes for any other user who had "ALL".  To list them beforehand:
  `mysql -e "SELECT loginid FROM primal.user WHERE rec_sec = 'ALL';"`
- **Studies of receivers you deleted earlier are removed** within minutes of the upgrade, if they are older than the
  !Global! receiver's retention period (Setup, Defaults; 4320 minutes, 3 days, unless changed).  To keep them, set it
  to -1 before upgrading, or copy them elsewhere first.

## 6.00.00 (2026-12-23)

A new server is set up from the packages alone, with a guided setup page.  install.bash is only needed to build
PRIMAL from its source.

- After `dnf install`, https://<server>/primal/ opens the setup page (newsetup.php 2.00.00).  The web pages never
  run anything as root: the page shows each command for someone with root to run, and goes on when they click Next.
  Its steps:
  1. the command that creates the databases and prints a one-time code
  2. the code, so a stranger who finds the page first can't set the server up (24 hours, 10 tries)
  3. the server's name, and the primal account's password and email address
  4. a warning to check that the disks are encrypted, which PRIMAL can't see, and the encryption key for archived
     studies
  5. AD logins
  6. the command that shows the answers, asks for a yes, writes them to PRIMAL's settings and starts PRIMAL
     (`primal_setup finish`).  The login after it opens Setup, to add the first receiver.
- The answers are kept in the database until then, so closing the browser loses none of them.
- Until the setup is finished nobody can log in, so the default password primal is never usable on a server set up
  this way (login.php 1.10.05, login2.php 1.03.01, functions.php 1.00.36 fSetupPending).
- New /opt/primal/bin/primal_setup (1.00.00, in primal-server), run as root.  On a new server it creates the
  databases and logins and gives the code.  On others it brings the databases up to date, repairs the logins and
  starts PRIMAL.  `primal_setup key` makes the encryption key, `--no-web` sets a server up without the page, and
  `--help` lists the rest.
- install.bash 36 runs primal_setup instead of doing those steps itself.  A new server now ends with the code for
  the setup page; with PRIMAL_SERVERNAME set it is set up without the page, as before.
- A new server's prim_server database login gets a generated password.  Before, install.bash kept the password
  primal that primal.db is packaged with.
- error.php 1.02.02, setup_key.php 1.00.02 and prim_server 4.16.01 name primal_setup instead of install.bash.
- On EL9 (PHP 8.0) a database that can't be reached shows the page that says so (config.php 2.00.01).
- README.rpm 1.01.00 and README.txt: installing with the setup page.
- Tested on EL10 and EL9: upgrades on the test servers, and new servers in containers.

*Database* – step 18 (`db/018.sql`): a setting in the config table (conf_value) can have 256 characters instead
of 64, for the setup page's answers.

*Upgrade notes*

- After `dnf upgrade`, run `/opt/primal/bin/primal_setup` (it includes `primal_db upgrade`).  Nothing else changes on
  a server that is set up already.
- A server set up earlier may still have the database password primal: see DBPASS in /etc/primal/primal.db.  It only
  works on the server itself.  To change it, set a new DBPASS there (and in the HL7 engine, if it uses this login),
  then run primal_setup and restart prim_server.

## 5.08.00 (2026-12-23)

Security: AD logins over LDAPS, an audit trail, private logs, and https on every server.

- AD logins use LDAPS (port 636) and check the server's certificate (login2.php 1.03.00).  Before, they used
  plain LDAP, which sent the password over the network in the clear.
  - It never falls back to plain LDAP.  When there is no secure connection the login is refused, the login page
    says so (login.php 1.10.04), PHP's error log says why, and it doesn't count toward the lockout.  Before, any
    AD failure counted as a wrong password.
  - New settings in /etc/primal/config.php (2.01.00): $LDAPServer, the domain controller's name (or several,
    tried in order), and $LDAPCACert, the CA certificate file.  Both may be left out: the domain name is used
    then, with the CAs the server trusts.
- An audit trail of the web pages: who did what, when, from which address, and to which study.
  - New Audit Log page (audit.php 1.00.00), linked from every page for security level 254 and users with "Can
    access the Audit logs".  It searches by date, user, patient ID, accession number, PRIMAL ID and what was
    done.
  - Recorded: opening studies, cases, images, DICOM tags, study files, HL7 messages, logs and the audit log
    itself; searches; sending, reprocessing, restoring, editing and anonymizing; logins, failed logins and
    logouts; changes to users, passwords, receivers, rules, destinations, settings and the encryption key; and
    starting and stopping prim_server.
  - Not recorded: showing the study list without a search, and the same thing looked at again within 5 minutes
    (pages reload themselves).
  - The web pages' database login can add entries but not change or delete them (triggers on audit_log).
  - Entries are kept 10 years: config audit_keep_years, on Setup Database (1 to 99; 0 keeps them forever).
    prim_server (4.16.00) removes older ones, hourly.
  - functions.php 1.00.35: fAudit, fAuditView, fAuditDiff, fAuditActions, fAuditAllowed.
- A user's Receiver Access now also applies to the study page (resend.php 1.05.03), tag editing (tagedit.php
  1.02.01), and HL7 messages (hl7.php 1.00.01).  Before, only the study list used it, so a user who knew a
  PRIMAL ID could open, send or edit a study of a receiver they had no access to, and saw every HL7 message.
  Refused attempts are in the audit log.  functions.php: fUserReceivers, fReceiverWhere, fReceiverAllowed.
- "Can access the Audit logs" on Add User and Edit User (add_user.php 3.02.01, update_user.php 1.01.08) is
  shown and saved on every server.  Before, it was only there with the archive migration database, and nothing
  used it.
- /var/log/primal can be read only by root and the primal group, which is the web server (0750, root:primal).
  Before, any login on the server could read the logs.
- primal-web requires mod_ssl, so every server has https and the pages are always sent there (primal.spec
  1.02.00).  For a server behind a proxy that does the https, PRIMAL_HTTPS_PROXY in
  /etc/httpd/conf.d/primal.conf (1.03.00) turns the redirect off.
- README.rpm 1.00.11: the certificate, AD logins and how to test them.  install.bash 35: the address it ends
  with is https.
- Tested on EL10 and EL9 with SELinux enforcing, with a stand-in for AD: a good certificate, a wrong name in
  it, an untrusted CA, a server that is down, and wrong passwords.  Not tested against a real AD server.

*Database*

DBVER 17 (db/017.sql 1.00.00, install.sql 1.14.00, functions.php 1.00.35 PRIMAL_DBVER 17): the audit_log table
and its triggers, and config audit_keep_years.

*Upgrade notes*

- **AD logins stop working until AD answers over LDAPS.**  Before upgrading, check from the PRIMAL server that
  this says "Verification: OK" (with your domain controller's name):

      openssl s_client -connect dc1.example.com:636 -verify_hostname dc1.example.com -brief </dev/null

  Then add $LDAPServer = "dc1.example.com"; to /etc/primal/config.php, and $LDAPCACert if the CA isn't one the
  server trusts.  With SELinux enforcing, also run: setsebool -P httpd_can_connect_ldap on.  Local logins, such as
  primal, aren't affected.
- mod_ssl is installed with primal-web, and turns on https (port 443) for the whole web server.  Open 443 in the
  firewall first.  Its certificate is self-signed, so browsers warn until it is replaced with your own.
- Users limited to some receivers (Receiver Access on Edit User) no longer see HL7 messages of the others: tick
  the HL7 receivers for those who need them.
- Scripts or monitoring that read /var/log/primal must run as root or a member of the primal group.

## 5.07.00 (2026-12-21)

- The web pages moved out of the web server's own folder, to where packaged web applications go (primal.spec
  1.01.00, primal-httpd.conf 1.02.00).  Their address is still /primal.
  - The pages are in /usr/share/primal/web, served at /primal by an Alias in /etc/httpd/conf.d/primal.conf.
    Before, they were in /var/www/html/primal.
  - Their settings (the database login and the LDAP settings) are in /etc/primal/config.php (root:apache,
    0640), outside any folder the web server serves.  The config.php with the pages (2.00.00) only reads it
    and connects to the database.
  - The upgrade carries an existing /var/www/html/primal/config.php over to /etc/primal unchanged, then
    removes the old copy.  Anything else left in /var/www/html/primal wasn't installed by PRIMAL's packages;
    it stays, with a MOVED.txt saying where things went.
  - A new install gets the placeholder settings from /usr/share/primal/config.php.dist.  The package owns
    /etc/primal/config.php but never writes it (an RPM %ghost file), so no upgrade can put the placeholder over
    a login.  Removing primal-web removes it.
  - The archive migration pages (/primal/migration) aren't part of the packages.  Where a server has them,
    they stay in /var/www/html/primal/migration and keep their address.
  - The empty, unused web tmp folder is gone.
- primal_selinux 1.01.00 labels /usr/share/primal/web as web content.
- install.bash 34 reads and sets the web login in /etc/primal/config.php.  error.php, newsetup.php and
  README.rpm say where it is now.

### Upgrade notes

- Edit the web pages' database login and LDAP settings in /etc/primal/config.php from now on.
- Anything outside PRIMAL that points at /var/www/html/primal (notes, backups, monitoring) needs the new
  places.

## 5.06.02 (2026-12-21)

- New Logs page (logs.php 1.00.00), for security level 254, linked from the Server Overview and Setup.
  - Pick any log in /var/log/primal: the current ones (primal.log, receive.log, prim_server_out.log and the
    rest) and logrotate's .gz copies.
  - Newest lines first, 100 a page, with Newest, Newer and Older.  Only as much of the file as the page needs
    is read, so a 1 GB log opens quickly.  A .gz copy is read from its start, so a big one takes longer.
  - Search is case sensitive; tick "Ignore case" for any case.  "Errors and warnings only" shows just the
    lines with ERROR, Error or WARN.  Matches are highlighted, errors are red and warnings orange.  The search
    is kept for the session and never put in the page's address.
  - Follow reloads the newest page every 5 seconds.
- The PRIMAL Service page (setup_restart.php) is gone.  Start, Stop and Restart are on the Server Overview
  (overview.php 1.01.00), which now also has:
  - the receiver check that was on that page: each receiver's storescp listener, flagged when it is not
    running or runs with old settings;
  - the last 20 lines of primal.log, with a link to the Logs page.
- Starting, stopping and restarting prim_server from the web now needs security level 254 (the Server
  Overview's), not 250.  Setup links to the Server Overview and the Logs page for level 254 only.
- prim_service_web 1.00.02: the storescp command, used only by the old page, is removed.

## 5.06.01 (2026-12-21)

- Sends that could never go no longer fill primal.log (prim_server 4.15.01).
  - A send to a destination that was deleted on the Setup page stayed queued.  prim_server logged "No
    destination found.  Not sending." for it every 3 seconds, for good.  It now fails on the first try
    ("its destination ... no longer exists"), and the study moves on: to sent_dir if another destination
    got it, otherwise to error_dir.  Sends already stuck like this are cleared the same way after the
    upgrade.
  - A destination with no receiver fails the same way.
  - A send to an inactive destination still waits until the destination is made active again, but is
    logged once instead of every 3 seconds.
  - A send held for its HL7 final (key images) is no longer logged every 3 seconds while it waits.  The
    "waiting to send" line still appears about every 5 minutes.
  - "Processing send for" is logged once a send is going, and now names the destination and its AET
    (the separate "Sending to AET" line is gone).
  - The HL7 branch now reads the send's start time correctly.  The old check only worked by accident,
    and a blank time would have stopped prim_server.

## 5.06.00 (2026-12-21)

- AD (LDAP) logins use the PRIMAL account (login2.php 1.02.00).  Every login, AD or local, now needs an
  account in the user table.  For an AD user, AD only checks the password.  The account, with AD User
  ticked, supplies the security level, receivers, permissions, page size and timeout.
  - AD groups are no longer looked at.  Before, Primal_Admin gave level 250 and Primal_User level 100,
    every AD user got receivers 1 to 9 and a 5-minute timeout, and the local account was ignored.
  - An AD login whose PRIMAL account doesn't have AD User ticked is refused with a message saying so
    (login.php 1.10.03).  One with no PRIMAL account goes to Request access (below).
  - An AD account has no local password.  Its AD password can't be used without the AD box, and the
    password page and its Reset Password links don't offer one (password.php 1.01.01, options.php
    1.01.04).  Ticking AD User on Edit User clears any local password.  The primal account can't be
    made an AD user, so there is always a way in without AD.
  - Add User has an AD User box.  With it ticked no password is asked for.
  - Active -1 (change the password) doesn't apply to an AD user: they log in as active.
  - AD logins count toward the lockout like local ones.  A locked account isn't sent to AD at all.
  - Login IDs may now hold dots, dashes and underscores as well as letters and numbers, for AD names
    such as john.smith (functions.php 1.00.34 fLoginIDValid, the same rule on the login page, Add User
    and Edit User).  Up to 36 characters, the column's size.
  - If PHP's LDAP module isn't installed, AD logins are refused and the log says why.
- Request access (request_access.php 1.00.00).  Someone AD accepts who has no PRIMAL account can ask
  for one.  Only they can: the page takes a request for the AD name just accepted, within 10 minutes
  of the login, so nobody can ask in someone else's name or fill the list from outside.
  - Their name and email are filled in from their own AD entry (displayName, mail), and they can add
    a note saying what they need.  Asking again while it waits updates the request.
  - Setup User (setup_user.php 1.02.00) lists waiting requests, and Setup (setup.php 1.02.00) shows
    how many.  Create account opens Add User (add_user.php 3.02.00) filled in as an AD user; adding
    the account closes the request.  Decline takes an optional reason, for administrators only.
  - A declined request is kept, and they can't ask again: their next AD login says the request was
    declined, without the reason.  Setup User lists declined requests (folded away) with Allow
    again, which lets them ask once more, and Create account.
  - Each request, decline and allow-again is logged with who did it.
- Email.  PRIMAL emails the primal account's address (prim_server 4.15.00):
  - access requests, as they come in;
  - PRIMAL stopping because a disk is full, and carrying on again;
  - sends that gave up after their last retry, at most one email every 30 minutes listing them all.
    Each destination has "Email when a send gives up" in Setup (ticked by default); untick it for one
    where failures are normal, such as a test destination;
  - the key server holding the master key can't be reached, and can again (checked every 10 minutes);
  - prim_server starting again after it stopped without shutting down (a crash or a power loss).  It
    keeps /var/opt/primal/prim_server.running while it runs and removes it when it stops cleanly.
  No patient information goes in them: studies are named by their PUID.  The pages add emails to
  mail_queue and prim_server's new mail thread hands them to the mail server's /usr/sbin/sendmail, so
  the web server never sends mail itself and needs no SELinux change.  PRIMAL doesn't install or set up
  the mail server (Postfix); install.bash (33) and Setup say when there is none, and README.rpm
  (1.00.09) has an Email section on setting up Postfix.  What waits more than a day (no mail server or
  no address yet) isn't sent.  Each email sent is logged in primal.log.
- The primal account must have an email address.  A primal login without one goes to a page asking
  for it (primal_email.php 1.00.00) and can't open any other until it is set.  Edit User
  (update_user.php 1.01.07) shows Email for primal only, and won't save primal without one.  Nobody
  else has an email address: AD users have theirs in AD.
- Tested on EL10 (http) and EL9 (https), both with SELinux enforcing, with a stand-in for AD (the test
  servers have none):
  - Request access: offered only after an AD login with no account, filled in from AD, refused
    without one.  Decline, the declined message (without the reason), Allow again, and Create account
    closing the request.  An AD login to a local account got its message.
  - Primal's email: asked for at login, every other page held back until set, bad addresses refused,
    Edit User refusing primal without one.
  - The destination's email box saved both ways.  A send that gave up, the disk guard stopping and
    carrying on, and a killed prim_server each queued their email.
  - On EL10, with Postfix delivering only on the server itself: the emails were delivered, the two
    failed sends came as one email, a third within 30 minutes waited, and a line break in a subject
    couldn't add a header.  The key server check wasn't tested: neither server uses a key server.
  - No PHP warnings, no SELinux denials.  The 5.05.05 security tests passed again.

### Database

DBVER 16 (db/016.sql 1.00.00, install.sql 1.13.00, functions.php 1.00.34 PRIMAL_DBVER 16): user.email,
conf_send.email_on_fail (default 1), and the access_request and mail_queue tables.

### Upgrade notes

AD users need a PRIMAL account now: add one for each (Add User, AD User ticked, the Login ID their AD
name), or let them ask with Request access at their next login.  The AD groups Primal_Admin and
Primal_User no longer matter.

The next login as primal asks for its email address.  For the emails to go out, the server needs a mail
server: see README.rpm, "Email".

## 5.05.05 (2026-12-18)

- Setup (setup.php 1.01.00, default.css): the Add Receiver column is gone.  It was a column for a
  receiver 0 that doesn't exist, so rules and destinations added under it never ran.  Beside the
  receivers, a round + button adds one, and a round D button under it (Defaults) replaces the "Modify
  Default Settings" link.  In the defaults view a Back button there replaces the "Normal" link.
  It no longer logs a PHP warning when opened without a view (?action=).
- Fixed: the login page (login2.php 1.00.12) put the typed login ID straight into its SQL, so anyone who
  could reach the page could log in as any user without a password.  It is now sent as a parameter.
  The session gets a new ID at each login.
- Login passwords are stored hashed (PHP password_hash) instead of base64, which anyone who could read
  the user table could turn back into the passwords.  An old password still works, and is stored hashed
  the next time it is used to log in, so nobody has to reset theirs.  Shared helpers are in
  functions.php (1.00.33): fPasswordCheck, fPasswordHash, fPasswordProblem.
- The install's primal account has to get a new password at its first login: install.sql (1.12.00)
  creates it with Active -1.  The login also asks for a new one whenever the default password is used,
  on any account.  install.bash (32) says so at the end.
- The password page (password.php 1.01.00):
  - New passwords must be at least 8 characters, with a capital letter and a number.  They can't be the
    default password or the login ID, and a changed password must be different from the old one.
  - It stops at once for a visitor it wasn't meant for (it carried on before).  Only level 250 and up can
    set another user's password, and only for a user whose level isn't above their own.
  - After a change, the login page says to log in with the new password (login.php 1.10.02).
- Add User (add_user.php 3.00.00) works again.  It still used PHP's old mysql_ functions, which PHP 7
  removed, so adding a user failed.  It now also sets the new user's password, which it never did.
  New users start at Active -1, so they choose their own password at their first login.  Add User and
  Edit User (update_user.php 1.01.05) need security level 250, like the rest of Setup.
- Fixed: Setup (setup.php 1.01.00) and its Setup User, Setup Database, rule test and PRIMAL Service
  pages only checked that someone was logged in.  A user of any level could open them by their
  address, change receivers, rules, destinations and settings, or stop PRIMAL.  They now need level
  250 (functions.php fRequireLevel, PRIMAL_SETUP_LEVEL).
- Login lockout: after 5 wrong passwords in a row an account is locked for 5 minutes.  Each lockout
  after that is twice as long as the last (10, 20, 40 minutes, up to a day) until a good login starts
  it over.  While it is locked the password isn't checked at all.  The login page says the account is
  locked and for how long.  Failed logins and lockouts are logged.  An administrator can unlock an
  account on its user page (an Unlock box shows while it's locked), or by setting a new password.
- AD (LDAP) login (login2.php):
  - An empty password is refused.  Many directory servers take a name with an empty password as an
    anonymous login and report it as a success, so anyone could log in under any AD name.
  - The name is escaped in the group search (ldap_escape) and may not hold the characters AD refuses
    in account names.
  - A failed AD login now shows the "invalid" message and is logged.
- Forged posts: every form sent with method post now carries a per-session token that the page checks
  (functions.php fCsrfToken; the field is added to each form as the page goes out).  Another site can no
  longer make a logged-in browser add users, change rules or resend studies.  The links that hide or
  move columns (Options, the user page) carry it too.  A post without it changes nothing and gets a page
  saying so.
- SQL built from typed text, now sent as query parameters or whole numbers:
  - setup.php: receiver and destination saves and deletes, and the receiver, rule and destination ids
    in its links.
  - setup_user.php (1.01.00): the search.  Its User ID search never worked (it asked for a column that
    doesn't exist), and the sort links went to the Setup page.
  - setup_db.php (1.01.00): it also deleted any setting named by any form field.  The form now sends
    the chosen settings as a list.
  - options.php (1.01.03), update_user.php: the column links.
  - The unused run_query and pingAddress helpers (pingAddress put its argument into a shell command)
    are gone.
- Text from the database or a link is escaped on the page: Setup's forms and lists, Setup User, Setup
  Database, the column names, the user name and server names in the header and footer, and the login
  page's messages.
- Every page sends X-Frame-Options: SAMEORIGIN (and CSP frame-ancestors 'self'), so no other site can
  show PRIMAL inside a frame, and X-Content-Type-Options: nosniff.
  They no longer send X-Powered-By, which told every visitor the PHP version.  PHP's expose_php setting
  is left alone, since it is for the whole server.
- Edit User can no longer save a user above your own level (the form could still be sent before).
- The login page shows its message once instead of on every later visit.
- Logging out after a time without activity: each user has a Timeout in minutes, 5 unless set on Add
  User or Edit User.  0 never logs them out, for a screen that shows the study list or the Server
  Overview all day.  The study list's automatic reloads and the Server Overview's "refresh every 30
  seconds" don't count as activity, so a page left open still logs out.  The login page says why.  A
  changed Timeout applies from the user's next login, and AD users get 5 (functions.php,
  index.php 1.04.05).
- Plain http is sent on to https for the PRIMAL pages, when the web server has https (mod_ssl).  This
  is in PRIMAL's own Apache file (primal-httpd.conf 1.01.00, /etc/httpd/conf.d/primal.conf) and covers
  only /primal.  Without mod_ssl (as on the EL10 test server) the pages stay on http.
- The session cookie is sent HttpOnly and SameSite=Lax, and Secure over https.
- Tested on EL10 (http) and EL9 (https), both with SELinux enforcing:
  - Setup: both views, the + and Defaults buttons, and saving, listing and deleting a receiver and a
    destination with quotes in their values.
  - Logins: the two injection attempts were refused.  An old base64 password logged in and was stored
    hashed.  The default password forced a change, and weak passwords, the login ID and "primal" were
    refused.  The lockout went 5, 10 and 20 minutes and Unlock cleared it.  Empty AD passwords were
    refused.
  - A level 100 user was sent away from every Setup page.  Posts without the token, or with a wrong one,
    changed nothing.
  - Timeouts: a 1-minute user whose page only reloaded itself was logged out, a user active 35 seconds
    before was not, and a 0 user never was.
  - http went to https on EL9 only.  PRIMAL's pages sent no PHP version, while another PHP page on the
    same server still did.
  - No PHP warnings, no SELinux denials.

### Database

DBVER 13 (db/013.sql 1.00.00, install.sql 1.12.00, functions.php 1.00.33 PRIMAL_DBVER 13): user.password
is widened to 255 characters for the hashes, and the primal account is set to Active -1 if its password is
still the default.

DBVER 14 (db/014.sql 1.00.00, install.sql 1.12.00, functions.php 1.00.33 PRIMAL_DBVER 14): user.failed_logins,
lockouts and locked_until for the login lockout.

DBVER 15 (db/015.sql 1.00.00, install.sql 1.12.00, functions.php 1.00.33 PRIMAL_DBVER 15): user.session_timeout,
default 5.

### Upgrade notes

Whoever logs in as primal with the default password is asked for a new one before anything else.
Forms left open in a browser from before the upgrade have no token: sending one shows a page saying so,
and reloading the page fixes it.

A server with https now sends the PRIMAL pages from http to https.  If /etc/httpd/conf.d/primal.conf was
edited by hand, the RPM leaves it as it is and puts the new one beside it as primal.conf.rpmnew.

## 5.05.04 (2026-12-15)

- New Change Log page (changelog.php 1.00.00, security level 250), linked from Setup (setup.php
  1.00.33).  It shows this file, every version on one page, newest first, with the version this server
  runs marked.  primal-web now installs the file as /opt/primal/share/CHANGELOG.md (primal.spec 1.00.10,
  build_rpms.bash 1.00.07), outside the web folder, so it is only seen after a login.
- This file has a section for each release again: 5.05.01 (failed sends and resends) and 5.05.02 (the
  disk space guard) had been added under 5.05.00.

## 5.05.03 (2026-12-15)

- The study list's Page Size now has a default: 30 rows.
  - The study list already used 30 for a user with none, but nothing stored it.  The pages accepted 0
    to 1000, while the study list replaced anything outside 10 to 100 with 30, without saying so.
  - Database step 12 (db/012.sql 1.00.00, install.sql 1.11.00, DBVER 12, functions.php 1.00.32
    PRIMAL_DBVER 12) gives user.page_size a default of 30, and sets users with none, or one out of
    range, to 30.
  - Add User starts the box at 30, and blank means 30.  Add User, Edit User and Options (add_user.php
    2.99.04, update_user.php 1.01.04, options.php 1.01.02) accept only 10 to 100.
  - The study list and the login use the same check (login2.php 1.00.11, functions.php fPageSize).
- The study list (index.php 1.04.04) shows one modality per study: the one with the most images, with a
  + after it when the study has others (OT+).  Sorting by MOD uses that modality.  The study page's
  series table (resend.php 1.05.02) gains a Modality column, so all of them are seen there.
- Tested on EL10 with SELinux enforcing:
  - Page Size: a user with none showed 30 on Edit User, and Add User started at 30.  Options and Edit
    User saved blank as 30 and 50 or 75 as given, and refused 5 and 500.
  - The study list showed OT+, SC+ and CT+ for studies with an SR series beside their images, and CT
    and XR alone.  It sorted by MOD, and the study page listed each series' modality.
  - No SELinux denials.

## 5.05.02 (2026-12-15)

The disk space guard.

- The disk space guard (it was in the old age.bash, and was lost when that went).  prim_server (4.14.00)
  checks every 15 seconds each disk PRIMAL uses on this server: the receivers' folders, the active
  Archive destinations' folders, /var/log/primal, and the database's when it is local.  The figure is
  df's Use%.
  - When any of them reaches disk_stop_pct (default 95), PRIMAL stops on this server.  It logs an ERROR
    saying which disk, how full, and why.  Then the receivers' listeners are stopped and their folders
    no longer read.  Processing, sending, requests (reprocess, tag edits, restores, key moves, HL7
    intake) and retention all wait.  A send that waits doesn't use up a retry.  Everything starts again
    once every disk is below disk_resume_pct (default 90).
  - The Server Overview page (overview.php 1.00.02) has a "Keep running" override (config
    disk_override), for when the space can't be freed at once.  It ends by itself once no disk is at the
    stop level.
  - Before that, from disk_prune_pct (default 80; 0 turns it off), retention removes the oldest sent
    studies of a receiver whose sent folder is on that disk, until it is below the level.  It never
    removes a study with a send still waiting, never touches error_dir, and never touches a receiver
    kept forever.
  - Every page shows a red box, with the disk and what waits, while PRIMAL is stopped, and an orange
    one while it is overridden (functions.php 1.00.31).  The overview's Disk Space bars have a red line
    at the stop level and a dashed one at the pruning level, and say what PRIMAL keeps on each disk.
  - Database step 11 (db/011.sql 1.00.00, install.sql 1.10.00, DBVER 11, functions.php PRIMAL_DBVER 11)
    adds the config rows disk_stop_pct, disk_resume_pct, disk_prune_pct and disk_override, and the
    disk_status table that prim_server fills for the pages.
- Tested on EL10 with SELinux enforcing, with the stop level set below the disk's 16% to make it "full":
  - PRIMAL stopped, logging the ERROR and why; the receiver's listener was stopped.
  - A send queued meanwhile waited with its retries untouched.
  - The pages showed the red box and the overview the "Keep running" button.
  - Keep running started the listener again and the send went.
  - Setting the stop level back to 95% ended the override by itself.
  - Early pruning removed the oldest sent studies and kept the one with a send waiting.
  - No SELinux denials.
  EL9 was upgraded to DBVER 11 with prim_server 4.14.00 the same way.

## 5.05.01 (2026-12-15)

Failed sends and resends (prim_server 4.13.01).

- A study no longer stays in out_dir for good when a destination fails.  Once its last send ends (sent,
  or given up after the destination's retries), it moves to sent_dir if any destination got it (or it had
  no sends), and to the receiver's error_dir if every send failed.  A resend from the study page finds it
  there (out_dir, then error_dir), and a resend from error_dir that works moves it on to sent_dir.  Each
  retention pass also moves studies left in out_dir from before: ones with a failed send and nothing
  still waiting, at least 10 minutes old.
- A manual resend no longer stays queued for good when the study has no image rows: it is sent from
  its folder (out_dir, error_dir, or where the send row points) like any other, and fails (retried,
  then given up) only if no folder is found.  A resend to a destination of another organization, or
  whose image lookup fails, also fails instead of waiting forever.
- Retention never removes from a receiver's sent_dir that is also an Archive destination's folder: the
  archive copies (<send_arc_dir>/<PUID>) look just like sent studies.  It logs a warning once and
  skips that receiver.
- The study page's Resend list (resend.php 1.05.01) shows each destination once.  Destinations belong to
  a receiver, so the same one set up on two receivers was listed twice; rows with the same name and
  target are now one, using the study's own receiver's row.  Two with the same name but different
  targets are both listed, each with its receiver's name.
- Tested on EL10 with SELinux enforcing:
  - A study with one failing and one working destination went to sent_dir; one whose only destination
    failed went to error_dir, and a resend from there went to sent_dir; a study left in out_dir with a
    failed send was moved to error_dir by the retention pass; a sent_dir that is an archive folder was
    skipped with its warning; the Resend list showed a destination on two receivers once.
  - A manual resend of a study with no image rows was sent from its folder (9 files) and moved to
    sent_dir; one to another organization's destination failed, gave up and moved to error_dir.
  - No SELinux denials.

## 5.05.00 (2026-12-15)

The encryption key and the encrypted archive.  Database step 10 (db/010.sql 1.00.00, install.sql
1.09.00, DBVER 10, functions.php PRIMAL_DBVER 10) adds the request tables archive_restore and
key_request.

- install.bash (31) checks for an encryption key (primal.config row MK, or a key server).  With none it
  asks to make one: 32 random bytes as 64 hex characters, then says to keep an offline copy and how to
  show it.  Unattended, PRIMAL_CREATE_KEY=yes makes one; with no answer it only says how.
- Setup Database (setup_db.php 1.00.04) no longer shows the key (MK) or the key server settings
  (key_*), and won't add, change or delete them.  A note points to the new page.
- New Encryption Key page (setup_key.php 1.00.00, security level 254, linked from setup.php 1.00.31):
  where the key is, a Check button, and moving it to a key server (another server's MariaDB) and back.
  The page queues the request; prim_server (4.12.00) does it:
  - Away: with an admin login on the key server, typed once and wiped from the request as soon as
    prim_server takes it, it stores the key in primal_keys.mk_<servername> and makes the login
    pk_<servername>@<this server's address>.  That login can only read that table, and needs TLS.
    Only after the key reads back the same through that login does this server switch to it (config
    key_host, key_port, key_user, key_pass, key_table, key_ca) and delete its own copy.  A different
    key already stored there under this server's name is never overwritten.
  - Back: copies the key home, checks it reads back, switches, then with the admin login drops the
    table and login on the key server (or says to remove them by hand).
  - An optional CA file on this server makes the key server's certificate and address checked
    (file_crypto 1.01.00 also gets a 10-second connect timeout).  Without one the connection is still
    encrypted, but not verified.
  - Archiving, decrypting before a send, and restoring all read the key from wherever it is now.
- Restoring archived studies.  Once retention has removed a study that was sent to an Archive
  destination, prim_server can decrypt its archive copy back into the receiver's sent folder, where
  retention removes it again after the receiver's keep time.  The archive copy is never changed.
  - A resend does this by itself (resend.php 1.05.00 now allows resending such a study).  This works
    in both send paths.  The manual resend path no longer reads a NULL image location unsafely.
  - Viewing its images or header (resend.php), or editing its tags (tagedit.php 1.02.00), asks
    "Decrypt it?" first.  The page refreshes until it is done, and shows the reason if it fails.
- Sending, by the destination's type, is one function (fSendStudy, prim_server 4.12.02) for both send
  paths.  A manual resend to an Archive destination now archives it (before, it was sent as DICOM),
  and a manual resend to a DICOM destination decrypts any encrypted files first.
- Archive destinations honor "Encrypt on store?": No copies the files as they are; Yes, or never set,
  encrypts them.  New destinations start at Yes (setup.php 1.00.32; it was No), and the label now
  says it is for Archive destinations.  Restoring copies an unencrypted archive copy instead of
  decrypting it, and the study page says "Restore" for one (functions.php 1.00.30).
- New /opt/primal/bin/primal_crypt (primal.spec 1.00.09, 0750 root:root, README.rpm 1.00.08): root's
  tool to decrypt or encrypt a file, or every file in a study folder, with the master key read from
  wherever it is now (this server's database or the key server), as prim_server does.  Nobody
  handles the key.
- Binding the key to the VM's SMBIOS UUID is gone from file_crypto (1.02.00).  It was never switched
  on, and a check on the VM itself can be edited away by whoever has a copy of the VM.  The key
  server's login limited to this server's address, with TLS, does that job.
- file_crypto_DEPLOYMENT.md (1.02.00): a new section 0 on what PRIMAL now does itself; section 5
  (binding) and 11 (the CLI) rewritten.
- prim_server's signal handler checks the result of its write() to stderr, which was the one compiler
  warning in the build.
- Tested on EL10 with SELinux enforcing:
  - Created a key from the install prompt.
  - Archived a study, removed it as retention would, then decrypted it from the study page (files
    identical) and resent it with no files on disk.
  - Moved the key to EL9's MariaDB and back, with and without a CA file.  A wrong admin password and a
    wrong CA are both refused, and the key stays where it was.
  - Archived and restored again while the key was on EL9.
  - A manual resend to an Archive destination with "Encrypt on store?" never set (9 encrypted files)
    and with No (9 plain DICOM files), then a restore from the plain copy (files identical).
  - primal_crypt: a whole archived study folder decrypted (identical) and a single file round trip,
    with the key here and with it on EL9; a wrong CA refused; a non-root user refused.
  - No SELinux denials.
  EL9 was upgraded to DBVER 10 the same way.

## 5.04.01 (2026-12-14)

- Server Overview (overview.php 1.00.01):
  - Below the PRIMAL Service box, every DCMTK program running: storescp listeners (with their
    receiver and port) and the copies receiving, and whatever prim_server or a page has started
    (dcmsend, dcmodify, dcmj2pnm...), with how long each has run.  Hover over a program's name for
    what it does.  The list comes from prim_service_web's new `dcmtk` option (1.00.01), so it works
    with SELinux enforcing.
  - PRIMAL Folders no longer lists the !Global! defaults, and says so when there are no DICOM
    receivers.
  - Database Tables shows only the Studies and Work groups.
  - Headings, notes and buttons are centered, like the tables.
- The menu on the right has a Setup link below Main Page, on every page but Setup itself, for
  security level 250 and up (functions.php 1.00.28).
- Tested on EL9 and EL10 with SELinux enforcing: no PHP warnings and no denials.

## 5.04.00 (2026-12-14)

- New Server Overview page (overview.php 1.00.00, security level 254), linked from the menu
  (functions.php 1.00.27) and from setup.php (1.00.30).  It shows:
  - prim_server's state, when it last received and sent, and Start, Stop and Restart buttons (the
    same ones as setup_restart.php).
  - Queue counts: receiving, processing, sends waiting, retrying and failed, errors in the last 24
    hours, tag edits and reprocessing waiting, and HL7 messages when there is an HL7 receiver.  Counts
    that mean trouble are red, and the newest 20 such studies are listed with links.
  - Uptime, load, CPU, memory and swap, and the 15 busiest processes over half a second (from top).
  - Free space on each filesystem (df).
  - The size of each DICOM receiver's six folders and of /var/log/primal, measured with du when the
    page loads (30 seconds at most for each folder).
  - The size and estimated row count of each table in the primal database, always in the same
    grouped order.  Tables a newer or older version left behind are listed last.
  - A Refresh button, or refreshing every 30 seconds.
- PRIMAL now runs with SELinux enforcing.  install.bash (30) no longer turns SELinux off.  prim_server
  runs unconfined and needed nothing.  The web pages are confined (httpd_t), so:
  - The new `primal_selinux` (in primal-server) labels the data folder (/var/opt/primal, or
    PRIMALDATA) `httpd_sys_content_t` and /var/log/primal `httpd_log_t`.  These cover the image
    preview, the header dump, tag editing, the folder sizes and the service page's log.  On EL10 the
    policy already labels /var/opt like /opt (`usr_t`, readable by the web server), so the data folder
    keeps that label there.  A relabel walks a folder only when its top isn't labeled yet.  Run it
    again with a folder's name for a receiver whose folders are elsewhere.
  - The new `prim_service_web` (in primal-web, labeled `httpd_unconfined_script_exec_t`) is the one
    program the pages run for prim_server's state, Start/Stop/Restart (still through the same sudo
    rule), `top`, and the list of running receivers.  functions.php (1.00.27), setup_restart.php
    (2.02.00) and overview.php use it.
  - primal.spec (1.00.08) runs primal_selinux after install and removes its rules when the packages
    are removed.  The rules are recorded even while SELinux is disabled, so turning it on later (with
    a relabel) just works.  build_rpms.bash (1.00.06) and README.rpm (1.00.07, new SELinux section)
    are updated.
  - Tested enforcing on EL9 and EL10 with no denials: receive, process, send, anonymize, the rule
    test, every page that reads files or runs programs, and Restart.  Not tested: HL7 from the Open
    Integration Engine container.

## 5.03.00 (2026-12-14)

- Studies can be anonymized, by a rule or by a button.  Anonymizing always makes a copy under a new
  PRIMAL ID (an anonymized copy, sender ANON) and keeps the original.  The copy follows the DICOM
  PS3.15 Annex E basic profile (prim_server 4.11.00):
  - Every person name, IDs, addresses, the accession number, institution, physicians, operators,
    device serial numbers, comments and similar text are removed or emptied.
  - The patient name and ID become random values, new for every copy.
  - Every instance UID becomes a new random 2.25 UID, the same throughout the copy, so references
    inside the study still work.  No mapping is kept.
  - Dates and times are removed by default.  Options keep them, or move the dates back by a random
    number of days, one number per copy.
  - Private tags, overlays and curves are removed.  Private tags can be kept.
  - Sequences, structured report content included, are treated the same way.
  - Patient Identity Removed (0012,0062) is set to YES, and the method is recorded in (0012,0063),
    (0012,0064) and (0028,0303).
  - Other options keep the patient's sex, age, size and weight, or clean the descriptions.  Cleaning
    keeps the study, series, protocol and procedure descriptions but takes out every name and ID found
    in the study's own headers: name parts, the patient ID and other IDs, the accession number and the
    birth date.  It matches whole words in any case.  Initials and common imaging words (HEAD, LEFT,
    CT) are left in, so a patient named Head doesn't empty "CT HEAD".  A name that appears in no header
    can't be found.

- The pixel data isn't changed.  Images that may have text burned into the pixels are flagged:
  ultrasound, secondary and screen captures, encapsulated documents, or Burned In Annotation YES.
- The new rule action 9, Anonymize (setup.php 1.00.29), works with tag rules.  If any file matches
  the condition (All matches every study that has the tag), the rule's destinations get an anonymized
  copy instead of the study.  It looks at the study after all the other rules.
  - With Destination 0, every destination gets the copy and the original is sent nowhere; the rule
    list marks such a rule in red.  With one destination, only that destination gets the copy and the
    others get the original.
  - The Action Value holds the options, such as `dates=shift patient=keep`.
  - A copy with flagged images is held: it is sent nowhere, and nor is the original, until someone
    looks at it and sends it from its page.  If a copy can't be made, those destinations get nothing
    and the study is marked in error.
- The Anonymize button on the study page (resend.php 1.04.00, security level 240) makes an anonymized
  copy with the options picked and doesn't send it.  Its page warns if images were flagged.  Until it
  is sent, its tags can be edited in place and it can be deleted, as with an edited copy
  (tagedit.php 1.01.00).
- The original's page lists its anonymized copies, with the options, who made each one (a login, or
  `rule:` and the rule's name) and the result.  The copies' files carry nothing that leads back to the
  original; only PRIMAL's database records where each came from.
- Deleting an unsent edited or anonymized copy now also removes its study and patient rows when
  nothing else uses them.
- Fixed: on EL9 an upgrade from before DBVER 5 stopped at database step 5 with "This command is not
  supported in the prepared statement protocol yet".  MariaDB 10.5 can't prepare `ALTER DATABASE`, so
  `db/005.sql` (1.00.01) now runs it as plain statements.  Servers already past DBVER 5 are not
  affected.

### Database

DBVER 9 (`db/009.sql`, install.sql 1.08.00, PRIMAL_DBVER in functions.php 1.00.25):
- adds `receive.anon_of`
- adds `tag_edit.options` (action 3 is now Anonymize)
- widens `tag_edit.requested_by` to 128 characters, for rule names.

## 5.02.00 (2026-12-11)

- DICOM tags can be edited from the study page (new tagedit.php 1.00.00; an Edit tags button on
  resend.php 1.03.00, also beside an image's header dump), from security level 240 up, so editing can
  be allowed without Setup (250).  The page shows the common tags (patient name, ID, birth date and
  sex, accession number, study and series descriptions, referring physician); Show all editable adds
  every other tag of the image that can be edited.  Each value is checked against its VR on the page
  and again by prim_server.  UIDs, sequences, private tags, binary data, the file meta header and
  Specific Character Set can't be edited, nor can encrypted images.  The common tags apply to the whole
  study, except Series Description, which applies to its series; any other tag applies to the whole
  study, the series or the image, as picked.
- An edit never changes the study it is made on.  prim_server (4.10.00) on the server that holds the
  study copies it under a new PRIMAL ID, an edited copy (sender EDIT), and changes the copy; every file
  is changed or none is.  Until the copy is sent, further edits change that same copy (and the original's
  page points to it), so repeated edits don't fill the server with copies; an unsent copy can also be
  deleted.  Once it is sent it is locked, and an edit makes a new copy from it.  An edited copy isn't
  processed by the rules (its Reprocess button is off until it is sent): it is sent only to the
  destinations picked on its page.  It has its own
  patient and study rows, so the study list shows the new values for the copy and the old ones for the
  original.  Each edit is listed on the page with who made it and the values before and after.
- The study page sends to several destinations at once: tick them and Send to selected (it was one
  Send button per destination).
- add_user.php (2.99.03) says what levels 240 and 250 allow.

### Database

DBVER 8 (`db/008.sql`, install.sql 1.07.00, PRIMAL_DBVER in functions.php 1.00.24): adds `receive.edit_of`, `study.edit_puid` (now part of
the study table's primary key, so an edited copy can have its own row), and the tables `tag_edit`
(the requests) and `tag_edit_change` (each tag changed, with the values before and after).

## 5.01.01 (2026-12-11)

- Pages opened over https now stay on https (issue #11): the redirects after adding or editing a
  user and the Reset Password, Hide, Unhide, Up and Down links no longer build `http://` addresses
  (add_user.php 2.99.02, update_user.php 1.01.03, options.php 1.01.01).  The options page's column
  links also drop an `e=` value that was always empty and never read.
- A new user's study list is shorter: End Receive, Start and End Process, Start and End Send, and
  PRIMAL ID start hidden (index.php 1.04.02).  Each can be shown again on the Options page; users who
  already have column settings keep them.
- The study list has a toolbar above it (index.php 1.04.03, default.css): Search and Clear, and the
  search in use, moved up from under the list, and Setup is now a button at the toolbar's right end
  instead of a small link.

### Database

No new step: the column defaults were added to DBVER 7's step (`db/007.sql`, install.sql), which
5.01.00 introduced the same day.

### Upgrade notes

- A server already upgraded to 5.01.00 (DBVER 7) doesn't rerun step 7, so new users there still
  start with every column shown.  To get the shorter list, run the `ALTER TABLE user_columns` at the
  end of `db/007.sql` once with `mysql primal`.

## 5.01.00 (2026-12-11)

- New receiver type HL7 (prim_server 4.09.00, setup.php 1.00.28).  An HL7 engine (Mirth Connect or
  any other) on the receiver's server inserts each whole message, as received, into the new table
  `mirth_primal.hl7_msg`; PRIMAL does all the parsing.  prim_server reads that table on its own
  machine's database server, even when the primal database is a central one, so each HL7 receiver
  belongs to the server where its engine runs, and a server can have more than one (the message's
  `rec_id` picks one; empty goes to the server's lowest-numbered HL7 receiver).  Each message gets a
  PRIMAL ID, the receiver's HL7 rules run on it, and it is recorded for the new HL7 Messages page
  (hl7.php 1.00.00, linked in the header once an HL7 receiver exists).  The key image workflow's
  `mirth_primal.rec` table is unchanged.
- HL7 rules work: the rule's HL7 Field is a reference such as `MSH-9`, `ORC-1`, `PID-3.1` or
  `OBR-4.2`, a segment name, or `MSG` for the whole message.  It matches if any value there (each
  repetition and repeated segment) meets the condition, with the tag rule operators.  Stop ends the
  rules for a message; the other actions only log the match for now (prefetch will use them).  The
  rule page checks the field reference when a rule is saved (setup_test.php 1.01.04 and
  rules_help.php 1.01.04 explain it).
- The receiver edit page now keeps the receiver's type selected; before, it always showed Dicom, so
  saving a directory receiver without looking made it a DICOM one.
- Messages are kept 90 days (`hl7_keep_days` in the config table; 0 keeps them).

### Database

DBVER 7 (`db/007.sql`, install.sql 1.06.00): adds `mirth_primal.hl7_msg` (the inbox), `hl7msg`
(PRIMAL's record of each message) and the config row `hl7_keep_days`.  On a server with HL7
receivers, prim_server also creates `mirth_primal.hl7_msg` on its own machine's database server
if it is missing, since that may not be the primal database's server.

### Upgrade notes

- primal.db has optional HL7DBHOST, HL7DBPORT, HL7DBUSER and HL7DBPASS for the local inbox; the
  defaults (localhost, 3306, DBUSER and DBPASS) are usually right.  The login needs CREATE, SELECT,
  UPDATE and DELETE on mirth_primal (install.bash grants it all of mirth_primal), and the HL7 engine's
  login needs INSERT on mirth_primal.hl7_msg.

## 5.00.04 (2026-12-10)

- New rule type VR (prim_server 4.08.00, setup.php 1.00.27, setup_test.php 1.01.03, rules_help.php
  1.01.03), for a PACS that can't handle a VR such as UT.  The rule's VR field is the VR to look for; it
  matches a file with an element of that VR anywhere: top level, sequences at any depth and private
  elements (never Pixel Data or sequences themselves).  Modify changes every such element to the VR in
  the Action Value, keeping the value: any VR to UN (bytes kept exactly), or between SH, LO, UC, ST, LT
  and UT when every value fits.  A value is never cut short: if one doesn't fit, the file is left
  unchanged and the study is marked in error and not sent, with the reason in primal.log.  Implicit VR
  files are saved as Explicit VR Little Endian so the new VR is kept.  The rule page checks the VRs when
  a rule is saved.  Pass, Drop and Stop work on matching files as for tag rules.

## 5.00.03 (2026-12-10)

- The SR->Image rule action is renamed SR->SC (Secondary Capture), on the rule page, the help page and
  in the log.  It is still action 8, so existing rules keep working unchanged.
- SR->SC pages are now modality SC instead of OT (prim_server 4.07.01, rules_help.php 1.01.02), for
  PACS that don't handle OT.  Pages made before this stay OT; reprocessing the study doesn't remake them.

## 5.00.02 (2026-12-09)

- SR->Image (prim_server 4.06.01): the rule's Action Value, if given, is the series description of the
  report images.  Left empty, the report's own title is used as before (e.g. "X-Ray Radiation Dose
  Report").  It is cut to 64 characters, the most a series description holds.
- The rule page (setup.php 1.00.26) explains the Action Value for the chosen Action Type.  With
  SR->Image, a note under Action Value says it is the series description and that empty means the
  report's title, and the box shows "Series description (optional)".  The help page and the rule notes
  pop-up say the same.
- Setup page: the rule boxes are left-aligned instead of centered, so the arrows line up from box to
  box (default.css).
- Reprocess a study (DBVER 6, db/006.sql; prim_server 4.07.00, resend.php 1.02.00, index.php 1.04.01).
  The study page has a Reprocessing table and a Reprocess button.  The prim_server that holds the
  study copies the files of its folder, as they are now (not the per-destination copies), under a new
  PRIMAL ID, copies its database rows to it, and hands it straight to processing: the receiver's rules
  run on it and it is sent again, like a new receive.  Nothing earlier processing did is undone, and the
  original PRIMAL ID is left as it is.  The new receive's sender is REPROCESS and receive.reprocess_of is
  the original ID: its study page links back ("Reprocessed From"), the original lists every reprocess
  and its new ID, and the study list marks it "reprocessed" on its own line.  A study still being
  received or processed can't be reprocessed.  Requests are in the new reprocess table.

## 5.00.01 (2026-12-09)

- Setup page (setup.php 1.00.25, default.css):
  - The rule boxes size themselves to their rules.  They are at least wide enough for the arrows and a
    16-character name, and grow for longer names.  A name past about 32 characters ends in "...", with
    the whole name on hover.  They grow taller with more rules instead of hiding the extra ones, and
    every rule box in the row is as tall as the tallest.  The list is centered in its box, with the
    rules left-aligned, and "Add Rule" is a plain link instead of its own box.
  - A rule's "(destination N)" and "(not active)" notes are on a small line under its name.
  - The receiver and destination boxes stretch to their column's width, so they line up with the rules.
  - Small down arrows between the receivers, their rules and their destinations show which way the
    studies go.
- primal-web installs `/etc/httpd/conf.d/primal.conf` (packaging/rpm/primal-httpd.conf).  It makes
  browsers check with the server before reusing a cached default.css, so a new look shows right after
  an upgrade.  Before, a browser could keep using its old copy for days, and the setup page showed new
  layout code with the old styles.  A browser that already has the current file gets a quick "not
  modified" reply.  To pick up the new styles once, before this setting reaches a browser, press
  Ctrl+F5 on any PRIMAL page.
- install.bash (29) no longer checks for Mirth Connect.  It used to offer to install it from
  `home/hl7/packages`, which is no longer in the source, and to set up the old `primalhl7` database.
  It also used to grant a `mirth`@`localhost` login access to mirth_primal.  Mirth Connect now runs in
  a container, so give its database login access to mirth_primal yourself.  The mirth_primal database
  is still created and upgraded as before.

## 5.00.00 (2026-12-09)

A major version: every database is now UTF-8, so names and descriptions in any language are stored and
shown as sent.

- **Everything in UTF-8** (database step 5, prim_server 4.06.00, functions.php).
  - Until now the databases were latin1.  A patient name with a character Latin-1 doesn't have
    (Arabic, Greek, Japanese, ...) couldn't be recorded: the receive failed with "Illegal mix of
    collations" and tried again every 3 seconds, without end, so the study never got past receive.
  - The databases primal, mirth_primal and primpsg, and every table in them, are now utf8mb4 with
    the collation utf8mb4_unicode_ci (install.sql for new installs, `db/005.sql` for upgrades).
    Searches still ignore case and accents: "muller" finds MÜLLER, and it works for every script
    (lowercase Greek finds uppercase Greek).
  - prim_server converts each file's text from its Specific Character Set (ISO_IR 100, ISO_IR 192,
    ISO 2022 IR 87, ...) to UTF-8 before recording it, with DCMTK.  When the file gives no
    character set, or one that can't be converted, bytes that aren't valid UTF-8 are read as
    Latin-1, and primal.log says so once per character set.  Before, the raw bytes went to the
    database as they were, so even accented Latin-1 names could be stored wrongly.
  - prim_server and the web pages both connect to MariaDB as utf8mb4.  The web pages set it in
    functions.php, so config.php, which each server keeps on upgrade, doesn't need changing.
  - Values cut to a column's size are cut by characters, never in the middle of one.
  - Tested on EL10: an upgrade from DBVER 4 (6 seconds on a small database); a fresh install.sql;
    and patients named in Latin-1, UTF-8 Greek, ISO 2022 Japanese, Latin-1 with no character set,
    and the Arabic Siemens dose report that used to stop the receive.  All were recorded and shown
    correctly on the study list.
- New rule action **SR->Image** (prim_server 4.06.00, setup.php, rules_help.php).  It makes a structured
  report, such as a radiation dose report, show in a PACS viewer with the rest of the study, so
  radiologists don't need a separate program to see it.
  - When a tag rule with this action matches a file that is an SR (any SR SOP class), prim_server
    reads it with DCMTK's SR library.  It writes the report out as text: a header (title, patient,
    study, report date, device, completion and verification flags), then every content item in
    order, indented by level, with containers as headings.
  - Ghostscript draws the pages: US Letter at 120 dpi (1020 x 1320), 8-bit gray.
  - Each page is saved in the study folder as a Secondary Capture image named
    `<SR file name>.srimg<N>.dcm`:
    - the SR's patient and study tags
    - a new series: modality OT, the SR's series number, and the report's title as the series
      description
    - Burned In Annotation YES
  - The pages are recorded in the database like received images and sent with the study.
  - The SR itself is unchanged and still sent.  Files that aren't SRs are skipped, and if page 1
    already exists, no pages are made again.
  - As a destination's rule, it gives that destination its own copy of the study with the pages in
    it.
  - Typical rule: tag `(0008,0060)`, equals, `SR`, action SR->Image.
  - Characters outside Latin-1 show as `?` on the pages.
  - Tested on EL10 with OpenREM's Siemens AXIOM-Artis fluoro RDSR (`RF-RDSR-Siemens-Zee.dcm`), which
    made 8 pages.
- The primal-server RPM now requires `ghostscript`, and prim_server links `libdcmsr` from
  primal-dcmtk.

### Database

- DBVER 5 (`db/005.sql`): converts the databases primal, mirth_primal and primpsg, and all their tables,
  to utf8mb4 / utf8mb4_unicode_ci.  It finds the tables in information_schema, so tables a server
  doesn't have are skipped and running it twice does nothing.

### Upgrade notes

- Install the new RPMs; install.bash, or `primal_db upgrade`, runs step 5.  dnf brings in ghostscript.
- **Each table is rebuilt.**  That takes seconds on a small database, but can take minutes or longer
  on a big image table.  primal_db stops prim_server and Mirth Connect while it runs, and backs the
  databases up first.  Plan the upgrade for a quiet time.
- If two rows of a unique key differ only by a letter latin1 told apart but the new collation doesn't
  (A and Å, say, for the same birth date, ID and organization), step 5 stops with a duplicate key
  error.  The databases stay at DBVER 4.  Merge or rename one of the two rows and run
  `primal_db upgrade` again, or put things back with `primal_db restore`.
- Mirth Connect writes HL7 results to mirth_primal.  If its database connection sets a character set,
  make it utf8mb4 (`characterEncoding=UTF-8` in a MySQL/MariaDB JDBC URL).  Accession numbers and UIDs
  are plain ASCII, so the usual setup needs no change.
- To use SR->Image, add a rule on the receiver (or on Modify Default Settings for every receiver)
  as above.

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

- install.bash 28 leaves the firewall alone.  It used to add rules to firewalld's `internal` zone and
  then stop and disable firewalld; on later runs it printed "Waiting on dbus connection... /
  FirewallD is not running" six times.

- install.bash 28 keeps the database logins it finds, and gives prim_server and the web pages separate
  logins, so the web can be locked out (`ALTER USER primal_web@localhost ACCOUNT LOCK`) while
  prim_server carries on.
  - Before: it asked for a username and password on every run and wrote them into primal.db, and
    it never set up the web pages' login.  Run with no answers, it set DBUSER and DBPASS to empty and
    gave MariaDB's anonymous login (no name, no password) all privileges on `primal` and
    `mirth_primal`.
  - prim_server (primal.db) gets all privileges on `primal` and `mirth_primal`; its default login is
    `primal`.  The web pages (config.php) get only SELECT, INSERT, UPDATE and DELETE on `primal`;
    their default login is `primal_web`.
  - For each file:
    - a login that works is kept (config.php's is tried as apache, the way the web pages connect, so
      root with no password, which only works for programs running as root, does not count)
    - a login that is set but doesn't work is given access (created, or its password set to the
      file's, and granted), and the file is left as it is
    - primal.db with no login: install.bash asks, or uses `PRIMAL_DBUSER`/`PRIMAL_DBPASS`, or the
      login `primal` with a generated password
    - config.php with no login, or with prim_server's login: it gets `primal_web` with a generated
      password
  - It removes any access to the PRIMAL databases that the anonymous login has.
  - It never writes MariaDB's own logins (`root`, `mysql`, `mariadb.sys`) into either file, and
    never creates them or changes their password.  One that someone put in a file by hand is kept if
    it works, even if both files name it.
  - The database must be `primal`: install.bash stops if primal.db's `DBNAME` is anything else, warns
    if config.php's `$DBName` is, and never grants any other database.

- The web pages no longer write config.php.  newsetup.php (shown while config.php has no login) and
  error.php (shown when the login in config.php doesn't work) had forms that anyone could submit,
  with no login.  They took any login, including root, and wrote what was typed into config.php
  unchecked, so a form could put PHP code into it.  Only config.php being read-only to the web
  server (root:apache 0640) stopped them.  Both pages now say to run install.bash, or to edit
  config.php by hand.  error.php's form also put the database password into the page.
  README.rpm's manual steps now set up the two logins.

- prim_server 4.05.03: a study whose receiver has no active send destinations is moved to sent_dir
  as soon as it is processed, with "SEND  WARNING: receiver N has no active send destinations
  configured" in primal.log.  Before, it stayed in out_dir with nothing to send it.

- Rule test (setup_test.php, the "test" link on a rule):
  - it shows the rule's type, tag and operator as well as its condition and action value
  - all of them can be changed there to try them out, but nothing is saved: the rule changes only on the
    setup page.  Reset puts back the saved rule.
  - picking a study from the list fills "Condition Value to be tested" with that study's value of the tag
    on the page (UIDs as numbers, long values in full).  Picking a study keeps the changes on the page.
  - the test uses the values on the page, through prim_server's new `-testrule` mode: the same code that
    processes studies (operator, condition and Modify), which needs no database and writes no log.  Its
    action Result is the value a Modify rule would set the tag to.  Before, the test read the rule from
    the database under the receiver's number instead of the rule's, so it tested the wrong rule or none.
  - `prim_server -tc` and `-ta`, the old test, are removed, and the page no longer uses the `test_rule_*`
    settings.

- prim_server 4.05.05: tag rules follow their Operator Type.  Before, every tag rule's condition was a
  regex, whatever its operator.
  - regex: the condition is a PCRE2 regex, and Modify sets the tag to its value with each match replaced
    by the action value (`$1`, `${1}`, `$0`, `$$`), as the rule test shows.  `^(DOE)\^(.*)` with `$2 $1`
    turns DOE^JOHN into JOHN DOE.
  - equals, !equals, contains, !Contains, Begins, !Begins: the condition is plain text, case-sensitive.
  - `>` and `<`: compared as numbers when both are numbers, otherwise as text.
  - All: every value matches.
  - Modify with any operator but regex sets the tag to the action value as written (as before).
  - a tag rule with the operator script, or none, is skipped, with a line in primal.log.
  - a Modify that would leave the value as it is doesn't run dcmodify.  The log line now gives the old
    value as well as the new one.
- setup.php saves the operator as text in both the add and edit forms.  The add form used to save a number
  (1-11), and the edit form saved All as `>`.  Rules saved either way still work: prim_server, setup.php
  and the rule test read the numbers, `=` and `!=` as the same operators.  New rules start with regex.
- The rule notes pop-up (setup.php and the rule test) explains each operator.

- setup.php: the rule-condition (PCRE2) note and the rule-order warning are one "click here to see" link
  under Rule Condition, which opens them in a pop-up.  setup_test.php's rule test does the same with its
  rule-condition and action-rule (PCRE2 replacement) notes.

- prim_server 4.05.06: the Pass, Drop and Stop actions work, on each file of a study on its own.
  Before, Pass and Drop only wrote a line in primal.log, and Skip did nothing.
  - Pass: the file is sent.  Drop: the file isn't sent.  Rules after either one still run.
  - The first Pass or Drop that matches a file decides; a later Pass or Drop on that file is ignored,
    with a line in primal.log.  A destination's own rules can't undo a Destination 0 rule's decision.
  - Skip is renamed Stop (setup.php): no more rules run on the file, including the destination's own
    rules.  What an earlier Pass or Drop decided stands.
  - Once all the rules have run, each dropped file gets a `.dropped` extension and stays in the study's
    folder.  The DICOM send (`*.dcm`) and the archive send leave `.dropped` files out.
  - A destination whose copy of the study has no files left to send is not queued (PROC WARNING).  If
    every destination's files were dropped, the study is moved to sent_dir with a SEND WARNING.
  - A destination's copy of the study is made when its own rules would modify a file or drop or pass a
    different set of files than the Destination 0 rules.

- New page rules_help.php, "How rules work": the rule's fields, the order rules run in, Destination 0
  and destination rules, each action, how the actions work together, the operators, examples and
  what primal.log shows.  It is linked from the rule list and the rule notes pop-ups on setup.php and
  the rule test.
- setup.php's rule list shows each receiver's rules in the order they run, with ▲ and ▼ buttons to move
  a rule up or down.  Moving a rule numbers that receiver's rules' Order 1, 2, 3... in their current
  order, then swaps the two.  The list also marks rules for one destination and rules that are not
  active.
- setup.php saves a rule's fields exactly as typed.  Before, they went into the SQL unescaped:
  MariaDB took a backslash as an escape and dropped it (`^(DOE)\^(.*)` was saved as `^(DOE)^(.*)`,
  `\d` as `d`), a `'` made the save fail, and a `"` cut the value short on the rule's page, so saving
  it again lost the rest.  The rule form now shows quotes and `<` as typed too.
- The study list's search (index.php 1.04.00) is a Search button under the list, in place of the boxes
  under the column headings and the Query and Clear buttons.
  - The button opens a pop-up with the search boxes, and Search, Clear and Cancel.  While a search is
    in use, a Clear button is shown beside Search, and the search on the line below.
  - Boxes for Patient Name, Patient ID and Accession #.  PRIMAL ID and the receive date, which had
    boxes before, are in the Any field list.
  - "Any field": pick a field from a list and give a value.  The list has the study list's fields
    (patient name and ID, accession, DOB, modality, study date, receive, process and send dates,
    destination, PRIMAL ID, sender AET), the calling AET, and the DICOM tags PRIMAL stores: Study
    Description, Study Instance UID, Series Description, Series Instance UID, SOP Instance UID and
    Transfer Syntax UID.  A date field has two date boxes: the first alone finds that day, both find
    the days from one to the other (both included), and the second alone finds that day or before.
  - Each Any field search is kept as a line of its own in the pop-up, with the field's name and its
    box, and a new Any field line under them adds another, so searches can be chained (MOD is MR and
    Series Description is brain*).  The Add button beside the Any field line does the same without
    searching, so several can be set up before one search.  Emptying a line's box takes it away.  Up
    to 10.
  - A text box must match the whole value, as before, unless it has a `*` or `%`, which stands for any
    text: `DOE*` finds DOE^JANE.  Not case-sensitive.  `_` is now matched as itself (before, it
    stood for any one character when the value had a `%`).
  - A study is listed when it matches every box.  Each box looks at the whole study, so they can match
    different parts of one study (one part's CT series, another's sender).
  - The page's automatic reload waits while the search pop-up is open.

**Upgrade notes:**
- install.bash no longer turns firewalld off, and it no longer turns it back on either.  A server it
  set up before still has firewalld stopped and disabled.  To run it, enable it and open the web
  server and each receiver's DICOM port (see packaging/rpm/README.rpm).
- A rule saved from setup.php before this version lost any backslash in its condition or action
  rule.  Check regex rules (`\^`, `\d`, `\s`, `\.` and so on) and put the backslashes back.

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
