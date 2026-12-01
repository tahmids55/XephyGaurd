// Actor-core primitives and message flow (docs/DECISIONS.md "agent actor core").
#include <catch2/catch_test_macros.hpp>
#include <iostream>
#include <sstream>
#include <string>
#include <thread>

#include "xg/mailbox.hpp"
#include "xg/uplink.hpp"

using namespace xg;
using namespace std::chrono_literals;

TEST_CASE("mailbox keeps FIFO order across producers and drops when full") {
    Mailbox<int> mb(1000);
    std::vector<std::thread> producers;
    for (int t = 0; t < 4; ++t)
        producers.emplace_back([&mb, t] {
            for (int i = 0; i < 200; ++i) mb.post(t * 1000 + i);
        });
    for (auto& p : producers) p.join();
    auto all = mb.take_all();
    REQUIRE(all.size() == 800);
    // Per producer, messages arrive in the order they were posted.
    for (int t = 0; t < 4; ++t) {
        int last = -1;
        for (int v : all)
            if (v / 1000 == t) {
                CHECK(v % 1000 > last);
                last = v % 1000;
            }
    }
    Mailbox<int> small(2);
    CHECK(small.post(1));
    CHECK(small.post(2));
    CHECK_FALSE(small.post(3));
    CHECK(small.dropped() == 1);
    small.close();
    CHECK_FALSE(small.post(4));
    CHECK(small.take_all().size() == 2);
}

TEST_CASE("mailbox wait returns on a message, on wake, or on timeout") {
    Mailbox<std::string> mb;
    auto t0 = std::chrono::steady_clock::now();
    CHECK(mb.wait_take_all(30ms).empty());
    CHECK(std::chrono::steady_clock::now() - t0 >= 25ms);
    std::thread th([&] {
        std::this_thread::sleep_for(20ms);
        mb.post("hi");
    });
    auto got = mb.wait_take_all(5s);
    th.join();
    REQUIRE(got.size() == 1);
    CHECK(got[0] == "hi");
    std::thread w([&] {
        std::this_thread::sleep_for(20ms);
        mb.wake();
    });
    t0 = std::chrono::steady_clock::now();
    CHECK(mb.wait_take_all(5s).empty());
    w.join();
    CHECK(std::chrono::steady_clock::now() - t0 < 4s);
}

TEST_CASE("snapshot readers keep their copy while a writer publishes") {
    Snapshot<std::vector<int>> s;
    CHECK(s.get()->empty());
    s.set({1, 2, 3});
    auto held = s.get();
    s.set({4});
    CHECK(held->size() == 3);
    CHECK(s.get()->front() == 4);
}

// ------------------------------------------------------------------ agent core fed by messages
#include <filesystem>

#include "fakes.hpp"
#include "xg/agent.hpp"
#include "xg/util.hpp"

namespace fs = std::filesystem;

namespace {
struct Core {
    fs::path dir = fs::temp_directory_path() / ("xgc-" + random_hex(4));
    ServicePlatform plat;
    test::FakeProcesses* procs;
    test::FakeIsolator* iso;
    test::FakeIpc* ipc;
    VectorSink sink;
    std::unique_ptr<Agent> agent;
    Core() {
        fs::create_directories(dir);
        auto p = std::make_unique<test::FakeProcesses>(); procs = p.get(); plat.processes = std::move(p);
        auto i = std::make_unique<test::FakeIsolator>(); iso = i.get(); plat.isolator = std::move(i);
        auto c = std::make_unique<test::FakeIpc>(); ipc = c.get(); plat.ipc = std::move(c);
        plat.network = std::make_unique<test::FakeNetwork>();
        plat.system = std::make_unique<test::FakeSystem>();
        Config cfg = Config::defaults();
        cfg.data_dir = dir.string();
        cfg.ccc_host = "10.0.0.5";
        agent = std::make_unique<Agent>(cfg, (dir / "agent.toml").string(), plat);
        agent->set_sink_for_tests(&sink);
        REQUIRE(agent->apply_signatures({{"version", "t"}, {"bundle", test::sample_signatures().dump()}}, false));
    }
    ~Core() { agent.reset(); fs::remove_all(dir); }
    size_t count(const std::string& t) {
        size_t n = 0;
        for (const auto& e : sink.events) n += e.type == t;
        return n;
    }
};
}  // namespace

TEST_CASE("core applies posted messages only when it drains them") {
    Core c;
    c.agent->apply_policy(Policy::default_for(Mode::test));
    // Process exec from the watcher thread.
    REQUIRE(c.agent->post(msg::ProcessExec{{42, 1, "/usr/bin/ollama", "ollama", "", "alice", 0, 2}}));
    CHECK(c.count(ev::process_start) == 0);
    c.agent->drain();
    CHECK(c.count(ev::process_start) == 1);
    CHECK(c.procs->killed == std::vector<int64_t>{42});
    // The same pid again is not "fresh".
    c.agent->post(msg::ProcessExec{{42, 1, "/usr/bin/ollama", "ollama", "", "alice", 0, 2}});
    c.agent->drain();
    CHECK(c.count(ev::process_start) == 1);

    // Command from the realtime thread runs on the core, in order.
    c.agent->post(msg::CommandMsg{{"c1", "message", {{"text", "hello class"}}}});
    c.agent->post(msg::CommandMsg{{"c2", "ping", json::object()}});
    CHECK(c.ipc->count_containing("hello class") == 0);
    c.agent->drain();
    CHECK(c.ipc->count_containing("hello class") == 1);
    REQUIRE(c.count(ev::command_result) == 2);
    CHECK(c.sink.events.back().data["command_id"] == "c2");
}

TEST_CASE("core handles uplink messages: ack isolation, policy, enrollment") {
    Core c;
    protocol::BatchAck ack;
    ack.ack_seq = 5;
    ack.isolated = true;
    c.agent->post(msg::AckReceived{ack, 1000, 1100});
    c.agent->drain();
    CHECK(c.agent->isolated());
    CHECK(c.iso->on);

    auto pol = Policy::default_for(Mode::practice);
    pol.version = 9;
    pol.intervals.heartbeat_s = 15;
    c.agent->post(msg::PolicyFetched{{{"policy", pol.to_json()}, {"realtime", {{"app_key", "k"}}}, {"screen", {{"port", 70000}}}}});
    c.agent->drain();
    CHECK(c.agent->policy().mode == Mode::practice);
    CHECK(c.agent->policy().version == 9);
    auto v = c.agent->view();
    CHECK(v->heartbeat_s == 15);
    CHECK(v->realtime["app_key"] == "k");
    CHECK(v->heartbeat["policy_version"] == 9);

    CHECK_FALSE(v->enrolled);
    c.agent->post(msg::EnrollApproved{"-----BEGIN CERTIFICATE-----\n", "", "tok", 12});
    c.agent->drain();
    v = c.agent->view();
    CHECK(v->enrolled);
    CHECK(v->pc_id == "12");
    CHECK(v->token == "tok");
}

TEST_CASE("helper connections are tracked by the core") {
    Core c;
    IIpcServer::Peer peer{7, 1000, 555, "alice"};
    c.agent->post(msg::HelperConn{peer, true});
    c.agent->post(msg::HelperLine{peer, R"({"t":"ping"})"});
    c.agent->drain();
    CHECK(c.agent->build_heartbeat()["helpers"] == 1);
    CHECK(c.ipc->count_containing("pong") == 1);
    c.agent->post(msg::HelperConn{peer, false});
    c.agent->drain();
    CHECK(c.agent->build_heartbeat()["helpers"] == 0);
}

TEST_CASE("agent run loop serves messages from many threads and stops cleanly") {
    Core c;
    c.agent->apply_policy(Policy::default_for(Mode::test));
    std::atomic<bool> stop{false};
    std::thread core([&] { c.agent->run(stop); });
    std::vector<std::thread> producers;
    for (int t = 0; t < 4; ++t)
        producers.emplace_back([&, t] {
            for (int i = 0; i < 200; ++i) {
                c.agent->post(msg::ProcessExec{{1000 + t * 1000 + i, 1, "/usr/bin/true", "true", "", "alice", 0, 1}});
                c.agent->post(msg::KeyEvent{now_ms(), i % 7 == 0, false});
                c.agent->post(msg::NetworkChanged{});
            }
            c.agent->post(msg::CommandMsg{{"p" + std::to_string(t), "ping", json::object()}});
        });
    for (auto& p : producers) p.join();
    // Wait until the four pings are acknowledged.
    for (int i = 0; i < 200; ++i) {
        size_t n = 0;
        {
            std::lock_guard lk(c.sink.mu);
            for (const auto& e : c.sink.events) n += e.type == ev::command_result;
        }
        if (n >= 4) break;
        std::this_thread::sleep_for(10ms);
    }
    stop = true;
    core.join();
    CHECK(c.count(ev::command_result) == 4);
    CHECK(c.count(ev::agent_stopping) == 1);
}

TEST_CASE("helper disconnect is tamper only if the session stays without a helper (I-AGENT-17)") {
    Core c;
    c.agent->set_helper_grace_for_tests(30);
    auto tampers = [&] {
        size_t n = 0;
        for (const auto& e : c.sink.events) n += e.type == ev::tamper && e.data["kind"] == "helper_terminated";
        return n;
    };
    IIpcServer::Peer peer{7, 1000, 555, "alice"};  // FakeSystem: alice uid 1000, x11, active
    c.agent->post(msg::HelperConn{peer, true});
    c.agent->post(msg::HelperConn{peer, false});
    c.agent->drain();
    CHECK(tampers() == 0);  // not immediately
    // Helper comes back within the grace period: nothing reported.
    c.agent->post(msg::HelperConn{IIpcServer::Peer{8, 1000, 556, "alice"}, true});
    c.agent->drain();
    std::this_thread::sleep_for(50ms);
    c.agent->check_helpers();
    CHECK(tampers() == 0);
    // Killed and not back while the session is still active: reported after the grace period.
    c.agent->post(msg::HelperConn{IIpcServer::Peer{8, 1000, 556, "alice"}, false});
    c.agent->drain();
    c.agent->check_helpers();
    CHECK(tampers() == 0);
    std::this_thread::sleep_for(50ms);
    c.agent->check_helpers();
    CHECK(tampers() == 1);
}

TEST_CASE("Uplink::poll_enrollment handles collected, superseded, rejected, and approved (BUG-22)") {
    struct CerrCapture {
        std::ostringstream buf;
        std::streambuf* prev;
        CerrCapture() : prev(std::cerr.rdbuf(buf.rdbuf())) {}
        ~CerrCapture() { std::cerr.rdbuf(prev); }
        size_t count(const std::string& needle) const {
            const std::string s = buf.str();
            size_t n = 0, pos = 0;
            while ((pos = s.find(needle, pos)) != std::string::npos) {
                ++n;
                pos += needle.size();
            }
            return n;
        }
    };

    Snapshot<UplinkView> view;
    Mailbox<AgentMessage> core(32);
    AgentStatus status;
    std::string next_body = R"({"status":"pending"})";
    int calls = 0;
    Uplink uplink(nullptr, view, core, status, [&](const UplinkView&) {
        ++calls;
        return net::HttpResponse{200, {}, next_body, {}};
    });

    UplinkView v;
    v.enrollment_id = "17";
    v.poll_token = "tok";

    CerrCapture cap;

    // pending: normal 5 s poll interval, no error logged.
    CHECK(uplink.poll_enrollment(v, 1000) == Uplink::kEnrollPollMs);
    CHECK(calls == 1);
    CHECK(cap.count("ERROR") == 0);

    // collected: logs error once and backs off 60 s; early wakeups do not hit the network.
    next_body = R"({"status":"collected"})";
    CHECK(uplink.poll_enrollment(v, 6000) == Uplink::kEnrollBackoffMs);
    CHECK(calls == 2);
    CHECK(cap.count("status is 'collected'") == 1);
    CHECK(uplink.poll_enrollment(v, 15000) == Uplink::kEnrollBackoffMs - 9000);
    CHECK(calls == 2);  // still inside backoff window
    CHECK(uplink.poll_enrollment(v, 66000) == Uplink::kEnrollBackoffMs);
    CHECK(calls == 3);
    CHECK(cap.count("status is 'collected'") == 1);  // logged only once

    // superseded (on a new enrollment id): logs once and backs off 60 s.
    v.enrollment_id = "18";
    next_body = R"({"status":"superseded"})";
    CHECK(uplink.poll_enrollment(v, 70000) == Uplink::kEnrollBackoffMs);
    CHECK(calls == 4);
    CHECK(cap.count("status is 'superseded'") == 1);
    CHECK(uplink.poll_enrollment(v, 130000) == Uplink::kEnrollBackoffMs);
    CHECK(calls == 5);
    CHECK(cap.count("status is 'superseded'") == 1);

    // rejected: logs once and stops polling permanently for this enrollment id.
    v.enrollment_id = "19";
    next_body = R"({"status":"rejected"})";
    CHECK(uplink.poll_enrollment(v, 140000) == Uplink::kEnrollBackoffMs);
    CHECK(calls == 6);
    CHECK(cap.count("was rejected") == 1);
    CHECK(uplink.poll_enrollment(v, 500000) == Uplink::kEnrollBackoffMs);
    CHECK(calls == 6);  // stopped polling
    CHECK(cap.count("was rejected") == 1);

    // A new enrollment id resets stopped state and delivers approved credentials once.
    v.enrollment_id = "20";
    next_body = R"({"status":"approved","cert_pem":"CERT","ca_pem":"CA","token":"TOK","pc_id":42})";
    CHECK(uplink.poll_enrollment(v, 600000) == Uplink::kEnrollPollMs);
    CHECK(calls == 7);
    auto msgs = core.take_all();
    REQUIRE(msgs.size() == 1);
    auto* approved = std::get_if<msg::EnrollApproved>(&msgs[0]);
    REQUIRE(approved != nullptr);
    CHECK(approved->pc_id == 42);
    CHECK(approved->token == "TOK");
    CHECK(uplink.poll_enrollment(v, 605000) == Uplink::kEnrollPollMs);
    CHECK(calls == 7);  // already posted to core
}

TEST_CASE("Uplink evidence queue retries transient errors until 60 s deadline without overwriting (BUG-34)") {
    Mailbox<AgentMessage> core(32);
    Snapshot<UplinkView> view;
    AgentStatus status;

    std::vector<std::string> attempted_nonces;
    std::vector<net::HttpResponse> responses;
    size_t resp_idx = 0;

    Uplink uplink(nullptr, view, core, status, {}, [&](const UplinkView&, const EvidenceUpload& u) {
        attempted_nonces.push_back(u.nonce);
        if (resp_idx < responses.size()) return responses[resp_idx++];
        return net::HttpResponse{200, {}, "ok", {}};
    });

    UplinkView v;
    v.enrolled = true;
    v.ccc_host = "ccc.local";
    const std::string n1(32, 'a');
    const std::string n2(32, 'b');
    const std::string n3(32, 'c');
    const std::string n4(32, 'd');

    // Queue two evidence uploads: bounded queue keeps both instead of overwriting n1.
    EvidenceUpload u1{n1, "jpeg-one", false, false, 0, 1000};
    EvidenceUpload u2{n2, "jpeg-two", false, false, 0, 1000};
    uplink.queue_evidence(u1);
    uplink.queue_evidence(u2);
    CHECK(uplink.pending_evidence_count() == 2);

    // 1. Network error (status 0) then 503 -> retries with 2 s then 4 s backoff, then both succeed.
    responses = {
        net::HttpResponse{0, {}, "", "connection reset"},
        net::HttpResponse{503, {}, "", ""},
        net::HttpResponse{200, {}, "ok", ""},
        net::HttpResponse{200, {}, "ok", ""},
    };
    uplink.send_evidence(v, 1000);
    CHECK(attempted_nonces == std::vector<std::string>{n1});
    CHECK(uplink.pending_evidence_count() == 2);
    CHECK(uplink.next_evidence_wait_ms(1500) == 1500);
    uplink.send_evidence(v, 1500);  // still inside backoff
    CHECK(attempted_nonces.size() == 1);

    uplink.send_evidence(v, 3000);  // attempt 2 -> 503, backoff 4000 ms
    CHECK(attempted_nonces == std::vector<std::string>{n1, n1});
    CHECK(uplink.pending_evidence_count() == 2);

    uplink.send_evidence(v, 7000);  // attempt 3 -> 200, then immediately sends n2 -> 200
    CHECK(attempted_nonces == std::vector<std::string>{n1, n1, n1, n2});
    CHECK(uplink.pending_evidence_count() == 0);
    CHECK(status.bytes_up.load() == std::string("jpeg-one").size() + std::string("jpeg-two").size());

    // 2. Permanent 4xx (409) drops immediately without retry.
    attempted_nonces.clear();
    responses = {net::HttpResponse{409, {}, "", ""}};
    resp_idx = 0;
    uplink.queue_evidence(EvidenceUpload{n3, "x", false, false, 0, 10000});
    uplink.send_evidence(v, 10000);
    CHECK(attempted_nonces == std::vector<std::string>{n3});
    CHECK(uplink.pending_evidence_count() == 0);

    // 3. Past 60 s nonce deadline: transient failure is dropped instead of retrying forever.
    attempted_nonces.clear();
    responses = {net::HttpResponse{502, {}, "", ""}};
    resp_idx = 0;
    uplink.queue_evidence(EvidenceUpload{n4, "y", false, false, 0, 20000});
    uplink.send_evidence(v, 79000);  // next retry at 81000 >= 20000 + 60000 -> dropped
    CHECK(attempted_nonces == std::vector<std::string>{n4});
    CHECK(uplink.pending_evidence_count() == 0);

    // 4. Bounded queue drops oldest beyond kMaxEvidenceQueue.
    for (size_t i = 0; i < Uplink::kMaxEvidenceQueue + 2; ++i) {
        std::string n(32, static_cast<char>('0' + i));
        uplink.queue_evidence(EvidenceUpload{n, "z", false, false, 0, 100000});
    }
    CHECK(uplink.pending_evidence_count() == Uplink::kMaxEvidenceQueue);
}

TEST_CASE("Realtime::run detects UplinkView app_key, channel, and ccc_host changes and reconnects (BUG-34)") {
    Mailbox<AgentMessage> core(32);
    Snapshot<UplinkView> view;
    AgentStatus status;

    auto make_view = [](std::string host, std::string app_key, std::string channel) {
        UplinkView v;
        v.enrolled = true;
        v.pc_id = "7";
        v.ccc_host = std::move(host);
        v.api_port = 8443;
        v.token = "tok";
        v.realtime = {{"app_key", std::move(app_key)}, {"channel", std::move(channel)}};
        return v;
    };
    view.set(make_view("10.0.0.1", "key1", "private-pc.7"));

    std::mutex mu;
    std::vector<std::string> seen_keys;
    Realtime rt(view, core, status, [&](const UplinkView& v, const std::atomic<bool>& sstop) {
        {
            std::lock_guard lk(mu);
            seen_keys.push_back(Realtime::config_key(v));
        }
        while (!sstop.load()) std::this_thread::sleep_for(std::chrono::milliseconds(10));
    });

    std::atomic<bool> stop{false};
    std::thread th([&] { rt.run(stop); });

    auto wait_count = [&](size_t want) {
        for (int i = 0; i < 100; ++i) {
            {
                std::lock_guard lk(mu);
                if (seen_keys.size() >= want) return true;
            }
            std::this_thread::sleep_for(std::chrono::milliseconds(20));
        }
        return false;
    };

    REQUIRE(wait_count(1));
    view.set(make_view("10.0.0.1", "key2", "private-pc.7"));  // app_key changed
    REQUIRE(wait_count(2));
    view.set(make_view("10.0.0.1", "key2", "private-pc.8"));  // channel changed
    REQUIRE(wait_count(3));
    view.set(make_view("10.0.0.9", "key2", "private-pc.8"));  // ccc_host changed
    REQUIRE(wait_count(4));

    stop.store(true);
    th.join();
    std::lock_guard lk(mu);
    REQUIRE(seen_keys.size() >= 4);
    CHECK(seen_keys[0].find("10.0.0.1:8443|key1|private-pc.7") != std::string::npos);
    CHECK(seen_keys[1].find("10.0.0.1:8443|key2|private-pc.7") != std::string::npos);
    CHECK(seen_keys[2].find("10.0.0.1:8443|key2|private-pc.8") != std::string::npos);
    CHECK(seen_keys[3].find("10.0.0.9:8443|key2|private-pc.8") != std::string::npos);
}

#ifndef _WIN32
#include <arpa/inet.h>
#include <netinet/in.h>
#include <sys/socket.h>
#include <unistd.h>

TEST_CASE("LLM port probes run on the probe worker and report back to the core (F74)") {
    // Local server that answers /v1/models like an OpenAI-compatible API.
    int lfd = ::socket(AF_INET, SOCK_STREAM, 0);
    sockaddr_in a{};
    a.sin_family = AF_INET;
    a.sin_addr.s_addr = htonl(INADDR_LOOPBACK);
    REQUIRE(::bind(lfd, reinterpret_cast<sockaddr*>(&a), sizeof a) == 0);
    ::listen(lfd, 4);
    socklen_t al = sizeof a;
    ::getsockname(lfd, reinterpret_cast<sockaddr*>(&a), &al);
    const uint16_t port = ntohs(a.sin_port);
    std::thread srv([lfd] {
        int c = ::accept(lfd, nullptr, nullptr);
        if (c < 0) return;
        char b[1024];
        (void)::recv(c, b, sizeof b, 0);
        const char r[] = "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: 11\r\n\r\n{\"data\":[]}";
        ::send(c, r, sizeof r - 1, MSG_NOSIGNAL);
        ::close(c);
    });

    Core c;
    json sig = test::sample_signatures();
    sig["ports"]["probe"] = {{"enabled", true}, {"paths", {"/v1/models"}}, {"severity", "high"}, {"min_rss_mb", 1}};
    REQUIRE(c.agent->apply_signatures({{"version", "t2"}, {"bundle", sig.dump()}}, false));
    c.agent->apply_policy(Policy::default_for(Mode::test));
    auto* net = static_cast<test::FakeNetwork*>(c.plat.network.get());
    net->socks = {{port, "127.0.0.1", true, 4242, "llama-server-renamed", 512ull * 1024 * 1024}};

    c.agent->scan_ports();  // returns without waiting for the probe
    bool seen = false;
    for (int i = 0; i < 300 && !seen; ++i) {
        std::this_thread::sleep_for(10ms);
        c.agent->drain();
        for (const auto& e : c.sink.events)
            seen = seen || (e.type == ev::listening_port && e.data["probed"] == true &&
                            e.data["rule_id"] == "port.generic_llm_api");
    }
    srv.join();
    ::close(lfd);
    CHECK(seen);
}
#endif
