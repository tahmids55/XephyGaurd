// Named-pipe IPC (\\.\pipe\XephyGuardHelper). The service verifies each client's image path and
// session; the pipe DACL lets authenticated users read/write data but not create server instances, the first
// instance is created with FILE_FLAG_FIRST_PIPE_INSTANCE, and the helper checks that the server is the agent
// running in session 0 (I-AGENT-5).
#include "win_common.hpp"  // must precede other Windows SDK headers
#include <sddl.h>
#include <wtsapi32.h>

#include <atomic>
#include <chrono>
#include <condition_variable>
#include <cstdlib>
#include <deque>
#include <map>
#include <memory>
#include <mutex>
#include <thread>
#include <vector>

#include "xg/ipc_framing.hpp"
#include "xg/ipc_messages.hpp"
#include "xg/log.hpp"
#include "xg/util.hpp"

namespace xg::win {
namespace {

constexpr DWORD kDefaultWriteTimeoutMs = 2000;

bool overlapped_write(HANDLE h, const std::string& s, DWORD timeout_ms = kDefaultWriteTimeoutMs,
                      HANDLE cancel_ev = nullptr) {
    if (!h || h == INVALID_HANDLE_VALUE) return false;
    if (s.empty()) return true;
    OVERLAPPED ov{};
    ov.hEvent = CreateEventW(nullptr, TRUE, FALSE, nullptr);
    if (!ov.hEvent) return false;
    DWORD n = 0;
    BOOL ok = WriteFile(h, s.data(), DWORD(s.size()), nullptr, &ov);
    if (!ok) {
        if (GetLastError() == ERROR_IO_PENDING) {
            DWORD w = WAIT_FAILED;
            if (cancel_ev) {
                HANDLE waits[2] = {ov.hEvent, cancel_ev};
                w = WaitForMultipleObjects(2, waits, FALSE, timeout_ms);
            } else {
                w = WaitForSingleObject(ov.hEvent, timeout_ms);
            }
            if (w == WAIT_OBJECT_0) {
                ok = GetOverlappedResult(h, &ov, &n, FALSE) && n == s.size();
            } else {
                CancelIoEx(h, &ov);
                GetOverlappedResult(h, &ov, &n, TRUE);
                ok = FALSE;
            }
        }
    } else {
        ok = GetOverlappedResult(h, &ov, &n, TRUE) && n == s.size();
    }
    CloseHandle(ov.hEvent);
    return ok != FALSE;
}

class IpcServer final : public IIpcServer {
public:
    explicit IpcServer(std::string allowed)
        : allowed_(to_lower(std::move(allowed))), stop_ev_(CreateEventW(nullptr, TRUE, FALSE, nullptr)) {}
    ~IpcServer() override {
        stop();
        if (stop_ev_) {
            CloseHandle(stop_ev_);
            stop_ev_ = nullptr;
        }
    }

    bool start(const std::string& endpoint, std::function<void(const Peer&, const std::string&)> on_msg,
               std::function<void(const Peer&, bool)> on_peer) override {
        name_ = to_wide(endpoint);
        if (stop_ev_) ResetEvent(stop_ev_);
        running_ = true;
        accept_ = std::thread([this, on_msg, on_peer] { accept_loop(on_msg, on_peer); });
        return true;
    }

    bool send(uint64_t id, const std::string& line) override {
        std::shared_ptr<Conn> c;
        {
            std::lock_guard lk(mu_);
            auto it = conns_.find(id);
            if (it == conns_.end()) return false;
            c = it->second;
        }
        std::lock_guard wl(c->write_mu);
        if (c->closed || c->h == INVALID_HANDLE_VALUE) return false;
        return overlapped_write(c->h, line, kDefaultWriteTimeoutMs, stop_ev_);
    }

    void broadcast(const std::string& line) override {
        std::vector<std::shared_ptr<Conn>> all;
        {
            std::lock_guard lk(mu_);
            for (auto& [id, c] : conns_) all.push_back(c);
        }
        for (auto& c : all) {
            std::lock_guard wl(c->write_mu);
            if (c->closed || c->h == INVALID_HANDLE_VALUE) continue;
            overlapped_write(c->h, line, kDefaultWriteTimeoutMs, stop_ev_);
        }
    }

    void set_frame_handler(FrameHandler h) override { on_frame_ = std::move(h); }
    void set_evidence_handler(FrameHandler h) override { on_evidence_ = std::move(h); }

    void stop() override {
        running_ = false;
        if (stop_ev_) SetEvent(stop_ev_);
        if (accept_.joinable()) accept_.join();
        std::vector<Reader> readers;
        {
            std::lock_guard lk(mu_);
            readers.swap(readers_);
        }
        for (auto& r : readers) r.th.join();
        std::vector<std::shared_ptr<Conn>> leftover;
        {
            std::lock_guard lk(mu_);
            for (auto& [id, c] : conns_) leftover.push_back(c);
            conns_.clear();
        }
        for (auto& c : leftover) c->close();
    }

private:
    struct Conn {
        HANDLE h = INVALID_HANDLE_VALUE;
        Peer peer;
        std::mutex write_mu;
        bool closed = false;

        void close() {
            std::lock_guard wl(write_mu);
            if (closed || h == INVALID_HANDLE_VALUE) return;
            closed = true;
            DisconnectNamedPipe(h);
            CloseHandle(h);
            h = INVALID_HANDLE_VALUE;
        }
        ~Conn() { close(); }
    };
    struct Reader {
        std::thread th;
        std::shared_ptr<std::atomic<bool>> done;
    };
    static constexpr size_t kMaxConnections = 64;  // same cap as the Linux socket server (I-AGENT-28)

    // Joins reader threads whose connection ended (called from the accept loop).
    void reap_readers() {
        std::vector<Reader> finished;
        {
            std::lock_guard lk(mu_);
            for (auto it = readers_.begin(); it != readers_.end();) {
                if (it->done->load()) {
                    finished.push_back(std::move(*it));
                    it = readers_.erase(it);
                } else {
                    ++it;
                }
            }
        }
        for (auto& r : finished) r.th.join();
    }

    static std::wstring current_user_sid() {
        HANDLE tok = nullptr;
        if (!OpenProcessToken(GetCurrentProcess(), TOKEN_QUERY, &tok)) return {};
        DWORD need = 0;
        GetTokenInformation(tok, TokenUser, nullptr, 0, &need);
        std::wstring out;
        if (need > 0) {
            std::vector<BYTE> buf(need);
            if (GetTokenInformation(tok, TokenUser, buf.data(), need, &need)) {
                LPWSTR s = nullptr;
                if (ConvertSidToStringSidW(reinterpret_cast<TOKEN_USER*>(buf.data())->User.Sid, &s) && s) {
                    out = s;
                    LocalFree(s);
                }
            }
        }
        CloseHandle(tok);
        return out;
    }

    void accept_loop(const std::function<void(const Peer&, const std::string&)>& on_msg,
                     const std::function<void(const Peer&, bool)>& on_peer) {
        PSECURITY_DESCRIPTOR sd = nullptr;
        // SYSTEM, Administrators: full. Authenticated Users: FILE_GENERIC_READ | FILE_WRITE_DATA (0x0012008B), so
        // they can talk as clients but lack FILE_CREATE_PIPE_INSTANCE and cannot add a squatting server instance.
        std::wstring sddl = L"D:P(A;;GA;;;SY)(A;;GA;;;BA)(A;;0x0012008b;;;AU)";
        if (std::getenv("XG_IPC_ALLOW_ANY")) {
            // Dev/test mode only: allow a non-elevated test runner to open subsequent instances of its own test pipe.
            if (const std::wstring sid = current_user_sid(); !sid.empty()) sddl += L"(A;;GA;;;" + sid + L")";
        }
        ConvertStringSecurityDescriptorToSecurityDescriptorW(sddl.c_str(), SDDL_REVISION_1, &sd, nullptr);
        SECURITY_ATTRIBUTES sa{sizeof sa, sd, FALSE};
        auto create_instance = [&](bool first) -> HANDLE {
            const DWORD open_mode =
                PIPE_ACCESS_DUPLEX | FILE_FLAG_OVERLAPPED | (first ? FILE_FLAG_FIRST_PIPE_INSTANCE : 0);
            return CreateNamedPipeW(name_.c_str(), open_mode,
                                    PIPE_TYPE_BYTE | PIPE_READMODE_BYTE | PIPE_WAIT | PIPE_REJECT_REMOTE_CLIENTS,
                                    PIPE_UNLIMITED_INSTANCES, 64 * 1024, 64 * 1024, 0, &sa);
        };

        // Pass FILE_FLAG_FIRST_PIPE_INSTANCE only once at server startup so a squatter cannot own the name, then
        // keep a listening server handle alive continuously until stop() so a closing or rogue client handle can
        // never lock out helper reconnects with ERROR_ACCESS_DENIED (BUG-03).
        HANDLE listen_h = INVALID_HANDLE_VALUE;
        while (running_ && listen_h == INVALID_HANDLE_VALUE) {
            listen_h = create_instance(/*first=*/true);
            if (listen_h == INVALID_HANDLE_VALUE) {
                log::error("ipc: cannot create {} as first instance (error {}); is another process holding it?",
                           to_utf8(name_), GetLastError());
                if (stop_ev_) WaitForSingleObject(stop_ev_, 1000);
                else Sleep(1000);
            }
        }

        while (running_) {
            reap_readers();
            if (listen_h == INVALID_HANDLE_VALUE) {
                listen_h = create_instance(/*first=*/false);
                if (listen_h == INVALID_HANDLE_VALUE) {
                    log::warn("ipc: cannot create pipe instance for {} (error {})", to_utf8(name_), GetLastError());
                    if (stop_ev_) WaitForSingleObject(stop_ev_, 1000);
                    else Sleep(1000);
                    continue;
                }
            }
            HANDLE h = listen_h;
            listen_h = INVALID_HANDLE_VALUE;

            OVERLAPPED ov{};
            ov.hEvent = CreateEventW(nullptr, TRUE, FALSE, nullptr);
            BOOL connected = ConnectNamedPipe(h, &ov);
            DWORD err = GetLastError();
            if (!connected && err == ERROR_IO_PENDING) {
                DWORD dummy = 0;
                HANDLE waits[2] = {ov.hEvent, stop_ev_};
                const DWORD w = stop_ev_ ? WaitForMultipleObjects(2, waits, FALSE, INFINITE)
                                         : WaitForSingleObject(ov.hEvent, INFINITE);
                if (w == WAIT_OBJECT_0 && running_) {
                    connected = GetOverlappedResult(h, &ov, &dummy, FALSE);
                } else {
                    CancelIoEx(h, &ov);
                    GetOverlappedResult(h, &ov, &dummy, TRUE);
                    connected = FALSE;
                }
            } else if (!connected && err == ERROR_PIPE_CONNECTED) {
                connected = TRUE;
            }
            CloseHandle(ov.hEvent);

            // Create the next listening instance BEFORE closing or handing off `h` so at least one server handle
            // (and its secure DACL) stays alive in NPFS until stop().
            if (running_) {
                listen_h = create_instance(/*first=*/false);
            }
            if (!connected) {
                CloseHandle(h);
                continue;
            }

            ULONG pid = 0, sid = 0;
            GetNamedPipeClientProcessId(h, &pid);
            ProcessIdToSessionId(pid, &sid);
            const std::string exe = to_lower(process_image(pid));
            if (exe != allowed_ && !std::getenv("XG_IPC_ALLOW_ANY")) {
                log::warn("ipc: rejected pipe client pid {} ({})", pid, exe);
                DisconnectNamedPipe(h);
                CloseHandle(h);
                continue;
            }
            {
                std::lock_guard lk(mu_);
                if (conns_.size() >= kMaxConnections) {
                    log::warn("ipc: {} helper connections open, rejecting pid {}", conns_.size(), pid);
                    DisconnectNamedPipe(h);
                    CloseHandle(h);
                    continue;
                }
            }
            auto c = std::make_shared<Conn>();
            c->h = h;
            c->peer.conn_id = ++next_id_;
            c->peer.pid = pid;
            c->peer.uid = sid;
            c->peer.user = process_user(pid);
            {
                std::lock_guard lk(mu_);
                conns_[c->peer.conn_id] = c;
                auto done = std::make_shared<std::atomic<bool>>(false);
                readers_.push_back(Reader{std::thread([this, c, on_msg, on_peer, done] {
                                              read_loop(c, on_msg, on_peer);
                                              done->store(true);
                                          }),
                                          done});
            }
            on_peer(c->peer, true);
        }
        if (listen_h != INVALID_HANDLE_VALUE) CloseHandle(listen_h);
        if (sd) LocalFree(sd);
    }

    void read_loop(std::shared_ptr<Conn> c, const std::function<void(const Peer&, const std::string&)>& on_msg,
                   const std::function<void(const Peer&, bool)>& on_peer) {
        ipc::StreamReader reader;
        std::vector<ipc::Record> records;
        std::vector<char> tmp(64 * 1024);
        OVERLAPPED ov{};
        ov.hEvent = CreateEventW(nullptr, TRUE, FALSE, nullptr);
        const HANDLE h = c->h;  // valid until c->close() below
        while (running_) {
            ResetEvent(ov.hEvent);
            DWORD n = 0;
            BOOL ok = ReadFile(h, tmp.data(), DWORD(tmp.size()), nullptr, &ov);
            if (!ok) {
                if (GetLastError() != ERROR_IO_PENDING) break;
                HANDLE waits[2] = {ov.hEvent, stop_ev_};
                const DWORD w = stop_ev_ ? WaitForMultipleObjects(2, waits, FALSE, INFINITE)
                                         : WaitForSingleObject(ov.hEvent, INFINITE);
                if (w != WAIT_OBJECT_0 || !running_) {
                    CancelIoEx(h, &ov);
                    GetOverlappedResult(h, &ov, &n, TRUE);
                    break;
                }
                if (!GetOverlappedResult(h, &ov, &n, FALSE) || n == 0) break;
            } else {
                if (!GetOverlappedResult(h, &ov, &n, TRUE) || n == 0) break;
            }
            records.clear();
            const bool valid = reader.feed(tmp.data(), n, records);
            for (auto& r : records) {
                if (r.kind == ipc::Record::Kind::line) on_msg(c->peer, r.data);
                else if (r.kind == ipc::Record::Kind::screen_frame) { if (on_frame_) on_frame_(c->peer, std::move(r.data)); }
                else if (on_evidence_) on_evidence_(c->peer, std::move(r.data));
            }
            if (!valid) {
                log::warn("ipc: protocol error from helper pid {}, closing", c->peer.pid);
                break;
            }
        }
        CloseHandle(ov.hEvent);
        {
            std::lock_guard lk(mu_);
            conns_.erase(c->peer.conn_id);
        }
        c->close();
        on_peer(c->peer, false);
    }

    std::string allowed_;
    FrameHandler on_frame_;
    FrameHandler on_evidence_;
    std::wstring name_;
    HANDLE stop_ev_ = nullptr;
    std::atomic<bool> running_{false};
    std::thread accept_;
    std::mutex mu_;
    std::map<uint64_t, std::shared_ptr<Conn>> conns_;
    std::vector<Reader> readers_;
    std::atomic<uint64_t> next_id_{0};
};

// The real server is the agent service: session 0 (user processes cannot run there) and xephyguard-agent.exe.
// A standard user cannot read a SYSTEM token, so the session id is the check that matters.
bool server_is_agent(HANDLE h) {
    if (std::getenv("XG_IPC_ALLOW_ANY")) return true;  // development only, same switch as the server side
    ULONG session = ULONG(-1), pid = 0;
    if (!GetNamedPipeServerSessionId(h, &session) || session != 0) {
        log::warn("ipc: pipe server is not in session 0 (session {}); refusing it", session);
        return false;
    }
    if (!GetNamedPipeServerProcessId(h, &pid)) return false;
    const std::string exe = to_lower(process_image(pid));
    if (!exe.empty() && !exe.ends_with("\\xephyguard-agent.exe")) {
        log::warn("ipc: pipe server is {} (pid {}), not the agent; refusing it", exe, pid);
        return false;
    }
    return true;
}

class IpcClient final : public IIpcClient {
public:
    explicit IpcClient(DWORD write_timeout_ms = kDefaultWriteTimeoutMs) : write_timeout_ms_(write_timeout_ms) {}
    ~IpcClient() override {
        std::shared_ptr<PipeConn> old;
        {
            std::lock_guard lk(mu_);
            writer_stop_ = true;
            old = close_locked();
        }
        writer_cv_.notify_one();
        if (writer_thread_.joinable()) writer_thread_.join();
        // `old` drops here, outside mu_ and after writer_thread_ has exited.
    }

    bool connect(const std::string& endpoint) override {
        close();
        // SECURITY_IDENTIFICATION: a squatting server may not impersonate the student.
        // Exactly the rights the server's pipe DACL grants authenticated users (0x0012008b). GENERIC_WRITE would
        // also ask for FILE_APPEND_DATA/FILE_WRITE_ATTRIBUTES/FILE_WRITE_EA, which the DACL withholds, so the
        // open would fail with ACCESS_DENIED and the helper could never connect.
        constexpr DWORD kClientAccess = FILE_READ_DATA | FILE_WRITE_DATA | FILE_READ_ATTRIBUTES | READ_CONTROL | SYNCHRONIZE;
        HANDLE h = CreateFileW(to_wide(endpoint).c_str(), kClientAccess, 0, nullptr, OPEN_EXISTING,
                               FILE_FLAG_OVERLAPPED | SECURITY_SQOS_PRESENT | SECURITY_IDENTIFICATION, nullptr);
        if (h == INVALID_HANDLE_VALUE) return false;
        if (!server_is_agent(h)) {
            CloseHandle(h);
            return false;
        }
        HANDLE rev = CreateEventW(nullptr, TRUE, FALSE, nullptr);
        HANDLE cev = CreateEventW(nullptr, TRUE, FALSE, nullptr);
        if (!rev || !cev) {
            if (rev) CloseHandle(rev);
            if (cev) CloseHandle(cev);
            CloseHandle(h);
            return false;
        }
        auto next = std::make_shared<PipeConn>(h, rev, cev);
        std::shared_ptr<PipeConn> old;
        {
            std::lock_guard lk(mu_);
            if (writer_stop_) return false;
            old = close_locked();
            if (!writer_thread_.joinable()) {
                writer_thread_ = std::thread([this] { writer_loop(); });
            }
            conn_ = std::move(next);
        }
        return true;
    }

    bool send(const std::string& line) override {
        const bool is_screen_frame =
            line.size() >= 2 && static_cast<uint8_t>(line[0]) == ipc::kBinaryMarker &&
            static_cast<uint8_t>(line[1]) == ipc::kScreenFrame;
        if (is_screen_frame && frame_q_size_.load(std::memory_order_relaxed) >= kMaxFrameQueue) return false;
        // Allocate/copy outside mu_ so THREAD_MODE_BACKGROUND_BEGIN screen threads never hold mu_ during large copies.
        std::string copy;
        if (!line.empty()) copy = line;
        std::lock_guard lk(mu_);
        if (!conn_ || conn_->closed.load()) return false;
        if (copy.empty()) return true;
        if (is_screen_frame) {
            if (frame_q_.size() >= kMaxFrameQueue) return false;
            frame_q_.push_back(std::move(copy));
            frame_q_size_.store(frame_q_.size(), std::memory_order_relaxed);
        } else {
            if (ctrl_q_.size() >= kMaxControlQueue || ctrl_bytes_ + copy.size() > kMaxControlBytes) return false;
            ctrl_bytes_ += copy.size();
            ctrl_q_.push_back(std::move(copy));
        }
        writer_cv_.notify_one();
        return true;
    }

    std::optional<std::string> receive(int timeout_ms) override {
        std::shared_ptr<PipeConn> c;
        {
            std::lock_guard lk(mu_);
            c = conn_;
        }
        if (!c || c->closed.load()) return std::nullopt;

        std::lock_guard rlk(c->read_mu);
        if (c->closed.load()) return std::nullopt;
        if (auto l = c->pop()) return l;

        const auto deadline = timeout_ms > 0
                                  ? std::chrono::steady_clock::now() + std::chrono::milliseconds(timeout_ms)
                                  : std::chrono::steady_clock::time_point{};
        while (true) {
            DWORD n = 0;
            bool got_data = false;
            if (!c->read_pending) {
                c->read_ov = OVERLAPPED{};
                ResetEvent(c->read_ev);
                c->read_ov.hEvent = c->read_ev;
                BOOL ok = ReadFile(c->h, c->read_tmp, sizeof c->read_tmp, nullptr, &c->read_ov);
                if (ok) {
                    if (!GetOverlappedResult(c->h, &c->read_ov, &n, TRUE) || n == 0) {
                        close_if(c);
                        return std::nullopt;
                    }
                    got_data = true;
                } else if (GetLastError() == ERROR_IO_PENDING) {
                    c->read_pending = true;
                } else {
                    close_if(c);
                    return std::nullopt;
                }
            }
            if (!got_data) {
                DWORD wait_ms = 0;
                if (timeout_ms < 0) {
                    wait_ms = INFINITE;
                } else if (timeout_ms > 0) {
                    const auto now = std::chrono::steady_clock::now();
                    if (now >= deadline) return std::nullopt;
                    wait_ms = static_cast<DWORD>(
                        std::chrono::duration_cast<std::chrono::milliseconds>(deadline - now).count());
                }
                HANDLE waits[2] = {c->read_ev, c->cancel_ev};
                const DWORD w = WaitForMultipleObjects(2, waits, FALSE, wait_ms);
                if (w == WAIT_TIMEOUT) return std::nullopt;
                if (w != WAIT_OBJECT_0) {
                    if (c->read_pending) {
                        CancelIoEx(c->h, &c->read_ov);
                        DWORD dummy = 0;
                        GetOverlappedResult(c->h, &c->read_ov, &dummy, TRUE);
                        c->read_pending = false;
                    }
                    return std::nullopt;
                }
                c->read_pending = false;
                if (!GetOverlappedResult(c->h, &c->read_ov, &n, FALSE) || n == 0) {
                    close_if(c);
                    return std::nullopt;
                }
            }
            if (c->read_buf.size() + n > ipc::kMaxLine * 4) {
                log::warn("ipc: line buffer overflow from service, closing pipe");
                close_if(c);
                return std::nullopt;
            }
            c->read_buf.append(c->read_tmp, n);
            if (auto l = c->pop()) return l;
            if (timeout_ms == 0) return std::nullopt;
        }
    }

    bool connected() const override {
        std::lock_guard lk(mu_);
        return conn_ != nullptr && !conn_->closed.load();
    }

    void close() override {
        std::shared_ptr<PipeConn> old;
        {
            std::lock_guard lk(mu_);
            old = close_locked();
        }
        // `old` drops here outside mu_ so ~PipeConn() never runs under mu_.
    }

private:
    static constexpr size_t kMaxControlQueue = 256;
    static constexpr size_t kMaxControlBytes = 16 * 1024 * 1024;
    static constexpr size_t kMaxFrameQueue = 4;

    struct PipeConn {
        HANDLE h = INVALID_HANDLE_VALUE;
        HANDLE read_ev = nullptr;
        HANDLE cancel_ev = nullptr;
        std::atomic<bool> closed{false};
        std::mutex read_mu;
        OVERLAPPED read_ov{};
        bool read_pending = false;
        char read_tmp[8192];
        std::string read_buf;

        PipeConn(HANDLE pipe, HANDLE rev, HANDLE cev) : h(pipe), read_ev(rev), cancel_ev(cev) {}
        ~PipeConn() {
            if (read_pending && h != INVALID_HANDLE_VALUE) {
                CancelIoEx(h, &read_ov);
                DWORD n = 0;
                GetOverlappedResult(h, &read_ov, &n, TRUE);
                read_pending = false;
            }
            if (h != INVALID_HANDLE_VALUE && h != nullptr) CloseHandle(h);
            if (read_ev) CloseHandle(read_ev);
            if (cancel_ev) CloseHandle(cancel_ev);
        }

        void mark_closed() {
            if (!closed.exchange(true) && cancel_ev) SetEvent(cancel_ev);
        }

        std::optional<std::string> pop() {
            const auto pos = read_buf.find('\n');
            if (pos == std::string::npos) return std::nullopt;
            std::string l = read_buf.substr(0, pos);
            read_buf.erase(0, pos + 1);
            return l;
        }
    };

    // Requires mu_ held. Returns the previous PipeConn so the caller drops it outside mu_.
    std::shared_ptr<PipeConn> close_locked(const std::shared_ptr<PipeConn>& expected = nullptr) {
        if (!conn_) return nullptr;
        if (expected && conn_ != expected) return nullptr;
        auto old = std::move(conn_);
        old->mark_closed();
        ctrl_q_.clear();
        ctrl_bytes_ = 0;
        frame_q_.clear();
        frame_q_size_.store(0, std::memory_order_relaxed);
        writer_cv_.notify_one();
        return old;
    }

    void close_if(const std::shared_ptr<PipeConn>& expected) {
        std::shared_ptr<PipeConn> old;
        {
            std::lock_guard lk(mu_);
            old = close_locked(expected);
        }
    }

    void writer_loop() {
        while (true) {
            std::shared_ptr<PipeConn> c;
            std::string msg;
            {
                std::unique_lock lk(mu_);
                writer_cv_.wait(lk, [&] {
                    return writer_stop_ || (conn_ && (!ctrl_q_.empty() || !frame_q_.empty()));
                });
                if (writer_stop_) return;
                c = conn_;
                if (!ctrl_q_.empty()) {
                    msg = std::move(ctrl_q_.front());
                    ctrl_bytes_ -= msg.size();
                    ctrl_q_.pop_front();
                } else if (!frame_q_.empty()) {
                    msg = std::move(frame_q_.front());
                    frame_q_.pop_front();
                    frame_q_size_.store(frame_q_.size(), std::memory_order_relaxed);
                }
            }
            if (!c || c->closed.load() || msg.empty()) continue;
            if (!overlapped_write(c->h, msg, write_timeout_ms_, c->cancel_ev)) {
                close_if(c);
            }
        }
    }

    DWORD write_timeout_ms_;
    mutable std::mutex mu_;
    std::shared_ptr<PipeConn> conn_;
    std::deque<std::string> ctrl_q_;
    size_t ctrl_bytes_ = 0;
    std::deque<std::string> frame_q_;
    std::atomic<size_t> frame_q_size_{0};
    bool writer_stop_ = false;
    std::condition_variable writer_cv_;
    std::thread writer_thread_;
};

}  // namespace

std::unique_ptr<IIpcServer> make_ipc_server(std::string allowed_exe) {
    return std::make_unique<IpcServer>(std::move(allowed_exe));
}
std::unique_ptr<IIpcClient> make_ipc_client() { return std::make_unique<IpcClient>(); }
std::unique_ptr<IIpcClient> make_ipc_client_for_tests(DWORD write_timeout_ms) {
    return std::make_unique<IpcClient>(write_timeout_ms);
}

}  // namespace xg::win
