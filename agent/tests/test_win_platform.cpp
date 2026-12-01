#ifdef _WIN32

#include <catch2/catch_test_macros.hpp>

#include <algorithm>
#include <atomic>
#include <chrono>
#include <condition_variable>
#include <cstdlib>
#include <filesystem>
#include <fstream>
#include <mutex>
#include <string>
#include <thread>
#include <vector>

#include "win_common.hpp"
#include <netfw.h>
#include <shellapi.h>
#include "xg/ipc_framing.hpp"
#include "xg/policy.hpp"
#include "xg/spsc_ring.hpp"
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

namespace {

struct EnvGuard {
    std::string name;
    bool had_old = false;
    std::string old_val;
    EnvGuard(std::string n, const char* val) : name(std::move(n)) {
        if (const char* cur = std::getenv(name.c_str())) {
            had_old = true;
            old_val = cur;
        }
        _putenv_s(name.c_str(), val ? val : "");
    }
    ~EnvGuard() { _putenv_s(name.c_str(), had_old ? old_val.c_str() : ""); }
};

}  // namespace

TEST_CASE("Windows IPC handles concurrent sends, receives, and disconnects without racing handles (BUG-12)", "[bug12]") {
    EnvGuard allow("XG_IPC_ALLOW_ANY", "1");
    const std::string pipe = "\\\\.\\pipe\\XephyGuardTest_" + random_hex(6);

    std::atomic<int> srv_lines{0}, srv_frames{0}, peers_up{0}, peers_down{0};
    auto server = win::make_ipc_server("unused.exe");
    server->set_frame_handler([&](const IIpcServer::Peer&, std::string&&) { srv_frames.fetch_add(1); });
    REQUIRE(server->start(
        pipe, [&](const IIpcServer::Peer&, const std::string&) { srv_lines.fetch_add(1); },
        [&](const IIpcServer::Peer&, bool up) { (up ? peers_up : peers_down).fetch_add(1); }));

    auto client = win::make_ipc_client();
    bool connected = false;
    for (int i = 0; i < 40 && !connected; ++i) {
        connected = client->connect(pipe);
        if (!connected) std::this_thread::sleep_for(std::chrono::milliseconds(25));
    }
    REQUIRE(connected);
    for (int i = 0; i < 40 && peers_up.load() == 0; ++i) std::this_thread::sleep_for(std::chrono::milliseconds(10));
    REQUIRE(peers_up.load() == 1);

    // Hammer client->send from 4 threads while server broadcasts and client receives concurrently.
    std::vector<std::thread> senders;
    for (int t = 0; t < 4; ++t) {
        senders.emplace_back([&, t] {
            for (int i = 0; i < 30; ++i) {
                client->send("{\"t\":\"ping\",\"th\":" + std::to_string(t) + ",\"i\":" + std::to_string(i) + "}\n");
                if (i % 5 == 0) ipc::send_screen_frame(*client, std::string(1024, 'x'));
            }
        });
    }
    std::atomic<bool> stop_bcast{false};
    std::thread bcast([&] {
        while (!stop_bcast.load()) {
            server->broadcast("{\"t\":\"pong\"}\n");
            std::this_thread::sleep_for(std::chrono::milliseconds(1));
        }
    });

    int client_pongs = 0;
    const auto deadline = std::chrono::steady_clock::now() + std::chrono::seconds(3);
    while (std::chrono::steady_clock::now() < deadline && (srv_lines.load() < 120 || client_pongs == 0)) {
        if (auto msg = client->receive(20); msg && msg->find("pong") != std::string::npos) ++client_pongs;
    }
    for (auto& th : senders) th.join();

    // Disconnect client while server is still actively broadcasting (tests BUG-12 server close_mu vs write_mu).
    client->close();
    CHECK_FALSE(client->connected());
    std::this_thread::sleep_for(std::chrono::milliseconds(50));
    stop_bcast.store(true);
    bcast.join();

    CHECK(srv_lines.load() == 120);
    CHECK(client_pongs > 0);
    for (int i = 0; i < 40 && peers_down.load() == 0; ++i) std::this_thread::sleep_for(std::chrono::milliseconds(10));
    CHECK(peers_down.load() == 1);
    server->stop();
}

TEST_CASE("Windows IpcClient times out stalled writes without blocking callers or deadlocking receive (BUG-12)",
          "[bug12]") {
    EnvGuard allow("XG_IPC_ALLOW_ANY", "1");
    const std::string pipe = "\\\\.\\pipe\\XephyGuardTestStall_" + random_hex(6);
    const std::wstring wpipe = win::to_wide(pipe);

    HANDLE srv = CreateNamedPipeW(wpipe.c_str(), PIPE_ACCESS_DUPLEX | FILE_FLAG_OVERLAPPED,
                                  PIPE_TYPE_BYTE | PIPE_READMODE_BYTE | PIPE_WAIT, 1, 4096, 4096, 0, nullptr);
    REQUIRE(srv != INVALID_HANDLE_VALUE);

    auto client = win::make_ipc_client_for_tests(150);
    REQUIRE(client->connect(pipe));

    // Start a blocking receive() on another thread to ensure writer-side close wakes it cleanly without deadlock.
    std::atomic<bool> recv_done{false};
    std::thread reader([&] {
        (void)client->receive(3000);
        recv_done.store(true);
    });

    // Overflow the 4 KiB pipe buffer with an unread server; send() must remain non-blocking.
    const std::string big_ctrl = "{\"t\":\"big\",\"d\":\"" + std::string(16384, 'a') + "\"}\n";
    const auto t0 = std::chrono::steady_clock::now();
    for (int i = 0; i < 4; ++i) client->send(big_ctrl);
    const auto enqueue_ms =
        std::chrono::duration_cast<std::chrono::milliseconds>(std::chrono::steady_clock::now() - t0).count();
    CHECK(enqueue_ms < 100);

    // Writer hits the 150 ms write timeout, closes the client, and wakes receive().
    for (int i = 0; i < 40 && (client->connected() || !recv_done.load()); ++i)
        std::this_thread::sleep_for(std::chrono::milliseconds(25));
    CHECK_FALSE(client->connected());
    CHECK(recv_done.load());
    reader.join();
    CloseHandle(srv);
}

TEST_CASE("SpscRing preserves FIFO order, drops on overflow, and handles SPSC concurrency (BUG-13)", "[bug13]") {
    SpscRing<int, 8> ring;
    for (int i = 0; i < 7; ++i) CHECK(ring.push(i));
    CHECK_FALSE(ring.push(999));  // capacity 8 holds 7 items before full
    int v = -1;
    for (int i = 0; i < 7; ++i) {
        REQUIRE(ring.pop(v));
        CHECK(v == i);
    }
    CHECK_FALSE(ring.pop(v));

    SpscRing<int, 256> concurrent;
    constexpr int kCount = 5000;
    std::atomic<int> received{0};
    std::atomic<bool> ordered{true};
    std::thread consumer([&] {
        int last = -1;
        while (received.load() < kCount) {
            int x = 0;
            if (concurrent.pop(x)) {
                if (x <= last) ordered.store(false);
                last = x;
                received.fetch_add(1);
            } else {
                std::this_thread::yield();
            }
        }
    });
    for (int i = 0; i < kCount; ++i) {
        while (!concurrent.push(i)) std::this_thread::yield();
    }
    consumer.join();
    CHECK(ordered.load());
    CHECK(received.load() == kCount);
}

TEST_CASE("Background-priority screen frames do not stall control IPC sends (BUG-13)", "[bug13]") {
    EnvGuard allow("XG_IPC_ALLOW_ANY", "1");
    const std::string pipe = "\\\\.\\pipe\\XephyGuardTestPrio_" + random_hex(6);

    std::atomic<int> ctrl_rx{0};
    auto server = win::make_ipc_server("unused.exe");
    server->set_frame_handler([](const IIpcServer::Peer&, std::string&&) {});
    REQUIRE(server->start(
        pipe, [&](const IIpcServer::Peer&, const std::string&) { ctrl_rx.fetch_add(1); },
        [](const IIpcServer::Peer&, bool) {}));

    auto client = win::make_ipc_client();
    bool connected = false;
    for (int i = 0; i < 40 && !connected; ++i) {
        connected = client->connect(pipe);
        if (!connected) std::this_thread::sleep_for(std::chrono::milliseconds(25));
    }
    REQUIRE(connected);

    std::atomic<bool> stop_bg{false};
    std::thread bg_encoder([&] {
        SetThreadPriority(GetCurrentThread(), THREAD_MODE_BACKGROUND_BEGIN);
        const std::string big_frame(256 * 1024, 'F');
        while (!stop_bg.load()) {
            ipc::send_screen_frame(*client, big_frame);
        }
        SetThreadPriority(GetCurrentThread(), THREAD_MODE_BACKGROUND_END);
    });

    const auto t0 = std::chrono::steady_clock::now();
    for (int i = 0; i < 20; ++i) {
        CHECK(client->send("{\"t\":\"window\",\"app\":\"code\",\"title\":\"a.cpp\",\"pid\":1}\n"));
    }
    const auto send_ms =
        std::chrono::duration_cast<std::chrono::milliseconds>(std::chrono::steady_clock::now() - t0).count();
    CHECK(send_ms < 200);

    for (int i = 0; i < 60 && ctrl_rx.load() < 20; ++i) std::this_thread::sleep_for(std::chrono::milliseconds(25));
    stop_bg.store(true);
    bg_encoder.join();

    CHECK(ctrl_rx.load() == 20);
    client->close();
    server->stop();
}

TEST_CASE("Windows InputMonitor starts and stops cleanly with lock-free hook dispatch (BUG-13)", "[bug13]") {
    auto mon = win::make_input_monitor();
    REQUIRE(mon->available());
    REQUIRE(mon->start([](int64_t, bool, bool) {}));
    std::this_thread::sleep_for(std::chrono::milliseconds(30));
    mon->stop();
    mon->stop();  // idempotent
}

TEST_CASE("Windows WindowMonitor and probe_clipboard operate concurrently without race or extra sleep (BUG-16)",
          "[bug16]") {
    auto win_mon = win::make_window_monitor();
    REQUIRE(win_mon->available());
    REQUIRE(win_mon->start([](const WindowInfo&) {}));
    std::atomic<bool> stop{false};
    std::thread prober([&] {
        for (int i = 0; i < 5 && !stop.load(); ++i) {
            PasteInfo pi;
            (void)win::probe_clipboard(pi);
        }
    });
    std::this_thread::sleep_for(std::chrono::milliseconds(30));
    stop.store(true);
    prober.join();
    win_mon->stop();
}

TEST_CASE("Windows FileWatcher deduplicates dirs, tracks running total_bytes, and cancels overlapped IO safely (BUG-17)",
          "[bug17]") {
    namespace fs = std::filesystem;
    const fs::path root = fs::temp_directory_path() / ("xg-fw-test-" + random_hex(6));
    fs::create_directories(root);
    // Pre-existing file so initial walk seeds total_bytes = 10.
    {
        std::ofstream f(root / "seed.txt", std::ios::binary);
        f << "0123456789";
    }

    std::string fwd_slash = root.string();
    std::replace(fwd_slash.begin(), fwd_slash.end(), '\\', '/');
    std::string lower_path = to_lower(root.string());

    std::mutex mu;
    std::vector<FileActivity> events;
    auto fw = win::make_file_watcher();
    // Pass 3 equivalent spellings of the same folder; must deduplicate to 1 watcher thread.
    REQUIRE(fw->watch({root.string(), fwd_slash, lower_path}, [&](const FileActivity& a) {
        std::lock_guard lk(mu);
        events.push_back(a);
    }));
    std::this_thread::sleep_for(std::chrono::milliseconds(80));

    // Create a 5-byte file: expect total_bytes == 15 and no duplicate thread doubling events.
    const fs::path added = root / "work.cpp";
    {
        std::ofstream f(added, std::ios::binary);
        f << "hello";
    }
    for (int i = 0; i < 40; ++i) {
        {
            std::lock_guard lk(mu);
            if (!events.empty() && events.back().total_bytes == 15) break;
        }
        std::this_thread::sleep_for(std::chrono::milliseconds(25));
    }
    {
        std::lock_guard lk(mu);
        REQUIRE_FALSE(events.empty());
        CHECK(events.back().total_bytes == 15);
        int created_count = 0;
        for (const auto& e : events)
            if (e.action == "created" && e.file_ext == "cpp") ++created_count;
        CHECK(created_count == 1);
    }

    // Delete the file: running total_bytes returns to 10.
    fs::remove(added);
    for (int i = 0; i < 40; ++i) {
        {
            std::lock_guard lk(mu);
            if (!events.empty() && events.back().action == "deleted") break;
        }
        std::this_thread::sleep_for(std::chrono::milliseconds(25));
    }
    {
        std::lock_guard lk(mu);
        CHECK(events.back().action == "deleted");
        CHECK(events.back().total_bytes == 10);
    }

    // Repeated stop/watch cycles exercise CancelIoEx + GetOverlappedResult(..., TRUE) cleanup.
    for (int i = 0; i < 5; ++i) {
        fw->stop();
        REQUIRE(fw->watch({root.string()}, [](const FileActivity&) {}));
    }
    fw->stop();
    fs::remove_all(root);
}

TEST_CASE("Windows IpcServer allows helper reconnects even when a closed/rogue client holds a pipe handle (BUG-03)",
          "[bug03]") {
    EnvGuard allow("XG_IPC_ALLOW_ANY", "1");
    const std::string pipe = "\\\\.\\pipe\\XephyGuardTestBug03_" + random_hex(6);
    const std::wstring wpipe = win::to_wide(pipe);

    std::atomic<int> peers_down{0}, rx_lines{0};
    auto server = win::make_ipc_server("unused.exe");
    REQUIRE(server->start(
        pipe, [&](const IIpcServer::Peer&, const std::string&) { rx_lines.fetch_add(1); },
        [&](const IIpcServer::Peer&, bool up) {
            if (!up) peers_down.fetch_add(1);
        }));

    // Connect a rogue client handle, trigger a server-side disconnect (bad binary framing), and KEEP the handle open.
    constexpr DWORD kClientAccess = FILE_READ_DATA | FILE_WRITE_DATA | FILE_READ_ATTRIBUTES | READ_CONTROL | SYNCHRONIZE;
    HANDLE rogue = INVALID_HANDLE_VALUE;
    for (int i = 0; i < 40 && rogue == INVALID_HANDLE_VALUE; ++i) {
        rogue = CreateFileW(wpipe.c_str(), kClientAccess, 0, nullptr, OPEN_EXISTING, 0, nullptr);
        if (rogue == INVALID_HANDLE_VALUE) std::this_thread::sleep_for(std::chrono::milliseconds(25));
    }
    REQUIRE(rogue != INVALID_HANDLE_VALUE);
    const unsigned char bad_frame[] = {0x00, 0xFF, 0x00, 0x00, 0x00, 0x01, 'x'};
    DWORD written = 0;
    CHECK(WriteFile(rogue, bad_frame, sizeof bad_frame, &written, nullptr) != FALSE);

    // Wait until server drops the rogue connection (conns_ is now empty while `rogue` still holds its client HANDLE).
    for (int i = 0; i < 40 && peers_down.load() == 0; ++i) std::this_thread::sleep_for(std::chrono::milliseconds(25));
    REQUIRE(peers_down.load() == 1);

    // A legitimate helper must still reconnect immediately even though `rogue` has NOT closed its handle.
    auto client = win::make_ipc_client();
    REQUIRE(client->connect(pipe));
    REQUIRE(client->send("{\"t\":\"ping\"}\n"));
    for (int i = 0; i < 40 && rx_lines.load() == 0; ++i) std::this_thread::sleep_for(std::chrono::milliseconds(25));
    CHECK(rx_lines.load() == 1);

    client->close();
    CloseHandle(rogue);
    server->stop();
}

TEST_CASE("Windows HelperLauncher kills and relaunches spawned helper that fails to connect before timeout (BUG-04)",
          "[bug04]") {
    std::vector<HANDLE> dup_handles;
    int spawns = 0;
    auto spawner = [&](const UserSession&, HANDLE& out_proc, DWORD& out_pid) -> bool {
        STARTUPINFOW si{};
        si.cb = sizeof si;
        PROCESS_INFORMATION pi{};
        std::wstring cmd = L"C:\\Windows\\System32\\ping.exe -n 30 127.0.0.1";
        if (!CreateProcessW(nullptr, cmd.data(), nullptr, nullptr, FALSE, CREATE_NO_WINDOW, nullptr, nullptr, &si, &pi))
            return false;
        CloseHandle(pi.hThread);
        HANDLE dup = nullptr;
        DuplicateHandle(GetCurrentProcess(), pi.hProcess, GetCurrentProcess(), &dup,
                        SYNCHRONIZE | PROCESS_TERMINATE, FALSE, 0);
        if (dup) dup_handles.push_back(dup);
        out_proc = pi.hProcess;
        out_pid = pi.dwProcessId;
        ++spawns;
        return true;
    };

    auto launcher = win::make_helper_launcher_for_tests("unused.exe", /*connect_timeout_ms=*/120, spawner);
    const std::vector<UserSession> sessions{{"student", "C:\\Users\\student", 1, "console", "console", true}};

    // Initial launch.
    CHECK(launcher->ensure_helpers(sessions, {}) == 1);
    CHECK(spawns == 1);
    // Before timeout: still starting, must not relaunch.
    CHECK(launcher->ensure_helpers(sessions, {}) == 0);
    CHECK(spawns == 1);

    // Past timeout without connecting: first process is terminated and a second is launched.
    std::this_thread::sleep_for(std::chrono::milliseconds(160));
    CHECK(launcher->ensure_helpers(sessions, {}) == 1);
    CHECK(spawns == 2);
    REQUIRE(dup_handles.size() == 2);
    CHECK(WaitForSingleObject(dup_handles[0], 1000) == WAIT_OBJECT_0);

    // Clean up second dummy child process.
    TerminateProcess(dup_handles[1], 0);
    WaitForSingleObject(dup_handles[1], 1000);
    for (HANDLE h : dup_handles) CloseHandle(h);
}

TEST_CASE("Windows DisableTaskMgr is written only by SystemInfo (HKLM), never by HelperSystem (HKCU) (BUG-05)",
          "[bug05]") {
    TempRegTree tmp;
    const std::wstring inet = tmp.prefix() + L"Internet Settings";
    const std::wstring managed = tmp.prefix() + L"XephyGuard";
    const std::wstring hkcu_pol = tmp.prefix() + L"Policies\\System";
    const std::wstring hklm_pol = tmp.prefix() + L"SOFTWARE\\Microsoft\\Windows\\CurrentVersion\\Policies\\System";

    auto reg_has_dword = [](const std::wstring& subkey, const wchar_t* name, DWORD* out_val = nullptr) {
        HKEY hk = nullptr;
        if (RegOpenKeyExW(HKEY_CURRENT_USER, subkey.c_str(), 0, KEY_QUERY_VALUE, &hk) != ERROR_SUCCESS) return false;
        DWORD type = 0, val = 0, bytes = sizeof(val);
        const bool ok = RegQueryValueExW(hk, name, nullptr, &type, reinterpret_cast<BYTE*>(&val), &bytes) ==
                            ERROR_SUCCESS &&
                        type == REG_DWORD;
        RegCloseKey(hk);
        if (ok && out_val) *out_val = val;
        return ok;
    };

    // Helper must never write DisableTaskMgr into HKCU.
    auto helper = win::make_helper_system_for_tests(HKEY_CURRENT_USER, inet, managed, false, hkcu_pol);
    helper->set_taskmgr_disabled(true);
    CHECK_FALSE(reg_has_dword(hkcu_pol, L"DisableTaskMgr"));

    // If a legacy helper version left HKCU DisableTaskMgr behind, set_taskmgr_disabled(false) clears it.
    {
        HKEY hk = nullptr;
        REQUIRE(RegCreateKeyExW(HKEY_CURRENT_USER, hkcu_pol.c_str(), 0, nullptr, 0, KEY_SET_VALUE, nullptr, &hk,
                                nullptr) == ERROR_SUCCESS);
        DWORD one = 1;
        REQUIRE(RegSetValueExW(hk, L"DisableTaskMgr", 0, REG_DWORD, reinterpret_cast<const BYTE*>(&one), sizeof(one)) ==
                ERROR_SUCCESS);
        RegCloseKey(hk);
    }
    REQUIRE(reg_has_dword(hkcu_pol, L"DisableTaskMgr"));
    helper->set_taskmgr_disabled(false);
    CHECK_FALSE(reg_has_dword(hkcu_pol, L"DisableTaskMgr"));

    // Service-side SystemInfo still enforces DisableTaskMgr in its machine policy tree and clears it cleanly.
    auto sys = win::make_system_info_for_tests(HKEY_CURRENT_USER, tmp.prefix(), false);
    sys->set_exam_mode(true);
    DWORD val = 0;
    REQUIRE(reg_has_dword(hklm_pol, L"DisableTaskMgr", &val));
    CHECK(val == 1);
    sys->set_exam_mode(false);
    CHECK_FALSE(reg_has_dword(hklm_pol, L"DisableTaskMgr"));
}

TEST_CASE("Windows SniFlowTable enforces 5-tuple matching, TTL, cap, and port-reuse clearing (BUG-19)") {
    win::SniFlowTable tbl;
    const std::string cdn_ip = "104.18.32.47";
    const std::string k_ai = win::SniFlowTable::make_key(50001, cdn_ip, 443);
    const std::string k_benign = win::SniFlowTable::make_key(50002, cdn_ip, 443);

    tbl.observe(k_ai, "chatgpt.com", true, 1000);
    // Exact 5-tuple matches; sibling connection to the same shared CDN IP must NOT match (Option A).
    CHECK(tbl.match_live(k_ai, 2000) == "chatgpt.com");
    CHECK(tbl.match_live(k_benign, 2000).empty());

    // Long-lived active socket refreshes TTL past 5 minutes.
    const int64_t t_mid = 1000 + win::SniFlowTable::kTtlMs - 1000;
    CHECK(tbl.match_live(k_ai, t_mid) == "chatgpt.com");
    CHECK(tbl.match_live(k_ai, t_mid + 60000) == "chatgpt.com");

    // Ephemeral port reuse for a benign SNI immediately clears the prior AI entry.
    tbl.observe(k_ai, "stackoverflow.com", false, t_mid + 61000);
    CHECK(tbl.match_live(k_ai, t_mid + 62000).empty());

    // Prune drops closed sockets past grace window and expired entries.
    tbl.observe(k_ai, "claude.ai", true, 10000);
    tbl.prune({}, 10000 + win::SniFlowTable::kClosedGraceMs - 1);
    CHECK(tbl.size() == 1);  // still inside handshake grace window
    tbl.prune({}, 10000 + win::SniFlowTable::kClosedGraceMs + 1);
    CHECK(tbl.size() == 0);

    // Bounded size cap evicts oldest entries.
    for (size_t i = 0; i < win::SniFlowTable::kMaxEntries + 25; ++i) {
        const auto k = win::SniFlowTable::make_key(uint16_t(10000 + (i % 50000)),
                                                   "198.51.100." + std::to_string(i % 250), 443);
        tbl.observe(k, "api.openai.com", true, 100000 + int64_t(i));
    }
    CHECK(tbl.size() <= win::SniFlowTable::kMaxEntries);

    // NetworkMonitor starts and stops cleanly without closing the raw socket out from under sni_thread_.
    for (int i = 0; i < 3; ++i) {
        auto nm = win::make_network_monitor();
        nm->set_ai_domains({"chatgpt.com"});
        std::this_thread::sleep_for(std::chrono::milliseconds(20));
        nm->stop();
    }
}

TEST_CASE("Windows DeviceMonitor uses CM_Register_Notification, stops cleanly, and resolves USBSTOR VID/PID (BUG-18)") {
    CHECK(win::device_path_to_instance_id_for_tests(
              R"(\\?\USBSTOR#Disk&Ven_SanDisk&Prod_Ultra&Rev_1.00#4C53000123456789&0#{53f56307-b6bf-11d0-94f2-00a0c91efb8b})") ==
          R"(USBSTOR\Disk&Ven_SanDisk&Prod_Ultra&Rev_1.00\4C53000123456789&0)");

    auto d = win::parse_usbstor_with_parent_for_tests(
        R"(\\?\USBSTOR#Disk&Ven_SanDisk&Prod_Ultra&Rev_1.00#4C53000123456789&0#{53f56307-b6bf-11d0-94f2-00a0c91efb8b})",
        "add", R"(USB\VID_0781&PID_5583\4C53000123456789)");
    REQUIRE(d.has_value());
    CHECK(d->devclass == "usb_storage");
    CHECK(d->action == "add");
    CHECK(d->vendor_id == "0781");
    CHECK(d->product_id == "5583");
    CHECK(d->serial_hash.size() == 16);

    // Internal non-USBSTOR disks are ignored.
    CHECK_FALSE(win::parse_usbstor_with_parent_for_tests(
                    R"(\\?\SCSI#Disk&Ven_NVMe&Prod_SSD#4&1234&0&000000#{53f56307-b6bf-11d0-94f2-00a0c91efb8b})",
                    "add", R"(PCI\VEN_144D&DEV_A808\0000)")
                    .has_value());

    std::string vid, pid;
    CHECK_FALSE(win::extract_usb_vid_pid_for_tests("USB\\VID_ZZZZ&PID_12", vid, pid));
    CHECK(vid.empty());
    CHECK(pid.empty());

    // Repeated start + immediate stop exercises CM_Register_Notification / CM_Unregister_Notification without deadlock.
    auto dm = win::make_device_monitor();
    (void)dm->scan();
    for (int i = 0; i < 5; ++i) {
        REQUIRE(dm->start([](const DeviceInfo&) {}));
        dm->stop();
    }
}

TEST_CASE("Windows ProcessMonitor::kill walks full descendant tree with creation-time and kill_exempt guards (BUG-33)") {
    const auto exempt = Policy::default_for(Mode::test).kill_exempt;
    // Tree rooted at PID 100 (start_time = 1000):
    //   100 (ollama, t=1000)
    //    ├── 200 (llama-server, t=1050) -> child (KILL)
    //    │    ├── 300 (worker.exe, t=1100) -> grandchild (KILL)
    //    │    └── 301 (older-reused.exe, t=900) -> started BEFORE parent 200 (SKIP!)
    //    ├── 201 (conhost.exe, t=1010) -> in kill_exempt (SKIP!)
    //    │    └── 302 (child-of-exempt.exe, t=1020) -> under exempt process (SKIP!)
    //    ├── 202 (reused-pid.exe, t=500) -> started BEFORE root 100 (SKIP!)
    //    └── 203 (svchost.exe, t=1060) -> in kill_exempt (SKIP!)
    //   Plus a cycle (400 <-> 401 under 300) that must not loop forever.
    std::vector<win::ProcTreeNode> all = {
        {200, 100, 1050, R"(C:\Tools\llama-server.exe)"},
        {300, 200, 1100, "worker.exe"},
        {301, 200, 900, "older-reused.exe"},
        {201, 100, 1010, R"(C:\Windows\System32\conhost.exe)"},
        {302, 201, 1020, "child-of-exempt.exe"},
        {202, 100, 500, "reused-pid.exe"},
        {203, 100, 1060, R"(C:\Windows\System32\svchost.exe)"},
        {400, 300, 1200, "greatgrand.exe"},
        {300, 400, 1100, "worker.exe"},  // synthetic cycle back-edge
    };
    const auto got = win::collect_kill_descendants_for_tests(100, 1000, all, exempt);
    std::vector<DWORD> pids;
    for (const auto& n : got) pids.push_back(n.pid);
    CHECK(pids == std::vector<DWORD>{200, 300, 400});

    // Live safety checks on ProcessMonitor::kill: system PID 4 and self PID must never be killed.
    auto pm = win::make_process_monitor();
    CHECK_FALSE(pm->kill(4, 0));
    CHECK_FALSE(pm->kill(int64_t(GetCurrentProcessId()), 0));
}

TEST_CASE("Windows TrayUi uses hidden top-level window, retries NIM_ADD, handles TaskbarCreated, and caps instructor dialogs (BUG-25, BUG-36)") {
    std::mutex mu;
    std::condition_variable cv;
    bool shell_ready = false;
    int add_attempts = 0, add_ok = 0, set_ver_calls = 0, delete_calls = 0;
    std::wstring last_added_tip;
    std::vector<win::TrayIconSnapshot> modifies;

    int dialog_calls = 0;
    int active_dialogs = 0;
    int max_concurrent_dialogs = 0;
    bool hold_dialog = true;
    bool cancel_called = false;
    std::vector<std::wstring> dialog_bodies;

    win::TrayTestHooks hooks;
    hooks.retry_interval_ms = 25;
    hooks.on_add = [&](const win::TrayIconSnapshot& s) {
        std::lock_guard lk(mu);
        ++add_attempts;
        if (!shell_ready) return false;
        ++add_ok;
        last_added_tip = s.tip;
        return true;
    };
    hooks.on_set_version = [&] {
        std::lock_guard lk(mu);
        ++set_ver_calls;
    };
    hooks.on_modify = [&](const win::TrayIconSnapshot& s) {
        std::lock_guard lk(mu);
        modifies.push_back(s);
        return true;
    };
    hooks.on_delete = [&] {
        std::lock_guard lk(mu);
        ++delete_calls;
    };
    hooks.on_dialog = [&](const std::wstring&, const std::wstring& body, bool) {
        std::unique_lock lk(mu);
        ++dialog_calls;
        ++active_dialogs;
        max_concurrent_dialogs = (std::max)(max_concurrent_dialogs, active_dialogs);
        dialog_bodies.push_back(body);
        cv.notify_all();
        cv.wait(lk, [&] { return !hold_dialog; });
        --active_dialogs;
        cv.notify_all();
    };
    hooks.on_cancel_dialog = [&] {
        std::lock_guard lk(mu);
        cancel_called = true;
        hold_dialog = false;
        cv.notify_all();
    };

    HWND hwnd = nullptr;
    UINT taskbar_msg = 0;
    {
        auto ui = win::make_student_ui_for_tests(hooks, &hwnd, &taskbar_msg);
        REQUIRE(hwnd != nullptr);
        REQUIRE(taskbar_msg != 0);

        // Must be a hidden top-level window (NOT HWND_MESSAGE) so broadcast TaskbarCreated arrives.
        CHECK(GetParent(hwnd) == nullptr);
        CHECK((GetWindowLongW(hwnd, GWL_STYLE) & WS_VISIBLE) == 0);
        CHECK(FindWindowExW(HWND_MESSAGE, nullptr, L"XephyGuardTray", nullptr) != hwnd);

        // Initial NIM_ADD failed (explorer.exe not ready yet). Update indicator before shell is ready.
        CHECK(add_attempts == 1);
        CHECK(add_ok == 0);
        ui->set_indicator("Monitored · Test mode", "always_on");

        // Once explorer.exe becomes ready, pump() retries NIM_ADD and applies the latest tooltip text.
        {
            std::lock_guard lk(mu);
            shell_ready = true;
        }
        std::this_thread::sleep_for(std::chrono::milliseconds(40));
        ui->pump(0);
        CHECK(add_ok == 1);
        CHECK(set_ver_calls == 1);
        CHECK(last_added_tip == L"Monitored · Test mode");

        // Broadcast TaskbarCreated (explorer.exe restarted) re-adds the icon with the current tooltip.
        SendMessageW(hwnd, taskbar_msg, 0, 0);
        CHECK(add_ok == 2);
        CHECK(set_ver_calls == 2);
        CHECK(last_added_tip == L"Monitored · Test mode");

        // Routine rule warning (even urgent=true) shows tray balloon only — never spawns a modal dialog.
        ui->notify("XephyGuard notice", "Ollama was closed", true);
        CHECK(dialog_calls == 0);
        REQUIRE_FALSE(modifies.empty());
        CHECK((modifies.back().flags & NIF_INFO) != 0);
        CHECK(modifies.back().info_body == L"Ollama was closed");

        // Burst of direct instructor messages: at most 1 dialog open at a time, intermediate coalesced.
        ui->notify_dialog("Instructor", "First message", false);
        {
            std::unique_lock lk(mu);
            REQUIRE(cv.wait_for(lk, std::chrono::seconds(2), [&] { return dialog_calls == 1; }));
        }
        ui->notify_dialog("Instructor", "Skipped intermediate", false);
        ui->notify_dialog("Instructor", "Latest message", true);
        std::this_thread::sleep_for(std::chrono::milliseconds(30));
        CHECK(max_concurrent_dialogs == 1);

        // Release first dialog -> second (latest) dialog runs, then destructor cancels & joins cleanly.
        {
            std::lock_guard lk(mu);
            hold_dialog = false;
        }
        cv.notify_all();
        {
            std::unique_lock lk(mu);
            REQUIRE(cv.wait_for(lk, std::chrono::seconds(2), [&] { return dialog_calls == 2; }));
        }
        CHECK(dialog_bodies == std::vector<std::wstring>{L"First message", L"Latest message"});

        // Block a third dialog open and destroy TrayUi -> must cancel and join without hanging.
        {
            std::lock_guard lk(mu);
            hold_dialog = true;
        }
        ui->notify_dialog("Instructor", "Open at shutdown", false);
        {
            std::unique_lock lk(mu);
            REQUIRE(cv.wait_for(lk, std::chrono::seconds(2), [&] { return dialog_calls == 3 && active_dialogs == 1; }));
        }
    }

    CHECK(cancel_called);
    CHECK(max_concurrent_dialogs == 1);
    CHECK(delete_calls == 1);
    CHECK_FALSE(IsWindow(hwnd));
}

TEST_CASE("Windows helper resolves %LOCALAPPDATA%\\XephyGuard\\helper.log and TrayUi exits cleanly on WM_ENDSESSION / WM_QUIT (BUG-26)") {
    // 1. default_helper_log_path() uses %LOCALAPPDATA%\XephyGuard\helper.log and honours XG_HELPER_LOG.
    SetEnvironmentVariableW(L"XG_HELPER_LOG", nullptr);
    const std::string def_log = default_helper_log_path();
    REQUIRE_FALSE(def_log.empty());
    const std::filesystem::path def_p(def_log);
    CHECK(def_p.filename() == "helper.log");
    CHECK(def_p.parent_path().filename() == "XephyGuard");

    SetEnvironmentVariableW(L"XG_HELPER_LOG", L"C:\\Custom\\my-helper.log");
    CHECK(default_helper_log_path() == "C:\\Custom\\my-helper.log");
    SetEnvironmentVariableW(L"XG_HELPER_LOG", nullptr);

    // 2. WM_QUERYENDSESSION returns TRUE, WM_ENDSESSION(FALSE) does not quit, WM_ENDSESSION(TRUE) sets should_quit().
    win::TrayTestHooks hooks;
    hooks.on_add = [](const win::TrayIconSnapshot&) { return true; };
    hooks.on_set_version = [] {};
    hooks.on_delete = [] {};
    HWND hwnd = nullptr;
    {
        auto ui = win::make_student_ui_for_tests(hooks, &hwnd);
        REQUIRE(hwnd != nullptr);
        CHECK_FALSE(ui->should_quit());
        CHECK(SendMessageW(hwnd, WM_QUERYENDSESSION, 0, 0) == TRUE);
        CHECK_FALSE(ui->should_quit());

        SendMessageW(hwnd, WM_ENDSESSION, FALSE, 0);
        CHECK_FALSE(ui->should_quit());

        SendMessageW(hwnd, WM_ENDSESSION, TRUE, 0);
        CHECK(ui->should_quit());

        const auto t0 = std::chrono::steady_clock::now();
        ui->pump(2000);
        const auto elapsed = std::chrono::duration_cast<std::chrono::milliseconds>(
                                 std::chrono::steady_clock::now() - t0)
                                 .count();
        CHECK(elapsed < 250);
    }

    // 3. WM_QUIT posted to the helper UI thread exits pump() immediately and sets should_quit().
    {
        auto ui = win::make_student_ui_for_tests(hooks, &hwnd);
        REQUIRE(hwnd != nullptr);
        CHECK_FALSE(ui->should_quit());
        PostThreadMessageW(GetCurrentThreadId(), WM_QUIT, 0, 0);
        const auto t0 = std::chrono::steady_clock::now();
        ui->pump(2000);
        const auto elapsed = std::chrono::duration_cast<std::chrono::milliseconds>(
                                 std::chrono::steady_clock::now() - t0)
                                 .count();
        CHECK(ui->should_quit());
        CHECK(elapsed < 250);
    }
}

TEST_CASE("Windows SystemInfo retries GetAdaptersAddresses, resolves session profile via GetUserProfileDirectoryW, and keeps set_lab_dns no-op (BUG-27)") {
    auto sys = win::make_system_info();
    const auto macs = sys->mac_addresses();
    for (const auto& m : macs) {
        CHECK(m.size() == 17);
        CHECK(m[2] == ':');
        CHECK(m[5] == ':');
    }

    // Current session home path should match the real %USERPROFILE% directory (via GetUserProfileDirectoryW).
    DWORD my_sid = 0;
    REQUIRE(ProcessIdToSessionId(GetCurrentProcessId(), &my_sid));
    const auto sessions = sys->sessions();
    const DWORD need = GetEnvironmentVariableW(L"USERPROFILE", nullptr, 0);
    if (need > 1) {
        std::wstring up(need, L'\0');
        const DWORD got = GetEnvironmentVariableW(L"USERPROFILE", up.data(), need);
        up.resize(got);
        const std::string expected_home = to_lower(win::to_utf8(up));
        bool matched_self = false;
        for (const auto& s : sessions) {
            if (s.uid == my_sid) {
                CHECK(to_lower(s.home) == expected_home);
                matched_self = true;
            }
        }
        if (my_sid != 0) CHECK(matched_self);
    }

    // set_lab_dns() is a documented no-op on Windows (Option A).
    CHECK_NOTHROW(sys->set_lab_dns("192.168.10.2"));
    CHECK_NOTHROW(sys->set_lab_dns(""));
}

TEST_CASE("Windows WH_KEYBOARD_LL filter ignores physical held-key auto-repeat and keeps injected keys (BUG-29)") {
    uint8_t held[256] = {};
    // Modifier keys are never counted.
    CHECK_FALSE(win::filter_ll_key_for_tests(held, WM_KEYDOWN, VK_CONTROL, 0));
    CHECK_FALSE(win::filter_ll_key_for_tests(held, WM_KEYDOWN, VK_LSHIFT, 0));

    // Physical key press counts once; repeated WM_KEYDOWN while held is ignored until WM_KEYUP.
    CHECK(win::filter_ll_key_for_tests(held, WM_KEYDOWN, 'A', 0));
    CHECK_FALSE(win::filter_ll_key_for_tests(held, WM_KEYDOWN, 'A', 0));
    CHECK_FALSE(win::filter_ll_key_for_tests(held, WM_KEYDOWN, 'A', 0));
    CHECK_FALSE(win::filter_ll_key_for_tests(held, WM_KEYUP, 'A', 0));
    CHECK(win::filter_ll_key_for_tests(held, WM_KEYDOWN, 'A', 0));

    // Injected SendInput/auto-typer keydowns are always counted.
    CHECK(win::filter_ll_key_for_tests(held, WM_KEYDOWN, 'B', LLKHF_INJECTED));
    CHECK(win::filter_ll_key_for_tests(held, WM_KEYDOWN, 'B', LLKHF_INJECTED));
}

TEST_CASE("Windows NetworkIsolator carves IPv6 CCC addresses and verifies COM firewall rule properties (BUG-31)") {
    const std::string remote = win::blocked_remote_for_tests({"203.0.113.5", "2001:db8::42"});
    CHECK(remote.find("203.0.113.4") != std::string::npos);
    CHECK(remote.find("203.0.113.6") != std::string::npos);
    CHECK(remote.find("2000::-2001:db8::41") != std::string::npos);
    CHECK(remote.find("2001:db8::43-3fff:ffff:ffff:ffff:ffff:ffff:ffff:ffff") != std::string::npos);

    // Enforced full-block outbound rule passes; disabled, allow, inbound, or wrong-protocol rules fail.
    CHECK(win::firewall_rule_enforced_for_tests(true, NET_FW_ACTION_BLOCK, NET_FW_RULE_DIR_OUT,
                                                NET_FW_IP_PROTOCOL_ANY, L"*", false));
    CHECK_FALSE(win::firewall_rule_enforced_for_tests(false, NET_FW_ACTION_BLOCK, NET_FW_RULE_DIR_OUT,
                                                      NET_FW_IP_PROTOCOL_ANY, L"*", false));
    CHECK_FALSE(win::firewall_rule_enforced_for_tests(true, NET_FW_ACTION_ALLOW, NET_FW_RULE_DIR_OUT,
                                                      NET_FW_IP_PROTOCOL_ANY, L"*", false));
    CHECK_FALSE(win::firewall_rule_enforced_for_tests(true, NET_FW_ACTION_BLOCK, NET_FW_RULE_DIR_IN,
                                                      NET_FW_IP_PROTOCOL_ANY, L"*", false));
    CHECK_FALSE(win::firewall_rule_enforced_for_tests(true, NET_FW_ACTION_BLOCK, NET_FW_RULE_DIR_OUT,
                                                      NET_FW_IP_PROTOCOL_UDP, L"443", false));

    // Observe-mode QUIC lock requires UDP + port 443.
    CHECK(win::firewall_rule_enforced_for_tests(true, NET_FW_ACTION_BLOCK, NET_FW_RULE_DIR_OUT,
                                                NET_FW_IP_PROTOCOL_UDP, L"443", true));
    CHECK_FALSE(win::firewall_rule_enforced_for_tests(true, NET_FW_ACTION_BLOCK, NET_FW_RULE_DIR_OUT,
                                                      NET_FW_IP_PROTOCOL_UDP, L"80", true));

    // Live in-process COM check on Windows must complete quickly without spawning netsh.
    auto iso = win::make_network_isolator();
    const auto t0 = std::chrono::steady_clock::now();
    (void)iso->active();
    const auto elapsed_ms = std::chrono::duration_cast<std::chrono::milliseconds>(
                                std::chrono::steady_clock::now() - t0)
                                .count();
    CHECK(elapsed_ms < 2000);
}

TEST_CASE("Windows AgentUpgrader validates staging dir, rejects reparse points, and builds silent NSIS launch (BUG-08.1)") {
    namespace fs = std::filesystem;

    // 1. Command-line construction quotes spaces and rejects embedded quotes/control chars.
    CHECK(win::build_windows_upgrade_cmdline("C:\\ProgramData\\XephyGuard\\updates\\XephyGuard-Setup-0.2.0.exe") ==
          L"\"C:\\ProgramData\\XephyGuard\\updates\\XephyGuard-Setup-0.2.0.exe\" /S");
    CHECK(win::build_windows_upgrade_cmdline("C:\\With Space\\XephyGuard-Setup-0.2.0.exe") ==
          L"\"C:\\With Space\\XephyGuard-Setup-0.2.0.exe\" /S");
    CHECK(win::build_windows_upgrade_cmdline("C:\\evil\" /D=C:\\bad.exe").empty());
    CHECK(win::build_windows_upgrade_cmdline("C:\\line\nbreak.exe").empty());
    CHECK(win::build_windows_upgrade_cmdline("").empty());

    // 2. ServicePlatform factory wires a live Windows upgrader.
    auto plat = make_service_platform(Config::defaults());
    CHECK(plat->upgrader != nullptr);

    const fs::path root = fs::temp_directory_path() / ("xg-win-upg-" + std::to_string(now_ms()));
    fs::create_directories(root);
    struct Cleanup {
        fs::path p;
        ~Cleanup() {
            std::error_code ec;
            fs::remove_all(p, ec);
        }
    } cleanup{root};

    std::wstring spawned_app, spawned_cmd, spawned_dir;
    DWORD spawned_flags = 0;
    int spawn_calls = 0;

    auto upg = win::make_agent_upgrader_for_tests(
        root.string(), false,
        [&](const std::wstring& app, const std::wstring& cmdline, const std::wstring& work_dir, DWORD flags,
            std::string&) {
            ++spawn_calls;
            spawned_app = app;
            spawned_cmd = cmdline;
            spawned_dir = work_dir;
            spawned_flags = flags;
            return true;
        });

    // 3. prepare_staging_dir creates updates/ and cleans stale files.
    const fs::path updates = root / "updates";
    fs::create_directories(updates);
    {
        std::ofstream stale(updates / "XephyGuard-Setup-0.1.0.exe", std::ios::binary);
        stale << "old";
    }
    std::string dir_out, err;
    REQUIRE(upg->prepare_staging_dir(dir_out, err));
    CHECK(err.empty());
    CHECK(fs::path(dir_out) == updates);
    CHECK_FALSE(fs::exists(updates / "XephyGuard-Setup-0.1.0.exe"));

    // 4. launch_upgrade rejects installers outside staging dir and launches valid staged installers detached.
    const fs::path outside = root / "XephyGuard-Setup-0.2.0.exe";
    {
        std::ofstream f(outside, std::ios::binary);
        f << "outside";
    }
    CHECK_FALSE(upg->launch_upgrade(outside.string(), "0.2.0", err));
    CHECK(spawn_calls == 0);

    const fs::path staged = updates / "XephyGuard-Setup-0.2.0.exe";
    {
        std::ofstream f(staged, std::ios::binary);
        f << "MZ-test";
    }
    REQUIRE(upg->launch_upgrade(staged.string(), "0.2.0", err));
    CHECK(spawn_calls == 1);
    CHECK(spawned_app == win::to_wide(staged.string()));
    CHECK(spawned_cmd == L"\"" + win::to_wide(staged.string()) + L"\" /S");
    CHECK(spawned_dir == win::to_wide(updates.string()));
    CHECK((spawned_flags & CREATE_BREAKAWAY_FROM_JOB) != 0);
    CHECK((spawned_flags & DETACHED_PROCESS) != 0);
    CHECK((spawned_flags & CREATE_NO_WINDOW) != 0);

    // 5. Unexpected subdirectory inside staging_dir is rejected.
    fs::create_directories(updates / "sub");
    CHECK_FALSE(upg->prepare_staging_dir(dir_out, err));
    fs::remove_all(updates / "sub");

    // 6. NTFS junction (reparse point) at updates/ is rejected.
    const fs::path decoy = root / "decoy";
    fs::create_directories(decoy);
    fs::remove_all(updates);
    std::wstring mklink = L"cmd.exe /c mklink /J \"" + win::to_wide(updates.string()) + L"\" \"" +
                          win::to_wide(decoy.string()) + L"\" >NUL 2>&1";
    STARTUPINFOW si{};
    si.cb = sizeof si;
    PROCESS_INFORMATION pi{};
    std::vector<wchar_t> cmdbuf(mklink.begin(), mklink.end());
    cmdbuf.push_back(L'\0');
    if (CreateProcessW(nullptr, cmdbuf.data(), nullptr, nullptr, FALSE, CREATE_NO_WINDOW, nullptr, nullptr, &si, &pi)) {
        WaitForSingleObject(pi.hProcess, 5000);
        CloseHandle(pi.hThread);
        CloseHandle(pi.hProcess);
        const DWORD jattrs = GetFileAttributesW(win::to_wide(updates.string()).c_str());
        if (jattrs != INVALID_FILE_ATTRIBUTES && (jattrs & FILE_ATTRIBUTE_REPARSE_POINT) != 0) {
            CHECK_FALSE(upg->prepare_staging_dir(dir_out, err));
            CHECK(err.find("reparse point") != std::string::npos);
            RemoveDirectoryW(win::to_wide(updates.string()).c_str());
        }
    }
}

#endif
