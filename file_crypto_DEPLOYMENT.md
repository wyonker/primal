# file_crypto — Deployment & Key-Management Controls

Version 1.02.00, 2026-12-15

Operational controls for `file_crypto.cpp` that live **outside** the binary.
The code enforces the host-side half (TLS fetch, certificate-checked with a CA,
RAM-only key, fail-closed on any error). Everything below is your
responsibility to configure and document in the HIPAA risk analysis.

Context: PRIMAL is an air-gapped (no internet) DICOM archive handling PHI
(~10 MB studies). Servers are VMware VMs in **separate vCenters** per site.
VMware-level settings are owned by a different team, so the controls here are
chosen to NOT depend on that team where possible.

---

## 0. In PRIMAL itself (5.05.00)

What PRIMAL now does for you; the sections below are the background and the
controls that stay yours.

- **Making the key.** `install.bash` checks for one. With none (no `MK` row and
  no key server), it asks to make one (64 hex characters from /dev/urandom, into
  `primal.config` row `MK`); unattended, `PRIMAL_CREATE_KEY=yes`. Escrow it as
  in §2 straight away.
- **Hidden.** Setup Database (`setup_db.php`) never shows, adds, changes or
  deletes `MK` or the `key_*` rows.
- **Moving it to a key server and back.** Setup, Encryption Key
  (`setup_key.php`, security level 254). You type the key server's address, an
  optional CA file on this server, and an admin login there (used once: the
  request row's copy of the password is wiped as soon as prim_server takes it).
  prim_server stores the key in `primal_keys.mk_<servername>` on the key server
  and makes `pk_<servername>`@`<this server's address>`, which can only SELECT
  that table, `REQUIRE SSL`. Only after the key reads back the same through that
  login does it save the `key_*` settings here and delete its own `MK` row.
  Moving it back copies it home, switches back, and (with the admin login)
  drops that table and login. With a CA file the key server's certificate and
  address are checked; without one the connection is still encrypted, but not
  verified.
- **Archive destinations.** A send to an Archive destination (send type 4),
  from a rule or a manual resend, encrypts each file and copies the `.enc` files
  to `<send_arc_dir>/<study folder>`. Its "Encrypt on store?" set to **No**
  copies the files as they are instead (never set counts as Yes, and new
  destinations start at Yes). A DICOM send decrypts any encrypted files first.
- **Restoring from the archive.** Once retention has removed a study, a resend
  decrypts its archive copy (or copies it, if it isn't encrypted) back into the
  receiver's sent folder and sends that. Viewing or editing it asks first
  ("Decrypt it?"). Retention removes the restored copy again after the
  receiver's keep time; the archive copy is never changed.
- **Root CLI.** `/opt/primal/bin/primal_crypt` (§11), in primal-server, reads
  the key from wherever it is, as prim_server does.
- **Not done yet:** an audit of key reads on the key server (§3) is still yours
  to set up.

---

## 1. How the encryption works (recap)

Envelope encryption:

- Each file gets a random **AES-256 data key (DEK)**; the DICOM is encrypted
  with AES-256-GCM under the DEK.
- The DEK is wrapped (AES-256-GCM) under the **master key (MK)**.
- The wrapped DEK is stored **inside** the `.enc` container, so decryption
  needs only the MK — there is no per-file key to manage.
- The MK lives on **dc2primal02** (a different physical site, different
  vCenter): database `primal`, table `config`, row `conf_name = 'MK'`, key
  material in `conf_value`.

The PRIMAL host holds the MK **only in RAM**, fetched at startup. A stolen
PRIMAL VM image / snapshot / backup therefore contains only ciphertext.

---

## 2. Generate and store the master key (one time)

Generate a 32-byte AES-256 key as hex (recommended) or base64:

```bash
openssl rand -hex 32
```

On **dc2primal02**, insert it (run as an admin account, NOT the app account):

```sql
INSERT INTO primal.config (conf_name, conf_value) VALUES ('MK', '<paste-hex>');
```

`conf_value` accepts 64 hex chars or standard base64; the loader verifies it
decodes to exactly 32 bytes.

### Escrow (REQUIRED)

Keep **one offline copy** of the MK — printed and sealed in a safe, or on an
encrypted USB stored in a locked location at a different site. Without escrow,
loss of dc2primal02 (or its data) means permanent, unrecoverable loss of every
encrypted study. Record who holds it and the retrieval procedure.

---

## 3. dc2primal02 — lock down the key host

The MK sits in the clear in a DB row, so this host must be hardened. A
compromise or backup of dc2primal02 alone leaks the MK.

- **Dedicated least-privilege account.** Create a MySQL user used ONLY to read
  the MK row — no access to the PHI database, no writes:

  ```sql
  CREATE USER 'primal_mk'@'<PRIMAL-host-IP>' IDENTIFIED BY '<strong-random>'
      REQUIRE SSL;                                  -- forces TLS (see §4)
  GRANT SELECT (conf_value) ON primal.config TO 'primal_mk'@'<PRIMAL-host-IP>';
  -- Consider a dedicated table/view exposing only the MK row if `config`
  -- holds other sensitive values.
  ```

- **Source-IP allow-listing.** The `'primal_mk'@'<PRIMAL-host-IP>'` host part
  above restricts logins to the PRIMAL host. Back it with a firewall rule on
  dc2primal02 allowing port 3306 only from the PRIMAL host(s). A cloned VM
  booted elsewhere (different IP) is refused the key.

- **At-rest encryption on dc2primal02.** Your IBM/Pure array covers drive
  theft. If the `config` table may be included in filesystem/DB backups, also
  enable MySQL InnoDB tablespace encryption (keyring) or ensure backups land on
  encrypted media, so a backup of dc2primal02 does not leak the MK in cleartext.

- **Audit logging.** Enable the MySQL audit log (or equivalent) and alert on
  reads of the MK row. Under HIPAA 45 CFR 164.312(b) you must be able to show
  who/what accessed the key and when. Expect exactly one fetch per PRIMAL
  service start; anything else is suspicious.

---

## 4. TLS between PRIMAL and dc2primal02 (REQUIRED)

The MK crosses the inter-site network, so the connection must be encrypted.
Enforcement is **server-side** (version-independent, fully in your control):

1. Create the account `REQUIRE SSL` (or `REQUIRE X509` for mutual auth) as in
   §3 — the server then rejects any cleartext connection.
2. Configure the client (PRIMAL host) to trust dc2primal02's CA, e.g. in the
   client `my.cnf`:

   ```ini
   [client]
   ssl-ca=/etc/primal/dc2primal02-ca.pem
   # for REQUIRE X509, also:
   ssl-cert=/etc/primal/primal-client-cert.pem
   ssl-key=/etc/primal/primal-client-key.pem
   ```

The code reads `[client]` options from `my.cnf` (so the `ssl-ca` above takes
effect), requests `SSL_MODE_REQUIRED`, then **verifies** TLS is actually in
effect after connecting (via `mysql_get_ssl_cipher()`) and **fails closed** if
the session is not encrypted — it will not transmit or use the MK over cleartext.

---

## 5. Clone/copy protection (no host binding)

file_crypto 1.00 could refuse to run unless the VM's SMBIOS UUID matched a
stored value. 1.02.00 removed it: the check ran on the host it was protecting,
so whoever has a copy of the VM also has the database or file holding the
expected UUID and can change it, and it stopped a legitimately restored VM
backup from reading the key.

What does protect against a copied VM:

- **The key isn't on the VM.** With the key on a key server (§0), a copy of the
  PRIMAL VM holds only ciphertext and a login that works from the PRIMAL
  server's own address only.
- **The key server decides.** The login is `pk_<servername>`@`<PRIMAL host
  address>`, `REQUIRE SSL`, with a firewall rule allowing only that address
  (§3). A copy booted elsewhere is refused. Revoke that login to cut off a
  stolen copy that kept the same address.

---

## 6. Fail-closed contract (for the integrating code)

`loadMasterKey()`, `encryptFile()`, `decryptFile()`, and the
`MasterKeySession` constructor **throw** on any failure (bad certificate, no TLS, MK
missing, auth failure, tamper). The DICOM receiver **must**:

- Treat a thrown exception as a hard stop for that file — **never** write the
  plaintext study to disk unencrypted as a fallback.
- Prefer `MasterKeySession`: construct it once at startup so the service fails
  to start (loudly) if the host/TLS/MK checks fail, rather than discovering it
  per file. The MK is then cached in RAM for the service lifetime and scrubbed
  on shutdown — this also rides out brief inter-site link outages.

---

## 7. Residual plaintext exposure (track in the risk analysis)

Application-level encryption protects the DICOM **once encrypted**. These gaps
remain and are NOT closed by this module, the storage-array encryption, or
host/LUKS encryption on a *running* system:

- **Inbound/processing dirs.** The receiver writes incoming studies to
  `/home/dicom/inbound` (then `processing`, `outbound`) in the clear before they
  are encrypted. Encrypt as early in the pipeline as feasible, restrict
  directory permissions to the service user, and confine with SELinux.
- **PRIMAL metadata database.** If the PRIMAL DB stores patient
  names/MRNs/study info, that is PHI and is plaintext to the running host.
  Consider InnoDB tablespace encryption; the array still covers drive theft.
- **VM memory.** The MK and in-flight DEKs live in the PRIMAL VM's RAM. A VMware
  **memory snapshot** or suspended-VM `.vmem`/`.vmsn` captures them. You cannot
  set VMware RBAC yourself, so **file a request with the VMware team** to:
  restrict snapshot/suspend/clone/console privileges on the PRIMAL VM, avoid
  memory snapshots, and enable **Encrypted vMotion** (DRS moves VM memory across
  the network). Document the request and their response for the risk analysis.

---

## 8. Key rotation

Because only the small wrapped DEK is encrypted under the MK (not the file),
rotating the MK re-wraps DEKs **without** re-encrypting the DICOM: for each
container, unwrap the DEK with the old MK and re-wrap it with the new MK,
rewriting only the fixed-size header. Plan a rotation schedule; a helper for
this is not yet implemented.

---

## 9. Honest limits

- A **live, fully-rooted PRIMAL host** can fetch/hold the MK exactly as the
  service does, then decrypt. No same-host scheme — and no KMS/HSM — removes
  this; the controls above raise the bar and specifically defeat the realistic
  "exfiltrate a copy of the VM and decrypt it elsewhere" path.
- Defense rests on compromising **both** sites/vCenters, TLS in transit, strict
  least privilege and source-address limits on the key server. Document
  each control and its owner.

---

## 10. Build

```bash
# With MySQL-backed MK lookup (RHEL 10, OpenSSL 3.x + MySQL C API):
g++ -std=c++20 -DPRIMAL_WITH_MYSQL file_crypto.cpp -c $(mysql_config --cflags)
#   link: $(mysql_config --libs) -lssl -lcrypto
#   (mariadb_config works the same if only MariaDB Connector/C is installed;
#    install headers via `dnf install mysql-devel` or `mariadb-connector-c-devel`)

# Crypto-core self-test, no DB (proves round-trip):
g++ -std=c++20 -DFILE_CRYPTO_DEMO file_crypto.cpp -o file_crypto -lssl -lcrypto
KEY=$(openssl rand -hex 32)
./file_crypto enc sample.dcm "$KEY"
./file_crypto dec sample.dcm.enc "$KEY" out.dcm
cmp sample.dcm out.dcm && echo "round-trip OK"
```

---

## 11. Root CLI (manual decrypt / encrypt)

For decrypting (or encrypting) an archived study by hand, primal-server installs
`/opt/primal/bin/primal_crypt` (file_crypto.cpp built with `FILE_CRYPTO_CLI`),
`0750 root:root`. It reads the master key itself, so **the operator never
handles key material**.

Usage:

```bash
# One file (the output defaults to the name without .enc, next to it):
sudo /opt/primal/bin/primal_crypt decrypt /archive/<PUID>/IMG0001.dcm.enc
sudo /opt/primal/bin/primal_crypt decrypt /archive/<PUID>/IMG0001.dcm.enc /tmp/IMG0001.dcm

# A whole study folder: every encrypted file in it, into another folder (made if need be):
sudo /opt/primal/bin/primal_crypt decrypt /archive/<PUID> /tmp/<PUID>

# Encrypt a file, or every plain file in a folder (writes <file>.enc next to each):
sudo /opt/primal/bin/primal_crypt encrypt /path/to/IMG0001.dcm
```

Details:

- **Where the key is.** It reads PRIMAL's database connection from
  `/etc/primal/primal.db` (override with `PRIMAL_DB`). If that database's
  `config` table has `key_host` (the key was moved on Setup, Encryption Key),
  it reads the key from that key server with the saved read-only login and CA
  (`key_*` rows); otherwise from the `MK` row there. It prints which.
- **TLS.** As in the service, TLS is required for any key server that isn't
  this machine and checked after connecting; with a CA the certificate and
  address are verified too (see §4).
- **Fail-closed.** Exits non-zero with a message if the master key can't be
  fetched, TLS fails, the file isn't a valid `file_crypto` container, or
  authentication fails (wrong key / tampering). It never writes a partial or
  wrong-key output.
- **Restrict access.** It reads DB credentials and decrypts PHI: keep it
  `0750 root:root` and audit its use.
- **Building it by hand** (the RPM does this):
  ```bash
  g++ -std=c++20 -DPRIMAL_WITH_MYSQL -DFILE_CRYPTO_CLI file_crypto.cpp \
      $(mariadb_config --cflags) -o primal_crypt $(mariadb_config --libs) -lssl -lcrypto
  ```

> The same `file_crypto` container format is produced by the archive send path
> in `prim_server` and decrypted automatically before forwarding (the send path
> detects encrypted files by their header via `isFileCryptoContainer`). This CLI
> is the manual equivalent for ad-hoc recovery.
