#include <cstdlib>
#include <filesystem>
#include <string>
#include <vector>

#include "xg/config.hpp"
#include "xg/interfaces.hpp"

#ifdef _WIN32
#ifndef WIN32_LEAN_AND_MEAN
#define WIN32_LEAN_AND_MEAN
#endif
#include <windows.h>
#endif

namespace xg {

std::string resolve_windows_helper_path(const std::string& self_exe, const std::string& config_dir,
                                        const std::string& program_files) {
    namespace fs = std::filesystem;
    std::error_code ec;
    std::string sibling;
    if (!self_exe.empty()) {
        const fs::path parent = fs::path(self_exe).parent_path();
        if (!parent.empty()) {
            sibling = (parent / "xephyguard-helper.exe").string();
            if (fs::exists(sibling, ec) && !ec) return sibling;
        }
    }
    if (!config_dir.empty()) {
        const std::string next_to_config = (fs::path(config_dir) / "xephyguard-helper.exe").string();
        if (fs::exists(next_to_config, ec) && !ec) return next_to_config;
    }
    const std::string prog_files_path =
        (fs::path(program_files.empty() ? "C:\\Program Files" : program_files) / "XephyGuard" / "xephyguard-helper.exe")
            .string();
    if (fs::exists(prog_files_path, ec) && !ec) return prog_files_path;
    return !sibling.empty() ? sibling : prog_files_path;
}

#ifdef _WIN32
static std::string env_or_win(const char* name, const std::string& fallback) {
    const char* p = std::getenv(name);
    return (p && *p) ? std::string(p) : fallback;
}
static std::string env_wide_utf8(const wchar_t* name) {
    const DWORD need = GetEnvironmentVariableW(name, nullptr, 0);
    if (need <= 1) return {};
    std::wstring w(need, L'\0');
    const DWORD got = GetEnvironmentVariableW(name, w.data(), need);
    if (got == 0 || got >= need) return {};
    w.resize(got);
    const int bytes = WideCharToMultiByte(CP_UTF8, 0, w.data(), int(w.size()), nullptr, 0, nullptr, nullptr);
    if (bytes <= 0) return {};
    std::string out(size_t(bytes), '\0');
    WideCharToMultiByte(CP_UTF8, 0, w.data(), int(w.size()), out.data(), bytes, nullptr, nullptr);
    return out;
}
static std::string self_exe_win() {
    std::vector<wchar_t> buf(512, L'\0');
    while (buf.size() <= 32768) {
        const DWORD n = GetModuleFileNameW(nullptr, buf.data(), DWORD(buf.size()));
        if (n == 0) return {};
        if (n < buf.size() - 1) {
            const int need = WideCharToMultiByte(CP_UTF8, 0, buf.data(), int(n), nullptr, 0, nullptr, nullptr);
            if (need <= 0) return {};
            std::string out(size_t(need), '\0');
            WideCharToMultiByte(CP_UTF8, 0, buf.data(), int(n), out.data(), need, nullptr, nullptr);
            return out;
        }
        buf.resize(buf.size() * 2, L'\0');
    }
    return {};
}
static std::string program_data() { return env_or_win("ProgramData", "C:\\ProgramData"); }
std::string default_config_dir() { return env_or_win("XG_CONFIG_DIR", program_data() + "\\XephyGuard"); }
std::string default_data_dir() { return env_or_win("XG_DATA_DIR", program_data() + "\\XephyGuard\\data"); }
std::string default_log_dir() { return env_or_win("XG_LOG_DIR", program_data() + "\\XephyGuard\\logs"); }
std::string default_ipc_endpoint() { return env_or_win("XG_IPC_ENDPOINT", "\\\\.\\pipe\\XephyGuardHelper"); }
std::string default_config_path() { return default_config_dir() + "\\agent.toml"; }
std::string default_helper_log_path() {
    if (auto ov = env_wide_utf8(L"XG_HELPER_LOG"); !ov.empty()) return ov;
    std::string base = env_wide_utf8(L"LOCALAPPDATA");
    if (base.empty()) {
        if (auto prof = env_wide_utf8(L"USERPROFILE"); !prof.empty()) base = prof + "\\AppData\\Local";
    }
    if (base.empty()) base = env_wide_utf8(L"TEMP");
    if (base.empty()) return {};
    return (std::filesystem::path(base) / "XephyGuard" / "helper.log").string();
}
std::string default_helper_path() {
    return resolve_windows_helper_path(self_exe_win(), default_config_dir(),
                                       env_or_win("ProgramFiles", "C:\\Program Files"));
}
#else
static std::string env_or_unix(const char* name, const std::string& fallback) {
    const char* p = std::getenv(name);
    return (p && *p) ? std::string(p) : fallback;
}
std::string default_config_dir() { return env_or_unix("XG_CONFIG_DIR", "/etc/xephyguard"); }
std::string default_data_dir() { return env_or_unix("XG_STATE_DIR", "/var/lib/xephyguard"); }
std::string default_log_dir() { return env_or_unix("XG_LOG_DIR", "/var/log/xephyguard"); }
std::string default_ipc_endpoint() { return env_or_unix("XG_IPC_ENDPOINT", "/run/xephyguard/helper.sock"); }
std::string default_config_path() { return default_config_dir() + "/agent.toml"; }
std::string default_helper_log_path() { return env_or_unix("XG_HELPER_LOG", ""); }
std::string default_helper_path() { return "/usr/lib/xephyguard/xephyguard-helper"; }
#endif

}  // namespace xg
