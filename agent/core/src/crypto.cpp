#include "xg/crypto.hpp"

#include <openssl/bio.h>
#include <openssl/ec.h>
#include <openssl/err.h>
#include <openssl/evp.h>
#include <openssl/hmac.h>
#include <openssl/pem.h>
#include <openssl/rand.h>
#include <openssl/sha.h>
#include <openssl/x509.h>
#include <openssl/x509v3.h>

#include <cstdio>
#include <ctime>
#include <fstream>
#include <memory>

#include "xg/util.hpp"

#ifndef _WIN32
#include <fcntl.h>
#include <sys/stat.h>
#include <unistd.h>
#endif

namespace xg::crypto {

namespace {
template <class T, void (*F)(T*)>
struct Deleter { void operator()(T* p) const { F(p); } };
using BioPtr = std::unique_ptr<BIO, Deleter<BIO, BIO_free_all>>;
using X509Ptr = std::unique_ptr<X509, Deleter<X509, X509_free>>;
using PkeyPtr = std::unique_ptr<EVP_PKEY, Deleter<EVP_PKEY, EVP_PKEY_free>>;
using MdCtxPtr = std::unique_ptr<EVP_MD_CTX, Deleter<EVP_MD_CTX, EVP_MD_CTX_free>>;
using ReqPtr = std::unique_ptr<X509_REQ, Deleter<X509_REQ, X509_REQ_free>>;

std::string openssl_err() {
    char buf[256];
    ERR_error_string_n(ERR_get_error(), buf, sizeof buf);
    return buf;
}
X509Ptr load_cert(const std::string& pem) {
    BioPtr bio(BIO_new_mem_buf(pem.data(), int(pem.size())));
    return X509Ptr(PEM_read_bio_X509(bio.get(), nullptr, nullptr, nullptr));
}
}  // namespace

std::string sha256_hex(const std::string& data) {
    unsigned char md[SHA256_DIGEST_LENGTH];
    SHA256(reinterpret_cast<const unsigned char*>(data.data()), data.size(), md);
    return hex_encode(md, sizeof md);
}

std::optional<std::string> sha256_file_hex(const std::string& path) {
    std::ifstream f(path, std::ios::binary);
    if (!f) return std::nullopt;
    MdCtxPtr ctx(EVP_MD_CTX_new());
    EVP_DigestInit_ex(ctx.get(), EVP_sha256(), nullptr);
    char buf[64 * 1024];
    while (f) {
        f.read(buf, sizeof buf);
        if (f.gcount() > 0) EVP_DigestUpdate(ctx.get(), buf, size_t(f.gcount()));
    }
    unsigned char md[EVP_MAX_MD_SIZE];
    unsigned int len = 0;
    EVP_DigestFinal_ex(ctx.get(), md, &len);
    return hex_encode(md, len);
}

struct Sha256Hasher::Impl {
    MdCtxPtr ctx{EVP_MD_CTX_new()};
    bool ok = false;
    Impl() { ok = ctx && EVP_DigestInit_ex(ctx.get(), EVP_sha256(), nullptr) == 1; }
};

Sha256Hasher::Sha256Hasher() : impl_(std::make_unique<Impl>()) {}
Sha256Hasher::~Sha256Hasher() = default;

bool Sha256Hasher::update(const void* data, size_t len) {
    if (!impl_ || !impl_->ok) return false;
    if (len == 0) return true;
    impl_->ok = EVP_DigestUpdate(impl_->ctx.get(), data, len) == 1;
    return impl_->ok;
}

std::string Sha256Hasher::finish_hex() {
    if (!impl_ || !impl_->ok) return {};
    unsigned char md[EVP_MAX_MD_SIZE];
    unsigned int len = 0;
    const bool ok = EVP_DigestFinal_ex(impl_->ctx.get(), md, &len) == 1;
    impl_->ok = false;
    return ok ? hex_encode(md, len) : std::string{};
}

std::string sha1_raw(const std::string& data) {
    unsigned char md[SHA_DIGEST_LENGTH];
    SHA1(reinterpret_cast<const unsigned char*>(data.data()), data.size(), md);
    return std::string(reinterpret_cast<char*>(md), sizeof md);
}

std::string base64_encode(const std::string& data) {
    std::string out(4 * ((data.size() + 2) / 3) + 1, '\0');
    int n = EVP_EncodeBlock(reinterpret_cast<unsigned char*>(out.data()),
                            reinterpret_cast<const unsigned char*>(data.data()), int(data.size()));
    out.resize(size_t(n));
    return out;
}

std::optional<std::string> base64_decode(const std::string& in) {
    std::string b64;
    for (char c : in) if (c != '\n' && c != '\r' && c != ' ') b64 += c;
    if (b64.size() % 4 != 0) return std::nullopt;
    std::string out(3 * b64.size() / 4 + 1, '\0');
    int n = EVP_DecodeBlock(reinterpret_cast<unsigned char*>(out.data()),
                            reinterpret_cast<const unsigned char*>(b64.data()), int(b64.size()));
    if (n < 0) return std::nullopt;
    size_t pad = 0;
    if (!b64.empty() && b64.back() == '=') ++pad;
    if (b64.size() > 1 && b64[b64.size() - 2] == '=') ++pad;
    out.resize(size_t(n) - pad);
    return out;
}

std::string random_bytes(size_t n) {
    std::string s(n, '\0');
    RAND_bytes(reinterpret_cast<unsigned char*>(s.data()), int(n));
    return s;
}

std::string hmac_sha256_hex(const std::string& key, const std::string& data) {
    unsigned char md[EVP_MAX_MD_SIZE];
    unsigned int len = 0;
    HMAC(EVP_sha256(), key.data(), int(key.size()), reinterpret_cast<const unsigned char*>(data.data()), data.size(), md,
         &len);
    return hex_encode(md, len);
}

bool verify_signature(const std::string& data, const std::string& sig_b64, const std::string& cert_pem) {
    auto sig = base64_decode(sig_b64);
    if (!sig) return false;
    auto cert = load_cert(cert_pem);
    if (!cert) return false;
    PkeyPtr key(X509_get_pubkey(cert.get()));
    if (!key) return false;
    MdCtxPtr ctx(EVP_MD_CTX_new());
    if (EVP_DigestVerifyInit(ctx.get(), nullptr, EVP_sha256(), nullptr, key.get()) != 1) return false;
    return EVP_DigestVerify(ctx.get(), reinterpret_cast<const unsigned char*>(sig->data()), sig->size(),
                            reinterpret_cast<const unsigned char*>(data.data()), data.size()) == 1;
}

bool verify_signature_pubkey(const std::string& data, const std::string& sig_b64,
                             const std::string& pubkey_or_cert_pem) {
    auto sig = base64_decode(sig_b64);
    if (!sig || sig->empty() || pubkey_or_cert_pem.empty()) return false;
    PkeyPtr key;
    {
        BioPtr bio(BIO_new_mem_buf(pubkey_or_cert_pem.data(), int(pubkey_or_cert_pem.size())));
        if (bio) key.reset(PEM_read_bio_PUBKEY(bio.get(), nullptr, nullptr, nullptr));
    }
    if (!key) {
        auto cert = load_cert(pubkey_or_cert_pem);
        if (cert) key.reset(X509_get_pubkey(cert.get()));
    }
    if (!key) return false;
    MdCtxPtr ctx(EVP_MD_CTX_new());
    if (!ctx || EVP_DigestVerifyInit(ctx.get(), nullptr, EVP_sha256(), nullptr, key.get()) != 1) return false;
    return EVP_DigestVerify(ctx.get(), reinterpret_cast<const unsigned char*>(sig->data()), sig->size(),
                            reinterpret_cast<const unsigned char*>(data.data()), data.size()) == 1;
}

std::optional<std::string> generate_key_and_csr_pem(const std::string& cn, std::string* key_pem_out, std::string* err) {
    PkeyPtr key(EVP_EC_gen("P-256"));
    if (!key) { if (err) *err = "keygen: " + openssl_err(); return std::nullopt; }
    BioPtr kb(BIO_new(BIO_s_mem()));
    if (!kb || PEM_write_bio_PrivateKey(kb.get(), key.get(), nullptr, nullptr, 0, nullptr, nullptr) != 1) {
        if (err) *err = "key pem: " + openssl_err();
        return std::nullopt;
    }
    char* kdata = nullptr;
    long klen = BIO_get_mem_data(kb.get(), &kdata);
    std::string kpem(kdata, size_t(klen));

    ReqPtr req(X509_REQ_new());
    if (!req) { if (err) *err = "csr alloc: " + openssl_err(); return std::nullopt; }
    X509_REQ_set_version(req.get(), 0);
    X509_NAME* name = X509_REQ_get_subject_name(req.get());
    const std::string safe_cn = cn.empty() ? "xephyguard-agent" : cn;
    if (X509_NAME_add_entry_by_txt(name, "O", MBSTRING_UTF8, reinterpret_cast<const unsigned char*>("XephyGuard Agent"), -1, -1, 0) != 1 ||
        X509_NAME_add_entry_by_txt(name, "CN", MBSTRING_UTF8, reinterpret_cast<const unsigned char*>(safe_cn.c_str()), -1, -1, 0) != 1) {
        if (err) *err = "csr subject: " + openssl_err();
        return std::nullopt;
    }
    if (X509_REQ_set_pubkey(req.get(), key.get()) != 1) {
        if (err) *err = "csr pubkey: " + openssl_err();
        return std::nullopt;
    }
    if (!X509_REQ_sign(req.get(), key.get(), EVP_sha256())) { if (err) *err = "csr sign: " + openssl_err(); return std::nullopt; }
    BioPtr out(BIO_new(BIO_s_mem()));
    if (!out || PEM_write_bio_X509_REQ(out.get(), req.get()) != 1) {
        if (err) *err = "csr pem: " + openssl_err();
        return std::nullopt;
    }
    char* d = nullptr;
    long n = BIO_get_mem_data(out.get(), &d);
    if (key_pem_out) *key_pem_out = std::move(kpem);
    return std::string(d, size_t(n));
}

std::optional<std::string> generate_key_and_csr(const std::string& key_path, const std::string& cn, std::string* err) {
    std::string kpem;
    auto csr = generate_key_and_csr_pem(cn, &kpem, err);
    if (!csr) return std::nullopt;
    // Write the key with restrictive permissions from the start.
#ifndef _WIN32
    int fd = ::open(key_path.c_str(), O_WRONLY | O_CREAT | O_TRUNC, 0600);
    if (fd < 0 || ::write(fd, kpem.data(), kpem.size()) != ssize_t(kpem.size())) {
        if (fd >= 0) ::close(fd);
        if (err) *err = "cannot write key file " + key_path;
        return std::nullopt;
    }
    ::fchmod(fd, 0600);
    ::close(fd);
#else
    if (!write_file_atomic(key_path, kpem, FileMode::secret)) { if (err) *err = "cannot write key file"; return std::nullopt; }
#endif
    return csr;
}

std::optional<std::string> cert_fingerprint(const std::string& pem) {
    auto cert = load_cert(pem);
    if (!cert) return std::nullopt;
    unsigned char md[EVP_MAX_MD_SIZE];
    unsigned int len = 0;
    if (X509_digest(cert.get(), EVP_sha256(), md, &len) != 1) return std::nullopt;
    return hex_encode(md, len);
}

std::optional<long> cert_seconds_left(const std::string& pem) {
    auto cert = load_cert(pem);
    if (!cert) return std::nullopt;
    int days = 0, secs = 0;
    if (ASN1_TIME_diff(&days, &secs, nullptr, X509_get0_notAfter(cert.get())) != 1) return std::nullopt;
    return long(days) * 86400L + secs;
}

bool cert_is_ca(const std::string& pem) {
    auto cert = load_cert(pem);
    return cert && X509_check_ca(cert.get()) == 1;   // 1 = basicConstraints CA:TRUE
}

}  // namespace xg::crypto
