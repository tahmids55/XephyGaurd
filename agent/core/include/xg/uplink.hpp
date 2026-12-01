#pragma once
// I/O-only threads of the agent: they talk to the CCC and post what they learn to the core mailbox.
// They read agent state only through the core's UplinkView snapshot (DECISIONS #22).
#include <atomic>
#include <condition_variable>
#include <deque>
#include <functional>
#include <memory>
#include <mutex>
#include <optional>
#include <string>

#include "xg/agent_messages.hpp"
#include "xg/event_queue.hpp"
#include "xg/http.hpp"
#include "xg/mailbox.hpp"

namespace xg {

/// Connection status flags written by the I/O threads and read by the core (scalars only).
struct AgentStatus {
    std::atomic<bool> online{false};
    std::atomic<bool> realtime_connected{false};
    std::atomic<uint64_t> bytes_up{0};
};

net::TlsOptions tls_options_for(const UplinkView& v, bool with_client_cert);

/// One auto evidence upload (F123): the JPEG the helper took, or `masked` with no image. The core checked it.
struct EvidenceUpload {
    std::string nonce;  // 32 lowercase hex, from the CCC's evidence_snapshot command
    std::string jpeg;   // empty when masked
    bool masked = false;
    /// Local fast path (plan step 8): the nonce came with our own rule_hit, so the CCC knows it only once that event
    /// is stored. The uplink sends it after an ack covering `after_seq` (set by queue_evidence), within 60 s.
    bool after_events = false;
    int64_t after_seq = 0;
    int64_t queued_ms = 0;
    int64_t next_retry_ms = 0;
    int attempts = 0;
};

/// HTTPS batch uplink (POST /events), policy fetch and enrollment polling.
class Uplink {
public:
    using EnrollFetcher = std::function<net::HttpResponse(const UplinkView&)>;
    using EvidencePoster = std::function<net::HttpResponse(const UplinkView&, const EvidenceUpload&)>;
    static constexpr int kEnrollPollMs = 5000;
    static constexpr int kEnrollBackoffMs = 60000;
    static constexpr size_t kMaxEvidenceQueue = 4;
    static constexpr int64_t kEvidenceDeadlineMs = 60000;

    Uplink(EventQueue* queue, const Snapshot<UplinkView>& view, Mailbox<AgentMessage>& core, AgentStatus& status,
           EnrollFetcher enroll_fetcher = {}, EvidencePoster evidence_poster = {})
        : queue_(queue),
          view_(view),
          core_(core),
          status_(status),
          enroll_fetcher_(std::move(enroll_fetcher)),
          evidence_poster_(std::move(evidence_poster)) {}

    void run(const std::atomic<bool>& stop);
    /// Sends one batch (queued events + latest heartbeat). Used by run() and once more at shutdown.
    bool flush_once();
    /// Polls enrollment once and returns the recommended wait before the next poll (ms).
    int poll_enrollment(const UplinkView& v, int64_t now);
    /// Asks the next loop iteration to (re)fetch the policy.
    void request_policy() { policy_dirty_ = true; wake(); }
    /// Thread-safe: appends `u` to the bounded evidence queue (retries on transient network/5xx errors
    /// until the 60 s nonce deadline, BUG-34).
    void queue_evidence(EvidenceUpload u);
    /// Attempts ready evidence uploads at `now` (exposed for unit tests).
    void send_evidence(const UplinkView& v, int64_t now);
    /// Remaining ms until the next scheduled evidence retry, or -1 if none pending.
    int next_evidence_wait_ms(int64_t now);
    size_t pending_evidence_count();
    void set_acked_seq_for_tests(int64_t seq) { acked_seq_.store(seq); }
    void wake();

private:
    bool fetch_policy(const UplinkView& v);
    net::HttpsClient& api(const UplinkView& v);

    EventQueue* queue_;
    const Snapshot<UplinkView>& view_;
    Mailbox<AgentMessage>& core_;
    AgentStatus& status_;
    EnrollFetcher enroll_fetcher_;
    EvidencePoster evidence_poster_;
    std::unique_ptr<net::HttpsClient> api_;
    std::string api_key_;  // host/port/token the client was built for
    std::atomic<bool> policy_dirty_{true};
    int64_t last_policy_fetch_ = 0;
    bool warned_not_enrolled_ = false;
    std::string enroll_posted_for_;
    std::string enroll_state_id_;
    std::string enroll_error_status_;
    bool enroll_stopped_ = false;
    int64_t enroll_next_poll_ms_ = 0;
    std::mutex wake_mu_;
    std::condition_variable wake_cv_;
    bool wake_ = false;
    std::mutex evidence_mu_;
    std::deque<EvidenceUpload> evidence_queue_;  // bounded by kMaxEvidenceQueue, guarded by evidence_mu_
    int64_t evidence_backoff_until_ms_ = 0;      // shared backoff after a transient network/5xx error
    std::atomic<int64_t> acked_seq_{0};          // highest seq the CCC acknowledged (uplink thread writes)
};

/// Reverb (Pusher protocol) WSS channel for commands from the CCC.
class Realtime {
public:
    /// Test seam: runs one realtime client session for `v` until `session_stop` becomes true.
    using SessionRunner = std::function<void(const UplinkView& v, const std::atomic<bool>& session_stop)>;

    Realtime(const Snapshot<UplinkView>& view, Mailbox<AgentMessage>& core, AgentStatus& status,
             SessionRunner runner = {})
        : view_(view), core_(core), status_(status), runner_(std::move(runner)) {}
    void run(const std::atomic<bool>& stop);
    /// Canonical key of realtime connection settings; changes trigger a reconnect (BUG-34).
    static std::string config_key(const UplinkView& v);

private:
    const Snapshot<UplinkView>& view_;
    Mailbox<AgentMessage>& core_;
    AgentStatus& status_;
    SessionRunner runner_;
};

}  // namespace xg
