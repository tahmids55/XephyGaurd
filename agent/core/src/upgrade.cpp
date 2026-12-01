#include "xg/upgrade.hpp"

#include <charconv>
#include <string_view>

#include "xg/crypto.hpp"
#include "xg/event.hpp"
#include "xg/json_read.hpp"
#include "xg/types.hpp"
#include "xg/util.hpp"

namespace xg {

namespace {
bool parse_u32_segment(std::string_view sv, int& out) {
    if (sv.empty() || sv.size() > 9) return false;
    for (char c : sv)
        if (c < '0' || c > '9') return false;
    int v = 0;
    auto [p, ec] = std::from_chars(sv.data(), sv.data() + sv.size(), v, 10);
    if (ec != std::errc{} || p != sv.data() + sv.size() || v < 0) return false;
    out = v;
    return true;
}

bool is_lower_sha256_hex(std::string_view s) {
    if (s.size() != 64) return false;
    for (char c : s) {
        const bool ok = (c >= '0' && c <= '9') || (c >= 'a' && c <= 'f');
        if (!ok) return false;
    }
    return true;
}

bool is_lower_alnum(std::string_view s) {
    if (s.empty() || s.size() > 16) return false;
    for (char c : s) {
        const bool ok = (c >= '0' && c <= '9') || (c >= 'a' && c <= 'z');
        if (!ok) return false;
    }
    return true;
}
}  // namespace

std::optional<Semver> parse_semver(const std::string& s) {
    const size_t d1 = s.find('.');
    if (d1 == std::string::npos) return std::nullopt;
    const size_t d2 = s.find('.', d1 + 1);
    if (d2 == std::string::npos) return std::nullopt;
    if (s.find('.', d2 + 1) != std::string::npos) return std::nullopt;
    Semver out;
    if (!parse_u32_segment(std::string_view(s).substr(0, d1), out.major)) return std::nullopt;
    if (!parse_u32_segment(std::string_view(s).substr(d1 + 1, d2 - d1 - 1), out.minor)) return std::nullopt;
    if (!parse_u32_segment(std::string_view(s).substr(d2 + 1), out.patch)) return std::nullopt;
    return out;
}

std::optional<int> compare_semver(const std::string& a, const std::string& b) {
    auto pa = parse_semver(a);
    auto pb = parse_semver(b);
    if (!pa || !pb) return std::nullopt;
    if (*pa < *pb) return -1;
    if (*pa > *pb) return 1;
    return 0;
}

bool is_valid_release_filename(const std::string& file, bool for_windows) {
    if (for_windows) {
        constexpr std::string_view kPrefix = "XephyGuard-Setup-";
        constexpr std::string_view kSuffix = ".exe";
        if (file.size() <= kPrefix.size() + kSuffix.size()) return false;
        if (!file.starts_with(kPrefix) || !file.ends_with(kSuffix)) return false;
        const std::string ver = file.substr(kPrefix.size(), file.size() - kPrefix.size() - kSuffix.size());
        return parse_semver(ver).has_value();
    }
    constexpr std::string_view kPrefix = "xephyguard-agent_";
    constexpr std::string_view kSuffix = ".deb";
    if (file.size() <= kPrefix.size() + kSuffix.size()) return false;
    if (!file.starts_with(kPrefix) || !file.ends_with(kSuffix)) return false;
    const std::string mid = file.substr(kPrefix.size(), file.size() - kPrefix.size() - kSuffix.size());
    const size_t sep = mid.find('_');
    if (sep == std::string::npos || mid.find('_', sep + 1) != std::string::npos) return false;
    return parse_semver(mid.substr(0, sep)).has_value() && is_lower_alnum(std::string_view(mid).substr(sep + 1));
}

std::string default_release_public_key_pem() {
#ifdef XG_RELEASE_PUBLIC_KEY_PEM
    return std::string(XG_RELEASE_PUBLIC_KEY_PEM);
#else
    return {};
#endif
}

std::string load_release_public_key_pem(const Config& cfg) {
    if (!cfg.release_public_key_file.empty()) {
        bool ok = false;
        const std::string pem = read_file(cfg.release_public_key_file, &ok);
        if (ok && !trim(pem).empty()) return pem;
    }
    return default_release_public_key_pem();
}

bool verify_upgrade_request(const UpgradeRequest& req, const std::string& current_version,
                            const std::string& pubkey_pem, bool for_windows, std::string& reason_out,
                            uint64_t* expected_size_out) {
    reason_out.clear();
    if (expected_size_out) *expected_size_out = 0;

    if (trim(pubkey_pem).empty()) {
        reason_out = "no_signing_key";
        return false;
    }

    if (!parse_semver(req.version) || !is_valid_release_filename(req.file, for_windows) ||
        !is_lower_sha256_hex(req.sha256) || req.manifest.empty() || req.manifest.size() > kMaxUpgradeManifestBytes ||
        req.manifest_sig.empty() || req.manifest_sig.size() > kMaxUpgradeSigBytes) {
        reason_out = "invalid_args";
        return false;
    }

    auto cmp = compare_semver(req.version, current_version);
    if (!cmp || *cmp <= 0) {
        reason_out = "downgrade_rejected";
        return false;
    }

    if (!crypto::verify_signature_pubkey(req.manifest, req.manifest_sig, pubkey_pem)) {
        reason_out = "bad_signature";
        return false;
    }

    const json m = json::parse(req.manifest, nullptr, false);
    if (m.is_discarded() || !m.is_object()) {
        reason_out = "manifest_mismatch";
        return false;
    }
    if (jr::str(m, "version") != req.version) {
        reason_out = "manifest_mismatch";
        return false;
    }
    auto files_it = m.find("files");
    if (files_it == m.end() || !files_it->is_object()) {
        reason_out = "manifest_mismatch";
        return false;
    }
    auto entry_it = files_it->find(req.file);
    if (entry_it == files_it->end() || !entry_it->is_object()) {
        reason_out = "manifest_mismatch";
        return false;
    }
    const json& entry = *entry_it;
    if (jr::str(entry, "sha256") != req.sha256) {
        reason_out = "manifest_mismatch";
        return false;
    }
    const std::string plat = to_lower(jr::str(entry, "platform"));
    const std::string want_plat = for_windows ? "windows" : "linux";
    if (!plat.empty() && plat != want_plat) {
        reason_out = "manifest_mismatch";
        return false;
    }
    if (auto sz_it = entry.find("size"); sz_it != entry.end()) {
        if (!sz_it->is_number_integer()) {
            reason_out = "manifest_mismatch";
            return false;
        }
        const int64_t sz = sz_it->get<int64_t>();
        if (sz <= 0 || uint64_t(sz) > kMaxUpgradeBytes) {
            reason_out = "manifest_mismatch";
            return false;
        }
        if (expected_size_out) *expected_size_out = uint64_t(sz);
    }
    return true;
}

}  // namespace xg
