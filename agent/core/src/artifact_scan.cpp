#include "xg/artifact_scan.hpp"

#include <algorithm>
#include <cctype>
#include <filesystem>
#include <set>

#ifdef _WIN32
#ifndef WIN32_LEAN_AND_MEAN
#define WIN32_LEAN_AND_MEAN
#endif
#include <windows.h>
#endif

#include "xg/util.hpp"

namespace xg {

namespace fs = std::filesystem;

namespace {

bool is_symlink_or_junction(const fs::path& p) {
    std::error_code ec;
    const auto st = fs::symlink_status(p, ec);
    if (!ec && st.type() == fs::file_type::symlink) return true;
#ifdef _WIN32
    const DWORD attrs = ::GetFileAttributesW(p.c_str());
    if (attrs != INVALID_FILE_ATTRIBUTES && (attrs & FILE_ATTRIBUTE_REPARSE_POINT) != 0) return true;
#endif
    return false;
}

std::string canonical_dedup_key(const fs::path& raw) {
    std::error_code ec;
    fs::path p = fs::weakly_canonical(raw, ec);
    if (ec || p.empty()) p = raw.lexically_normal();
    else p = p.lexically_normal();
    std::string s = p.make_preferred().string();
    while (s.size() > 1 && (s.back() == '/' || s.back() == '\\')) {
#ifdef _WIN32
        if (s.size() == 3 && s[1] == ':') break;  // preserve drive root "X:\"
#endif
        s.pop_back();
    }
#ifdef _WIN32
    s = to_lower(s);
#endif
    return s;
}

bool default_is_removable_drive(const std::string& p) {
#ifdef _WIN32
    if (!is_windows_drive_root(p)) return false;
    wchar_t root[4] = {static_cast<wchar_t>(std::toupper(static_cast<unsigned char>(p[0]))), L':', L'\\', L'\0'};
    return ::GetDriveTypeW(root) == DRIVE_REMOVABLE;
#else
    (void)p;
    return false;
#endif
}

}  // namespace

bool is_windows_drive_root(std::string_view p) {
    if (p.size() < 2) return false;
    if (!std::isalpha(static_cast<unsigned char>(p[0])) || p[1] != ':') return false;
    for (size_t i = 2; i < p.size(); ++i) {
        if (p[i] != '\\' && p[i] != '/') return false;
    }
    return true;
}

ArtifactScanResult scan_artifacts(const RuleEngine& rules, const std::vector<std::string>& homes,
                                  const std::atomic<bool>& stop, DriveRemovableFn is_removable_drive) {
    ArtifactScanResult res;
    const auto spec = rules.artifact_scan();
    const auto arules = rules.artifact_rules();
    std::set<std::string> seen;

    // 1. Known model stores (cheap, exact).
    for (const auto& home : homes)
        for (const auto& r : arules)
            for (const auto& d : r.dirs) {
                const auto p_raw = expand_path(d, home);
                if (p_raw.find('%') != std::string::npos) continue;  // unexpanded Windows var on Linux
                const fs::path path = fs::path(p_raw).lexically_normal().make_preferred();
                if (is_symlink_or_junction(path)) continue;
                std::error_code ec;
                if (!fs::is_directory(path, ec)) continue;
                if (!seen.insert(canonical_dedup_key(path)).second) continue;
                // Same budget as the root walk: a user-made huge tree in ~/.ollama cannot pin the worker (I-AGENT-29).
                uint64_t total = 0, visited = 0;
                for (auto it = fs::recursive_directory_iterator(path, fs::directory_options::skip_permission_denied, ec);
                     it != fs::recursive_directory_iterator() && !stop; it.increment(ec)) {
                    if (ec) break;
                    if (++visited > spec.max_files) {
                        res.truncated = true;
                        break;
                    }
                    ++res.files_visited;
                    if (is_symlink_or_junction(it->path())) {
                        it.disable_recursion_pending();
                        continue;
                    }
                    std::error_code entry_ec;
                    if (it->is_directory(entry_ec)) {
                        if (it.depth() >= spec.max_depth) it.disable_recursion_pending();
                    } else if (it->is_regular_file(entry_ec)) {
                        const auto sz = it->file_size(entry_ec);
                        if (!entry_ec) total += sz;
                    }
                }
                res.found.push_back(ArtifactInfo{path.string(), total, r.id});
            }

    // 2. Bounded walk of the scan roots for weight files, prioritizing external/removable mounts
    // (/media, /run/media, /mnt, and removable Windows drive roots) before home trees and giving
    // each root its own file budget.
    const DriveRemovableFn removable =
        is_removable_drive ? std::move(is_removable_drive) : DriveRemovableFn(default_is_removable_drive);
    auto is_priority_mount = [](const std::string& p) {
        return p == "/media" || p.rfind("/media/", 0) == 0 || p == "/run/media" || p.rfind("/run/media/", 0) == 0 ||
               p == "/mnt" || p.rfind("/mnt/", 0) == 0 || is_windows_drive_root(p);
    };
    std::vector<std::string> ordered_roots;
    std::set<std::string> uniq_roots;
    auto push_root = [&](const std::string& p) {
        if (p.empty()) return;
        const fs::path path = fs::path(p).lexically_normal().make_preferred();
        if (uniq_roots.insert(canonical_dedup_key(path)).second) ordered_roots.push_back(path.string());
    };
    for (const auto& r : spec.roots) {
        if (r.rfind("~", 0) == 0 || r.find("%USERPROFILE%") != std::string::npos) {
            for (const auto& h : homes) push_root(expand_path(r, h));
        } else if (r.find('%') == std::string::npos) {
            if (is_windows_drive_root(r)) {
                if (!removable(r)) continue;  // skip fixed/network/CD-ROM partitions (BUG-35)
                std::string drive(1, static_cast<char>(std::toupper(static_cast<unsigned char>(r[0]))));
                drive += ":\\";
                push_root(drive);
            } else {
                push_root(r);
            }
        }
    }
    std::stable_partition(ordered_roots.begin(), ordered_roots.end(), is_priority_mount);

    for (const auto& root : ordered_roots) {
        std::error_code ec;
        if (!fs::is_directory(root, ec)) continue;
        uint64_t root_visited = 0;
        auto it = fs::recursive_directory_iterator(root, fs::directory_options::skip_permission_denied, ec);
        for (; it != fs::recursive_directory_iterator() && !stop; it.increment(ec)) {
            if (ec) { ec.clear(); continue; }
            if (++root_visited > spec.max_files) { res.truncated = true; break; }
            ++res.files_visited;
            const auto& e = *it;
            if (is_symlink_or_junction(e.path())) {
                it.disable_recursion_pending();
                continue;
            }
            const auto name = e.path().filename().string();
            std::error_code entry_ec;
            if (e.is_directory(entry_ec)) {
                const auto lname = to_lower(name);
                bool skip = it.depth() >= spec.max_depth || e.is_symlink(entry_ec) ||
                            lname == "appdata" || lname == "application data" || lname == "local settings" ||
                            lname == "$recycle.bin" || lname == "system volume information" || lname == "windows" ||
                            lname == "program files" || lname == "program files (x86)" || lname == "programdata" ||
                            lname == "node_modules" || lname == ".git" || lname == ".venv" || lname == "venv" ||
                            lname == "__pycache__" || lname == ".cache" || lname == ".local" || lname == ".vscode" ||
                            lname == ".antigravity" || lname == ".cargo" || lname == ".rustup" || lname == "snap";
                if (!skip) {
                    const auto full = e.path().string();
                    for (const auto& s : spec.skip_dirs) {
                        if (to_lower(s) == lname || iends_with(full, s)) {
                            skip = true;
                            break;
                        }
                    }
                }
                if (skip) it.disable_recursion_pending();
                continue;
            }
            if (!e.is_regular_file(entry_ec)) continue;
            const auto size = e.file_size(entry_ec);
            if (entry_ec) continue;
            if (auto hit = rules.match_artifact_file(name, size)) {
                const auto p = e.path().string();
                if (seen.insert(canonical_dedup_key(e.path())).second)
                    res.found.push_back(ArtifactInfo{p, size, hit->rule_id});
            }
        }
    }
    return res;
}

}  // namespace xg
