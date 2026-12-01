#pragma once
#include <cstddef>
#include <cstdint>
#include <optional>
#include <string>

#include "xg/config.hpp"

namespace xg {

inline constexpr size_t kMaxUpgradeBytes = 64ULL * 1024ULL * 1024ULL;  // 64 MiB download cap
inline constexpr size_t kMaxUpgradeManifestBytes = 16384;
inline constexpr size_t kMaxUpgradeSigBytes = 512;

struct UpgradeRequest {
    std::string command_id;
    std::string version;
    std::string file;
    std::string sha256;
    std::string manifest;
    std::string manifest_sig;
};

struct Semver {
    int major = 0;
    int minor = 0;
    int patch = 0;
    auto operator<=>(const Semver&) const = default;
};

/// Parses a strict `X.Y.Z` semver string (unsigned ASCII digits only).
std::optional<Semver> parse_semver(const std::string& s);

/// Compares two strict semver strings: returns -1, 0, or 1; nullopt if either is invalid.
std::optional<int> compare_semver(const std::string& a, const std::string& b);

/// Strict installer filename allowlist (docs/PROTOCOL.md):
/// - Windows: `^XephyGuard-Setup-[0-9]+\.[0-9]+\.[0-9]+\.exe$`
/// - Linux:   `^xephyguard-agent_[0-9]+\.[0-9]+\.[0-9]+_[a-z0-9]+\.deb$`
bool is_valid_release_filename(const std::string& file, bool for_windows);

/// Compile-time pinned offline release-signing public key PEM (empty unless configured at build time).
std::string default_release_public_key_pem();

/// Loads the release-signing public key PEM: checks root/SYSTEM-owned `cfg.release_public_key_file`
/// if configured, otherwise returns `default_release_public_key_pem()`.
std::string load_release_public_key_pem(const Config& cfg);

/// Verifies all upgrade preconditions before downloading any bytes:
/// - pinned signing key present (`no_signing_key`)
/// - valid semver, OS-matching filename allowlist, 64-hex sha256, bounded manifest/sig (`invalid_args`)
/// - target version strictly greater than `current_version` (`downgrade_rejected`)
/// - ECDSA/RSA SHA-256 signature verifies over exact `req.manifest` bytes (`bad_signature`)
/// - manifest JSON matches `req.version`, `req.file`, `req.sha256`, platform, and size cap (`manifest_mismatch`)
bool verify_upgrade_request(const UpgradeRequest& req, const std::string& current_version,
                            const std::string& pubkey_pem, bool for_windows, std::string& reason_out,
                            uint64_t* expected_size_out = nullptr);

}  // namespace xg
