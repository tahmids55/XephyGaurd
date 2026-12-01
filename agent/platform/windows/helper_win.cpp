// Helper-side Windows adapters (run in the user's session):
//  - foreground window via SetWinEventHook(EVENT_SYSTEM_FOREGROUND)
//  - copy events via AddClipboardFormatListener (content reduced to numbers, then wiped)
//  - key timing via WH_KEYBOARD_LL (timestamps + backspace/paste-chord bits only)
//  - tray icon indicator + balloon notifications via Shell_NotifyIcon
#include "win_common.hpp"  // must precede other Windows SDK headers
#include <shellapi.h>

#include <atomic>
#include <cstring>
#include <mutex>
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

private:
    static LRESULT CALLBACK ll_keyboard(int code, WPARAM wp, LPARAM lp) {
        if (code == HC_ACTION && (wp == WM_KEYDOWN || wp == WM_SYSKEYDOWN)) {
            if (auto* inst = g_input_monitor.load(std::memory_order_acquire)) {
                const auto* k = reinterpret_cast<KBDLLHOOKSTRUCT*>(lp);
                // injected keys (SendInput, auto-typers) are counted too: they are part of what we measure
                const DWORD vk = k->vkCode;
                const bool ctrl = (GetAsyncKeyState(VK_CONTROL) & 0x8000) != 0;
                const bool shift = (GetAsyncKeyState(VK_SHIFT) & 0x8000) != 0;
                const bool modifier = vk == VK_CONTROL || vk == VK_LCONTROL || vk == VK_RCONTROL || vk == VK_SHIFT ||
                                      vk == VK_LSHIFT || vk == VK_RSHIFT || vk == VK_MENU || vk == VK_LMENU ||
                                      vk == VK_RMENU;
                if (!modifier) {
                    inst->enqueue_from_hook(
                        KeyEvent{now_ms(), vk == VK_BACK, (ctrl && vk == 'V') || (shift && vk == VK_INSERT)});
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
    TrayUi() {
        WNDCLASSW wc{};
        wc.lpfnWndProc = DefWindowProcW;
        wc.hInstance = GetModuleHandleW(nullptr);
        wc.lpszClassName = L"XephyGuardTray";
        RegisterClassW(&wc);
        hwnd_ = CreateWindowExW(0, wc.lpszClassName, L"XephyGuard", 0, 0, 0, 0, 0, HWND_MESSAGE, nullptr, wc.hInstance,
                                nullptr);
        nid_.cbSize = sizeof nid_;
        nid_.hWnd = hwnd_;
        nid_.uID = 1;
        nid_.uFlags = NIF_ICON | NIF_TIP | NIF_SHOWTIP;
        nid_.hIcon = LoadIconW(nullptr, MAKEINTRESOURCEW(32518));  // IDI_SHIELD
        wcsncpy_s(nid_.szTip, L"Monitored by XephyGuard", _TRUNCATE);
        Shell_NotifyIconW(NIM_ADD, &nid_);
        nid_.uVersion = NOTIFYICON_VERSION_4;
        Shell_NotifyIconW(NIM_SETVERSION, &nid_);
    }
    ~TrayUi() override { Shell_NotifyIconW(NIM_DELETE, &nid_); }
    void set_indicator(const std::string& text, const std::string&) override {
        nid_.uFlags = NIF_TIP | NIF_SHOWTIP;
        wcsncpy_s(nid_.szTip, to_wide(text).c_str(), _TRUNCATE);
        Shell_NotifyIconW(NIM_MODIFY, &nid_);
    }
    void notify(const std::string& title, const std::string& body, bool urgent) override {
        nid_.uFlags = NIF_INFO | NIF_ICON | NIF_TIP;
        wcsncpy_s(nid_.szInfoTitle, to_wide(title).c_str(), _TRUNCATE);
        wcsncpy_s(nid_.szInfo, to_wide(body).c_str(), _TRUNCATE);
        nid_.dwInfoFlags = urgent ? (NIIF_WARNING | NIIF_LARGE_ICON) : (NIIF_INFO | NIIF_LARGE_ICON);
        Shell_NotifyIconW(NIM_MODIFY, &nid_);

        // Also display an unmistakable modal message dialog directly in the student's desktop session
        // in a detached thread so it does not block the helper message pump.
        const auto wtitle = to_wide(title.empty() ? "Message from your instructor" : title);
        const auto wbody = to_wide(body);
        std::thread([wtitle, wbody, urgent]() {
            UINT flags = MB_OK | MB_TOPMOST | MB_SETFOREGROUND;
            flags |= urgent ? (MB_ICONWARNING | MB_SYSTEMMODAL) : MB_ICONINFORMATION;
            MessageBoxW(nullptr, wbody.c_str(), wtitle.c_str(), flags);
        }).detach();
    }
    void pump(int ms) override {
        MsgWaitForMultipleObjects(0, nullptr, FALSE, DWORD(ms), QS_ALLINPUT);
        MSG m;
        while (PeekMessageW(&m, nullptr, 0, 0, PM_REMOVE)) {
            TranslateMessage(&m);
            DispatchMessageW(&m);
        }
    }

private:
    HWND hwnd_ = nullptr;
    NOTIFYICONDATAW nid_{};
};

}  // namespace

std::unique_ptr<IWindowMonitor> make_window_monitor() { return std::make_unique<WindowMonitor>(); }
std::unique_ptr<IClipboardMonitor> make_clipboard_monitor() { return std::make_unique<ClipboardMonitor>(); }
std::unique_ptr<IInputTimingMonitor> make_input_monitor() { return std::make_unique<InputMonitor>(); }
std::unique_ptr<IStudentUi> make_student_ui() { return std::make_unique<TrayUi>(); }
bool probe_clipboard(PasteInfo& out) {
    out.is_copy = false;
    // Caller (PasteProbeWorker) already waits 50 ms for the target app; measure_clipboard retries OpenClipboard.
    return measure_clipboard(out, nullptr);
}

}  // namespace xg::win
