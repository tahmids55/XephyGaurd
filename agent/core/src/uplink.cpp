#include "xg/uplink.hpp"

#include <algorithm>
#include <thread>

#include "xg/json_read.hpp"
#include "xg/log.hpp"
#include "xg/pusher.hpp"
#include "xg/util.hpp"

namespace xg {

namespace {
constexpr int64_t kMinPolicyFetchGapMs = 2000;  // never refetch in a tight loop (e.g. an invalid policy)
}

net::TlsOptions tls_options_for(const UplinkView& v, bool with_cert) {
    net::TlsOptions o;
    o.ca_file = v.ca_file;
    if (with_cert) {
        o.cert_file = v.cert_file;
        o.key_file = v.key_file;
    }
    o.expected_host = v.ccc_host;
    o.timeout_ms = 10000;
    return o;
}

void Uplink::wake() {
    {
        std::lock_guard lk(wake_mu_);
        wake_ = true;
    }
    wake_cv_.notify_all();
}

void Uplink::queue_evidence(EvidenceUpload u) {
    if (u.after_events) {
        // Called after the core emitted the rule_hit, so the queue's last seq covers it.
        u.after_seq = queue_ ? queue_->last_seq() : 0;
        u.queued_ms = steady_ms();
    }
    {
        std::lock_guard lk(evidence_mu_);
        evidence_ = std::move(u);
    }
    wake();
}

void Uplink::send_evidence(const UplinkView& v) {
    std::optional<EvidenceUpload> u;
    {
        std::lock_guard lk(evidence_mu_);
        if (evidence_ && evidence_->after_events) {
            if (steady_ms() - evidence_->queued_ms > kEvidenceWaitMs) {
                log::warn("evidence: dropped, its rule_hit was not stored within 60 s");
                evidence_.reset();
                return;
            }
            if (acked_seq_ < evidence_->after_seq) return;  // the CCC does not know this nonce yet
        }
        u.swap(evidence_);
    }
    if (!u || !protocol::valid_evidence_nonce(u->nonce)) return;
    auto r = api(v).request("POST", protocol::evidence_upload_path(u->nonce, u->masked), u->masked ? "" : u->jpeg,
                            {{"Content-Type", u->masked ? "application/octet-stream" : "image/jpeg"}});
    if (r.ok()) {
        status_.bytes_up += u->jpeg.size();
        log::info("evidence: {} uploaded", u->masked ? "masked notice" : "screenshot");
    } else {
        log::warn("evidence: upload failed ({} {})", r.status, r.error);
    }
}

net::HttpsClient& Uplink::api(const UplinkView& v) {
    const std::string key = v.ccc_host + ":" + std::to_string(v.api_port) + ":" + v.token;
    if (!api_ || key != api_key_) {
        api_ = std::make_unique<net::HttpsClient>(v.ccc_host, v.api_port, tls_options_for(v, true));
        api_->set_bearer(v.token);
        api_key_ = key;
    }
    return *api_;
}

int Uplink::poll_enrollment(const UplinkView& v, int64_t now) {
    if (v.enrollment_id.empty()) {
        if (!warned_not_enrolled_) {
            log::warn("agent is not enrolled: run `xephyguard-agent enroll --key <lab key>`");
            warned_not_enrolled_ = true;
        }
        return kEnrollPollMs;
    }
    if (enroll_state_id_ != v.enrollment_id) {
        enroll_state_id_ = v.enrollment_id;
        enroll_stopped_ = false;
        enroll_error_status_.clear();
        enroll_next_poll_ms_ = 0;
    }
    if (enroll_posted_for_ == v.enrollment_id) return kEnrollPollMs;  // the core is applying it
    if (enroll_stopped_) return kEnrollBackoffMs;
    if (now < enroll_next_poll_ms_) {
        return int(std::clamp<int64_t>(enroll_next_poll_ms_ - now, 1, kEnrollBackoffMs));
    }

    net::HttpResponse r;
    if (enroll_fetcher_) {
        r = enroll_fetcher_(v);
    } else {
        net::HttpsClient c(v.ccc_host, v.api_port, tls_options_for(v, false));
        r = c.request("GET", std::string(protocol::kEnrollPath) + "/" + v.enrollment_id + "?poll_token=" + v.poll_token);
    }
    if (!r.ok()) return kEnrollPollMs;
    auto j = json::parse(r.body, nullptr, false);
    const auto st = jr::str(j, "status");
    msg::EnrollApproved a{jr::str(j, "cert_pem"), jr::str(j, "ca_pem"), jr::str(j, "token"), jr::i64(j, "pc_id", 0, 1)};
    if (st == "approved" && !a.cert_pem.empty() && !a.token.empty() && a.pc_id > 0) {
        if (core_.post(std::move(a))) enroll_posted_for_ = v.enrollment_id;
        return kEnrollPollMs;
    }
    if (st == "rejected") {
        if (enroll_error_status_ != st) {
            log::error("enrollment #{} was rejected by the CCC administrator; stopping polling (re-run `xephyguard-agent enroll`)",
                       v.enrollment_id);
            enroll_error_status_ = st;
        }
        enroll_stopped_ = true;
        return kEnrollBackoffMs;
    }
    if (st == "collected" || st == "superseded") {
        if (enroll_error_status_ != st) {
            log::error("enrollment #{} status is '{}'; backing off {} s (re-run `xephyguard-agent enroll` if this PC stays offline)",
                       v.enrollment_id, st, kEnrollBackoffMs / 1000);
            enroll_error_status_ = st;
        }
        enroll_next_poll_ms_ = now + kEnrollBackoffMs;
        return kEnrollBackoffMs;
    }
    return kEnrollPollMs;
}

bool Uplink::fetch_policy(const UplinkView& v) {
    auto r = api(v).request("GET", protocol::kPolicyPath);
    if (!r.ok()) {
        log::warn("policy: fetch failed ({} {})", r.status, r.error);
        return false;
    }
    auto j = json::parse(r.body, nullptr, false);
    if (j.is_discarded() || !j.is_object() || !j.contains("policy") || !j["policy"].is_object()) {
        log::warn("policy: response is not a policy object");
        return false;
    }
    return core_.post(msg::PolicyFetched{std::move(j)});
}

bool Uplink::flush_once() {
    const auto v = view_.get();
    if (!v->enrolled) return false;
    const auto events = queue_ ? queue_->peek(protocol::kMaxBatchEvents) : std::vector<Event>{};
    json hb = v->heartbeat;
    if (hb.is_object()) {
        hb["local_time_ms"] = now_ms();
        if (hb.contains("usage") && hb["usage"].is_object()) hb["usage"]["bytes_up"] = status_.bytes_up.load();
        hb["queue_depth"] = queue_ ? queue_->size() : 0;
    }
    size_t included = 0;
    const std::string s = protocol::build_batch(v->pc_id, events, hb, &included).dump();
    const int64_t t0 = now_ms();
    auto r = api(*v).request("POST", protocol::kEventsPath, s);
    const int64_t t1 = now_ms();
    if (!r.ok()) {
        if (r.status == 401 || r.status == 403) log::error("uplink: CCC rejected our credentials ({})", r.status);
        else log::debug("uplink: send failed ({} {})", r.status, r.error);
        return false;
    }
    status_.bytes_up += s.size();
    std::string err;
    auto ack = protocol::parse_batch_ack(r.body, &err);
    if (!ack) {
        log::warn("uplink: bad ack: {}", err);
        return false;
    }
    if (queue_ && ack->ack_seq > 0) queue_->ack(ack->ack_seq);
    if (ack->ack_seq > acked_seq_) acked_seq_ = ack->ack_seq;
    core_.post(msg::AckReceived{*ack, t0, t1});
    return true;
}

void Uplink::run(const std::atomic<bool>& stop) {
    int fail_backoff_s = 1;
    while (!stop) {
        int wait_ms = kEnrollPollMs;
        try {
            const auto v = view_.get();
            if (!v->enrolled) {
                wait_ms = poll_enrollment(*v, steady_ms());
            } else {
                const int64_t now = steady_ms();
                if (policy_dirty_ && now - last_policy_fetch_ >= kMinPolicyFetchGapMs) {
                    last_policy_fetch_ = now;
                    if (fetch_policy(*v)) policy_dirty_ = false;
                }
                send_evidence(*v);  // first: the nonce expires 60 s after the alert
                const bool ok = flush_once();
                if (ok) send_evidence(*v);  // local fast path: right after the ack that stored its rule_hit
                if (ok != status_.online.load())
                    log::info("uplink: CCC {}", ok ? "reachable" : "unreachable (buffering locally)");
                status_.online = ok;
                if (ok) {
                    fail_backoff_s = 1;
                    // A new policy announced in the ack is fetched right away (realtime may be unavailable).
                    const int64_t gap = last_policy_fetch_ + kMinPolicyFetchGapMs - steady_ms();
                    wait_ms = policy_dirty_ ? int(std::max<int64_t>(0, gap))
                              : (queue_ && queue_->size() > 0) ? 200
                                                               : v->heartbeat_s * 1000;
                } else {
                    wait_ms = fail_backoff_s * 1000;
                    fail_backoff_s = std::min(fail_backoff_s * 2, 30);
                }
            }
        } catch (const std::exception& e) {
            // Server data must never terminate the root service (I-AGENT-13).
            log::error("uplink: {}", e.what());
            status_.online = false;
        }
        std::unique_lock lk(wake_mu_);
        wake_cv_.wait_for(lk, std::chrono::milliseconds(wait_ms), [&] { return stop.load() || wake_; });
        wake_ = false;
    }
}

void Realtime::run(const std::atomic<bool>& stop) {
    while (!stop) {
        const auto v = view_.get();
        if (!v->enrolled || !v->realtime.is_object() || jr::str(v->realtime, "app_key").empty()) {
            for (int i = 0; i < 20 && !stop; ++i) std::this_thread::sleep_for(std::chrono::milliseconds(100));
            continue;
        }
        net::PusherConfig pc;
        pc.host = v->ccc_host;
        // Reverb is served by the same nginx endpoint as the API, so reuse the port the agent already
        // reaches the CCC on (the server cannot know about NAT / port forwarding in between).
        pc.port = v->api_port;
        pc.app_key = jr::str(v->realtime, "app_key");
        pc.channel = jr::str(v->realtime, "channel", "private-pc." + v->pc_id);
        pc.auth_path = jr::str(v->realtime, "auth_path", protocol::kBroadcastAuthPath);
        net::HttpsClient api(v->ccc_host, v->api_port, tls_options_for(*v, true));
        api.set_bearer(v->token);
        net::PusherClient client(pc, tls_options_for(*v, true), api, [this](const std::string& event, const json& data) {
            if (event != "command") return;
            try {
                std::string err;
                if (auto cmd = protocol::parse_command(data, &err)) {
                    if (!core_.post(msg::CommandMsg{std::move(*cmd)})) log::error("realtime: core busy, command dropped");
                } else {
                    log::warn("realtime: rejected command: {}", err);
                }
            } catch (const std::exception& e) {
                log::error("realtime: command failed: {}", e.what());
            }
        });
        std::atomic<bool> session_stop{false};
        std::thread watcher([&] {
            while (!stop && !session_stop) {
                status_.realtime_connected = client.connected();
                std::this_thread::sleep_for(std::chrono::milliseconds(500));
            }
        });
        try {
            client.run(stop);
        } catch (const std::exception& e) {
            log::error("realtime: {}", e.what());
            std::this_thread::sleep_for(std::chrono::seconds(2));
        }
        session_stop = true;
        watcher.join();
        status_.realtime_connected = false;
    }
}

}  // namespace xg
