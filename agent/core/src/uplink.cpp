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
    if (!protocol::valid_evidence_nonce(u.nonce)) return;
    if (u.queued_ms == 0) u.queued_ms = steady_ms();
    if (u.after_events && u.after_seq == 0) {
        // Called after the core emitted the rule_hit, so the queue's last seq covers it.
        u.after_seq = queue_ ? queue_->last_seq() : 0;
    }
    {
        std::lock_guard lk(evidence_mu_);
        if (evidence_queue_.size() >= kMaxEvidenceQueue) {
            log::warn("evidence: queue full ({}), dropping oldest upload", kMaxEvidenceQueue);
            evidence_queue_.pop_front();
        }
        evidence_queue_.push_back(std::move(u));
    }
    wake();
}

size_t Uplink::pending_evidence_count() {
    std::lock_guard lk(evidence_mu_);
    return evidence_queue_.size();
}

int Uplink::next_evidence_wait_ms(int64_t now) {
    std::lock_guard lk(evidence_mu_);
    int best = -1;
    for (const auto& item : evidence_queue_) {
        if (now - item.queued_ms >= kEvidenceDeadlineMs) return 0;
        if (item.after_events && acked_seq_.load() < item.after_seq) continue;
        const int64_t ready_at = std::max(item.next_retry_ms, evidence_backoff_until_ms_);
        const int64_t wait = std::max<int64_t>(0, ready_at - now);
        const int clamped = int(std::min<int64_t>(wait, kEvidenceDeadlineMs));
        if (best < 0 || clamped < best) best = clamped;
    }
    return best;
}

void Uplink::send_evidence(const UplinkView& v, int64_t now) {
    for (size_t step = 0; step < kMaxEvidenceQueue; ++step) {
        std::optional<EvidenceUpload> u;
        {
            std::lock_guard lk(evidence_mu_);
            for (auto it = evidence_queue_.begin(); it != evidence_queue_.end();) {
                if (now - it->queued_ms >= kEvidenceDeadlineMs) {
                    log::warn("evidence: dropped, nonce expired after {} s", kEvidenceDeadlineMs / 1000);
                    it = evidence_queue_.erase(it);
                } else {
                    ++it;
                }
            }
            if (now < evidence_backoff_until_ms_) return;
            for (auto it = evidence_queue_.begin(); it != evidence_queue_.end(); ++it) {
                if (it->after_events && acked_seq_.load() < it->after_seq) continue;
                if (now < it->next_retry_ms) continue;
                u = std::move(*it);
                evidence_queue_.erase(it);
                break;
            }
        }
        if (!u) return;

        net::HttpResponse r;
        if (evidence_poster_) {
            r = evidence_poster_(v, *u);
        } else {
            r = api(v).request("POST", protocol::evidence_upload_path(u->nonce, u->masked),
                               u->masked ? "" : u->jpeg,
                               {{"Content-Type", u->masked ? "application/octet-stream" : "image/jpeg"}});
        }
        if (r.ok()) {
            {
                std::lock_guard lk(evidence_mu_);
                evidence_backoff_until_ms_ = 0;
            }
            status_.bytes_up += u->jpeg.size();
            log::info("evidence: {} uploaded", u->masked ? "masked notice" : "screenshot");
            continue;
        }
        // Retry transient network errors (status == 0), 429, and 5xx until the 60 s nonce deadline (BUG-34).
        const bool transient = (r.status == 0 || r.status >= 500 || r.status == 429);
        if (transient) {
            ++u->attempts;
            const int64_t delay_ms = std::min<int64_t>(int64_t{2000} << std::min(u->attempts - 1, 3), 15000);
            u->next_retry_ms = now + delay_ms;
            if (u->next_retry_ms < u->queued_ms + kEvidenceDeadlineMs) {
                log::warn("evidence: upload failed ({} {}), retrying in {} ms", r.status, r.error, delay_ms);
                std::lock_guard lk(evidence_mu_);
                evidence_backoff_until_ms_ = std::max(evidence_backoff_until_ms_, u->next_retry_ms);
                if (evidence_queue_.size() < kMaxEvidenceQueue) {
                    evidence_queue_.push_front(std::move(*u));
                }
            } else {
                log::warn("evidence: upload failed ({} {}), 60 s deadline reached; dropping", r.status, r.error);
            }
            return;
        }
        log::warn("evidence: upload rejected ({} {}); dropping", r.status, r.error);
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
                send_evidence(*v, steady_ms());  // first: the nonce expires 60 s after the alert
                const bool ok = flush_once();
                if (ok) send_evidence(*v, steady_ms());  // local fast path: right after the ack that stored its rule_hit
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
                const int ev_wait = next_evidence_wait_ms(steady_ms());
                if (ev_wait >= 0) wait_ms = std::min(wait_ms, ev_wait);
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

std::string Realtime::config_key(const UplinkView& v) {
    if (!v.enrolled || !v.realtime.is_object()) return {};
    const std::string app_key = jr::str(v.realtime, "app_key");
    if (app_key.empty()) return {};
    const std::string channel = jr::str(v.realtime, "channel", "private-pc." + v.pc_id);
    const std::string auth_path = jr::str(v.realtime, "auth_path", protocol::kBroadcastAuthPath);
    return v.ccc_host + ":" + std::to_string(v.api_port) + "|" + app_key + "|" + channel + "|" + auth_path + "|" +
           v.token;
}

void Realtime::run(const std::atomic<bool>& stop) {
    while (!stop) {
        const auto v = view_.get();
        const std::string started_key = config_key(*v);
        if (started_key.empty()) {
            for (int i = 0; i < 20 && !stop; ++i) std::this_thread::sleep_for(std::chrono::milliseconds(50));
            continue;
        }
        std::atomic<bool> client_stop{false};
        std::atomic<bool> session_done{false};
        if (runner_) {
            std::thread watcher([&] {
                while (!stop && !session_done) {
                    if (config_key(*view_.get()) != started_key) {
                        log::info("realtime: configuration changed, reconnecting");
                        client_stop.store(true);
                        return;
                    }
                    std::this_thread::sleep_for(std::chrono::milliseconds(50));
                }
                if (stop.load()) client_stop.store(true);
            });
            try {
                runner_(*v, client_stop);
            } catch (const std::exception& e) {
                log::error("realtime: {}", e.what());
            }
            session_done.store(true);
            watcher.join();
            status_.realtime_connected = false;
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
        std::thread watcher([&] {
            while (!stop && !session_done) {
                status_.realtime_connected = client.connected();
                if (config_key(*view_.get()) != started_key) {
                    log::info("realtime: configuration changed, reconnecting");
                    client_stop.store(true);
                    return;
                }
                std::this_thread::sleep_for(std::chrono::milliseconds(200));
            }
            if (stop.load()) client_stop.store(true);
        });
        try {
            client.run(client_stop);
        } catch (const std::exception& e) {
            log::error("realtime: {}", e.what());
            std::this_thread::sleep_for(std::chrono::seconds(2));
        }
        session_done.store(true);
        watcher.join();
        status_.realtime_connected = false;
    }
}

}  // namespace xg
