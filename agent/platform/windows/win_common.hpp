#pragma once
#include <windows.h>

#include <map>
#include <set>
#include <string>

#include "xg/interfaces.hpp"

namespace xg::win {

std::string to_utf8(const std::wstring& w);
std::wstring to_wide(const std::string& s);
std::string last_error_text(DWORD err = GetLastError());
/// Full image path of a process ("" if not accessible).
std::string process_image(DWORD pid);
std::string process_user(DWORD pid);
std::string profiles_dir();

std::unique_ptr<IProcessMonitor> make_process_monitor();
/// Process node used to walk descendant trees safely in ProcessMonitor::kill (BUG-33).
struct ProcTreeNode {
    DWORD pid = 0;
    DWORD ppid = 0;
    uint64_t start_time = 0;
    std::string exe_name;
};
std::vector<ProcTreeNode> collect_kill_descendants_for_tests(DWORD root_pid, uint64_t root_start,
                                                             const std::vector<ProcTreeNode>& all,
                                                             const std::set<std::string>& kill_exempt);
std::unique_ptr<INetworkMonitor> make_network_monitor();
/// Bounded per-5-tuple TLS SNI table for Windows AI traffic matching (BUG-19 Option A).
struct SniFlowTable {
    static constexpr int64_t kTtlMs = 5 * 60 * 1000;
    static constexpr int64_t kClosedGraceMs = 15 * 1000;
    static constexpr size_t kMaxEntries = 2048;

    struct Entry {
        std::string domain;
        int64_t seen_ms = 0;
    };

    static std::string make_key(uint16_t local_port, const std::string& remote_ip, uint16_t remote_port);
    void observe(const std::string& key, const std::string& sni, bool is_ai_domain, int64_t now_ms);
    std::string match_live(const std::string& key, int64_t now_ms);
    void prune(const std::set<std::string>& live_keys, int64_t now_ms);
    size_t size() const { return entries_.size(); }

private:
    std::map<std::string, Entry> entries_;
};
std::unique_ptr<INetworkIsolator> make_network_isolator();
std::vector<std::string> resolve_ipv4_for_tests(const std::string& host);
std::string blocked_remote_for_tests(const std::vector<std::string>& exempt_ips);
bool firewall_rule_enforced_for_tests(bool enabled, long action, long direction, long protocol,
                                      const std::wstring& remote_ports, bool expect_udp_443);
std::unique_ptr<IDeviceMonitor> make_device_monitor();
std::string device_path_to_instance_id_for_tests(const std::string& sym_link);
bool extract_usb_vid_pid_for_tests(const std::string& id, std::string& vid, std::string& pid);
std::optional<DeviceInfo> parse_usbstor_with_parent_for_tests(const std::string& sym_link, const char* action,
                                                              const std::string& parent_dev_id);
std::unique_ptr<IExtensionScanner> make_extension_scanner();
std::unique_ptr<IFileWatcher> make_file_watcher();
std::unique_ptr<ISystemInfo> make_system_info();
std::unique_ptr<ISystemInfo> make_system_info_for_tests(HKEY root, std::wstring key_prefix,
                                                        bool cleanup_on_destroy = true);
std::unique_ptr<IGpuMonitor> make_gpu_monitor();
std::unique_ptr<IServiceHost> make_service_host();
std::unique_ptr<IHelperLauncher> make_helper_launcher(std::string helper_path);
using HelperSpawnFn = std::function<bool(const UserSession&, HANDLE&, DWORD&)>;
std::unique_ptr<IHelperLauncher> make_helper_launcher_for_tests(std::string helper_path, int64_t connect_timeout_ms,
                                                                HelperSpawnFn spawner);
std::unique_ptr<IIpcServer> make_ipc_server(std::string allowed_exe);
std::unique_ptr<IIpcClient> make_ipc_client();
std::unique_ptr<IIpcClient> make_ipc_client_for_tests(DWORD write_timeout_ms);
std::unique_ptr<ITrustStore> make_trust_store();
std::unique_ptr<IAgentUpgrader> make_agent_upgrader();
/// Builds the quoted silent NSIS command line (`"<path>" /S`); empty if `installer_path` has unsafe chars.
std::wstring build_windows_upgrade_cmdline(const std::string& installer_path);
using WinUpgradeSpawnFn =
    std::function<bool(const std::wstring& app, const std::wstring& cmdline, const std::wstring& work_dir,
                       DWORD flags, std::string& err)>;
std::unique_ptr<IAgentUpgrader> make_agent_upgrader_for_tests(std::string base_dir, bool enforce_admin_acl,
                                                              WinUpgradeSpawnFn spawner = {});

std::unique_ptr<IWindowMonitor> make_window_monitor();
std::unique_ptr<IClipboardMonitor> make_clipboard_monitor();
std::unique_ptr<IInputTimingMonitor> make_input_monitor();
/// Helper for unit-testing Windows WH_KEYBOARD_LL held-key auto-repeat filtering (BUG-29).
bool filter_ll_key_for_tests(uint8_t held[256], WPARAM wp, DWORD vk, DWORD flags);
std::unique_ptr<IStudentUi> make_student_ui();
/// Test hooks for Windows TrayUi (BUG-25 + BUG-36) avoiding real shell/MessageBox side effects.
struct TrayIconSnapshot {
    UINT flags = 0;
    DWORD info_flags = 0;
    std::wstring tip;
    std::wstring info_title;
    std::wstring info_body;
};
struct TrayTestHooks {
    std::function<bool(const TrayIconSnapshot&)> on_add;
    std::function<bool(const TrayIconSnapshot&)> on_modify;
    std::function<void()> on_delete;
    std::function<void()> on_set_version;
    std::function<void(const std::wstring& title, const std::wstring& body, bool urgent)> on_dialog;
    std::function<void()> on_cancel_dialog;
    int64_t retry_interval_ms = 2000;
};
std::unique_ptr<IStudentUi> make_student_ui_for_tests(TrayTestHooks hooks, HWND* out_hwnd = nullptr,
                                                      UINT* out_taskbar_msg = nullptr);
std::unique_ptr<IHelperSystem> make_helper_system();
std::unique_ptr<IHelperSystem> make_helper_system_for_tests(
    HKEY root, std::wstring internet_settings_key, std::wstring managed_key, bool notify_wininet = false,
    std::wstring policies_system_key = L"Software\\Microsoft\\Windows\\CurrentVersion\\Policies\\System");
bool probe_clipboard(PasteInfo& out);

}  // namespace xg::win
