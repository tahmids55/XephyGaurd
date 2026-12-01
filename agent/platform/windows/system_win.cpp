// System info, GPU (NVML), SCM service host and helper launcher for Windows.
#include <winsock2.h>
#include <iphlpapi.h>
#include <psapi.h>
#include <userenv.h>
#include <wtsapi32.h>

#include <algorithm>
#include <atomic>
#include <cstdlib>
#include <map>
#include <mutex>

#include "win_common.hpp"
#include "xg/log.hpp"
#include "xg/util.hpp"

namespace xg::win {
namespace {

std::string token_profile_dir(HANDLE tok) {
    if (!tok) return {};
    DWORD chars = 0;
    GetUserProfileDirectoryW(tok, nullptr, &chars);
    if (chars <= 1) return {};
    std::wstring dir(chars, L'\0');
    if (!GetUserProfileDirectoryW(tok, dir.data(), &chars)) return {};
    const size_t nul = dir.find(L'\0');
    if (nul != std::wstring::npos) dir.resize(nul);
    return to_utf8(dir);
}

std::string session_home_dir(DWORD session_id, const std::string& user) {
    HANDLE tok = nullptr;
    if (WTSQueryUserToken(session_id, &tok) && tok) {
        std::string dir = token_profile_dir(tok);
        CloseHandle(tok);
        if (!dir.empty()) return dir;
    }
    DWORD my_sid = 0;
    if (ProcessIdToSessionId(GetCurrentProcessId(), &my_sid) && my_sid == session_id &&
        OpenProcessToken(GetCurrentProcess(), TOKEN_QUERY, &tok) && tok) {
        std::string dir = token_profile_dir(tok);
        CloseHandle(tok);
        if (!dir.empty()) return dir;
    }
    return profiles_dir() + "\\" + user;
}

// ---------------------------------------------------------------------------------- system info
class SystemInfo final : public ISystemInfo {
public:
    explicit SystemInfo(HKEY policy_root = HKEY_LOCAL_MACHINE, std::wstring key_prefix = {},
                        bool cleanup_on_destroy = true)
        : policy_root_(policy_root),
          key_prefix_(std::move(key_prefix)),
          cleanup_on_destroy_(cleanup_on_destroy) {
        load_managed_state();
    }
    json fallback_screen_caps(const std::vector<UserSession>&, bool screen_enabled) override {
        return {{"session_type", "win"}, {"snapshot", screen_enabled}, {"live", screen_enabled},
                {"delta_tiles", screen_enabled}, {"monitors", 1}, {"secure_desktop", true}};
    }
    std::string hostname() override {
        wchar_t buf[256];
        DWORD n = 256;
        return GetComputerNameExW(ComputerNameDnsHostname, buf, &n) ? to_utf8(buf) : "";
    }
    std::string os_name() override { return "Windows"; }
    std::string os_version() override {
        using RtlGetVersionFn = LONG(WINAPI*)(OSVERSIONINFOW*);
        auto fn = reinterpret_cast<RtlGetVersionFn>(
            reinterpret_cast<void*>(GetProcAddress(GetModuleHandleW(L"ntdll.dll"), "RtlGetVersion")));
        OSVERSIONINFOW v{};
        v.dwOSVersionInfoSize = sizeof v;
        if (fn && fn(&v) == 0)
            return std::to_string(v.dwMajorVersion) + "." + std::to_string(v.dwMinorVersion) + "." +
                   std::to_string(v.dwBuildNumber);
        return "unknown";
    }
    std::vector<std::string> mac_addresses() override {
        std::vector<std::string> out;
        ULONG len = 16 * 1024;
        std::vector<BYTE> buf;
        ULONG rc = ERROR_BUFFER_OVERFLOW;
        // Retry on ERROR_BUFFER_OVERFLOW: hosts with Hyper-V/WSL/VPN/Bluetooth adapters exceed 16 KB (BUG-27).
        for (int attempt = 0; attempt < 4 && rc == ERROR_BUFFER_OVERFLOW; ++attempt) {
            buf.resize(len);
            rc = GetAdaptersAddresses(AF_UNSPEC, 0, nullptr, reinterpret_cast<IP_ADAPTER_ADDRESSES*>(buf.data()), &len);
        }
        if (rc != NO_ERROR || buf.empty()) return out;
        auto* aa = reinterpret_cast<IP_ADAPTER_ADDRESSES*>(buf.data());
        for (auto* a = aa; a; a = a->Next) {
            if (a->IfType != IF_TYPE_ETHERNET_CSMACD && a->IfType != IF_TYPE_IEEE80211) continue;
            if (a->PhysicalAddressLength != 6) continue;
            char m[18];
            snprintf(m, sizeof m, "%02x:%02x:%02x:%02x:%02x:%02x", a->PhysicalAddress[0], a->PhysicalAddress[1],
                     a->PhysicalAddress[2], a->PhysicalAddress[3], a->PhysicalAddress[4], a->PhysicalAddress[5]);
            out.emplace_back(m);
        }
        std::sort(out.begin(), out.end());
        return out;
    }
    std::vector<UserSession> sessions() override {
        std::vector<UserSession> out;
        WTS_SESSION_INFOW* s = nullptr;
        DWORD n = 0;
        if (!WTSEnumerateSessionsW(WTS_CURRENT_SERVER_HANDLE, 0, 1, &s, &n)) return out;
        const DWORD console = WTSGetActiveConsoleSessionId();
        for (DWORD i = 0; i < n; ++i) {
            if (s[i].SessionId == 0) continue;
            if (s[i].State != WTSActive && s[i].State != WTSDisconnected) continue;
            LPWSTR name = nullptr;
            DWORD bytes = 0;
            std::string user;
            if (WTSQuerySessionInformationW(WTS_CURRENT_SERVER_HANDLE, s[i].SessionId, WTSUserName, &name, &bytes) && name) {
                user = to_utf8(name);
                WTSFreeMemory(name);
            }
            if (user.empty()) continue;
            UserSession us;
            us.user = user;
            us.uid = s[i].SessionId;
            us.home = session_home_dir(s[i].SessionId, user);
            us.session_type = s[i].SessionId == console ? "console" : "rdp";
            us.display = to_utf8(s[i].pWinStationName ? s[i].pWinStationName : L"");
            us.active = s[i].State == WTSActive;
            out.push_back(std::move(us));
        }
        WTSFreeMemory(s);
        return out;
    }
    void set_lab_dns(const std::string& dns_ip) override {
        // Option A (BUG-27): intentional no-op on Windows so per-NIC static DNS overrides never break
        // AD/campus DNS; Windows gateway deployments rely on proxy_only or router/DHCP DNS.
        if (dns_ip.empty() || dns_ip == last_lab_dns_logged_) return;
        last_lab_dns_logged_ = dns_ip;
        log::info("dns: gateway mode requested lab DNS {}, which is a no-op on Windows (use proxy_only or router/DHCP DNS)",
                  dns_ip);
    }
    int64_t uptime_s() override { return int64_t(GetTickCount64() / 1000); }
    std::string self_exe_path() override {
        wchar_t buf[MAX_PATH * 2];
        DWORD n = GetModuleFileNameW(nullptr, buf, DWORD(std::size(buf)));
        return to_utf8(std::wstring(buf, n));
    }
    SelfUsage self_usage() override {
        SelfUsage u;
        PROCESS_MEMORY_COUNTERS pmc{};
        if (GetProcessMemoryInfo(GetCurrentProcess(), &pmc, sizeof pmc)) u.rss_bytes = pmc.WorkingSetSize;
        FILETIME c, e, k, us;
        if (GetProcessTimes(GetCurrentProcess(), &c, &e, &k, &us)) {
            auto ft = [](FILETIME f) { return (uint64_t(f.dwHighDateTime) << 32) | f.dwLowDateTime; };
            u.cpu_time_ms = (ft(k) + ft(us)) / 10000;
        }
        return u;
    }
    ~SystemInfo() override {
        if (!cleanup_on_destroy_) return;
        if (ai_overview_suppressed_) {
            set_browser_ai_overview_suppressed(false);
        }
        if (proxy_pac_active_) {
            set_browser_proxy_pac({});
        }
        if (!blocked_extensions_.empty()) {
            set_browser_extension_blocklist({});
        }
    }
    void set_exam_mode(bool active) override {
        const std::wstring sub = reg_path(L"SOFTWARE\\Microsoft\\Windows\\CurrentVersion\\Policies\\System");
        HKEY hk = nullptr;
        if (RegCreateKeyExW(policy_root_, sub.c_str(),
                            0, nullptr, 0, KEY_SET_VALUE, nullptr, &hk, nullptr) == ERROR_SUCCESS) {
            if (active) {
                DWORD one = 1;
                RegSetValueExW(hk, L"DisableTaskMgr", 0, REG_DWORD, reinterpret_cast<const BYTE*>(&one), sizeof(one));
            } else {
                RegDeleteValueW(hk, L"DisableTaskMgr");
            }
            RegCloseKey(hk);
        }
    }
    void set_browser_ai_overview_suppressed(bool active, const std::string& search_url = {}) override {
        ai_overview_suppressed_ = active;
        std::wstring custom_url = utf8_to_wide(search_url);
        const wchar_t* effective_url = custom_url.empty()
            ? L"https://www.google.com/search?q={searchTerms}&udm=14"
            : custom_url.c_str();

        for (const auto* key_path : kChromiumPolicyKeys) {
            set_chromium_search_policy(key_path, active, effective_url);
        }

        // Mozilla Firefox
        set_firefox_search_policy(active, effective_url);

        log::info("browser policy: ai overview suppression {}", active ? "enabled (&udm=14 enforced)" : "disabled");
    }

    void set_browser_proxy_pac(const std::string& pac_url) override {
        const bool active = !pac_url.empty();
        if (!active) {
            if (!proxy_pac_active_ && persisted_pac_url_.empty()) return;
            for (const auto* key_path : kChromiumPolicyKeys) {
                set_chromium_proxy_policy(key_path, false, L"");
            }
            set_firefox_proxy_policy(false, L"");
            proxy_pac_active_ = false;
            applied_pac_url_.clear();
            persisted_pac_url_.clear();
            persist_managed_pac({});
            log::info("browser policy: proxy PAC disabled");
            return;
        }
        if (proxy_pac_active_ && applied_pac_url_ == pac_url && persisted_pac_url_ == pac_url) return;
        // Persist before mutating browser keys so a mid-update crash is still reconciled on restart (BUG-14).
        persist_managed_pac(pac_url);
        persisted_pac_url_ = pac_url;
        const std::wstring wide_pac = utf8_to_wide(pac_url);
        for (const auto* key_path : kChromiumPolicyKeys) {
            set_chromium_proxy_policy(key_path, true, wide_pac.c_str());
        }
        set_firefox_proxy_policy(true, wide_pac.c_str());
        proxy_pac_active_ = true;
        applied_pac_url_ = pac_url;
        log::info("browser policy: proxy PAC enabled ({})", pac_url);
    }

    // Chromium list policy: HKLM\<browser key>\ExtensionInstallBlocklist with values "1".."N" (REG_SZ). Entries an
    // administrator added are kept; ids this agent ever managed (persisted under HKLM\SOFTWARE\XephyGuard\Managed
    // so crashes/reboots still reconcile them, BUG-14) are replaced (plan alternative F80).
    void set_browser_extension_blocklist(const std::vector<std::string>& ids) override {
        if (!ext_state_dirty_ && ids == blocked_extensions_) return;
        for (const auto& id : ids)
            if (std::find(managed_extensions_.begin(), managed_extensions_.end(), id) == managed_extensions_.end())
                managed_extensions_.push_back(id);
        if (!ids.empty()) persist_managed_extensions(managed_extensions_, ids);
        for (const auto* key_path : kChromiumPolicyKeys) {
            const std::wstring sub = reg_path(key_path) + L"\\ExtensionInstallBlocklist";
            HKEY hk = nullptr;
            const LONG rc = ids.empty()
                ? RegOpenKeyExW(policy_root_, sub.c_str(), 0, KEY_READ | KEY_SET_VALUE, &hk)
                : RegCreateKeyExW(policy_root_, sub.c_str(), 0, nullptr, 0, KEY_READ | KEY_SET_VALUE, nullptr, &hk,
                                  nullptr);
            if (rc != ERROR_SUCCESS) continue;
            std::vector<std::wstring> keep;
            std::vector<std::wstring> names;
            for (DWORD i = 0;; ++i) {
                wchar_t name[64];
                wchar_t data[256];
                DWORD name_len = 64, data_len = sizeof data, type = 0;
                if (RegEnumValueW(hk, i, name, &name_len, nullptr, &type, reinterpret_cast<BYTE*>(data), &data_len) !=
                    ERROR_SUCCESS)
                    break;
                names.emplace_back(name, name_len);
                if (type != REG_SZ) continue;
                std::wstring v(data, wcsnlen(data, data_len / sizeof(wchar_t)));
                const std::string v8 = to_utf8(v);
                if (std::find(managed_extensions_.begin(), managed_extensions_.end(), v8) == managed_extensions_.end())
                    keep.push_back(v);
            }
            for (const auto& n : names) RegDeleteValueW(hk, n.c_str());
            for (const auto& id : ids) keep.push_back(utf8_to_wide(id));
            for (size_t i = 0; i < keep.size(); ++i) set_reg_sz(hk, std::to_wstring(i + 1).c_str(), keep[i].c_str());
            RegCloseKey(hk);
            if (keep.empty()) delete_reg_key_if_empty(sub);
        }
        blocked_extensions_ = ids;
        managed_extensions_ = ids;
        ext_state_dirty_ = false;
        persist_managed_extensions(managed_extensions_, blocked_extensions_);
        log::info("browser policy: {} AI extension(s) blocked", blocked_extensions_.size());
    }

private:
    HKEY policy_root_ = HKEY_LOCAL_MACHINE;
    std::wstring key_prefix_;
    bool cleanup_on_destroy_ = true;
    bool ai_overview_suppressed_ = false;
    bool proxy_pac_active_ = false;
    std::string applied_pac_url_;
    std::string persisted_pac_url_;
    bool ext_state_dirty_ = false;
    std::vector<std::string> blocked_extensions_, managed_extensions_;

    static constexpr const wchar_t* kManagedKey = L"SOFTWARE\\XephyGuard\\Managed";
    static constexpr const wchar_t* kChromiumPolicyKeys[] = {
        L"SOFTWARE\\Policies\\Google\\Chrome",
        L"SOFTWARE\\Policies\\Microsoft\\Edge",
        L"SOFTWARE\\Policies\\BraveSoftware\\Brave",
        L"SOFTWARE\\Policies\\Opera Software\\Opera",
        L"SOFTWARE\\Policies\\Vivaldi",
    };

    std::wstring reg_path(const wchar_t* subkey) const { return key_prefix_ + subkey; }

    static std::wstring utf8_to_wide(const std::string& s) {
        if (s.empty()) return {};
        int n = MultiByteToWideChar(CP_UTF8, 0, s.c_str(), -1, nullptr, 0);
        if (n <= 1) return {};
        std::wstring out(size_t(n - 1), L'\0');
        MultiByteToWideChar(CP_UTF8, 0, s.c_str(), -1, out.data(), n);
        return out;
    }

    static void set_reg_dword(HKEY hk, const wchar_t* name, DWORD value) {
        RegSetValueExW(hk, name, 0, REG_DWORD, reinterpret_cast<const BYTE*>(&value), sizeof(value));
    }

    static void set_reg_sz(HKEY hk, const wchar_t* name, const wchar_t* value) {
        RegSetValueExW(hk, name, 0, REG_SZ, reinterpret_cast<const BYTE*>(value), DWORD((wcslen(value) + 1) * sizeof(wchar_t)));
    }

    static std::string read_reg_sz(HKEY hk, const wchar_t* name) {
        DWORD type = 0, bytes = 0;
        if (RegQueryValueExW(hk, name, nullptr, &type, nullptr, &bytes) != ERROR_SUCCESS) return {};
        if (type != REG_SZ || bytes == 0 || bytes > 4096) return {};
        std::wstring buf(bytes / sizeof(wchar_t) + 1, L'\0');
        DWORD buf_bytes = DWORD(buf.size() * sizeof(wchar_t));
        if (RegQueryValueExW(hk, name, nullptr, &type, reinterpret_cast<BYTE*>(buf.data()), &buf_bytes) !=
                ERROR_SUCCESS ||
            type != REG_SZ)
            return {};
        buf.resize(wcsnlen(buf.c_str(), buf_bytes / sizeof(wchar_t)));
        return to_utf8(buf);
    }

    static std::vector<std::string> read_reg_multi_sz(HKEY hk, const wchar_t* name) {
        std::vector<std::string> out;
        DWORD type = 0, bytes = 0;
        if (RegQueryValueExW(hk, name, nullptr, &type, nullptr, &bytes) != ERROR_SUCCESS) return out;
        if (type != REG_MULTI_SZ || bytes < sizeof(wchar_t) || bytes > 64 * 1024) return out;
        std::wstring buf(bytes / sizeof(wchar_t) + 2, L'\0');
        DWORD buf_bytes = DWORD(buf.size() * sizeof(wchar_t));
        if (RegQueryValueExW(hk, name, nullptr, &type, reinterpret_cast<BYTE*>(buf.data()), &buf_bytes) !=
                ERROR_SUCCESS ||
            type != REG_MULTI_SZ)
            return out;
        const size_t nchars = buf_bytes / sizeof(wchar_t);
        size_t i = 0;
        while (i < nchars && buf[i] != L'\0') {
            const size_t len = wcsnlen(&buf[i], nchars - i);
            std::string s = to_utf8(std::wstring(&buf[i], len));
            if (!s.empty() && std::find(out.begin(), out.end(), s) == out.end()) out.push_back(std::move(s));
            i += len + 1;
        }
        return out;
    }

    static void write_reg_multi_sz(HKEY hk, const wchar_t* name, const std::vector<std::string>& vals) {
        std::wstring buf;
        for (const auto& s : vals) {
            std::wstring w = utf8_to_wide(s);
            w.erase(std::remove(w.begin(), w.end(), L'\0'), w.end());
            if (w.empty()) continue;
            buf += w;
            buf.push_back(L'\0');
        }
        if (buf.empty()) {
            RegDeleteValueW(hk, name);
            return;
        }
        buf.push_back(L'\0');
        RegSetValueExW(hk, name, 0, REG_MULTI_SZ, reinterpret_cast<const BYTE*>(buf.data()),
                       DWORD(buf.size() * sizeof(wchar_t)));
    }

    void load_managed_state() {
        const std::wstring path = reg_path(kManagedKey);
        HKEY hk = nullptr;
        if (RegOpenKeyExW(policy_root_, path.c_str(), 0, KEY_QUERY_VALUE, &hk) != ERROR_SUCCESS) return;
        persisted_pac_url_ = read_reg_sz(hk, L"ProxyPacUrl");
        managed_extensions_ = read_reg_multi_sz(hk, L"ManagedExtensions");
        for (const auto& id : read_reg_multi_sz(hk, L"BlockedExtensions")) {
            if (std::find(managed_extensions_.begin(), managed_extensions_.end(), id) == managed_extensions_.end())
                managed_extensions_.push_back(id);
        }
        ext_state_dirty_ = !managed_extensions_.empty();
        RegCloseKey(hk);
    }

    void persist_managed_pac(const std::string& pac_url) {
        const std::wstring path = reg_path(kManagedKey);
        if (pac_url.empty()) {
            HKEY hk = nullptr;
            if (RegOpenKeyExW(policy_root_, path.c_str(), 0, KEY_SET_VALUE, &hk) == ERROR_SUCCESS) {
                RegDeleteValueW(hk, L"ProxyPacUrl");
                RegCloseKey(hk);
            }
            delete_reg_key_if_empty(path);
            return;
        }
        HKEY hk = nullptr;
        if (RegCreateKeyExW(policy_root_, path.c_str(), 0, nullptr, 0, KEY_SET_VALUE, nullptr, &hk, nullptr) ==
            ERROR_SUCCESS) {
            const std::wstring w = utf8_to_wide(pac_url);
            set_reg_sz(hk, L"ProxyPacUrl", w.c_str());
            RegCloseKey(hk);
        }
    }

    void persist_managed_extensions(const std::vector<std::string>& managed, const std::vector<std::string>& blocked) {
        const std::wstring path = reg_path(kManagedKey);
        if (managed.empty() && blocked.empty()) {
            HKEY hk = nullptr;
            if (RegOpenKeyExW(policy_root_, path.c_str(), 0, KEY_SET_VALUE, &hk) == ERROR_SUCCESS) {
                RegDeleteValueW(hk, L"ManagedExtensions");
                RegDeleteValueW(hk, L"BlockedExtensions");
                RegCloseKey(hk);
            }
            delete_reg_key_if_empty(path);
            return;
        }
        HKEY hk = nullptr;
        if (RegCreateKeyExW(policy_root_, path.c_str(), 0, nullptr, 0, KEY_SET_VALUE, nullptr, &hk, nullptr) ==
            ERROR_SUCCESS) {
            write_reg_multi_sz(hk, L"ManagedExtensions", managed);
            write_reg_multi_sz(hk, L"BlockedExtensions", blocked);
            RegCloseKey(hk);
        }
    }

    static bool reg_sz_equals(HKEY hk, const wchar_t* name, const wchar_t* expected) {
        DWORD type = 0, bytes = 0;
        if (RegQueryValueExW(hk, name, nullptr, &type, nullptr, &bytes) != ERROR_SUCCESS) return false;
        if (type != REG_SZ || bytes == 0 || bytes > 4096) return false;
        std::wstring buf(bytes / sizeof(wchar_t) + 1, L'\0');
        DWORD buf_bytes = DWORD(buf.size() * sizeof(wchar_t));
        if (RegQueryValueExW(hk, name, nullptr, &type, reinterpret_cast<BYTE*>(buf.data()), &buf_bytes) !=
            ERROR_SUCCESS)
            return false;
        if (type != REG_SZ) return false;
        buf.resize(wcsnlen(buf.c_str(), buf_bytes / sizeof(wchar_t)));
        return buf == expected;
    }

    void delete_reg_key_if_empty(const std::wstring& full_subkey) const {
        HKEY hk = nullptr;
        if (RegOpenKeyExW(policy_root_, full_subkey.c_str(), 0, KEY_QUERY_VALUE, &hk) != ERROR_SUCCESS) return;
        DWORD subkeys = 0, values = 0;
        const LONG rc = RegQueryInfoKeyW(hk, nullptr, nullptr, nullptr, &subkeys, nullptr, nullptr, &values, nullptr,
                                         nullptr, nullptr, nullptr);
        RegCloseKey(hk);
        if (rc == ERROR_SUCCESS && subkeys == 0 && values == 0) {
            RegDeleteKeyW(policy_root_, full_subkey.c_str());
        }
    }

    void set_chromium_search_policy(const wchar_t* subkey, bool active, const wchar_t* search_url) const {
        const std::wstring full = reg_path(subkey);
        if (active) {
            HKEY hk = nullptr;
            if (RegCreateKeyExW(policy_root_, full.c_str(), 0, nullptr, 0, KEY_SET_VALUE, nullptr, &hk, nullptr) == ERROR_SUCCESS) {
                set_reg_dword(hk, L"DefaultSearchProviderEnabled", 1);
                set_reg_sz(hk, L"DefaultSearchProviderSearchURL", search_url);
                set_reg_sz(hk, L"DefaultSearchProviderSuggestURL", L"https://www.google.com/complete/search?output=chrome&q={searchTerms}");
                set_reg_sz(hk, L"DefaultSearchProviderNewTabURL", L"https://www.google.com");
                set_reg_sz(hk, L"DefaultSearchProviderName", L"Google");
                set_reg_sz(hk, L"DefaultSearchProviderIconURL", L"https://www.google.com/favicon.ico");
                set_reg_dword(hk, L"AIModeSettings", 1);
                set_reg_dword(hk, L"GenAiDefaultSettings", 2);
                set_reg_dword(hk, L"GeminiSettings", 1);
                set_reg_dword(hk, L"HelpMeWriteSettings", 2);
                set_reg_dword(hk, L"QuicAllowed", 0);
                set_reg_sz(hk, L"DnsOverHttpsMode", L"off");
                RegCloseKey(hk);
            }
        } else {
            HKEY hk = nullptr;
            if (RegOpenKeyExW(policy_root_, full.c_str(), 0, KEY_SET_VALUE, &hk) == ERROR_SUCCESS) {
                // Only remove the search/AI-mode values toggled by this feature; never delete installer baseline
                // GenAI / transport hardening policies (GenAiDefaultSettings, GeminiSettings, HelpMeWriteSettings,
                // QuicAllowed, DnsOverHttpsMode).
                RegDeleteValueW(hk, L"DefaultSearchProviderEnabled");
                RegDeleteValueW(hk, L"DefaultSearchProviderSearchURL");
                RegDeleteValueW(hk, L"DefaultSearchProviderSuggestURL");
                RegDeleteValueW(hk, L"DefaultSearchProviderNewTabURL");
                RegDeleteValueW(hk, L"DefaultSearchProviderName");
                RegDeleteValueW(hk, L"DefaultSearchProviderIconURL");
                RegDeleteValueW(hk, L"AIModeSettings");
                RegCloseKey(hk);
            }
        }
    }

    void set_chromium_proxy_policy(const wchar_t* subkey, bool active, const wchar_t* pac_url) const {
        const std::wstring full = reg_path(subkey);
        if (active) {
            HKEY hk = nullptr;
            if (RegCreateKeyExW(policy_root_, full.c_str(), 0, nullptr, 0, KEY_SET_VALUE, nullptr, &hk, nullptr) == ERROR_SUCCESS) {
                set_reg_sz(hk, L"ProxyMode", L"pac_script");
                set_reg_sz(hk, L"ProxyPacUrl", pac_url);
                set_reg_dword(hk, L"QuicAllowed", 0);
                set_reg_sz(hk, L"DnsOverHttpsMode", L"off");
                RegCloseKey(hk);
            }
        } else {
            HKEY hk = nullptr;
            if (RegOpenKeyExW(policy_root_, full.c_str(), 0, KEY_SET_VALUE, &hk) == ERROR_SUCCESS) {
                // Keep installer baseline transport hardening (QuicAllowed, DnsOverHttpsMode) intact.
                RegDeleteValueW(hk, L"ProxyMode");
                RegDeleteValueW(hk, L"ProxyPacUrl");
                RegCloseKey(hk);
            }
        }
    }

    void set_firefox_proxy_policy(bool active, const wchar_t* pac_url) const {
        const std::wstring proxy_key = reg_path(L"SOFTWARE\\Policies\\Mozilla\\Firefox\\Proxy");
        const std::wstring doh_key = reg_path(L"SOFTWARE\\Policies\\Mozilla\\Firefox\\DNSOverHTTPS");
        if (active) {
            HKEY hk = nullptr;
            if (RegCreateKeyExW(policy_root_, proxy_key.c_str(), 0, nullptr, 0, KEY_SET_VALUE, nullptr, &hk, nullptr) == ERROR_SUCCESS) {
                set_reg_sz(hk, L"Mode", L"autoConfig");
                set_reg_sz(hk, L"AutoConfigURL", pac_url);
                set_reg_dword(hk, L"Locked", 1);
                RegCloseKey(hk);
            }
            if (RegCreateKeyExW(policy_root_, doh_key.c_str(), 0, nullptr, 0, KEY_SET_VALUE, nullptr, &hk, nullptr) == ERROR_SUCCESS) {
                set_reg_dword(hk, L"Enabled", 0);
                set_reg_dword(hk, L"Locked", 1);
                RegCloseKey(hk);
            }
        } else {
            // Only remove Proxy values added by this feature; never delete installer baseline DNSOverHTTPS.
            HKEY hk = nullptr;
            if (RegOpenKeyExW(policy_root_, proxy_key.c_str(), 0, KEY_SET_VALUE, &hk) == ERROR_SUCCESS) {
                RegDeleteValueW(hk, L"Mode");
                RegDeleteValueW(hk, L"AutoConfigURL");
                RegDeleteValueW(hk, L"Locked");
                RegCloseKey(hk);
            }
            delete_reg_key_if_empty(proxy_key);
        }
    }

    void set_firefox_search_policy(bool active, const wchar_t* url) const {
        const std::wstring base_key = reg_path(L"SOFTWARE\\Policies\\Mozilla\\Firefox\\SearchEngines");
        const std::wstring add_key = reg_path(L"SOFTWARE\\Policies\\Mozilla\\Firefox\\SearchEngines\\Add");
        const std::wstring add_entry_key = reg_path(L"SOFTWARE\\Policies\\Mozilla\\Firefox\\SearchEngines\\Add\\1");
        constexpr const wchar_t* kEngineName = L"Google";
        constexpr const wchar_t* kEngineDesc = L"Google (Web Only)";
        if (active) {
            HKEY hk = nullptr;
            if (RegCreateKeyExW(policy_root_, base_key.c_str(), 0, nullptr, 0, KEY_SET_VALUE, nullptr, &hk, nullptr) == ERROR_SUCCESS) {
                set_reg_sz(hk, L"Default", kEngineName);
                RegCloseKey(hk);
            }
            HKEY hk_add = nullptr;
            if (RegCreateKeyExW(policy_root_, add_entry_key.c_str(), 0, nullptr, 0, KEY_SET_VALUE, nullptr, &hk_add, nullptr) == ERROR_SUCCESS) {
                set_reg_sz(hk_add, L"Name", kEngineName);
                set_reg_sz(hk_add, L"URLTemplate", url);
                set_reg_sz(hk_add, L"Method", L"GET");
                set_reg_sz(hk_add, L"IconURL", L"https://www.google.com/favicon.ico");
                set_reg_sz(hk_add, L"Alias", L"google");
                set_reg_sz(hk_add, L"Description", kEngineDesc);
                RegCloseKey(hk_add);
            }
        } else {
            // Only remove the XephyGuard-added SearchEngines entry rather than wiping all of SearchEngines.
            bool removed_entry = false;
            HKEY hk_add = nullptr;
            if (RegOpenKeyExW(policy_root_, add_entry_key.c_str(), 0, KEY_QUERY_VALUE | KEY_SET_VALUE, &hk_add) == ERROR_SUCCESS) {
                if (reg_sz_equals(hk_add, L"Description", kEngineDesc)) {
                    RegDeleteValueW(hk_add, L"Name");
                    RegDeleteValueW(hk_add, L"URLTemplate");
                    RegDeleteValueW(hk_add, L"Method");
                    RegDeleteValueW(hk_add, L"IconURL");
                    RegDeleteValueW(hk_add, L"Alias");
                    RegDeleteValueW(hk_add, L"Description");
                    removed_entry = true;
                }
                RegCloseKey(hk_add);
            }
            if (removed_entry) {
                delete_reg_key_if_empty(add_entry_key);
                delete_reg_key_if_empty(add_key);
                HKEY hk = nullptr;
                if (RegOpenKeyExW(policy_root_, base_key.c_str(), 0, KEY_QUERY_VALUE | KEY_SET_VALUE, &hk) == ERROR_SUCCESS) {
                    if (reg_sz_equals(hk, L"Default", kEngineName)) {
                        RegDeleteValueW(hk, L"Default");
                    }
                    RegCloseKey(hk);
                }
                delete_reg_key_if_empty(base_key);
            }
        }
    }

    std::string last_lab_dns_logged_;
};

// ------------------------------------------------------------------------------------------- GPU
struct NvmlUtil { unsigned int gpu, memory; };
struct NvmlMem { unsigned long long total, free, used; };

class GpuMonitor final : public IGpuMonitor {
public:
    GpuMonitor() {
        lib_ = LoadLibraryExW(L"nvml.dll", nullptr, LOAD_LIBRARY_SEARCH_SYSTEM32);
        if (!lib_) {
            const wchar_t* pf = _wgetenv(L"ProgramW6432");
            if (!pf || !*pf) pf = _wgetenv(L"ProgramFiles");
            if (pf && *pf) {
                std::wstring nvsmi = std::wstring(pf) + L"\\NVIDIA Corporation\\NVSMI\\nvml.dll";
                lib_ = LoadLibraryW(nvsmi.c_str());
            }
        }
        if (!lib_) return;
        auto init = reinterpret_cast<int (*)()>(reinterpret_cast<void*>(GetProcAddress(lib_, "nvmlInit_v2")));
        auto handle = reinterpret_cast<int (*)(unsigned, void**)>(
            reinterpret_cast<void*>(GetProcAddress(lib_, "nvmlDeviceGetHandleByIndex_v2")));
        util_ = reinterpret_cast<int (*)(void*, NvmlUtil*)>(
            reinterpret_cast<void*>(GetProcAddress(lib_, "nvmlDeviceGetUtilizationRates")));
        mem_ = reinterpret_cast<int (*)(void*, NvmlMem*)>(
            reinterpret_cast<void*>(GetProcAddress(lib_, "nvmlDeviceGetMemoryInfo")));
        if (!init || !handle || init() != 0 || handle(0, &dev_) != 0) dev_ = nullptr;
    }
    ~GpuMonitor() override { if (lib_) FreeLibrary(lib_); }
    bool available() const override { return dev_ != nullptr; }
    std::optional<Sample> sample() override {
        if (!dev_ || !util_ || !mem_) return std::nullopt;
        NvmlUtil u{};
        NvmlMem m{};
        if (util_(dev_, &u) != 0 || mem_(dev_, &m) != 0) return std::nullopt;
        return Sample{double(u.gpu), double(m.used) / 1048576.0, double(m.total) / 1048576.0, "nvidia"};
    }

private:
    HMODULE lib_ = nullptr;
    void* dev_ = nullptr;
    int (*util_)(void*, NvmlUtil*) = nullptr;
    int (*mem_)(void*, NvmlMem*) = nullptr;
};

// ------------------------------------------------------------------------------- service host
SERVICE_STATUS_HANDLE g_status_handle = nullptr;
SERVICE_STATUS g_status{};
std::atomic<bool>* g_stop = nullptr;
const std::function<int(std::atomic<bool>&)>* g_body = nullptr;
int g_rc = 0;

void set_state(DWORD state, DWORD wait_hint = 0) {
    g_status.dwServiceType = SERVICE_WIN32_OWN_PROCESS;
    g_status.dwCurrentState = state;
    g_status.dwControlsAccepted = state == SERVICE_RUNNING ? SERVICE_ACCEPT_STOP | SERVICE_ACCEPT_SHUTDOWN : 0;
    g_status.dwWaitHint = wait_hint;
    if (g_status_handle) SetServiceStatus(g_status_handle, &g_status);
}

DWORD WINAPI ctrl_handler(DWORD ctrl, DWORD, LPVOID, LPVOID) {
    if (ctrl == SERVICE_CONTROL_STOP || ctrl == SERVICE_CONTROL_SHUTDOWN) {
        set_state(SERVICE_STOP_PENDING, 10000);
        if (g_stop) g_stop->store(true);
        return NO_ERROR;
    }
    return ctrl == SERVICE_CONTROL_INTERROGATE ? NO_ERROR : ERROR_CALL_NOT_IMPLEMENTED;
}

void WINAPI service_main(DWORD, LPWSTR*) {
    g_status_handle = RegisterServiceCtrlHandlerExW(L"XephyGuardAgent", ctrl_handler, nullptr);
    set_state(SERVICE_START_PENDING, 10000);
    std::atomic<bool> stop{false};
    g_stop = &stop;
    g_rc = (*g_body)(stop);
    g_stop = nullptr;
    g_status.dwWin32ExitCode = g_rc == 0 ? NO_ERROR : ERROR_SERVICE_SPECIFIC_ERROR;
    g_status.dwServiceSpecificExitCode = DWORD(g_rc);
    set_state(SERVICE_STOPPED);
}

BOOL WINAPI console_handler(DWORD) {
    if (g_stop) g_stop->store(true);
    return TRUE;
}

class ServiceHost final : public IServiceHost {
public:
    int run(const std::function<int(std::atomic<bool>&)>& body) override {
        g_body = &body;
        SERVICE_TABLE_ENTRYW table[] = {{const_cast<LPWSTR>(L"XephyGuardAgent"), service_main}, {nullptr, nullptr}};
        if (StartServiceCtrlDispatcherW(table)) return g_rc;
        if (GetLastError() != ERROR_FAILED_SERVICE_CONTROLLER_CONNECT) return 1;
        // Started from a console (`xephyguard-agent run --foreground`).
        std::atomic<bool> stop{false};
        g_stop = &stop;
        SetConsoleCtrlHandler(console_handler, TRUE);
        int rc = body(stop);
        g_stop = nullptr;
        return rc;
    }
    void notify_ready() override { set_state(SERVICE_RUNNING); }
    void notify_stopping() override { set_state(SERVICE_STOP_PENDING, 10000); }
    void watchdog_ping() override {}  // SCM recovery actions restart the service on failure
};

// ---------------------------------------------------------------------------- helper launcher
class HelperLauncher final : public IHelperLauncher {
public:
    explicit HelperLauncher(std::string path, int64_t connect_timeout_ms = 60000, HelperSpawnFn spawner = {})
        : path_(std::move(path)), connect_timeout_ms_(connect_timeout_ms), spawner_(std::move(spawner)) {}
    ~HelperLauncher() override {
        for (auto& [sid, sp] : procs_) {
            if (sp.proc) CloseHandle(sp.proc);
        }
    }
    // Launches xephyguard-helper.exe into each interactive session with the user's own token
    // (WTSQueryUserToken + CreateProcessAsUser). No Run key or Startup shortcut exists to delete.
    int ensure_helpers(const std::vector<UserSession>& sessions, const std::vector<uint32_t>& connected) override {
        const int64_t now = steady_ms();
        // Release tracked launch handles once the session connects or logs out.
        for (auto it = procs_.begin(); it != procs_.end();) {
            const uint32_t sid = it->first;
            const bool still_present =
                std::any_of(sessions.begin(), sessions.end(), [&](const UserSession& s) { return s.uid == sid; });
            const bool is_connected = std::find(connected.begin(), connected.end(), sid) != connected.end();
            if (!still_present || is_connected) {
                if (it->second.proc) CloseHandle(it->second.proc);
                it = procs_.erase(it);
            } else {
                ++it;
            }
        }

        int launched = 0;
        for (const auto& s : sessions) {
            if (!s.active) continue;
            if (std::find(connected.begin(), connected.end(), s.uid) != connected.end()) continue;
            auto it = procs_.find(s.uid);
            if (it != procs_.end()) {
                if (WaitForSingleObject(it->second.proc, 0) == WAIT_TIMEOUT) {
                    if (now - it->second.launched_ms < connect_timeout_ms_) continue;  // still starting
                    log::warn("helper: spawned helper pid {} in session {} did not connect within {} s; terminating and relaunching",
                              it->second.pid, s.uid, connect_timeout_ms_ / 1000);
                    TerminateProcess(it->second.proc, 1);
                    WaitForSingleObject(it->second.proc, 2000);
                }
                CloseHandle(it->second.proc);
                procs_.erase(it);
            }
            HANDLE proc = nullptr;
            DWORD pid = 0;
            const bool ok = spawner_ ? spawner_(s, proc, pid) : spawn_in_session(s, proc, pid, now);
            if (ok && proc) {
                procs_[s.uid] = Spawned{proc, pid, now};
                last_token_warn_.erase(s.uid);
                ++launched;
                log::info("helper: launched pid {} in session {} for {}", pid, s.uid, s.user);
            }
        }
        return launched;
    }

private:
    struct Spawned {
        HANDLE proc = nullptr;
        DWORD pid = 0;
        int64_t launched_ms = 0;
    };

    void warn_token_throttled(uint32_t sid, const char* api, int64_t now) {
        auto& last = last_token_warn_[sid];
        if (last == 0 || now - last >= 60000) {
            last = now;
            log::warn("helper: {}(session {}) failed: {}", api, sid, last_error_text());
        }
    }

    bool spawn_in_session(const UserSession& s, HANDLE& out_proc, DWORD& out_pid, int64_t now) {
        HANDLE user_tok = nullptr, primary = nullptr;
        if (!WTSQueryUserToken(s.uid, &user_tok)) {
            warn_token_throttled(s.uid, "WTSQueryUserToken", now);
            return false;
        }
        if (!DuplicateTokenEx(user_tok, MAXIMUM_ALLOWED, nullptr, SecurityImpersonation, TokenPrimary, &primary)) {
            warn_token_throttled(s.uid, "DuplicateTokenEx", now);
            CloseHandle(user_tok);
            return false;
        }
        CloseHandle(user_tok);
        void* env = nullptr;
        CreateEnvironmentBlock(&env, primary, FALSE);
        STARTUPINFOW si{};
        si.cb = sizeof si;
        si.lpDesktop = const_cast<LPWSTR>(L"winsta0\\default");
        PROCESS_INFORMATION pi{};
        std::wstring cmd = L"\"" + to_wide(path_) + L"\"";
        bool ok = false;
        if (CreateProcessAsUserW(primary, nullptr, cmd.data(), nullptr, nullptr, FALSE,
                                 CREATE_UNICODE_ENVIRONMENT | CREATE_NO_WINDOW, env, nullptr, &si, &pi)) {
            CloseHandle(pi.hThread);
            out_proc = pi.hProcess;
            out_pid = pi.dwProcessId;
            ok = true;
        } else {
            log::warn("helper: CreateProcessAsUser failed: {}", last_error_text());
        }
        if (env) DestroyEnvironmentBlock(env);
        CloseHandle(primary);
        return ok;
    }

    std::string path_;
    int64_t connect_timeout_ms_;
    HelperSpawnFn spawner_;
    std::map<uint32_t, Spawned> procs_;
    std::map<uint32_t, int64_t> last_token_warn_;
};

}  // namespace

std::unique_ptr<ISystemInfo> make_system_info() { return std::make_unique<SystemInfo>(); }
std::unique_ptr<ISystemInfo> make_system_info_for_tests(HKEY root, std::wstring key_prefix,
                                                        bool cleanup_on_destroy) {
    return std::make_unique<SystemInfo>(root, std::move(key_prefix), cleanup_on_destroy);
}
std::unique_ptr<IGpuMonitor> make_gpu_monitor() { return std::make_unique<GpuMonitor>(); }
std::unique_ptr<IServiceHost> make_service_host() { return std::make_unique<ServiceHost>(); }
std::unique_ptr<IHelperLauncher> make_helper_launcher(std::string helper_path) {
    return std::make_unique<HelperLauncher>(std::move(helper_path));
}
std::unique_ptr<IHelperLauncher> make_helper_launcher_for_tests(std::string helper_path, int64_t connect_timeout_ms,
                                                                HelperSpawnFn spawner) {
    return std::make_unique<HelperLauncher>(std::move(helper_path), connect_timeout_ms, std::move(spawner));
}

}  // namespace xg::win
