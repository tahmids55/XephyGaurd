#ifdef _WIN32

#include <catch2/catch_test_macros.hpp>

#include <algorithm>
#include <string>
#include <vector>

#include "win_common.hpp"
#include "xg/util.hpp"

using namespace xg;

namespace {

struct TempRegTree {
    std::wstring root_key;
    TempRegTree() : root_key(L"Software\\XephyGuardTest_" + win::to_wide(random_hex(6))) {}
    ~TempRegTree() { RegDeleteTreeW(HKEY_CURRENT_USER, root_key.c_str()); }
    std::wstring prefix() const { return root_key + L"\\"; }
};

std::string reg_get_sz(const std::wstring& subkey, const wchar_t* name, bool* found = nullptr) {
    if (found) *found = false;
    HKEY hk = nullptr;
    if (RegOpenKeyExW(HKEY_CURRENT_USER, subkey.c_str(), 0, KEY_QUERY_VALUE, &hk) != ERROR_SUCCESS) return {};
    DWORD type = 0, bytes = 0;
    std::string out;
    if (RegQueryValueExW(hk, name, nullptr, &type, nullptr, &bytes) == ERROR_SUCCESS && type == REG_SZ && bytes > 0) {
        std::wstring buf(bytes / sizeof(wchar_t) + 1, L'\0');
        DWORD n = DWORD(buf.size() * sizeof(wchar_t));
        if (RegQueryValueExW(hk, name, nullptr, &type, reinterpret_cast<BYTE*>(buf.data()), &n) == ERROR_SUCCESS &&
            type == REG_SZ) {
            buf.resize(wcsnlen(buf.c_str(), n / sizeof(wchar_t)));
            out = win::to_utf8(buf);
            if (found) *found = true;
        }
    }
    RegCloseKey(hk);
    return out;
}

bool reg_key_exists(const std::wstring& subkey) {
    HKEY hk = nullptr;
    if (RegOpenKeyExW(HKEY_CURRENT_USER, subkey.c_str(), 0, KEY_QUERY_VALUE, &hk) != ERROR_SUCCESS) return false;
    RegCloseKey(hk);
    return true;
}

std::vector<std::string> reg_list_sz_values(const std::wstring& subkey) {
    std::vector<std::string> out;
    HKEY hk = nullptr;
    if (RegOpenKeyExW(HKEY_CURRENT_USER, subkey.c_str(), 0, KEY_QUERY_VALUE, &hk) != ERROR_SUCCESS) return out;
    for (DWORD i = 0;; ++i) {
        wchar_t name[64], data[256];
        DWORD nlen = 64, dlen = sizeof data, type = 0;
        if (RegEnumValueW(hk, i, name, &nlen, nullptr, &type, reinterpret_cast<BYTE*>(data), &dlen) != ERROR_SUCCESS)
            break;
        if (type == REG_SZ)
            out.push_back(win::to_utf8(std::wstring(data, wcsnlen(data, dlen / sizeof(wchar_t)))));
    }
    RegCloseKey(hk);
    std::sort(out.begin(), out.end());
    return out;
}

void reg_set_sz(const std::wstring& subkey, const wchar_t* name, const wchar_t* val) {
    HKEY hk = nullptr;
    REQUIRE(RegCreateKeyExW(HKEY_CURRENT_USER, subkey.c_str(), 0, nullptr, 0, KEY_SET_VALUE, nullptr, &hk, nullptr) ==
            ERROR_SUCCESS);
    REQUIRE(RegSetValueExW(hk, name, 0, REG_SZ, reinterpret_cast<const BYTE*>(val),
                           DWORD((wcslen(val) + 1) * sizeof(wchar_t))) == ERROR_SUCCESS);
    RegCloseKey(hk);
}

}  // namespace

TEST_CASE("Windows SystemInfo persists and reconciles PAC and extension blocklist across crashes (BUG-14)") {
    TempRegTree tmp;
    const std::wstring chrome = tmp.prefix() + L"SOFTWARE\\Policies\\Google\\Chrome";
    const std::wstring chrome_ext = chrome + L"\\ExtensionInstallBlocklist";
    const std::wstring ff_proxy = tmp.prefix() + L"SOFTWARE\\Policies\\Mozilla\\Firefox\\Proxy";
    const std::wstring managed = tmp.prefix() + L"SOFTWARE\\XephyGuard\\Managed";

    // Pre-existing admin-managed extension entry must survive reconciliation.
    reg_set_sz(chrome_ext, L"1", L"admin-ext-id");

    // 1. Simulate a process applying PAC and extensions, then crashing (cleanup_on_destroy = false).
    {
        auto sys = win::make_system_info_for_tests(HKEY_CURRENT_USER, tmp.prefix(), /*cleanup_on_destroy=*/false);
        sys->set_browser_proxy_pac("https://ccc.lab/proxy.pac");
        sys->set_browser_extension_blocklist({"ext-ai-1", "ext-ai-2"});
    }

    CHECK(reg_get_sz(chrome, L"ProxyPacUrl") == "https://ccc.lab/proxy.pac");
    CHECK(reg_get_sz(ff_proxy, L"AutoConfigURL") == "https://ccc.lab/proxy.pac");
    CHECK(reg_get_sz(managed, L"ProxyPacUrl") == "https://ccc.lab/proxy.pac");
    CHECK(reg_list_sz_values(chrome_ext) == std::vector<std::string>{"admin-ext-id", "ext-ai-1", "ext-ai-2"});

    // 2. An ephemeral SystemInfo (e.g. `enroll`) that never sets PAC/extensions must not clear active ones on exit.
    {
        auto ephemeral = win::make_system_info_for_tests(HKEY_CURRENT_USER, tmp.prefix(), /*cleanup_on_destroy=*/true);
    }
    CHECK(reg_get_sz(chrome, L"ProxyPacUrl") == "https://ccc.lab/proxy.pac");
    CHECK(reg_list_sz_values(chrome_ext) == std::vector<std::string>{"admin-ext-id", "ext-ai-1", "ext-ai-2"});

    // 3. Restarted service reconciles stale PAC and extension blocklist when policy disables both.
    {
        auto restarted = win::make_system_info_for_tests(HKEY_CURRENT_USER, tmp.prefix(), /*cleanup_on_destroy=*/true);
        restarted->set_browser_proxy_pac({});
        restarted->set_browser_extension_blocklist({});
    }
    bool found = true;
    reg_get_sz(chrome, L"ProxyPacUrl", &found);
    CHECK_FALSE(found);
    reg_get_sz(chrome, L"ProxyMode", &found);
    CHECK_FALSE(found);
    CHECK_FALSE(reg_key_exists(ff_proxy));
    CHECK(reg_list_sz_values(chrome_ext) == std::vector<std::string>{"admin-ext-id"});
    CHECK_FALSE(reg_key_exists(managed));
}

TEST_CASE("Windows HelperSystem persists and reconciles HKCU AutoConfigURL across crashes (BUG-14)") {
    TempRegTree tmp;
    const std::wstring inet = tmp.prefix() + L"Internet Settings";
    const std::wstring managed = tmp.prefix() + L"XephyGuard";

    // 1. Helper sets PAC, then crashes without running SettingsGuard.
    {
        auto h1 = win::make_helper_system_for_tests(HKEY_CURRENT_USER, inet, managed, false);
        h1->set_user_proxy("https://ccc.lab/proxy.pac");
    }
    CHECK(reg_get_sz(inet, L"AutoConfigURL") == "https://ccc.lab/proxy.pac");
    CHECK(reg_get_sz(managed, L"ProxyPacUrl") == "https://ccc.lab/proxy.pac");

    // 2. New helper starts after crash/reboot and clears the stale PAC when policy sends empty URL.
    {
        auto h2 = win::make_helper_system_for_tests(HKEY_CURRENT_USER, inet, managed, false);
        h2->set_user_proxy({});
    }
    bool found = true;
    reg_get_sz(inet, L"AutoConfigURL", &found);
    CHECK_FALSE(found);
    reg_get_sz(managed, L"ProxyPacUrl", &found);
    CHECK_FALSE(found);

    // 3. If user/IT replaced AutoConfigURL with another URL, clearing never deletes the non-XephyGuard URL.
    {
        auto h3 = win::make_helper_system_for_tests(HKEY_CURRENT_USER, inet, managed, false);
        h3->set_user_proxy("https://ccc.lab/proxy.pac");
    }
    reg_set_sz(inet, L"AutoConfigURL", L"https://campus.example/wpad.dat");
    {
        auto h4 = win::make_helper_system_for_tests(HKEY_CURRENT_USER, inet, managed, false);
        h4->set_user_proxy({});
    }
    CHECK(reg_get_sz(inet, L"AutoConfigURL") == "https://campus.example/wpad.dat");
    reg_get_sz(managed, L"ProxyPacUrl", &found);
    CHECK_FALSE(found);
}

TEST_CASE("Windows NetworkIsolator::resolve initializes Winsock before getaddrinfo (BUG-10)", "[bug10]") {
    const auto ips = win::resolve_ipv4_for_tests("127.0.0.1");
    CHECK(ips == std::vector<std::string>{"127.0.0.1"});
}

#endif
