#include "screen_streamer.hpp"

#include <algorithm>
#include <chrono>
#include <mutex>
#include <stdexcept>
#include <vector>

#include "agent_state.h"
#include "downscale.h"
#include "still_jpeg.h"

#if defined(_WIN32)
#include "win_dxgi_capture.h"
#include "win_gdi_capture.h"
#include "win_multi_capture.h"
#else
#include "x11_capture.h"
#ifdef Status
#undef Status
#endif
#endif

namespace xg {
namespace {

// Defers creating and initializing the underlying capture backend until initialize() (on_view_start)
// and releases it in stop() (on_view_stop). On Windows this keeps D3D11/DXGI closed while idle and
// retries DXGI on each new view instead of permanently downgrading to GDI after lock-screen startup (BUG-24).
class LazyCapture final : public ScreenCapture {
public:
    using MakeInitialized = std::function<std::shared_ptr<ScreenCapture>()>;

    explicit LazyCapture(MakeInitialized make_initialized) : make_(std::move(make_initialized)) {}
    ~LazyCapture() override { stop(); }

    bool initialize() override {
        stop();
        auto next = make_ ? make_() : nullptr;
        if (!next) return false;
        std::lock_guard lk(mu_);
        backend_ = std::move(next);
        if (pending_monitor_ != 0) backend_->select_monitor(pending_monitor_);
        return true;
    }

    bool start() override {
        auto b = backend();
        return b && b->start();
    }

    CaptureStatus capture(Frame& out) override {
        auto b = backend();
        return b ? b->capture(out) : CaptureStatus::Error;
    }

    void stop() override {
        std::shared_ptr<ScreenCapture> old;
        {
            std::lock_guard lk(mu_);
            old = std::move(backend_);
        }
        if (old) old->stop();
    }

    void request_full() override {
        if (auto b = backend()) b->request_full();
    }

    bool wait_for_change(int timeout_ms) override {
        auto b = backend();
        return b && b->wait_for_change(timeout_ms);
    }

    void interrupt_wait() override {
        if (auto b = backend()) b->interrupt_wait();
    }

    bool cursor_position(int& x, int& y) override {
        auto b = backend();
        return b && b->cursor_position(x, y);
    }

    std::vector<MonitorInfo> monitors() override {
        auto b = backend();
        return b ? b->monitors() : std::vector<MonitorInfo>{};
    }

    bool select_monitor(uint16_t id) override {
        std::lock_guard lk(mu_);
        pending_monitor_ = id;
        return backend_ ? backend_->select_monitor(id) : false;
    }

    bool all_screens_view() const override {
        auto b = backend();
        return b && b->all_screens_view();
    }

private:
    std::shared_ptr<ScreenCapture> backend() const {
        std::lock_guard lk(mu_);
        return backend_;
    }

    MakeInitialized make_;
    mutable std::mutex mu_;
    std::shared_ptr<ScreenCapture> backend_;
    uint16_t pending_monitor_ = 0;
};

std::shared_ptr<ScreenCapture> make_platform_live_initialized() {
#if defined(_WIN32)
    auto dxgi = std::make_shared<WinMultiOutputCapture>();  // every output, one at a time (screen Step 36)
    if (dxgi->initialize()) return dxgi;
    auto gdi = std::make_shared<WinGdiCapture>();
    return gdi->initialize() ? gdi : nullptr;
#else
    auto x11 = std::make_shared<X11Capture>();
    return x11->initialize() ? x11 : nullptr;
#endif
}

std::shared_ptr<ScreenCapture> make_platform_evidence_initialized(bool live_active) {
#if defined(_WIN32)
    // Prefer GDI for one-shot evidence captures so we never open a competing DXGI duplication
    // alongside an active live view (and static desktops capture immediately without wait timeout).
    auto gdi = std::make_shared<WinGdiCapture>();
    if (gdi->initialize()) return gdi;
    if (!live_active) {
        auto dxgi = std::make_shared<WinMultiOutputCapture>();
        if (dxgi->initialize()) return dxgi;
    }
    return nullptr;
#else
    (void)live_active;
    auto x11 = std::make_shared<X11Capture>();
    return x11->initialize() ? x11 : nullptr;
#endif
}

// The gateway's Status message carries the viewers' mode in the reserved header field (bytes 26-27, u16 LE,
// docs/PROTOCOL.md): 2 snapshot, 3 wall, anything else (0 not stated, 1 live) is live.
const char* mode_from_status(std::string_view msg) {
    if (msg.size() < kHeaderSize) return "live";
    const uint16_t code = static_cast<uint8_t>(msg[26]) | (static_cast<uint16_t>(static_cast<uint8_t>(msg[27])) << 8);
    return code == 2 ? "snapshot" : code == 3 ? "wall" : "live";
}

constexpr size_t kMaxTitleBytes = 512;  // bounds the regex work on a title the student controls

std::shared_ptr<PrivacyFilter> make_filter(const WindowSource& src, const std::vector<MaskRule>& rules) {
    auto f = std::make_shared<PrivacyFilter>();
    std::vector<PrivacyRule> pr;
    for (const auto& r : rules) {
        PrivacyRule x;
        if (!r.app.empty()) x.process_name = r.app;
        if (!r.title_regex.empty()) x.title_regex = r.title_regex;
        pr.push_back(std::move(x));
    }
    f->set_rules(std::move(pr));
    f->set_window_provider([src]() -> xg::WindowInfo {
        auto w = src ? src() : std::nullopt;
        if (!w) throw std::runtime_error("foreground window unknown");  // PrivacyFilter turns this into MASKED
        if (w->title.size() > kMaxTitleBytes) w->title.resize(kMaxTitleBytes);
        return {w->app, {}, w->title};
    });
    return f;
}

}  // namespace

struct ScreenStreamer::Impl {
    CaptureFactory factory;
    CaptureFactory evidence_factory;
    mutable std::mutex mu;
    std::unique_ptr<AgentStateMachine> sm;
    uint32_t stream_id = 0;
    std::chrono::steady_clock::time_point lease_until{};  // default (epoch): no lease
    bool lease_active_locked() const { return std::chrono::steady_clock::now() < lease_until; }
    std::string mode = "live";  // what the gateway last asked for: wall, snapshot or live
    bool viewing = false;
    std::function<void(bool)> on_viewing_changed;
    WindowSource window_source;
    std::vector<MaskRule> mask_rules;
    ScreenEncoding encoding;
    double cpu_budget_pct = 8.0;
    std::shared_ptr<FrameOut> out;  // kept so a settings change can rebuild the state machine
    LazyCapture::MakeInitialized live_maker_locked() const {
        if (factory) {
            return [f = factory]() -> std::shared_ptr<ScreenCapture> {
                auto cap = f();
                return (cap && cap->initialize()) ? cap : nullptr;
            };
        }
        return make_platform_live_initialized;
    }
    void make_sm_locked() {
        EncoderConfig cfg{};
        cfg.codec = encoding.webp ? Codec::Webp : Codec::Jpeg;
        cfg.quality_text = std::clamp(encoding.quality, 10, 100);
        cfg.webp_method = std::clamp(encoding.webp_method, 0, 6);
        auto capture = std::make_shared<LazyCapture>(live_maker_locked());
        // Called on the capture thread; the IPC client serialises writes with the helper's other messages.
        sm = std::make_unique<AgentStateMachine>(std::move(capture), cfg, [o = out](const std::vector<uint8_t>& d) {
            (*o)(std::string_view(reinterpret_cast<const char*>(d.data()), d.size()));
        });
        sm->set_cpu_budget_pct(cpu_budget_pct);
        install_filter_locked();  // always: with no window source the filter masks everything
    }
    // The filter is rebuilt (not mutated) when the rules change; the state machine swaps it under its own lock.
    void install_filter_locked() {
        if (sm) sm->set_privacy_filter(make_filter(window_source, mask_rules));
    }

    void set_viewing(bool v) {
        if (viewing == v) return;
        viewing = v;
        if (on_viewing_changed) on_viewing_changed(v);
    }
    void stop_capture_locked() {
        if (sm && sm->is_thread_running()) sm->on_view_stop();
        set_viewing(false);
    }
};

ScreenStreamer::ScreenStreamer(CaptureFactory factory, CaptureFactory evidence_factory)
    : impl_(std::make_unique<Impl>()) {
    impl_->factory = std::move(factory);
    impl_->evidence_factory = std::move(evidence_factory);
}

ScreenStreamer::~ScreenStreamer() { stop(); }

void ScreenStreamer::set_window_source(WindowSource src) {
    std::lock_guard lk(impl_->mu);
    impl_->window_source = std::move(src);
    impl_->install_filter_locked();
}

void ScreenStreamer::set_mask_rules(std::vector<MaskRule> rules) {
    std::lock_guard lk(impl_->mu);
    impl_->mask_rules = std::move(rules);
    impl_->install_filter_locked();
}

void ScreenStreamer::set_encoding(const ScreenEncoding& enc) {
    std::lock_guard lk(impl_->mu);
    if (impl_->encoding == enc) return;
    impl_->encoding = enc;
    if (impl_->sm && !impl_->sm->is_thread_running()) {  // armed, not capturing: rebuild now
        impl_->make_sm_locked();
    }
}

void ScreenStreamer::set_cpu_budget_pct(double pct) {
    std::lock_guard lk(impl_->mu);
    impl_->cpu_budget_pct = std::clamp(pct, 1.0, 100.0);
    if (impl_->sm) impl_->sm->set_cpu_budget_pct(impl_->cpu_budget_pct);
}

StreamStats ScreenStreamer::stream_stats() const {
    std::lock_guard lk(impl_->mu);
    return impl_->sm ? impl_->sm->stream_stats() : StreamStats{};
}

ScreenCost ScreenStreamer::cost() const {
    const StreamStats s = stream_stats();
    return ScreenCost{s.cpu_pct, s.level};
}

bool ScreenStreamer::start(uint32_t stream_id, FrameOut out, std::function<void(bool)> on_viewing_changed) {
    if (stream_id == 0 || !out) return false;
    std::lock_guard lk(impl_->mu);
    if (impl_->sm && impl_->stream_id == stream_id) return true;
    impl_->stop_capture_locked();
    impl_->sm.reset();
    impl_->out = std::make_shared<FrameOut>(std::move(out));
    impl_->make_sm_locked();
    impl_->stream_id = stream_id;
    impl_->on_viewing_changed = std::move(on_viewing_changed);
    return true;
}

void ScreenStreamer::grant_lease(int ttl_s) {
    std::lock_guard lk(impl_->mu);
    impl_->lease_until = std::chrono::steady_clock::now() + std::chrono::seconds(std::clamp(ttl_s, 1, 120));
}

void ScreenStreamer::tick() {
    std::lock_guard lk(impl_->mu);
    if (impl_->sm && impl_->sm->is_thread_running() && !impl_->lease_active_locked()) impl_->stop_capture_locked();
}

void ScreenStreamer::on_gateway_message(std::string_view msg) {
    std::lock_guard lk(impl_->mu);
    if (!impl_->sm) return;
    const auto* bytes = reinterpret_cast<const uint8_t*>(msg.data());
    if (auto m = decode(bytes, msg.size())) {
        if (m->type == MsgType::Status && m->flags == 0) {  // no viewer left
            impl_->stop_capture_locked();
            impl_->mode = "live";
            return;
        }
        if (m->type == MsgType::Status) impl_->mode = mode_from_status(msg);
        if (m->type == MsgType::KeyframeReq || (m->type == MsgType::Status && m->flags > 0)) {
            if (!impl_->lease_active_locked()) return;  // no CCC lease: a gateway request alone never starts capture
            // A different mode (a wall viewer became a live one, or the reverse) restarts capture with it.
            if (impl_->sm->is_thread_running() && impl_->sm->mode() != impl_->mode) impl_->sm->on_view_stop();
            if (!impl_->sm->is_thread_running()) {
                impl_->sm->on_view_stop();
                impl_->sm->on_view_start(impl_->stream_id, impl_->mode);
            }
            impl_->set_viewing(impl_->sm->is_thread_running());
        }
    }
    impl_->sm->on_incoming_message(bytes, msg.size());
}

void ScreenStreamer::on_link_lost() {
    std::lock_guard lk(impl_->mu);
    impl_->lease_until = {};  // the service grants it again when it reconnects
    impl_->stop_capture_locked();
}

void ScreenStreamer::stop() {
    if (!impl_) return;
    std::lock_guard lk(impl_->mu);
    impl_->stop_capture_locked();
    impl_->sm.reset();
    impl_->stream_id = 0;
}

EvidenceShot ScreenStreamer::evidence_shot(const EvidenceRequest& req) {
    using Kind = EvidenceShot::Kind;
    const int max_w = std::clamp(req.max_width, 320, 3840);
    const int quality = std::clamp(req.quality, 30, 95);
    const size_t max_bytes = std::clamp<size_t>(req.max_bytes, 64 * 1024, 4 * 1024 * 1024);
    CaptureFactory factory;
    CaptureFactory evidence_factory;
    bool live_active = false;
    std::shared_ptr<PrivacyFilter> filter;
    {
        std::lock_guard lk(impl_->mu);  // copies only: the capture below runs without the streamer lock
        factory = impl_->factory;
        evidence_factory = impl_->evidence_factory;
        live_active = impl_->sm && impl_->sm->is_thread_running();
        filter = make_filter(impl_->window_source, impl_->mask_rules);
    }
    auto ms = [] {
        return static_cast<uint64_t>(std::chrono::duration_cast<std::chrono::milliseconds>(
                                         std::chrono::steady_clock::now().time_since_epoch()).count());
    };
    if (filter->check_masked(ms())) return {Kind::masked, {}, {}};
    std::shared_ptr<ScreenCapture> cap;
    if (evidence_factory) {
        auto c = evidence_factory();
        if (c && c->initialize()) cap = std::move(c);
    } else if (factory) {
        auto c = factory();
        if (c && c->initialize()) cap = std::move(c);
    } else {
        cap = make_platform_evidence_initialized(live_active);
    }
    if (!cap || !cap->start()) return {Kind::failed, {}, "capture_unavailable"};
    if (cap->all_screens_view()) cap->select_monitor(kAllScreens);  // the whole desktop, every monitor
    cap->request_full();
    Frame f;
    CaptureStatus st = CaptureStatus::Error;
    for (int i = 0; i < 5; ++i) {  // a fresh capture normally returns the whole screen at once
        st = cap->capture(f);
        if (st != CaptureStatus::NoChange) break;
        cap->wait_for_change(50);
        cap->request_full();
    }
    cap->stop();
    if (st == CaptureStatus::SecureDesktop || (st == CaptureStatus::Ok && f.secure_desktop))
        return {Kind::masked, {}, {}};
    if (st != CaptureStatus::Ok || f.width <= 0 || f.height <= 0 || f.stride < f.width * 4 ||
        f.bgra.size() < static_cast<size_t>(f.stride) * static_cast<size_t>(f.height))
        return {Kind::failed, {}, "capture_failed"};
    // The window may have changed while the screen was read: check again, the picture is dropped if masked now.
    if (filter->check_masked(ms())) return {Kind::masked, {}, {}};

    std::vector<uint8_t> scaled;
    const uint8_t* px = f.bgra.data();
    int w = f.width, h = f.height, stride = f.stride;
    if (w > max_w) {
        int sh = 0;
        scaled = downscale_box(f, max_w, &sh);
        if (scaled.empty() || sh <= 0) return {Kind::failed, {}, "scale_failed"};
        px = scaled.data();
        w = max_w;
        h = sh;
        stride = max_w * 4;
    }
    std::string jpeg = encode_still_jpeg(px, w, h, stride, quality);
    if (jpeg.size() > max_bytes) jpeg = encode_still_jpeg(px, w, h, stride, 30);  // busy screen: one smaller try
    if (jpeg.empty()) return {Kind::failed, {}, "encode_failed"};
    if (jpeg.size() > max_bytes) return {Kind::failed, {}, "too_large"};
    return {Kind::jpeg, std::move(jpeg), {}};
}

bool ScreenStreamer::is_running() const {
    std::lock_guard lk(impl_->mu);
    return impl_->sm != nullptr;
}

bool ScreenStreamer::is_capturing() const {
    std::lock_guard lk(impl_->mu);
    return impl_->sm && impl_->sm->is_thread_running();
}

}  // namespace xg
