// Helper-side OS settings for the logged-in user (HKCU): WinINet PAC URL (Task Manager lockdown lives in HKLM
// only, managed by the LocalSystem service; see BUG-05).
#include <mutex>
#include <string>

#include "win_common.hpp"

namespace xg::win {

namespace {
void clear_legacy_user_taskmgr(HKEY root, const std::wstring& policies_system_key) {
    HKEY hk = nullptr;
    if (RegOpenKeyExW(root, policies_system_key.c_str(), 0, KEY_SET_VALUE, &hk) == ERROR_SUCCESS) {
        RegDeleteValueW(hk, L"DisableTaskMgr");
        RegCloseKey(hk);
    }
}

void notify_wininet_proxy_changed() {
    using InternetSetOptionWFn = BOOL(WINAPI*)(void*, DWORD, void*, DWORD);
    if (HMODULE lib = LoadLibraryW(L"wininet.dll")) {
        auto fn = reinterpret_cast<InternetSetOptionWFn>(reinterpret_cast<void*>(GetProcAddress(lib, "InternetSetOptionW")));
        if (fn) {
            constexpr DWORD kSettingsChanged = 39;  // INTERNET_OPTION_SETTINGS_CHANGED
            constexpr DWORD kRefresh = 37;          // INTERNET_OPTION_REFRESH
            fn(nullptr, kSettingsChanged, nullptr, 0);
            fn(nullptr, kRefresh, nullptr, 0);
        }
        FreeLibrary(lib);
    }
    SendNotifyMessageW(HWND_BROADCAST, WM_SETTINGCHANGE, 0, reinterpret_cast<LPARAM>(L"Internet Settings"));
}

std::wstring read_reg_sz_w(HKEY root, const std::wstring& subkey, const wchar_t* name) {
    HKEY hk = nullptr;
    if (RegOpenKeyExW(root, subkey.c_str(), 0, KEY_QUERY_VALUE, &hk) != ERROR_SUCCESS) return {};
    DWORD type = 0, bytes = 0;
    std::wstring out;
    if (RegQueryValueExW(hk, name, nullptr, &type, nullptr, &bytes) == ERROR_SUCCESS &&
        type == REG_SZ && bytes > 0 && bytes <= 4096) {
        std::wstring buf(bytes / sizeof(wchar_t) + 1, L'\0');
        DWORD buf_bytes = DWORD(buf.size() * sizeof(wchar_t));
        if (RegQueryValueExW(hk, name, nullptr, &type, reinterpret_cast<BYTE*>(buf.data()), &buf_bytes) ==
                ERROR_SUCCESS &&
            type == REG_SZ) {
            buf.resize(wcsnlen(buf.c_str(), buf_bytes / sizeof(wchar_t)));
            out = std::move(buf);
        }
    }
    RegCloseKey(hk);
    return out;
}

class HelperSystem final : public IHelperSystem {
public:
    HelperSystem(HKEY root = HKEY_CURRENT_USER,
                 std::wstring internet_settings_key = L"Software\\Microsoft\\Windows\\CurrentVersion\\Internet Settings",
                 std::wstring managed_key = L"Software\\XephyGuard",
                 bool notify_wininet = true,
                 std::wstring policies_system_key = L"Software\\Microsoft\\Windows\\CurrentVersion\\Policies\\System")
        : root_(root),
          internet_settings_key_(std::move(internet_settings_key)),
          managed_key_(std::move(managed_key)),
          policies_system_key_(std::move(policies_system_key)),
          notify_wininet_(notify_wininet) {
        // Load any PAC URL persisted by a prior run so a crash/reboot never strands AutoConfigURL (BUG-14).
        persisted_pac_ = to_utf8(read_reg_sz_w(root_, managed_key_, L"ProxyPacUrl"));
    }

    // Do not write DisableTaskMgr into HKCU (BUG-05): students own HKCU and crashes leave it stuck.
    // The LocalSystem service enforces DisableTaskMgr in HKLM; clear any legacy HKCU leftover when disabled.
    void set_taskmgr_disabled(bool disabled) override {
        if (!disabled) clear_legacy_user_taskmgr(root_, policies_system_key_);
    }

    void set_user_proxy(const std::string& pac_url) override {
        std::lock_guard lk(mu_);
        if (!pac_url.empty()) {
            if (applied_in_process_ && applied_pac_ == pac_url && persisted_pac_ == pac_url) return;
            const std::wstring wurl = to_wide(pac_url);
            if (wurl.empty()) return;
            // Persist before modifying AutoConfigURL so a crash mid-update is still reconciled on restart.
            write_persisted_pac(wurl);
            HKEY hk = nullptr;
            if (RegCreateKeyExW(root_, internet_settings_key_.c_str(), 0, nullptr, 0, KEY_SET_VALUE, nullptr, &hk,
                                nullptr) == ERROR_SUCCESS) {
                RegSetValueExW(hk, L"AutoConfigURL", 0, REG_SZ, reinterpret_cast<const BYTE*>(wurl.c_str()),
                               DWORD((wurl.size() + 1) * sizeof(wchar_t)));
                RegCloseKey(hk);
                applied_in_process_ = true;
                applied_pac_ = pac_url;
                persisted_pac_ = pac_url;
                if (notify_wininet_) notify_wininet_proxy_changed();
            }
            return;
        }

        const std::string expected_utf8 = !applied_pac_.empty() ? applied_pac_ : persisted_pac_;
        if (expected_utf8.empty()) return;

        const std::wstring expected = to_wide(expected_utf8);
        bool changed = false;
        HKEY hk = nullptr;
        if (RegOpenKeyExW(root_, internet_settings_key_.c_str(), 0, KEY_QUERY_VALUE | KEY_SET_VALUE, &hk) ==
            ERROR_SUCCESS) {
            DWORD type = 0, bytes = 0;
            if (RegQueryValueExW(hk, L"AutoConfigURL", nullptr, &type, nullptr, &bytes) == ERROR_SUCCESS &&
                type == REG_SZ && bytes > 0 && bytes <= 4096) {
                std::wstring buf(bytes / sizeof(wchar_t) + 1, L'\0');
                DWORD buf_bytes = DWORD(buf.size() * sizeof(wchar_t));
                if (RegQueryValueExW(hk, L"AutoConfigURL", nullptr, &type, reinterpret_cast<BYTE*>(buf.data()),
                                     &buf_bytes) == ERROR_SUCCESS &&
                    type == REG_SZ) {
                    buf.resize(wcsnlen(buf.c_str(), buf_bytes / sizeof(wchar_t)));
                    if (buf == expected && RegDeleteValueW(hk, L"AutoConfigURL") == ERROR_SUCCESS) {
                        changed = true;
                    }
                }
            }
            RegCloseKey(hk);
        }
        delete_persisted_pac();
        applied_in_process_ = false;
        applied_pac_.clear();
        persisted_pac_.clear();
        if (changed && notify_wininet_) notify_wininet_proxy_changed();
    }

private:
    void write_persisted_pac(const std::wstring& wurl) {
        HKEY hk = nullptr;
        if (RegCreateKeyExW(root_, managed_key_.c_str(), 0, nullptr, 0, KEY_SET_VALUE, nullptr, &hk, nullptr) ==
            ERROR_SUCCESS) {
            RegSetValueExW(hk, L"ProxyPacUrl", 0, REG_SZ, reinterpret_cast<const BYTE*>(wurl.c_str()),
                           DWORD((wurl.size() + 1) * sizeof(wchar_t)));
            RegCloseKey(hk);
        }
    }

    void delete_persisted_pac() {
        HKEY hk = nullptr;
        if (RegOpenKeyExW(root_, managed_key_.c_str(), 0, KEY_SET_VALUE, &hk) == ERROR_SUCCESS) {
            RegDeleteValueW(hk, L"ProxyPacUrl");
            RegCloseKey(hk);
        }
    }

    HKEY root_;
    std::wstring internet_settings_key_;
    std::wstring managed_key_;
    std::wstring policies_system_key_;
    bool notify_wininet_;
    std::mutex mu_;
    bool applied_in_process_ = false;
    std::string applied_pac_;
    std::string persisted_pac_;
};
}  // namespace

std::unique_ptr<IHelperSystem> make_helper_system() { return std::make_unique<HelperSystem>(); }
std::unique_ptr<IHelperSystem> make_helper_system_for_tests(HKEY root, std::wstring internet_settings_key,
                                                            std::wstring managed_key, bool notify_wininet,
                                                            std::wstring policies_system_key) {
    return std::make_unique<HelperSystem>(root, std::move(internet_settings_key), std::move(managed_key),
                                          notify_wininet, std::move(policies_system_key));
}

}  // namespace xg::win
