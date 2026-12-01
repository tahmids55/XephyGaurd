// Helper-side Windows adapters (run in the user's session):
//  - foreground window via SetWinEventHook(EVENT_SYSTEM_FOREGROUND)
//  - copy events via AddClipboardFormatListener (content reduced to numbers, then wiped)
//  - key timing via WH_KEYBOARD_LL (timestamps + backspace/paste-chord bits only)
//  - tray icon indicator + balloon notifications via Shell_NotifyIcon
#include "win_common.hpp"  // must precede other Windows SDK headers
#include <shellapi.h>

#include <array>
#include <atomic>
#include <chrono>
#include <condition_variable>
#include <cstring>
#include <mutex>
#include <optional>
#include <thread>

#include "xg/paste.hpp"
#include "xg/spsc_ring.hpp"
#include "xg/util.hpp"

namespace xg::win {
namespace {

std::mutex g_last_win_mu;
std::string g_last_win_app;
std::string g_last_win_title;

std::string window_app(HWND w) {
    if (!w) return "";
    DWORD pid = 0;
    GetWindowThreadProcessId(w, &pid);
    if (pid == 0) return "";
    return normalize_exe(process_image(pid));
}

/// Reads CF_UNICODETEXT, converts to features, wipes the copy. Caller must not hold the clipboard.
bool measure_clipboard(PasteInfo& out, HWND owner_hint) {
    for (int attempt = 0; attempt < 5; ++attempt) {
        if (OpenClipboard(owner_hint)) break;
        if (attempt == 4) return false;
        Sleep(20);
    }
    bool ok = false;
    if (HANDLE h = GetClipboardData(CF_UNICODETEXT)) {
        if (auto* p = static_cast<const wchar_t*>(GlobalLock(h))) {
            std::wstring w(p, wcsnlen(p, 4 * 1024 * 1024));
            GlobalUnlock(h);
            std::string text = to_utf8(w);
            SecureZeroMemory(w.data(), w.size() * sizeof(wchar_t));
            PasteInfo pi = analyze_clipboard_text(text);
            SecureZeroMemory(text.data(), text.size());
            out.chars = pi.chars;
            out.lines = pi.lines;
            out.code_score = pi.code_score;
            out.looks_like_code = pi.looks_like_code;
            ok = true;
        }
    }
    if (HWND o = GetClipboardOwner()) out.source_app = window_app(o);
    if (out.is_copy && out.source_app.empty()) {
        if (HWND fg = GetForegroundWindow()) out.source_app = window_app(fg);
        if (out.source_app.empty()) {
            std::lock_guard lk(g_last_win_mu);
            out.source_app = g_last_win_app;
        }
    }
    CloseClipboard();
    return ok;
}

/// Runs a message loop on its own thread with a message-only window; subclasses handle messages.
class MsgThread {
public:
    virtual ~MsgThread() { stop_thread(); }

protected:
    bool start_thread(const wchar_t* cls) {
        cls_ = cls;
        running_ = true;
        thread_ = std::thread([this] {
            thread_id_ = GetCurrentThreadId();
            WNDCLASSW wc{};
            wc.lpfnWndProc = &MsgThread::proc;
            wc.hInstance = GetModuleHandleW(nullptr);
            wc.lpszClassName = cls_;
            RegisterClassW(&wc);
            hwnd_ = CreateWindowExW(0, cls_, L"", 0, 0, 0, 0, 0, HWND_MESSAGE, nullptr, wc.hInstance, nullptr);
            if (!hwnd_) return;
            SetWindowLongPtrW(hwnd_, GWLP_USERDATA, reinterpret_cast<LONG_PTR>(this));
            on_thread_start();
            MSG m;
            while (running_ && GetMessageW(&m, nullptr, 0, 0) > 0) {
                TranslateMessage(&m);
                DispatchMessageW(&m);
            }
            on_thread_stop();
            DestroyWindow(hwnd_);
        });
        return true;
    }
    void stop_thread() {
        if (!running_) return;
        running_ = false;
        if (const DWORD tid = thread_id_.load()) PostThreadMessageW(tid, WM_QUIT, 0, 0);
        if (thread_.joinable()) thread_.join();
        thread_id_.store(0);
    }
    virtual void on_thread_start() {}
    virtual void on_thread_stop() {}
    virtual LRESULT on_message(HWND h, UINT m, WPARAM w, LPARAM l) { return DefWindowProcW(h, m, w, l); }

    HWND hwnd_ = nullptr;
    std::atomic<DWORD> thread_id_{0};

private:
    static LRESULT CALLBACK proc(HWND h, UINT m, WPARAM w, LPARAM l) {
        auto* self = reinterpret_cast<MsgThread*>(GetWindowLongPtrW(h, GWLP_USERDATA));
        return self ? self->on_message(h, m, w, l) : DefWindowProcW(h, m, w, l);
    }
    const wchar_t* cls_ = L"";
    std::atomic<bool> running_{false};
    std::thread thread_;
};

// ------------------------------------------------------------------------------ window monitor
std::function<void(const WindowInfo&)> g_window_cb;

void CALLBACK win_event(HWINEVENTHOOK, DWORD, HWND hwnd, LONG id_object, LONG id_child, DWORD, DWORD) {
    if (id_object != OBJID_WINDOW || id_child != CHILDID_SELF || !hwnd || !g_window_cb) return;
    if (hwnd != GetForegroundWindow()) return;
    wchar_t title[512];
    int n = GetWindowTextW(hwnd, title, 512);
    const std::string app = window_app(hwnd);
    const std::string utf8_title = to_utf8(std::wstring(title, size_t(n > 0 ? n : 0)));
    if (app.empty() && utf8_title.empty()) return;
    {
        std::lock_guard lk(g_last_win_mu);
        if (app == g_last_win_app && utf8_title == g_last_win_title) return;
        g_last_win_app = app;
        g_last_win_title = utf8_title;
    }
    DWORD pid = 0;
    GetWindowThreadProcessId(hwnd, &pid);
    g_window_cb(WindowInfo{app, utf8_title, int64_t(pid)});
}

class WindowMonitor final : public IWindowMonitor, MsgThread {
public:
    ~WindowMonitor() override { stop(); }
    bool available() const override { return true; }
    bool start(std::function<void(const WindowInfo&)> cb) override {
        stop();
        g_window_cb = std::move(cb);
        {
            std::lock_guard lk(g_last_win_mu);
            g_last_win_app.clear();
            g_last_win_title.clear();
        }
        return start_thread(L"XephyGuardWindowMon");
    }
    void stop() override {
        stop_thread();
        g_window_cb = nullptr;
    }

private:
    void on_thread_start() override {
        hook_fg_ = SetWinEventHook(EVENT_SYSTEM_FOREGROUND, EVENT_SYSTEM_FOREGROUND, nullptr, win_event, 0, 0,
                                   WINEVENT_OUTOFCONTEXT | WINEVENT_SKIPOWNPROCESS);
        hook_name_ = SetWinEventHook(EVENT_OBJECT_NAMECHANGE, EVENT_OBJECT_NAMECHANGE, nullptr, win_event, 0, 0,
                                     WINEVENT_OUTOFCONTEXT | WINEVENT_SKIPOWNPROCESS);
        if (HWND fg = GetForegroundWindow()) win_event(nullptr, 0, fg, OBJID_WINDOW, CHILDID_SELF, 0, 0);
    }
    void on_thread_stop() override {
        if (hook_fg_) UnhookWinEvent(hook_fg_);
        if (hook_name_) UnhookWinEvent(hook_name_);
        hook_fg_ = nullptr;
        hook_name_ = nullptr;
    }
    HWINEVENTHOOK hook_fg_ = nullptr;
    HWINEVENTHOOK hook_name_ = nullptr;
};

// --------------------------------------------------------------------------- clipboard monitor
class ClipboardMonitor final : public IClipboardMonitor, MsgThread {
public:
    ~ClipboardMonitor() override { stop(); }
    bool available() const override { return true; }
    bool start(std::function<void(const PasteInfo&)> cb) override {
        cb_ = std::move(cb);
        return start_thread(L"XephyGuardClipMon");
    }
    void stop() override { stop_thread(); }

private:
    void on_thread_start() override { AddClipboardFormatListener(hwnd_); }
    void on_thread_stop() override { RemoveClipboardFormatListener(hwnd_); }
    LRESULT on_message(HWND h, UINT m, WPARAM w, LPARAM l) override {
        if (m == WM_CLIPBOARDUPDATE) {
            PasteInfo pi;
            pi.is_copy = true;
            if (measure_clipboard(pi, hwnd_) && cb_) cb_(pi);
            return 0;
        }
        return DefWindowProcW(h, m, w, l);
    }
    std::function<void(const PasteInfo&)> cb_;
};

// ------------------------------------------------------------------------------- key timing
struct KeyEvent {
    int64_t t = 0;
    bool backspace = false;
    bool paste_chord = false;
};

class InputMonitor;
std::atomic<InputMonitor*> g_input_monitor{nullptr};

class InputMonitor final : public IInputTimingMonitor, MsgThread {
public:
    ~InputMonitor() override { stop(); }
    bool available() const override { return true; }
    bool start(std::function<void(int64_t, bool, bool)> cb) override {
        stop();
        cb_ = std::move(cb);
        held_.fill(0);
        ring_.reset();
        wake_pending_.store(false, std::memory_order_relaxed);
        wake_ev_ = CreateEventW(nullptr, FALSE, FALSE, nullptr);
        stop_ev_ = CreateEventW(nullptr, TRUE, FALSE, nullptr);
        if (!wake_ev_ || !stop_ev_) {
            close_events();
            cb_ = nullptr;
            return false;
        }
        dispatch_running_.store(true, std::memory_order_release);
        dispatch_ = std::thread([this] { dispatch_loop(); });
        g_input_monitor.store(this, std::memory_order_release);
        return start_thread(L"XephyGuardKeyTiming");
    }
    void stop() override {
        g_input_monitor.store(nullptr, std::memory_order_release);
        stop_thread();
        dispatch_running_.store(false, std::memory_order_release);
        if (stop_ev_) SetEvent(stop_ev_);
        if (dispatch_.joinable()) dispatch_.join();
        close_events();
        cb_ = nullptr;
    }

    // Called from WH_KEYBOARD_LL: wait-free ring push only, never blocks or allocates (BUG-13).
    void enqueue_from_hook(const KeyEvent& ev) {
        if (ring_.push(ev)) {
            std::atomic_thread_fence(std::memory_order_seq_cst);
            if (!wake_pending_.exchange(true, std::memory_order_seq_cst) && wake_ev_) {
                SetEvent(wake_ev_);
            }
        }
    }

    static bool filter_key_event(std::array<uint8_t, 256>& held, WPARAM wp, DWORD vk, DWORD flags) {
        if (wp == WM_KEYUP || wp == WM_SYSKEYUP) {
            if (vk < held.size()) held[vk] = 0;
            return false;
        }
        if (wp != WM_KEYDOWN && wp != WM_SYSKEYDOWN) return false;
        const bool modifier = vk == VK_CONTROL || vk == VK_LCONTROL || vk == VK_RCONTROL || vk == VK_SHIFT ||
                              vk == VK_LSHIFT || vk == VK_RSHIFT || vk == VK_MENU || vk == VK_LMENU ||
                              vk == VK_RMENU;
        if (modifier) return false;
        // Ignore OS key-repeat events while a physical key stays held down (BUG-29); injected events still count.
        if (vk < held.size() && (flags & LLKHF_INJECTED) == 0) {
            if (held[vk] != 0) return false;
            held[vk] = 1;
        }
        return true;
    }

private:
    static LRESULT CALLBACK ll_keyboard(int code, WPARAM wp, LPARAM lp) {
        if (code == HC_ACTION) {
            if (auto* inst = g_input_monitor.load(std::memory_order_acquire)) {
                const auto* k = reinterpret_cast<KBDLLHOOKSTRUCT*>(lp);
                // injected keys (SendInput, auto-typers) are counted too: they are part of what we measure
                const DWORD vk = k->vkCode;
                if (filter_key_event(inst->held_, wp, vk, k->flags)) {
                    const bool ctrl = (GetAsyncKeyState(VK_CONTROL) & 0x8000) != 0;
                    const bool shift = (GetAsyncKeyState(VK_SHIFT) & 0x8000) != 0;
                    inst->enqueue_from_hook(
                        KeyEvent{steady_ms(), vk == VK_BACK, (ctrl && vk == 'V') || (shift && vk == VK_INSERT)});
                }
            }
        }
        return CallNextHookEx(nullptr, code, wp, lp);  // never swallow keys
    }

    void dispatch_loop() {
        while (dispatch_running_.load(std::memory_order_acquire)) {
            KeyEvent ev;
            bool any = false;
            while (ring_.pop(ev)) {
                any = true;
                if (cb_) cb_(ev.t, ev.backspace, ev.paste_chord);
            }
            if (any) continue;
            wake_pending_.store(false, std::memory_order_seq_cst);
            std::atomic_thread_fence(std::memory_order_seq_cst);
            if (ring_.pop(ev)) {
                if (cb_) cb_(ev.t, ev.backspace, ev.paste_chord);
                continue;
            }
            HANDLE waits[2] = {wake_ev_, stop_ev_};
            WaitForMultipleObjects(2, waits, FALSE, INFINITE);
        }
    }

    void close_events() {
        if (wake_ev_) {
            CloseHandle(wake_ev_);
            wake_ev_ = nullptr;
        }
        if (stop_ev_) {
            CloseHandle(stop_ev_);
            stop_ev_ = nullptr;
        }
    }

    void on_thread_start() override { hook_ = SetWindowsHookExW(WH_KEYBOARD_LL, ll_keyboard, GetModuleHandleW(nullptr), 0); }
    void on_thread_stop() override {
        if (hook_) UnhookWindowsHookEx(hook_);
        hook_ = nullptr;
    }
    HHOOK hook_ = nullptr;
    std::function<void(int64_t, bool, bool)> cb_;
    std::array<uint8_t, 256> held_{};
    SpscRing<KeyEvent, 256> ring_;
    std::atomic<bool> wake_pending_{false};
    std::atomic<bool> dispatch_running_{false};
    HANDLE wake_ev_ = nullptr;
    HANDLE stop_ev_ = nullptr;
    std::thread dispatch_;
};

// --------------------------------------------------------------------------------- tray UI
class TrayUi final : public IStudentUi {
public:
    explicit TrayUi(TrayTestHooks hooks = {}, HWND* out_hwnd = nullptr, UINT* out_taskbar_msg = nullptr)
        : hooks_(std::move(hooks)),
          retry_interval_ms_(hooks_.retry_interval_ms > 0 ? hooks_.retry_interval_ms : 2000) {
        taskbar_created_msg_ = RegisterWindowMessageW(L"TaskbarCreated");
        icon_ = LoadIconW(nullptr, MAKEINTRESOURCEW(32518));  // IDI_SHIELD

        // Hidden top-level window (NOT HWND_MESSAGE): only top-level windows receive broadcast
        // TaskbarCreated messages when explorer.exe starts or restarts (BUG-25).
        WNDCLASSEXW wc{};
        wc.cbSize = sizeof wc;
        wc.lpfnWndProc = &TrayUi::wnd_proc;
        wc.hInstance = GetModuleHandleW(nullptr);
        wc.lpszClassName = L"XephyGuardTray";
        RegisterClassExW(&wc);
        hwnd_ = CreateWindowExW(WS_EX_TOOLWINDOW | WS_EX_NOACTIVATE, wc.lpszClassName, L"XephyGuard",
                                WS_OVERLAPPED, 0, 0, 0, 0, nullptr, nullptr, wc.hInstance, this);
        if (out_hwnd) *out_hwnd = hwnd_;
        if (out_taskbar_msg) *out_taskbar_msg = taskbar_created_msg_;
        ensure_icon(false);
    }

    ~TrayUi() override {
        stop_dialog_thread();
        if (hwnd_) {
            if (icon_added_) {
                NOTIFYICONDATAW nid{};
                nid.cbSize = sizeof nid;
                nid.hWnd = hwnd_;
                nid.uID = 1;
                do_delete(nid);
            }
            SetWindowLongPtrW(hwnd_, GWLP_USERDATA, 0);
            DestroyWindow(hwnd_);
            hwnd_ = nullptr;
        }
    }

    void set_indicator(const std::string& text, const std::string&) override {
        tip_ = to_wide(text.empty() ? "Monitored by XephyGuard" : text);
        if (!ensure_icon(false)) return;
        NOTIFYICONDATAW nid{};
        nid.cbSize = sizeof nid;
        nid.hWnd = hwnd_;
        nid.uID = 1;
        nid.uFlags = NIF_TIP | NIF_SHOWTIP;
        wcsncpy_s(nid.szTip, tip_.c_str(), _TRUNCATE);
        if (!do_modify(nid)) {
            icon_added_ = false;
            ensure_icon(true);
        }
    }

    void notify(const std::string& title, const std::string& body, bool urgent) override {
        if (!ensure_icon(false)) return;
        NOTIFYICONDATAW nid{};
        nid.cbSize = sizeof nid;
        nid.hWnd = hwnd_;
        nid.uID = 1;
        nid.uFlags = NIF_INFO | NIF_ICON | NIF_TIP | NIF_SHOWTIP;
        nid.hIcon = icon_;
        wcsncpy_s(nid.szTip, tip_.c_str(), _TRUNCATE);
        wcsncpy_s(nid.szInfoTitle, to_wide(title).c_str(), _TRUNCATE);
        wcsncpy_s(nid.szInfo, to_wide(body).c_str(), _TRUNCATE);
        nid.dwInfoFlags = urgent ? (NIIF_WARNING | NIIF_LARGE_ICON) : (NIIF_INFO | NIIF_LARGE_ICON);
        if (!do_modify(nid)) {
            icon_added_ = false;
            if (ensure_icon(true)) do_modify(nid);
        }
    }

    void notify_dialog(const std::string& title, const std::string& body, bool urgent) override {
        // Always post the balloon notification too so it remains in Windows notification history.
        notify(title, body, urgent);

        // At most one non-overlapping instructor message dialog on a managed joinable worker thread (BUG-36).
        DialogMsg msg{to_wide(title.empty() ? "Message from your instructor" : title), to_wide(body), urgent};
        {
            std::lock_guard lk(dialog_mu_);
            if (dialog_stop_) return;
            pending_dialog_ = std::move(msg);
            if (!dialog_thread_.joinable()) {
                dialog_thread_ = std::thread([this] { dialog_loop(); });
            }
        }
        dialog_cv_.notify_one();
    }

    void pump(int ms) override {
        if (should_quit()) return;
        if (!icon_added_ && steady_ms() >= next_add_retry_ms_) ensure_icon(false);
        if (ms > 0) MsgWaitForMultipleObjects(0, nullptr, FALSE, DWORD(ms), QS_ALLINPUT);
        MSG m;
        while (PeekMessageW(&m, nullptr, 0, 0, PM_REMOVE)) {
            if (m.message == WM_QUIT) {
                quit_requested_.store(true, std::memory_order_release);
                break;
            }
            TranslateMessage(&m);
            DispatchMessageW(&m);
            if (should_quit()) break;
        }
    }

    bool should_quit() const override { return quit_requested_.load(std::memory_order_acquire); }

private:
    struct DialogMsg {
        std::wstring title;
        std::wstring body;
        bool urgent = false;
    };

    static TrayIconSnapshot snapshot_of(const NOTIFYICONDATAW& nid) {
        return TrayIconSnapshot{nid.uFlags, nid.dwInfoFlags, nid.szTip, nid.szInfoTitle, nid.szInfo};
    }

    bool do_add(NOTIFYICONDATAW& nid) {
        if (hooks_.on_add) return hooks_.on_add(snapshot_of(nid));
        return Shell_NotifyIconW(NIM_ADD, &nid) != FALSE;
    }

    bool do_modify(NOTIFYICONDATAW& nid) {
        if (hooks_.on_modify) return hooks_.on_modify(snapshot_of(nid));
        return Shell_NotifyIconW(NIM_MODIFY, &nid) != FALSE;
    }

    void do_delete(NOTIFYICONDATAW& nid) {
        if (hooks_.on_delete) {
            hooks_.on_delete();
            return;
        }
        Shell_NotifyIconW(NIM_DELETE, &nid);
    }

    void do_set_version(NOTIFYICONDATAW& nid) {
        if (hooks_.on_set_version) {
            hooks_.on_set_version();
            return;
        }
        Shell_NotifyIconW(NIM_SETVERSION, &nid);
    }

    bool ensure_icon(bool force_readd) {
        if (!hwnd_) return false;
        if (icon_added_ && !force_readd) return true;
        NOTIFYICONDATAW nid{};
        nid.cbSize = sizeof nid;
        nid.hWnd = hwnd_;
        nid.uID = 1;
        nid.uFlags = NIF_ICON | NIF_TIP | NIF_SHOWTIP;
        nid.hIcon = icon_;
        wcsncpy_s(nid.szTip, tip_.c_str(), _TRUNCATE);
        if (do_add(nid)) {
            icon_added_ = true;
            next_add_retry_ms_ = 0;
            nid.uVersion = NOTIFYICON_VERSION_4;
            do_set_version(nid);
            return true;
        }
        icon_added_ = false;
        next_add_retry_ms_ = steady_ms() + retry_interval_ms_;
        return false;
    }

    void on_taskbar_created() {
        icon_added_ = false;
        ensure_icon(true);
    }

    static LRESULT CALLBACK wnd_proc(HWND h, UINT m, WPARAM w, LPARAM l) {
        if (m == WM_NCCREATE) {
            const auto* cs = reinterpret_cast<const CREATESTRUCTW*>(l);
            if (cs && cs->lpCreateParams) {
                SetWindowLongPtrW(h, GWLP_USERDATA, reinterpret_cast<LONG_PTR>(cs->lpCreateParams));
            }
            return DefWindowProcW(h, m, w, l);
        }
        auto* self = reinterpret_cast<TrayUi*>(GetWindowLongPtrW(h, GWLP_USERDATA));
        if (self) {
            if (m == WM_QUERYENDSESSION) return TRUE;
            if (m == WM_ENDSESSION) {
                if (w != 0) self->quit_requested_.store(true, std::memory_order_release);
                return 0;
            }
            if (m == WM_CLOSE) {
                self->quit_requested_.store(true, std::memory_order_release);
                return 0;
            }
            if (self->taskbar_created_msg_ != 0 && m == self->taskbar_created_msg_) {
                self->on_taskbar_created();
                return 0;
            }
        }
        return DefWindowProcW(h, m, w, l);
    }

    void dialog_loop() {
        dialog_tid_.store(GetCurrentThreadId(), std::memory_order_release);
        for (;;) {
            DialogMsg msg;
            {
                std::unique_lock lk(dialog_mu_);
                dialog_cv_.wait(lk, [&] { return dialog_stop_ || pending_dialog_.has_value(); });
                if (dialog_stop_) break;
                msg = std::move(*pending_dialog_);
                pending_dialog_.reset();
                dialog_showing_ = true;
            }
            if (hooks_.on_dialog) {
                hooks_.on_dialog(msg.title, msg.body, msg.urgent);
            } else {
                UINT flags = MB_OK | MB_TOPMOST | MB_SETFOREGROUND;
                flags |= msg.urgent ? MB_ICONWARNING : MB_ICONINFORMATION;
                MessageBoxW(nullptr, msg.body.c_str(), msg.title.c_str(), flags);
            }
            {
                std::lock_guard lk(dialog_mu_);
                dialog_showing_ = false;
            }
            dialog_cv_.notify_all();
        }
        dialog_tid_.store(0, std::memory_order_release);
    }

    void stop_dialog_thread() {
        {
            std::lock_guard lk(dialog_mu_);
            dialog_stop_ = true;
            pending_dialog_.reset();
        }
        dialog_cv_.notify_all();
        if (!dialog_thread_.joinable()) return;
        for (int attempt = 0; attempt < 40; ++attempt) {
            {
                std::lock_guard lk(dialog_mu_);
                if (!dialog_showing_) break;
            }
            if (hooks_.on_cancel_dialog) {
                hooks_.on_cancel_dialog();
            } else if (const DWORD tid = dialog_tid_.load(std::memory_order_acquire); tid != 0) {
                EnumThreadWindows(
                    tid,
                    [](HWND h, LPARAM) -> BOOL {
                        PostMessageW(h, WM_CLOSE, 0, 0);
                        return TRUE;
                    },
                    0);
            }
            std::unique_lock lk(dialog_mu_);
            if (dialog_cv_.wait_for(lk, std::chrono::milliseconds(50), [&] { return !dialog_showing_; })) break;
        }
        dialog_thread_.join();
    }

    TrayTestHooks hooks_;
    int64_t retry_interval_ms_ = 2000;
    UINT taskbar_created_msg_ = 0;
    HICON icon_ = nullptr;
    HWND hwnd_ = nullptr;
    std::wstring tip_ = L"Monitored by XephyGuard";
    bool icon_added_ = false;
    int64_t next_add_retry_ms_ = 0;
    std::atomic<bool> quit_requested_{false};

    std::mutex dialog_mu_;
    std::condition_variable dialog_cv_;
    std::optional<DialogMsg> pending_dialog_;
    bool dialog_stop_ = false;
    bool dialog_showing_ = false;
    std::atomic<DWORD> dialog_tid_{0};
    std::thread dialog_thread_;
};

}  // namespace

std::unique_ptr<IWindowMonitor> make_window_monitor() { return std::make_unique<WindowMonitor>(); }
std::unique_ptr<IClipboardMonitor> make_clipboard_monitor() { return std::make_unique<ClipboardMonitor>(); }
std::unique_ptr<IInputTimingMonitor> make_input_monitor() { return std::make_unique<InputMonitor>(); }
bool filter_ll_key_for_tests(uint8_t held[256], WPARAM wp, DWORD vk, DWORD flags) {
    std::array<uint8_t, 256> arr{};
    std::memcpy(arr.data(), held, arr.size());
    const bool keep = InputMonitor::filter_key_event(arr, wp, vk, flags);
    std::memcpy(held, arr.data(), arr.size());
    return keep;
}
std::unique_ptr<IStudentUi> make_student_ui() { return std::make_unique<TrayUi>(); }
std::unique_ptr<IStudentUi> make_student_ui_for_tests(TrayTestHooks hooks, HWND* out_hwnd, UINT* out_taskbar_msg) {
    return std::make_unique<TrayUi>(std::move(hooks), out_hwnd, out_taskbar_msg);
}
bool probe_clipboard(PasteInfo& out) {
    out.is_copy = false;
    // Caller (PasteProbeWorker) already waits 50 ms for the target app; measure_clipboard retries OpenClipboard.
    return measure_clipboard(out, nullptr);
}

}  // namespace xg::win
