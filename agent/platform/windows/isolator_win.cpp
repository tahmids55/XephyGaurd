// Windows network isolation via Windows Defender Firewall COM API (INetFwPolicy2, with netsh fallback).
//
// One outbound BLOCK rule covering every public IPv4 range (+ IPv6 global unicast 2000::/3). Private,
// link-local and multicast ranges are simply not part of the rule, so the LAN keeps working; the CCC
// (IPv4 and IPv6) is carved out of the blocked ranges (block rules beat allow rules in Windows Firewall,
// so an allow rule would not be enough). Windows then reports "No Internet" (globe icon) because its
// connectivity probe is blocked.
// The session network lock (proxy_only mode) is a second rule, "XephyGuard Lock", built the same way.
#include <winsock2.h>
#include <ws2tcpip.h>
#include <netfw.h>
#include <oleauto.h>

#include <map>
#include <mutex>
#include <set>

#include "win_common.hpp"
#include "xg/isolation.hpp"
#include "xg/log.hpp"
#include "xg/policy.hpp"
#include "xg/tls.hpp"

namespace xg::win {
namespace {

constexpr const char* kRuleName = "XephyGuard Isolate";
constexpr const char* kLockRule = "XephyGuard Lock";  // session network lock (proxy_only), separate from Isolate

template <typename T>
struct ComPtr {
    T* p = nullptr;
    ~ComPtr() { reset(); }
    void reset(T* n = nullptr) {
        if (p) p->Release();
        p = n;
    }
    T** put() {
        reset();
        return &p;
    }
    T* operator->() const { return p; }
    explicit operator bool() const { return p != nullptr; }
};

struct Bstr {
    BSTR s = nullptr;
    explicit Bstr(const std::wstring& w) : s(SysAllocString(w.c_str())) {}
    ~Bstr() {
        if (s) SysFreeString(s);
    }
    Bstr(const Bstr&) = delete;
    Bstr& operator=(const Bstr&) = delete;
    operator BSTR() const { return s; }
};

struct ComScope {
    HRESULT hr = E_FAIL;
    bool uninit = false;
    ComScope() {
        hr = CoInitializeEx(nullptr, COINIT_MULTITHREADED);
        if (SUCCEEDED(hr)) uninit = true;
        else if (hr == RPC_E_CHANGED_MODE) hr = S_OK;  // caller thread already initialized COM as STA
    }
    ~ComScope() {
        if (uninit) CoUninitialize();
    }
    bool ok() const { return SUCCEEDED(hr); }
};

std::vector<std::string> resolve_host_ips(const std::string& host, int family = AF_UNSPEC) {
    std::vector<std::string> out;
    if (host.empty() || !net::net_init()) return out;
    addrinfo hints{};
    hints.ai_family = family;
    hints.ai_socktype = SOCK_STREAM;
    addrinfo* res = nullptr;
    if (getaddrinfo(host.c_str(), nullptr, &hints, &res) != 0 || !res) return out;
    for (auto* p = res; p; p = p->ai_next) {
        if (p->ai_family == AF_INET) {
            char buf[INET_ADDRSTRLEN] = {0};
            if (inet_ntop(AF_INET, &reinterpret_cast<sockaddr_in*>(p->ai_addr)->sin_addr, buf, sizeof buf))
                out.emplace_back(buf);
        } else if (p->ai_family == AF_INET6) {
            char buf[INET6_ADDRSTRLEN] = {0};
            if (inet_ntop(AF_INET6, &reinterpret_cast<sockaddr_in6*>(p->ai_addr)->sin6_addr, buf, sizeof buf))
                out.emplace_back(buf);
        }
    }
    freeaddrinfo(res);
    return out;
}

std::string build_blocked_remote(const std::vector<std::string>& exempt) {
    std::string remote;
    for (const auto& r : isolation::blocked_ipv4_ranges(exempt)) {
        if (!remote.empty()) remote += ",";
        remote += r;
    }
    for (const auto& r : isolation::blocked_ipv6_ranges(exempt)) {
        if (!remote.empty()) remote += ",";
        remote += r;
    }
    return remote;
}

bool rule_props_enforced(bool enabled, long action, long direction, long protocol, const std::wstring& remote_ports,
                         bool expect_udp_443) {
    if (!enabled) return false;
    if (action != NET_FW_ACTION_BLOCK) return false;
    if (direction != NET_FW_RULE_DIR_OUT) return false;
    if (expect_udp_443) {
        if (protocol != NET_FW_IP_PROTOCOL_UDP) return false;
        if (remote_ports.find(L"443") == std::wstring::npos) return false;
    } else {
        if (protocol != NET_FW_IP_PROTOCOL_ANY) return false;
    }
    return true;
}

// Runs `netsh <args>` without a console window; terminates child on timeout (BUG-31).
int run_netsh(const std::string& args) {
    wchar_t sysdir[MAX_PATH] = {0};
    GetSystemDirectoryW(sysdir, MAX_PATH);
    std::wstring cmd = L"\"" + std::wstring(sysdir) + L"\\netsh.exe\" " + to_wide(args);
    STARTUPINFOW si{};
    si.cb = sizeof si;
    si.dwFlags = STARTF_USESHOWWINDOW;
    si.wShowWindow = SW_HIDE;
    PROCESS_INFORMATION pi{};
    if (!CreateProcessW(nullptr, cmd.data(), nullptr, nullptr, FALSE, CREATE_NO_WINDOW, nullptr, nullptr, &si, &pi))
        return -1;
    const DWORD wait_rc = WaitForSingleObject(pi.hProcess, 30000);
    if (wait_rc == WAIT_TIMEOUT) {
        TerminateProcess(pi.hProcess, 1);
        WaitForSingleObject(pi.hProcess, 2000);
        CloseHandle(pi.hThread);
        CloseHandle(pi.hProcess);
        log::warn("isolate: netsh timed out after 30 s and was terminated");
        return -1;
    }
    DWORD code = DWORD(-1);
    GetExitCodeProcess(pi.hProcess, &code);
    CloseHandle(pi.hThread);
    CloseHandle(pi.hProcess);
    return int(code);
}

enum class RuleCheck { enforced, not_enforced, com_failed };

// Fast in-process Windows Firewall COM verification: checks the rule exists AND is Enabled + BLOCK + OUT (BUG-31).
RuleCheck com_check_rule(const char* name, bool expect_udp_443) {
    ComScope com;
    if (!com.ok()) return RuleCheck::com_failed;
    ComPtr<INetFwPolicy2> policy;
    if (FAILED(CoCreateInstance(CLSID_NetFwPolicy2, nullptr, CLSCTX_INPROC_SERVER, IID_INetFwPolicy2,
                                reinterpret_cast<void**>(policy.put()))) ||
        !policy) {
        return RuleCheck::com_failed;
    }
    ComPtr<INetFwRules> rules;
    if (FAILED(policy->get_Rules(rules.put())) || !rules) return RuleCheck::com_failed;

    Bstr bname(to_wide(name));
    ComPtr<INetFwRule> rule;
    const HRESULT hr = rules->Item(bname, rule.put());
    if (FAILED(hr) || !rule) return RuleCheck::not_enforced;

    VARIANT_BOOL enabled = VARIANT_FALSE;
    NET_FW_ACTION action = NET_FW_ACTION_ALLOW;
    NET_FW_RULE_DIRECTION dir = NET_FW_RULE_DIR_IN;
    LONG proto = 0;
    BSTR ports_raw = nullptr;
    if (FAILED(rule->get_Enabled(&enabled)) || FAILED(rule->get_Action(&action)) ||
        FAILED(rule->get_Direction(&dir)) || FAILED(rule->get_Protocol(&proto))) {
        return RuleCheck::not_enforced;
    }
    std::wstring ports;
    if (SUCCEEDED(rule->get_RemotePorts(&ports_raw)) && ports_raw) {
        ports.assign(ports_raw, SysStringLen(ports_raw));
        SysFreeString(ports_raw);
    }
    return rule_props_enforced(enabled == VARIANT_TRUE, long(action), long(dir), long(proto), ports, expect_udp_443)
               ? RuleCheck::enforced
               : RuleCheck::not_enforced;
}

bool com_delete_rule(const char* name) {
    ComScope com;
    if (!com.ok()) return false;
    ComPtr<INetFwPolicy2> policy;
    if (FAILED(CoCreateInstance(CLSID_NetFwPolicy2, nullptr, CLSCTX_INPROC_SERVER, IID_INetFwPolicy2,
                                reinterpret_cast<void**>(policy.put()))) ||
        !policy) {
        return false;
    }
    ComPtr<INetFwRules> rules;
    if (FAILED(policy->get_Rules(rules.put())) || !rules) return false;
    Bstr bname(to_wide(name));
    const HRESULT hr = rules->Remove(bname);
    return SUCCEEDED(hr) || hr == HRESULT_FROM_WIN32(ERROR_FILE_NOT_FOUND);
}

bool com_upsert_block_rule(const char* name, const std::string& remote, bool udp_443_only) {
    ComScope com;
    if (!com.ok()) return false;
    ComPtr<INetFwPolicy2> policy;
    if (FAILED(CoCreateInstance(CLSID_NetFwPolicy2, nullptr, CLSCTX_INPROC_SERVER, IID_INetFwPolicy2,
                                reinterpret_cast<void**>(policy.put()))) ||
        !policy) {
        return false;
    }
    // Ensure Windows Defender Firewall is enabled across all profiles (non-admin students cannot switch it off).
    for (NET_FW_PROFILE_TYPE2 prof :
         {NET_FW_PROFILE2_DOMAIN, NET_FW_PROFILE2_PRIVATE, NET_FW_PROFILE2_PUBLIC}) {
        policy->put_FirewallEnabled(prof, VARIANT_TRUE);
    }
    ComPtr<INetFwRules> rules;
    if (FAILED(policy->get_Rules(rules.put())) || !rules) return false;

    Bstr bname(to_wide(name));
    rules->Remove(bname);

    ComPtr<INetFwRule> rule;
    if (FAILED(CoCreateInstance(CLSID_NetFwRule, nullptr, CLSCTX_INPROC_SERVER, IID_INetFwRule,
                                reinterpret_cast<void**>(rule.put()))) ||
        !rule) {
        return false;
    }
    Bstr bremote(to_wide(remote));
    if (FAILED(rule->put_Name(bname)) || FAILED(rule->put_Direction(NET_FW_RULE_DIR_OUT)) ||
        FAILED(rule->put_Action(NET_FW_ACTION_BLOCK)) || FAILED(rule->put_Enabled(VARIANT_TRUE)) ||
        FAILED(rule->put_Profiles(NET_FW_PROFILE2_ALL)) ||
        FAILED(rule->put_Protocol(udp_443_only ? NET_FW_IP_PROTOCOL_UDP : NET_FW_IP_PROTOCOL_ANY)) ||
        FAILED(rule->put_RemoteAddresses(bremote))) {
        return false;
    }
    if (udp_443_only) {
        Bstr bports(L"443");
        if (FAILED(rule->put_RemotePorts(bports))) return false;
    }
    return SUCCEEDED(rules->Add(rule.p));
}

class NetworkIsolator final : public INetworkIsolator {
public:
    bool isolate(const std::vector<std::string>& exempt_hosts) override {
        std::lock_guard lk(mu_);
        const auto exempt = exempt_ips(exempt_hosts);
        const std::string remote = build_blocked_remote(exempt);

        bool ok = com_upsert_block_rule(kRuleName, remote, false);
        if (!ok) {
            run_netsh("advfirewall set allprofiles state on");
            run_netsh(std::string("advfirewall firewall delete rule name=\"") + kRuleName + "\"");
            const int rc = run_netsh(std::string("advfirewall firewall add rule name=\"") + kRuleName +
                                     "\" dir=out action=block enable=yes profile=any protocol=any remoteip=" + remote);
            ok = (rc == 0);
            if (!ok) log::error("isolate: firewall add rule failed (netsh exit {})", rc);
        }
        if (ok) log::info("isolate: outbound Internet blocked (LAN + {} exempt address(es) still reachable)", exempt.size());
        return ok;
    }

    bool restore() override {
        std::lock_guard lk(mu_);
        if (!com_delete_rule(kRuleName)) {
            run_netsh(std::string("advfirewall firewall delete rule name=\"") + kRuleName + "\"");
        }
        log::info("isolate: outbound Internet restored");
        return true;
    }

    bool active() override {
        std::lock_guard lk(mu_);
        const RuleCheck st = com_check_rule(kRuleName, false);
        if (st != RuleCheck::com_failed) return st == RuleCheck::enforced;
        return run_netsh(std::string("advfirewall firewall show rule name=\"") + kRuleName + "\"") == 0;
    }

    bool set_network_lock(NetworkLock level, const std::vector<std::string>& exempt_hosts) override {
        std::lock_guard lk(mu_);
        if (!com_delete_rule(kLockRule)) {
            run_netsh(std::string("advfirewall firewall delete rule name=\"") + kLockRule + "\"");
        }
        lock_ = NetworkLock::off;
        if (level == NetworkLock::off) return true;
        const auto exempt = exempt_ips(exempt_hosts);
        const std::string remote = build_blocked_remote(exempt);
        const bool udp_443 = (level == NetworkLock::observe);

        bool ok = com_upsert_block_rule(kLockRule, remote, udp_443);
        if (!ok) {
            // observe: QUIC only, so browsers fall back to TCP through the proxy; strict: everything public.
            const std::string proto = udp_443 ? "protocol=UDP remoteport=443" : "protocol=any";
            run_netsh("advfirewall set allprofiles state on");
            const int rc = run_netsh(std::string("advfirewall firewall add rule name=\"") + kLockRule +
                                     "\" dir=out action=block enable=yes profile=any " + proto +
                                     " remoteip=" + remote);
            ok = (rc == 0);
            if (!ok) {
                log::error("network lock: firewall add rule failed (netsh exit {})", rc);
                return false;
            }
        }
        lock_ = level;
        log::info("network lock: {} ({} exempt address(es))", to_string(level), exempt.size());
        return true;
    }

    NetworkLock network_lock() override {
        std::lock_guard lk(mu_);
        if (lock_ == NetworkLock::off) return NetworkLock::off;
        const RuleCheck st = com_check_rule(kLockRule, lock_ == NetworkLock::observe);
        if (st != RuleCheck::com_failed) return st == RuleCheck::enforced ? lock_ : NetworkLock::off;
        return run_netsh(std::string("advfirewall firewall show rule name=\"") + kLockRule + "\"") == 0
                   ? lock_ : NetworkLock::off;
    }

private:
    // Resolved now (before a block exists); remembered because DNS may be unreachable later. Caller holds mu_.
    std::vector<std::string> exempt_ips(const std::vector<std::string>& hosts) {
        for (const auto& h : hosts) {
            auto ips = resolve_host_ips(h, AF_UNSPEC);
            if (!ips.empty()) known_ips_[h] = std::move(ips);
        }
        std::set<std::string> out;
        for (const auto& h : hosts)
            if (auto it = known_ips_.find(h); it != known_ips_.end()) out.insert(it->second.begin(), it->second.end());
        return {out.begin(), out.end()};
    }

    std::mutex mu_;
    std::map<std::string, std::vector<std::string>> known_ips_;
    NetworkLock lock_ = NetworkLock::off;
};

}  // namespace

std::unique_ptr<INetworkIsolator> make_network_isolator() { return std::make_unique<NetworkIsolator>(); }
std::vector<std::string> resolve_ipv4_for_tests(const std::string& host) { return resolve_host_ips(host, AF_INET); }
std::string blocked_remote_for_tests(const std::vector<std::string>& exempt_ips) {
    return build_blocked_remote(exempt_ips);
}
bool firewall_rule_enforced_for_tests(bool enabled, long action, long direction, long protocol,
                                      const std::wstring& remote_ports, bool expect_udp_443) {
    return rule_props_enforced(enabled, action, direction, protocol, remote_ports, expect_udp_443);
}

}  // namespace xg::win
