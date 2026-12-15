// file_crypto.cpp
// Version 1.02.00
// 2026-12-15
//
// Envelope file encryption / decryption for PRIMAL.
//
// Intended for protecting PHI (e.g. ~10 MB DICOM objects) at rest.
//
// Scheme (envelope / hybrid encryption):
//   * Per file: a random 256-bit data key (DEK) encrypts the file contents
//     with AES-256-GCM (confidentiality + integrity / tamper detection).
//   * The DEK is wrapped (encrypted) with AES-256-GCM under a master key (MK,
//     a key-encryption key). The wrapped DEK is stored inside the output file,
//     so decryption needs only the MK -- there is no per-file key to transport.
//   * The MK lives in MySQL on a separate host (see MasterKeyDbConfig): in the
//     `primal` database, `config` table, row where conf_name = 'MK', with the
//     key material in conf_value.
//
// MK encoding in conf_value: the 32-byte AES-256 master key, encoded as either
//   * 64 lowercase hex characters (recommended), e.g. `openssl rand -hex 32`
//   * or standard base64 (e.g. `openssl rand -base64 32`).
// The loader accepts either and verifies it decodes to exactly 32 bytes.
//
// === PHI / HIPAA key-handling notes (READ THIS) =============================
//   The master key protects every file it wraps; its compromise is total.
//   Storing MK in a MySQL row keeps it on a different host from the ciphertext,
//   which is better than colocation, but the row holds the key in the CLEAR --
//   a DB dump, backup, or stolen credential exposes it (unlike a KMS/HSM, which
//   never releases key material). To keep this defensible, the deployment MUST:
//     * connect to the MK host over TLS only;
//     * use a dedicated MySQL account allowed to SELECT only the MK row, with
//       no access to the PHI database;
//     * network-restrict the MK host (dc2primal02) to the app hosts;
//     * enable MySQL at-rest / keyring encryption so backups don't leak MK;
//     * audit-log every read of the MK row (HIPAA 45 CFR 164.312(b));
//     * rotate the MK on a schedule. Because only the small wrapped DEK is
//       encrypted under MK (not the file), rotation re-wraps DEKs without
//       re-encrypting the DICOM: decrypt the wrapped DEK with the old MK and
//       re-wrap it with the new MK. (Not implemented here.)
//   This module scrubs MK/DEK/plaintext from its own memory after use.
//
//   AES-256-GCM is a FIPS-approved primitive suitable for PHI. For FIPS-mode
//   deployments, build against the OpenSSL FIPS provider; this code uses only
//   the default EVP interfaces.
//
//   This module enforces what the host itself can enforce: the master key is
//   fetched over a TLS session (certificate-checked when a CA is given) and
//   held in RAM only (never written to disk). The controls that live OUTSIDE
//   the binary -- the key server's account/REQUIRE SSL, source-IP
//   allow-listing, audit logging, MK escrow -- are documented in the companion
//   file: file_crypto_DEPLOYMENT.md. Read it before deploying.
// ============================================================================
//
// Requires OpenSSL 3.x (the RHEL 10 system OpenSSL); also builds on 1.1.1.
// The MySQL-backed layer uses the MySQL C API (libmysqlclient / MariaDB
// Connector/C) and is compiled only when PRIMAL_WITH_MYSQL is defined. The
// crypto core (the *WithKey functions) needs only OpenSSL.
//
// Build (core self-test, no DB):
//   g++ -std=c++20 -DFILE_CRYPTO_DEMO file_crypto.cpp -o file_crypto -lssl -lcrypto
// Build (with MySQL-backed MK lookup) -- use mysql_config for flags:
//   g++ -std=c++20 -DPRIMAL_WITH_MYSQL file_crypto.cpp -c $(mysql_config --cflags)
//   # link: $(mysql_config --libs) -lssl -lcrypto
//   # (mariadb_config works the same if only MariaDB Connector/C is installed)

#include <openssl/evp.h>
#include <openssl/rand.h>
#include <openssl/err.h>

#include <algorithm>
#include <array>
#include <cctype>
#include <cstdint>
#include <cstring>
#include <fstream>
#include <memory>
#include <stdexcept>
#include <string>
#include <vector>

// ============================================================================
// Public interface -- declared in the shared header so prim_server and other
// PRIMAL translation units can call into this module.
// ============================================================================
#include "file_crypto.h"

// ============================================================================
// Implementation
// ============================================================================

namespace {

// ---- On-disk container format (fixed offsets) ------------------------------
//   magic[8]       = "PRMLENC2"
//   wrapIv[12]     = GCM nonce used to wrap the DEK
//   wrapTag[16]    = GCM tag over the wrapped DEK
//   wrappedDek[32] = AES-256-GCM(DEK) under the master key
//   fileIv[12]     = GCM nonce used to encrypt the file
//   fileTag[16]    = GCM tag over the file ciphertext
//   ciphertext[]   = AES-256-GCM(file contents) under the DEK
constexpr std::array<unsigned char, 8> kMagic =
    {'P', 'R', 'M', 'L', 'E', 'N', 'C', '2'};
constexpr int kKeyLen = 32;  // AES-256 (both DEK and MK)
constexpr int kIvLen  = 12;  // 96-bit GCM nonce
constexpr int kTagLen = 16;  // 128-bit GCM tag
constexpr size_t kHeaderLen =
    kMagic.size() + kIvLen + kTagLen + kKeyLen + kIvLen + kTagLen;  // 96

struct CipherDeleter { void operator()(EVP_CIPHER_CTX* p) const { EVP_CIPHER_CTX_free(p); } };
using CipherPtr = std::unique_ptr<EVP_CIPHER_CTX, CipherDeleter>;

[[noreturn]] void fail(const std::string& what) {
    unsigned long e = ERR_get_error();
    char buf[256] = {0};
    if (e) ERR_error_string_n(e, buf, sizeof(buf));
    throw std::runtime_error(what + (e ? (": " + std::string(buf)) : ""));
}

template <typename Container>
void scrub(Container& c) {
    if (!c.empty())
        OPENSSL_cleanse(c.data(), c.size() * sizeof(typename Container::value_type));
}

std::vector<unsigned char> readWholeFile(const std::string& path) {
    std::ifstream in(path, std::ios::binary);
    if (!in) throw std::runtime_error("cannot open input file: " + path);
    return std::vector<unsigned char>((std::istreambuf_iterator<char>(in)),
                                       std::istreambuf_iterator<char>());
}

void writeAll(std::ostream& os, const unsigned char* p, size_t n) {
    os.write(reinterpret_cast<const char*>(p), static_cast<std::streamsize>(n));
}

// AES-256-GCM encrypt. Returns ciphertext; fills tag (kTagLen bytes).
std::vector<unsigned char> gcmEncrypt(const std::vector<unsigned char>& key,
                                      const unsigned char* iv,
                                      const unsigned char* plain, size_t plainLen,
                                      unsigned char* tagOut) {
    CipherPtr ctx(EVP_CIPHER_CTX_new());
    if (!ctx) fail("EVP_CIPHER_CTX_new");
    if (EVP_EncryptInit_ex(ctx.get(), EVP_aes_256_gcm(), nullptr, nullptr, nullptr) != 1)
        fail("EncryptInit (cipher)");
    if (EVP_CIPHER_CTX_ctrl(ctx.get(), EVP_CTRL_GCM_SET_IVLEN, kIvLen, nullptr) != 1)
        fail("set IV len");
    if (EVP_EncryptInit_ex(ctx.get(), nullptr, nullptr, key.data(), iv) != 1)
        fail("EncryptInit (key/iv)");

    std::vector<unsigned char> out(plainLen + EVP_MAX_BLOCK_LENGTH);
    int len = 0, total = 0;
    if (plainLen > 0) {
        if (EVP_EncryptUpdate(ctx.get(), out.data(), &len, plain,
                              static_cast<int>(plainLen)) != 1)
            fail("EncryptUpdate");
        total = len;
    }
    if (EVP_EncryptFinal_ex(ctx.get(), out.data() + total, &len) != 1)
        fail("EncryptFinal");
    total += len;
    out.resize(total);
    if (EVP_CIPHER_CTX_ctrl(ctx.get(), EVP_CTRL_GCM_GET_TAG, kTagLen, tagOut) != 1)
        fail("get GCM tag");
    return out;
}

// AES-256-GCM decrypt with authentication. Throws on tag mismatch.
std::vector<unsigned char> gcmDecrypt(const std::vector<unsigned char>& key,
                                      const unsigned char* iv,
                                      const unsigned char* cipher, size_t cipherLen,
                                      const unsigned char* tag) {
    CipherPtr ctx(EVP_CIPHER_CTX_new());
    if (!ctx) fail("EVP_CIPHER_CTX_new");
    if (EVP_DecryptInit_ex(ctx.get(), EVP_aes_256_gcm(), nullptr, nullptr, nullptr) != 1)
        fail("DecryptInit (cipher)");
    if (EVP_CIPHER_CTX_ctrl(ctx.get(), EVP_CTRL_GCM_SET_IVLEN, kIvLen, nullptr) != 1)
        fail("set IV len");
    if (EVP_DecryptInit_ex(ctx.get(), nullptr, nullptr, key.data(), iv) != 1)
        fail("DecryptInit (key/iv)");

    std::vector<unsigned char> out(cipherLen + EVP_MAX_BLOCK_LENGTH);
    int len = 0, total = 0;
    if (cipherLen > 0) {
        if (EVP_DecryptUpdate(ctx.get(), out.data(), &len, cipher,
                              static_cast<int>(cipherLen)) != 1)
            fail("DecryptUpdate");
        total = len;
    }
    if (EVP_CIPHER_CTX_ctrl(ctx.get(), EVP_CTRL_GCM_SET_TAG, kTagLen,
                            const_cast<unsigned char*>(tag)) != 1)
        fail("set GCM tag");
    if (EVP_DecryptFinal_ex(ctx.get(), out.data() + total, &len) != 1)
        throw std::runtime_error(
            "authentication failed: file is corrupt, truncated, tampered with, "
            "or the wrong master key was supplied");
    total += len;
    out.resize(total);
    return out;
}

std::string trim(const std::string& s) {
    size_t a = 0, b = s.size();
    while (a < b && std::isspace(static_cast<unsigned char>(s[a]))) ++a;
    while (b > a && std::isspace(static_cast<unsigned char>(s[b - 1]))) --b;
    return s.substr(a, b - a);
}

std::vector<unsigned char> fromHex(const std::string& s) {
    auto nib = [](char c) -> int {
        if (c >= '0' && c <= '9') return c - '0';
        if (c >= 'a' && c <= 'f') return c - 'a' + 10;
        if (c >= 'A' && c <= 'F') return c - 'A' + 10;
        return -1;
    };
    std::vector<unsigned char> out(s.size() / 2);
    for (size_t i = 0; i < out.size(); ++i) {
        int hi = nib(s[2 * i]), lo = nib(s[2 * i + 1]);
        if (hi < 0 || lo < 0) throw std::runtime_error("invalid hex in master key");
        out[i] = static_cast<unsigned char>((hi << 4) | lo);
    }
    return out;
}

std::vector<unsigned char> fromBase64(const std::string& s) {
    if (s.empty() || s.size() % 4 != 0)
        throw std::runtime_error("invalid base64 length in master key");
    std::vector<unsigned char> out(s.size() / 4 * 3);
    int n = EVP_DecodeBlock(out.data(),
                            reinterpret_cast<const unsigned char*>(s.data()),
                            static_cast<int>(s.size()));
    if (n < 0) throw std::runtime_error("invalid base64 in master key");
    size_t pad = 0;
    if (s[s.size() - 1] == '=') ++pad;
    if (s[s.size() - 2] == '=') ++pad;
    out.resize(static_cast<size_t>(n) - pad);
    return out;
}

} // namespace

std::vector<unsigned char> decodeMasterKey(const std::string& encoded) {
    const std::string s = trim(encoded);
    std::vector<unsigned char> key;
    bool looksHex = (s.size() == 64) &&
        std::all_of(s.begin(), s.end(),
                    [](unsigned char c) { return std::isxdigit(c); });
    key = looksHex ? fromHex(s) : fromBase64(s);
    if (key.size() != static_cast<size_t>(kKeyLen)) {
        scrub(key);
        throw std::runtime_error(
            "master key must decode to 32 bytes (AES-256); got " +
            std::to_string(key.size()));
    }
    return key;
}

bool isFileCryptoContainer(const std::string& path) {
    std::ifstream in(path, std::ios::binary);
    if (!in) return false;
    char hdr[kMagic.size()];
    in.read(hdr, static_cast<std::streamsize>(kMagic.size()));
    if (static_cast<size_t>(in.gcount()) != kMagic.size()) return false;
    return std::memcmp(hdr, kMagic.data(), kMagic.size()) == 0;
}

std::string encryptFileWithKey(const std::string& fileName,
                               const std::vector<unsigned char>& masterKey) {
    if (masterKey.size() != static_cast<size_t>(kKeyLen))
        throw std::runtime_error("master key must be 32 bytes (AES-256)");

    std::vector<unsigned char> plaintext = readWholeFile(fileName);

    // Random per-file data key (DEK) and nonces.
    std::vector<unsigned char> dek(kKeyLen);
    unsigned char fileIv[kIvLen], wrapIv[kIvLen];
    if (RAND_bytes(dek.data(), kKeyLen) != 1) fail("RAND_bytes (dek)");
    if (RAND_bytes(fileIv, kIvLen) != 1)      fail("RAND_bytes (fileIv)");
    if (RAND_bytes(wrapIv, kIvLen) != 1)      fail("RAND_bytes (wrapIv)");

    // Encrypt the file under the DEK.
    unsigned char fileTag[kTagLen];
    std::vector<unsigned char> ciphertext =
        gcmEncrypt(dek, fileIv, plaintext.data(), plaintext.size(), fileTag);
    scrub(plaintext);

    // Wrap the DEK under the master key.
    unsigned char wrapTag[kTagLen];
    std::vector<unsigned char> wrappedDek =
        gcmEncrypt(masterKey, wrapIv, dek.data(), dek.size(), wrapTag);
    scrub(dek);
    if (wrappedDek.size() != static_cast<size_t>(kKeyLen))
        throw std::runtime_error("unexpected wrapped-key length");

    const std::string outName = fileName + ".enc";
    std::ofstream out(outName, std::ios::binary | std::ios::trunc);
    if (!out) throw std::runtime_error("cannot open output file: " + outName);
    writeAll(out, kMagic.data(), kMagic.size());
    writeAll(out, wrapIv, kIvLen);
    writeAll(out, wrapTag, kTagLen);
    writeAll(out, wrappedDek.data(), wrappedDek.size());
    writeAll(out, fileIv, kIvLen);
    writeAll(out, fileTag, kTagLen);
    writeAll(out, ciphertext.data(), ciphertext.size());
    out.flush();
    if (!out) throw std::runtime_error("write failed: " + outName);
    return outName;
}

std::string decryptFileWithKey(const std::string& encFileName,
                               const std::vector<unsigned char>& masterKey,
                               const std::string& outFileName) {
    if (masterKey.size() != static_cast<size_t>(kKeyLen))
        throw std::runtime_error("master key must be 32 bytes (AES-256)");

    std::vector<unsigned char> blob = readWholeFile(encFileName);
    if (blob.size() < kHeaderLen)
        throw std::runtime_error("file too small to be a valid container: " + encFileName);
    if (std::memcmp(blob.data(), kMagic.data(), kMagic.size()) != 0)
        throw std::runtime_error("bad magic (not a PRMLENC2 file): " + encFileName);

    size_t pos = kMagic.size();
    const unsigned char* wrapIv     = blob.data() + pos; pos += kIvLen;
    const unsigned char* wrapTag    = blob.data() + pos; pos += kTagLen;
    const unsigned char* wrappedDek = blob.data() + pos; pos += kKeyLen;
    const unsigned char* fileIv     = blob.data() + pos; pos += kIvLen;
    const unsigned char* fileTag    = blob.data() + pos; pos += kTagLen;
    const unsigned char* ciphertext = blob.data() + pos;
    const size_t ciphertextLen      = blob.size() - pos;

    // Unwrap the DEK under the master key (authenticated).
    std::vector<unsigned char> dek =
        gcmDecrypt(masterKey, wrapIv, wrappedDek, kKeyLen, wrapTag);
    if (dek.size() != static_cast<size_t>(kKeyLen)) {
        scrub(dek);
        throw std::runtime_error("unwrapped DEK has unexpected length");
    }

    // Decrypt the file under the DEK (authenticated).
    std::vector<unsigned char> plaintext;
    try {
        plaintext = gcmDecrypt(dek, fileIv, ciphertext, ciphertextLen, fileTag);
    } catch (...) {
        scrub(dek);
        throw;
    }
    scrub(dek);

    std::string outName = outFileName;
    if (outName.empty()) {
        const std::string suffix = ".enc";
        if (encFileName.size() > suffix.size() &&
            encFileName.compare(encFileName.size() - suffix.size(),
                                suffix.size(), suffix) == 0)
            outName = encFileName.substr(0, encFileName.size() - suffix.size());
        else
            outName = encFileName + ".dec";
    }

    std::ofstream out(outName, std::ios::binary | std::ios::trunc);
    if (!out) { scrub(plaintext); throw std::runtime_error("cannot open output file: " + outName); }
    writeAll(out, plaintext.data(), plaintext.size());
    out.flush();
    bool ok = static_cast<bool>(out);
    scrub(plaintext);
    if (!ok) throw std::runtime_error("write failed: " + outName);
    return outName;
}

// ============================================================================
// MySQL-backed layer: fetch MK from primal.config on the configured host.
// Uses the MySQL C API (libmysqlclient / MariaDB Connector/C): mysql_init,
// mysql_real_connect, mysql_real_query, mysql_store_result, mysql_fetch_row.
// ============================================================================
#ifdef PRIMAL_WITH_MYSQL
#include <mysql.h>

namespace {

// RAII wrappers for the C API handles so they are released on every path.
struct MysqlDeleter    { void operator()(MYSQL* m)     const { if (m) mysql_close(m); } };
struct MysqlResDeleter { void operator()(MYSQL_RES* r) const { if (r) mysql_free_result(r); } };
using MysqlPtr    = std::unique_ptr<MYSQL, MysqlDeleter>;
using MysqlResPtr = std::unique_ptr<MYSQL_RES, MysqlResDeleter>;

} // namespace

std::vector<unsigned char> loadMasterKey(const MasterKeyDbConfig& db) {
    if (db.user.empty())
        throw std::runtime_error("MasterKeyDbConfig.user is empty; supply a "
                                 "dedicated least-privilege account");

    // NOTE: for a long-running / multithreaded receiver, call
    // mysql_library_init() once at process start and mysql_library_end() at
    // exit, plus mysql_thread_init()/mysql_thread_end() per worker thread.
    // A lone call here still works, since mysql_init() auto-initializes.
    MysqlPtr conn(mysql_init(nullptr));
    if (!conn)
        throw std::runtime_error("mysql_init failed (out of memory)");

    // Honor [client] options (e.g. ssl-ca) from the client my.cnf, so the CA
    // configured per the deployment file takes effect.
    mysql_options(conn.get(), MYSQL_READ_DEFAULT_GROUP, "client");

    // TLS: require an encrypted connection. The two client libraries spell this
    // differently -- MariaDB Connector/C (the RHEL 10 system client) uses
    // MYSQL_OPT_SSL_ENFORCE, while MySQL's libmysqlclient uses
    // MYSQL_OPT_SSL_MODE = SSL_MODE_REQUIRED -- so branch on the MariaDB macro.
    // For stronger MITM protection once the CA is deployed, additionally set
    // MYSQL_OPT_SSL_VERIFY_SERVER_CERT (MariaDB) or SSL_MODE_VERIFY_CA (MySQL).
    // Regardless, we verify after connecting that the session is actually
    // encrypted (mysql_get_ssl_cipher) and fail closed, which together with
    // server-side `REQUIRE SSL` is authoritative.
    // Give up on an unreachable key server after connectTimeout seconds rather than
    // the library's default, so a send or restore isn't held up for minutes.
    if (db.connectTimeout > 0) {
        unsigned int timeout = db.connectTimeout;
        mysql_options(conn.get(), MYSQL_OPT_CONNECT_TIMEOUT, &timeout);
    }
    // A CA file to check the key server's certificate against (the "CA file" on
    // the Encryption Key page, setup_key.php).
    // With one, the certificate (and the host name or address in it) is checked,
    // so a server that isn't the key server is refused.
    if (!db.sslCa.empty()) {
        mysql_options(conn.get(), MYSQL_OPT_SSL_CA, db.sslCa.c_str());
#if defined(MARIADB_BASE_VERSION) || defined(MARIADB_PACKAGE_VERSION)
        char verify = 1;
        mysql_options(conn.get(), MYSQL_OPT_SSL_VERIFY_SERVER_CERT, &verify);
#else
        unsigned int verify_mode = SSL_MODE_VERIFY_IDENTITY;
        mysql_options(conn.get(), MYSQL_OPT_SSL_MODE, &verify_mode);
#endif
    }

    if (db.requireTls) {
#if defined(MARIADB_BASE_VERSION) || defined(MARIADB_PACKAGE_VERSION)
        char enforce = 1;  // my_bool; read as a single byte by the driver
        mysql_options(conn.get(), MYSQL_OPT_SSL_ENFORCE, &enforce);
#else
        unsigned int ssl_mode = db.sslCa.empty() ? SSL_MODE_REQUIRED : SSL_MODE_VERIFY_IDENTITY;
        mysql_options(conn.get(), MYSQL_OPT_SSL_MODE, &ssl_mode);
#endif
    }

    if (!mysql_real_connect(conn.get(), db.host.c_str(), db.user.c_str(),
                            db.password.c_str(), db.schema.c_str(),
                            db.port, nullptr, 0))
        throw std::runtime_error(std::string("MySQL connect failed: ") +
                                 mysql_error(conn.get()));

    if (db.requireTls) {
        const char* cipher = mysql_get_ssl_cipher(conn.get());
        if (cipher == nullptr || *cipher == '\0')
            throw std::runtime_error(
                "TLS required but the MySQL session is NOT encrypted. Refusing "
                "to transmit the master key in cleartext. Create the account "
                "WITH REQUIRE SSL and configure the client CA (ssl-ca).");
    }

    // Parameterize the only variable value (keyName) by escaping it. The table
    // and column identifiers come from trusted configuration, not user input,
    // and cannot be bound as parameters anyway.
    std::string esc(db.keyName.size() * 2 + 1, '\0');
    unsigned long escLen = mysql_real_escape_string(
        conn.get(), esc.data(), db.keyName.data(),
        static_cast<unsigned long>(db.keyName.size()));
    esc.resize(escLen);

    const std::string query =
        "SELECT " + db.valueColumn + " FROM " + db.table +
        " WHERE " + db.nameColumn + " = '" + esc + "'";

    if (mysql_real_query(conn.get(), query.c_str(),
                         static_cast<unsigned long>(query.size())) != 0)
        throw std::runtime_error(std::string("MySQL query failed: ") +
                                 mysql_error(conn.get()));

    MysqlResPtr res(mysql_store_result(conn.get()));
    if (!res)
        throw std::runtime_error(std::string("MySQL store_result failed: ") +
                                 mysql_error(conn.get()));

    const my_ulonglong rows = mysql_num_rows(res.get());
    if (rows == 0)
        throw std::runtime_error("master key row not found: " + db.nameColumn +
                                 " = '" + db.keyName + "'");
    if (rows > 1)
        throw std::runtime_error("multiple master key rows found for " +
                                 db.keyName + "; refusing to guess");

    MYSQL_ROW row = mysql_fetch_row(res.get());
    unsigned long* lengths = mysql_fetch_lengths(res.get());
    if (!row || !row[0] || !lengths)
        throw std::runtime_error("master key value is NULL or unreadable");

    std::string encoded(row[0], lengths[0]);
    std::vector<unsigned char> key = decodeMasterKey(encoded);
    scrub(encoded);  // best effort
    return key;
}

std::string encryptFile(const std::string& fileName, const MasterKeyDbConfig& db) {
    std::vector<unsigned char> mk = loadMasterKey(db);
    try {
        std::string out = encryptFileWithKey(fileName, mk);
        scrub(mk);
        return out;
    } catch (...) { scrub(mk); throw; }
}

std::string decryptFile(const std::string& encFileName, const MasterKeyDbConfig& db,
                        const std::string& outFileName) {
    std::vector<unsigned char> mk = loadMasterKey(db);
    try {
        std::string out = decryptFileWithKey(encFileName, mk, outFileName);
        scrub(mk);
        return out;
    } catch (...) { scrub(mk); throw; }
}

// ---- MasterKeySession: fetch once at startup, hold in RAM only -------------
MasterKeySession::MasterKeySession(MasterKeyDbConfig db) {
    // Fetches the MK over TLS; throws (fails closed) if the session is not
    // encrypted, the certificate doesn't check out, or the key is unavailable.
    mk_ = loadMasterKey(db);
}

MasterKeySession::~MasterKeySession() {
    scrub(mk_);
}

std::string MasterKeySession::encryptFile(const std::string& fileName) const {
    return encryptFileWithKey(fileName, mk_);
}

std::string MasterKeySession::decryptFile(const std::string& encFileName,
                                          const std::string& outFileName) const {
    return decryptFileWithKey(encFileName, mk_, outFileName);
}
#endif // PRIMAL_WITH_MYSQL

// ============================================================================
// Optional self-test for the crypto core (no DB): build with -DFILE_CRYPTO_DEMO
//   file_crypto enc <file>      <hexkey>          -> writes <file>.enc
//   file_crypto dec <file.enc>  <hexkey> [out]    -> recovers the file
// Generate a test key with:  openssl rand -hex 32
// ============================================================================
#ifdef FILE_CRYPTO_DEMO
#include <iostream>

int main(int argc, char** argv) {
    try {
        if (argc >= 4 && std::string(argv[1]) == "enc") {
            std::vector<unsigned char> mk = decodeMasterKey(argv[3]);
            std::string out = encryptFileWithKey(argv[2], mk);
            scrub(mk);
            std::cout << "Encrypted -> " << out << "\n";
        } else if (argc >= 4 && std::string(argv[1]) == "dec") {
            std::vector<unsigned char> mk = decodeMasterKey(argv[3]);
            std::string out = decryptFileWithKey(argv[2], mk, argc >= 5 ? argv[4] : "");
            scrub(mk);
            std::cout << "Decrypted -> " << out << "\n";
        } else {
            std::cerr << "usage:\n"
                      << "  " << argv[0] << " enc <file> <hexkey>\n"
                      << "  " << argv[0] << " dec <file.enc> <hexkey> [out]\n";
            return 2;
        }
    } catch (const std::exception& e) {
        std::cerr << "Error: " << e.what() << "\n";
        return 1;
    }
    return 0;
}
#endif  // FILE_CRYPTO_DEMO

// ============================================================================
// Operational CLI (for root): decrypt/encrypt a file, or every file in a study
// folder, using the master key from wherever PRIMAL keeps it -- the operator
// never handles key material.  Packaged by primal-server as
// /opt/primal/bin/primal_crypt (0750 root:root).
//   Build (one line): g++ -std=c++20 -DPRIMAL_WITH_MYSQL -DFILE_CRYPTO_CLI file_crypto.cpp
//              $(mariadb_config --cflags) -o primal_crypt $(mariadb_config --libs) -lssl -lcrypto
//   Use:
//     primal_crypt decrypt <file.enc | folder> [out file | out folder]
//     primal_crypt encrypt <file | folder>          # writes <file>.enc next to each file
//   A folder: every encrypted file in it (by its header) is decrypted, into the
//   out folder if one is given (made if need be), else next to it; or every
//   plain file is encrypted.
//   Where the key is: /etc/primal/primal.db (override with $PRIMAL_DB) names
//   PRIMAL's database.  If its config table has key_host (the key was moved to
//   a key server on the Encryption Key page, setup_key.php), the key is read
//   from that key server with the saved read-only login; otherwise from the
//   config row MK there.  Exactly as prim_server does.
// ============================================================================
#ifdef FILE_CRYPTO_CLI
#ifndef PRIMAL_WITH_MYSQL
#error "FILE_CRYPTO_CLI requires PRIMAL_WITH_MYSQL (the DB-backed master key layer)."
#endif
#include <cstdlib>
#include <filesystem>
#include <fstream>
#include <iostream>
#include <map>

namespace {

bool isLocalHost(const std::string& host) {
    return host.empty() || host == "localhost" || host == "127.0.0.1" || host == "::1";
}

// Parse /etc/primal/primal.db (key=value lines) into a MasterKeyDbConfig for
// PRIMAL's own database, the same file and keys prim_server uses.
MasterKeyDbConfig loadCliDbConfig(const std::string& path) {
    std::ifstream in(path);
    if (!in)
        throw std::runtime_error("cannot open DB config: " + path +
                                 " (run as root?)");
    MasterKeyDbConfig db;
    db.host = "localhost";
    std::string line;
    while (std::getline(in, line)) {
        std::size_t pos = line.find('=');
        if (pos == std::string::npos) continue;
        std::string key = trim(line.substr(0, pos));
        std::string val = trim(line.substr(pos + 1));
        if      (key == "DBHOST") db.host     = val;
        else if (key == "DBNAME") db.schema   = val;
        else if (key == "DBUSER") db.user     = val;
        else if (key == "DBPASS") db.password = val;
        else if (key == "DBPORT") db.port     = static_cast<unsigned>(std::strtoul(val.c_str(), nullptr, 10));
    }
    // Enforce TLS for any non-local database (see loadMasterKey).
    db.requireTls = !isLocalHost(db.host);
    return db;
}

// Where the key is: PRIMAL's database itself, or the key server its config
// table (key_host, key_port, key_user, key_pass, key_table, key_ca) points to.
MasterKeyDbConfig resolveKeyConfig(const MasterKeyDbConfig& local) {
    MYSQL* conn = mysql_init(nullptr);
    if (!conn)
        throw std::runtime_error("mysql_init failed (out of memory)");
    unsigned int timeout = 10;
    mysql_options(conn, MYSQL_OPT_CONNECT_TIMEOUT, &timeout);
    mysql_options(conn, MYSQL_READ_DEFAULT_GROUP, "client");
    if (!mysql_real_connect(conn, local.host.c_str(), local.user.c_str(),
                            local.password.c_str(), local.schema.c_str(),
                            local.port, nullptr, 0)) {
        std::string why = mysql_error(conn);
        mysql_close(conn);
        throw std::runtime_error("cannot connect to PRIMAL's database: " + why);
    }
    std::map<std::string, std::string> conf;
    if (mysql_query(conn, "SELECT conf_name, conf_value FROM config WHERE conf_name LIKE 'key\\_%'") == 0) {
        if (MYSQL_RES* res = mysql_store_result(conn)) {
            while (MYSQL_ROW row = mysql_fetch_row(res))
                if (row[0] && row[1]) conf[row[0]] = row[1];
            mysql_free_result(res);
        }
    }
    mysql_close(conn);
    if (conf["key_host"].empty())
        return local;  // the key is in PRIMAL's own database (config row MK)
    MasterKeyDbConfig db;
    db.host        = conf["key_host"];
    db.port        = conf["key_port"].empty() ? 3306 : static_cast<unsigned>(std::strtoul(conf["key_port"].c_str(), nullptr, 10));
    db.user        = conf["key_user"];
    db.password    = conf["key_pass"];
    db.schema      = "primal_keys";
    db.table       = conf["key_table"];
    db.nameColumn  = "name";
    db.valueColumn = "key_value";
    db.keyName     = "MK";
    db.requireTls  = !isLocalHost(db.host);
    db.sslCa       = conf["key_ca"];
    return db;
}

} // namespace

int main(int argc, char** argv) {
    namespace fs = std::filesystem;
    try {
        if (argc < 3) {
            std::cerr << "usage:\n"
                      << "  " << argv[0] << " decrypt <file.enc | folder> [out file | out folder]\n"
                      << "  " << argv[0] << " encrypt <file | folder>\n"
                      << "The master key is read from wherever PRIMAL keeps it (its database in\n"
                         "/etc/primal/primal.db, or the key server it was moved to); override the\n"
                         "file with $PRIMAL_DB.\n";
            return 2;
        }
        const std::string cmd  = argv[1];
        const std::string path = argv[2];
        const std::string out  = (argc >= 4) ? argv[3] : "";
        if (cmd != "decrypt" && cmd != "encrypt") {
            std::cerr << "unknown command '" << cmd << "' (expected decrypt|encrypt)\n";
            return 2;
        }

        const char* dbEnv = std::getenv("PRIMAL_DB");
        MasterKeyDbConfig db = resolveKeyConfig(loadCliDbConfig(dbEnv ? dbEnv : "/etc/primal/primal.db"));
        MasterKeySession session(db);  // fetches MK (fails closed on any problem)
        std::cout << "Key read from " << (db.table == "config" ? "PRIMAL's database" : db.host + " (key server)") << ".\n";

        if (!fs::is_directory(path)) {
            std::string result = (cmd == "decrypt") ? session.decryptFile(path, out) : session.encryptFile(path);
            std::cout << (cmd == "decrypt" ? "Decrypted -> " : "Encrypted -> ") << result << "\n";
            return 0;
        }
        // A folder: each file in it (not its subfolders), in name order.
        std::vector<fs::path> files;
        for (const auto& entry : fs::directory_iterator(path))
            if (entry.is_regular_file()) files.push_back(entry.path());
        std::sort(files.begin(), files.end());
        if (cmd == "decrypt" && !out.empty())
            fs::create_directories(out);
        int done = 0;
        for (const fs::path& file : files) {
            const bool encrypted = isFileCryptoContainer(file.string());
            if (cmd == "decrypt" && encrypted) {
                std::string target;
                if (!out.empty())
                    target = (fs::path(out) / (file.extension() == ".enc" ? file.stem() : file.filename())).string();
                std::cout << "Decrypted -> " << session.decryptFile(file.string(), target) << "\n";
                done++;
            } else if (cmd == "encrypt" && !encrypted && file.extension() != ".enc") {
                std::cout << "Encrypted -> " << session.encryptFile(file.string()) << "\n";
                done++;
            }
        }
        std::cout << done << " file(s) " << (cmd == "decrypt" ? "decrypted" : "encrypted") << ".\n";
    } catch (const std::exception& e) {
        std::cerr << "Error: " << e.what() << "\n";
        return 1;
    }
    return 0;
}
#endif  // FILE_CRYPTO_CLI
