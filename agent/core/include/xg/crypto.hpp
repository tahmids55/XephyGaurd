#pragma once
#include <cstddef>
#include <memory>
#include <optional>
#include <string>
#include <vector>

namespace xg::crypto {

std::string sha256_hex(const std::string& data);
std::optional<std::string> sha256_file_hex(const std::string& path);

/// Incremental SHA-256 hasher for streaming large downloads without buffering in RAM.
class Sha256Hasher {
public:
    Sha256Hasher();
    ~Sha256Hasher();
    Sha256Hasher(const Sha256Hasher&) = delete;
    Sha256Hasher& operator=(const Sha256Hasher&) = delete;
    bool update(const void* data, size_t len);
    std::string finish_hex();

private:
    struct Impl;
    std::unique_ptr<Impl> impl_;
};

std::string sha1_raw(const std::string& data);
std::string base64_encode(const std::string& data);
std::optional<std::string> base64_decode(const std::string& b64);
std::string random_bytes(size_t n);
std::string hmac_sha256_hex(const std::string& key, const std::string& data);

/// Verifies `sig_b64` (RSA/ECDSA over SHA-256) of `data` with the public key in the PEM certificate.
bool verify_signature(const std::string& data, const std::string& sig_b64, const std::string& cert_pem);
/// Verifies `sig_b64` (ECDSA/RSA over SHA-256) of `data` using either a PEM SPKI public key
/// (`-----BEGIN PUBLIC KEY-----`) or a PEM X.509 certificate (`-----BEGIN CERTIFICATE-----`).
bool verify_signature_pubkey(const std::string& data, const std::string& sig_b64, const std::string& pubkey_or_cert_pem);

/// Generates an EC P-256 private key PEM and CSR PEM in memory (UTF-8 CN, checked OpenSSL calls, BUG-43).
std::optional<std::string> generate_key_and_csr_pem(const std::string& common_name, std::string* key_pem_out,
                                                    std::string* err = nullptr);
/// Generates an EC P-256 private key (PEM, written with 0600 permissions) and returns a CSR PEM.
std::optional<std::string> generate_key_and_csr(const std::string& key_path, const std::string& common_name,
                                                std::string* err = nullptr);
/// SHA-256 fingerprint (hex, lowercase) of the DER encoding of the first certificate in `pem`.
std::optional<std::string> cert_fingerprint(const std::string& pem);
/// Seconds until notAfter of the certificate, or nullopt.
std::optional<long> cert_seconds_left(const std::string& pem);
/// True if the first certificate in `pem` parses and is a CA (basicConstraints CA:TRUE).
bool cert_is_ca(const std::string& pem);

}  // namespace xg::crypto
