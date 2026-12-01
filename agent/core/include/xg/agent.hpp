#pragma once
#include <atomic>
#include <functional>
#include <map>
#include <memory>
#include <optional>
#include <set>
#include <string>
#include <vector>

#include "xg/agent_messages.hpp"
#include "xg/config.hpp"
#include "xg/discovery.hpp"
#include "xg/event_queue.hpp"
#include "xg/hit_dedup.hpp"
#include "xg/interfaces.hpp"
#include "xg/keystats.hpp"
#include "xg/mailbox.hpp"
#include "xg/policy.hpp"
#include "xg/process_tracker.hpp"
#include "xg/protocol.hpp"
#include "xg/rules.hpp"
#include "xg/screen_relay.hpp"
#include "xg/uplink.hpp"
#include "xg/worker.hpp"

namespace xg {

/// The agent core (actor). One thread, the one that calls run(), owns every member below. Platform
/// watchers, the uplink, the realtime channel and the worker only post AgentMessages; they read back
/// the published UplinkView. See DECISIONS #22.
///
/// The public scan_* / handle_* / apply_* methods are core-thread entry points; tests call them directly
/// on the test thread, which then acts as the core thread.
class Agent {
public:
    Agent(Config cfg, std::string config_path, ServicePlatform& platform);
    ~Agent();

    /// Main entry: blocks until `stop` becomes true.
    int run(std::atomic<bool>& stop);

    /// Thread-safe: hands a message to the core. Returns false if the mailbox is full.
    bool post(AgentMessage m) { return mailbox_.post(std::move(m)); }
    /// Processes every queued message now (core thread / tests).
    void drain();

    // ---- core-thread entry points (also used by unit tests) --------------------------------
    void apply_policy(const Policy& p);
    /// `envelope` = {"version","bundle":"<json text>","signature":"<b64>"} as served by the CCC.
    bool apply_signatures(const json& envelope, bool require_signature = true);
    /// Installs, replaces or removes the proxy's interception CA (policy `interception_ca_sha256`, response
    /// `interception_ca`; server S-75). Leaves `ca_file` and the agent's own TLS trust alone.
    void apply_interception_ca(const std::string& policy_sha, const std::string& pem);
    void handle_command(const protocol::Command& cmd);
    bool isolated() const { return isolated_; }
    NetworkLock network_lock() const { return network_lock_; }
    void handle_rule_hit(const RuleHit& hit, const std::string& subject, json context, int64_t pid = 0);
    void scan_processes();
    void process_snapshot();
    void scan_ports();
    void scan_network();
    void scan_ai_traffic();
    /// Flags tunnels the proxy cannot see into, during a session only (practice / test).
    void scan_tunnels();
    void scan_devices();
    void scan_extensions();
    void on_helper_message(const IIpcServer::Peer& peer, const std::string& line);
    void on_process_started(const ProcessInfo& p);
    /// Re-evaluates everything already present (called automatically after a mode change).
    void reevaluate_all();
    json build_heartbeat();
    Policy policy() const { return policy_; }
    IEventSink& sink() { return *sink_; }
    /// Replace the persistent queue by another sink (tests, one-shot scan).
    void set_sink_for_tests(IEventSink* s) { sink_ = s; }
    RuleEngine& rules() { return rules_; }
    /// What the I/O threads currently see (tests).
    std::shared_ptr<const UplinkView> view() const { return view_.get(); }
    void publish_view();
    void check_helpers();
    uint64_t screen_source() const;
    void set_helper_grace_for_tests(int64_t ms) { helper_grace_ms_ = ms; }
    void set_helper_silent_for_tests(int64_t ms) { helper_silent_ms_ = ms; }
    /// IPC thread (thread-safe): accepts one evidence JPEG record, only from the helper the core asked
    /// (`evidence_snap`), and posts it to the core. Anything else is dropped. True if posted.
    bool offer_evidence_record(const IIpcServer::Peer& peer, std::string&& jpeg);
    /// Core thread: checks the helper's evidence JPEG against the pending request and hands it to the uplink.
    void on_evidence_jpeg(const IIpcServer::Peer& peer, std::string&& jpeg);
    /// Where checked evidence goes (default: the uplink). Tests capture it.
    void set_evidence_out_for_tests(std::function<void(EvidenceUpload)> f) { evidence_out_ = std::move(f); }
    /// Override DNS resolution of cfg_.ccc_host (default: net::resolve_host_ips). Tests inject fixed IPs.
    void set_host_resolver_for_tests(std::function<std::vector<std::string>(const std::string&)> f) {
        host_resolver_ = std::move(f);
        ccc_ips_host_.clear();
        ccc_ips_cache_.clear();
        ccc_ips_at_ms_ = 0;
    }
    /// Test seams for signed remote upgrade (BUG-08.1).
    using UpgradeDownloader =
        std::function<net::DownloadResult(const std::string& url_path, const std::string& dest_path, size_t max_bytes,
                                          const std::atomic<bool>& stop)>;
    void set_release_public_key_for_tests(std::string pem) { release_pubkey_override_ = std::move(pem); }
    void set_version_for_tests(std::string ver) { version_override_ = std::move(ver); }
    void set_upgrade_downloader_for_tests(UpgradeDownloader fn) { upgrade_downloader_ = std::move(fn); }
    /// Blocks until any in-flight upgrade worker job finishes and drains its completion message (tests).
    void wait_upgrade_for_tests();

    static constexpr int64_t kEvidenceGapMs = 30000;    // at most one auto screenshot per 30 s (DECISIONS #32)
    static constexpr int64_t kEvidenceReplyMs = 10000;  // the helper must answer within this

private:
    void dispatch(AgentMessage& m);
    void on_policy_fetched(const json& body);
    void on_ack(const msg::AckReceived& a);
    void on_enroll_approved(const msg::EnrollApproved& e);
    void on_helper_conn(const IIpcServer::Peer& peer, bool connected);
    void on_device_event(const DeviceInfo& d);
    void emit_device(const DeviceInfo& d, const std::optional<RuleHit>& hit, bool raise_hit);
    void on_file_activity(const FileActivity& a);
    void on_key(int64_t t_ms, bool backspace, bool paste_chord);
    void on_artifacts_scanned(const ArtifactScanResult& res);
    void on_probe_done(const msg::ProbeDone& p);
    void handle_upgrade_command(const protocol::Command& cmd);
    void on_upgrade_done(const msg::UpgradeDone& u);
    void report_port(const ListeningSocket& s, const RuleHit& hit, bool probed);
    void maybe_start_artifact_scan(int64_t now_steady);
    void command_result(const std::string& id, const std::string& status, const json& detail);
    void wake_uplink() { uplink_->wake(); }
    /// The connection of the active session's helper that can take an evidence screenshot, or 0.
    uint64_t evidence_helper() const;
    /// Aligns screen_relay_'s source with the currently active session's streaming-capable helper (BUG-24).
    void reconcile_screen_source(const std::vector<UserSession>& sessions);
    void cancel_evidence(const char* why);
    /// Asks the active session's helper for one evidence screenshot, or returns why not (`disabled`, `busy`,
    /// `rate_limited`, `no_helper`). `local`: raised by our own rule hit (the upload waits for that event's ack).
    const char* request_evidence(const std::string& cmd_id, std::string nonce, std::string label, bool local);

    // periodic tasks
    void run_periodic(int64_t now_steady);
    void check_integrity(bool initial);
    /// Turns network isolation on/off (Internet cut, LAN + CCC kept), persists it and re-evaluates running apps.
    void apply_isolation(bool on);
    /// The lock the policy asks for: the session's network_lock in proxy_only mode, off otherwise.
    NetworkLock wanted_network_lock() const;
    /// Installs / removes the egress lock when it differs from what is installed (`force`: always).
    void apply_network_lock(bool force = false);
    void sample_gpu();
    void flush_keystats(int64_t now, bool force);
    void flush_file_activity();
    void push_helper_config();
    /// The policy's PAC URL if proxy_only and it is https:// on the CCC host or its resolved IP; empty otherwise.
    std::string effective_pac_url() const;
    std::vector<std::string> ccc_host_ips() const;
    void apply_extension_blocklist();
    void notify_student(const std::string& title, const std::string& body, bool urgent, bool modal = false);
    void restart_watchers();
    std::string active_user();
    std::vector<std::string> user_homes();

    Config cfg_;
    std::string config_path_;
    ServicePlatform& plat_;
    std::unique_ptr<EventQueue> queue_;
    IEventSink* sink_ = nullptr;

    // Actor plumbing. Declared before the I/O objects that reference them.
    Mailbox<AgentMessage> mailbox_{8192};
    Snapshot<UplinkView> view_;
    AgentStatus status_;
    std::unique_ptr<Uplink> uplink_;
    std::unique_ptr<Realtime> realtime_;
    std::unique_ptr<ScreenRelay> screen_relay_;  // helper frames -> gateway over mTLS (DECISIONS #24)
    Worker worker_;          // artifact walks
    Worker probe_worker_;    // LLM API port probes (F74)
    Worker upgrade_worker_;  // signed remote agent upgrade downloads (BUG-08.1)
    std::vector<std::thread> threads_;
    bool running_ = false;
    bool upgrade_in_progress_ = false;
    std::string release_pubkey_override_;
    std::string version_override_;
    UpgradeDownloader upgrade_downloader_;

    // Core-owned state (no locks: only the core thread touches it).
    RuleEngine rules_;
    Policy policy_;
    json realtime_cfg_;
    bool isolated_ = false;
    NetworkLock network_lock_ = NetworkLock::off;  // what set_network_lock() last installed successfully
    int64_t clock_offset_ms_ = 0;
    int64_t last_ack_seq_ = 0;
    HitDeduper dedup_;
    ProcessTracker tracker_;
    std::map<int64_t, std::string> rule_pids_;  // pid -> rule id, for stop events
    uint64_t suppressed_hits_ = 0;
    bool input_running_ = false;
    bool files_running_ = false;
    std::vector<std::string> watched_homes_;
    uint32_t paste_chords_ = 0;
    std::set<std::string> probed_ports_;
    std::string last_ext_hash_;
    json screen_caps_;
    double last_gpu_mem_ = -1;
    std::map<std::string, std::string> reported_tamper_;
    std::set<std::string> known_ports_, known_adapters_, known_extensions_;
    std::map<std::string, AdapterInfo> adapters_;
    std::vector<std::pair<int64_t, OutboundAiFlow>> recent_ai_flows_;
    int default_routes_ = -1;
    bool network_dirty_ = true;
    // Signature bundle the agent refused (bad signature, parse error, no domains). While the server keeps
    // announcing exactly this version, on_ack() does not re-trigger a fetch until the retry interval passes.
    std::string rejected_sig_version_;
    int64_t rejected_sig_at_ms_ = 0;
    bool rescan_extensions_ = false, rescan_artifacts_ = false;
    int64_t next_artifact_scan_ = 0;
    KeyStatsAggregator keys_;
    std::map<std::string, json> file_agg_;
    std::map<uint64_t, IIpcServer::Peer> helpers_;
    std::map<uint64_t, int64_t> helper_last_msg_;  // conn_id -> steady_ms() of last IPC message/connect (BUG-04)
    /// Token bucket per helper connection: helper data is user-controlled (I-AGENT-16, I-AGENT-23).
    struct PeerBudget { double tokens = 0; int64_t last_ms = 0; uint64_t dropped = 0; int64_t last_warn_ms = 0; };
    std::map<uint64_t, PeerBudget> peer_budget_;
    bool allow_helper_message(const IIpcServer::Peer& peer);
    struct LostHelper { int64_t since = 0; std::string user; };
    std::map<uint32_t, LostHelper> lost_helpers_;  // uid -> helper disconnect, pending the grace period
    int64_t helper_grace_ms_ = 90000;
    int64_t helper_silent_ms_ = 60000;
    int64_t helper_missing_since_ = 0;
    bool helper_missing_reported_ = false;
    std::map<std::string, std::string> file_hashes_;
    int last_cert_expiry_state_ = 0;       // 0=ok, 1=expiring_soon, 2=expired (BUG-38)
    int64_t last_cert_expiry_warn_ms_ = 0;
    int64_t wall_minus_steady_ = 0;
    int64_t started_steady_ = 0;
    uint64_t last_cpu_ms_ = 0;
    int64_t last_cpu_sample_ = 0;
    double cpu_pct_ = 0;
    // Screen streaming cost (screen Step 57): relay counters at the last heartbeat, the source helper's governor.
    uint64_t last_screen_frames_ = 0, last_screen_bytes_ = 0;
    int64_t last_screen_sample_ = 0;
    double screen_cpu_pct_ = 0;
    int64_t screen_level_ = 0, screen_cost_at_ = 0;
    std::map<std::string, int64_t> next_run_;
    // Steady-clock deadline of the CCC's process lease (Programs tab open): process_snapshot every 2 s until then.
    int64_t proc_lease_until_ = 0;
    // Auto evidence (F123), live streaming, and helper-side key timing (Windows, BUG-28).
    std::set<uint64_t> evidence_helpers_;
    std::set<uint64_t> stream_helpers_;
    std::set<uint64_t> key_helpers_;
    struct PendingEvidence {
        std::string cmd_id, nonce;
        std::string label;  // for the log: "alert 7", or "rule <id>" on the local path (the CCC links it by nonce)
        uint64_t conn = 0;
        int64_t deadline = 0;
        bool local = false;
    };
    std::optional<PendingEvidence> evidence_pending_;
    int64_t last_evidence_req_ = 0;  // steady_ms() of the last request sent to a helper; 0 = never
    std::atomic<uint64_t> evidence_wait_conn_{0};  // read by the IPC thread: the one conn allowed to send a JPEG
    std::function<void(EvidenceUpload)> evidence_out_;
    std::function<std::vector<std::string>(const std::string&)> host_resolver_;
    mutable std::string ccc_ips_host_;
    mutable std::vector<std::string> ccc_ips_cache_;
    mutable int64_t ccc_ips_at_ms_ = 0;
    bool reevaluate_ = false;
};

/// `xephyguard-agent enroll`: obtains the CA, generates a key + CSR and registers as Pending (or Approved with token).
struct EnrollOptions {
    std::string key;
    std::string token;
    std::string ccc_host;
    std::string ca_fingerprint;
    bool wait = true;
    int wait_timeout_s = 0;     // 0 = forever
    bool trust_on_first_use = false;
};
/// Resolves the enrollment key from `--key` or the `XG_ENROLL_KEY` environment variable (BUG-23).
std::string resolve_enroll_key(const std::string& cli_key);
/// Resolves the one-time enrollment token from `--token` or `XG_ENROLL_TOKEN` env var (BUG-37).
std::string resolve_enroll_token(const std::string& cli_token);
/// Builds the JSON payload for `POST /api/agent/enroll` (exposed for unit tests).
json build_enroll_request_body(const EnrollOptions& opts, ISystemInfo& sys, const std::string& machine_uid,
                               const std::string& csr_pem);

int enroll(Config& cfg, const std::string& config_path, const EnrollOptions& opts, ISystemInfo& sys,
           ITrustStore* trust = nullptr);
/// Takes the CCC address from a discovery reply; never its CA fingerprint.
void apply_discovery(Config& cfg, const net::DiscoveryResult& d);
/// Checks a PEM client certificate's remaining lifetime via crypto::cert_seconds_left() (BUG-38).
std::optional<std::string> check_cert_expiry_warning(const std::string& cert_pem, const std::string& path,
                                                     bool* expired = nullptr, long warn_threshold_s = 30L * 86400L);

}  // namespace xg
