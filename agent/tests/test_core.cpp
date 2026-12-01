#include <catch2/catch_approx.hpp>
#include <catch2/catch_test_macros.hpp>
#include <sqlite3.h>
#include <chrono>
#include <cstdlib>
#include <filesystem>
#include <fstream>
#include <iterator>
#include <thread>
#ifdef _WIN32
#include <windows.h>
#endif

#include "fakes.hpp"
#include "xg/artifact_scan.hpp"
#include "xg/config.hpp"
#include "xg/event_queue.hpp"
#include "xg/isolation.hpp"
#include "xg/json_read.hpp"
#include "xg/keystats.hpp"
#include "xg/log.hpp"
#include "xg/paste.hpp"
#include "xg/policy.hpp"
#include "xg/process_tracker.hpp"
#include "xg/protocol.hpp"
#include "xg/rules.hpp"
#include "xg/util.hpp"

using namespace xg;
namespace fs = std::filesystem;

namespace {
// agent.toml is saved with a SYSTEM/Administrators-only DACL (I-AGENT-2), so on Windows only an elevated
// process can rename it into place. The agent always runs as SYSTEM or elevated admin; a test run may not.
bool can_save_secret_files() {
#ifdef _WIN32
    BYTE sid[SECURITY_MAX_SID_SIZE];
    DWORD n = sizeof sid;
    BOOL member = FALSE;
    return CreateWellKnownSid(WinBuiltinAdministratorsSid, nullptr, sid, &n) &&
           CheckTokenMembership(nullptr, sid, &member) && member;
#else
    return true;
#endif
}
}  // namespace

TEST_CASE("util helpers") {
    CHECK(normalize_exe("C:\\Program Files\\Ollama\\Ollama.EXE") == "ollama");
    CHECK(normalize_exe("/usr/bin/llama-server") == "llama-server");
    CHECK(glob_match("*.gguf", "Model-Q4.GGUF"));
    CHECK_FALSE(glob_match("*.gguf", "model.gguf.part"));
    CHECK(glob_match("qemu-system-*", "qemu-system-x86_64"));
    CHECK(icontains("node /usr/lib/node_modules/@Anthropic-AI/claude-code/cli.js", "@anthropic-ai/claude-code"));
    CHECK(expand_path("~/.ollama/models", "/home/a") == "/home/a/.ollama/models");
    CHECK(expand_path("%USERPROFILE%\\.lmstudio", "C:\\Users\\a") == "C:\\Users\\a\\.lmstudio");
    CHECK(split("a,,b", ',').size() == 2);
}

TEST_CASE("rule engine matches processes") {
    RuleEngine re(SignatureSet::from_json(test::sample_signatures()));
    ProcessInfo p;
    p.exe_path = "/usr/local/bin/ollama";
    p.name = "ollama";
    auto hits = re.match_process(p);
    REQUIRE(hits.size() == 1);
    CHECK(hits[0].rule_id == "proc.ollama");
    CHECK(hits[0].severity == Severity::high);

    ProcessInfo llama{1, 0, "/opt/llama-server", "llama-server", "", "", 0, 0};
    CHECK(re.match_process(llama).at(0).rule_id == "proc.llamacpp");

    // CLI agent launched through node: cmdline match only when the interpreter is node.
    ProcessInfo node{2, 0, "/usr/bin/node", "node", "node /usr/lib/node_modules/@anthropic-ai/claude-code/cli.js", "", 0, 0};
    CHECK(re.match_process(node).at(0).rule_id == "proc.cli.claude_code");
    ProcessInfo grep{3, 0, "/usr/bin/grep", "grep", "grep @anthropic-ai/claude-code notes.txt", "", 0, 0};
    CHECK(re.match_process(grep).empty());

    ProcessInfo benign{4, 0, "/usr/bin/code", "code", "code .", "", 0, 0};
    CHECK(re.match_process(benign).empty());

    re.set_disabled({"proc.ollama"});
    CHECK(re.match_process(p).empty());
}

TEST_CASE("rule engine: extensions, ports, artifacts, adapters, devices") {
    RuleEngine re(SignatureSet::from_json(test::sample_signatures()));
    CHECK(re.match_extension({"vscode", "GitHub.Copilot", "1.0", "alice", ""})->rule_id == "ext.copilot");
    CHECK(re.match_extension({"cursor", "github.copilot-chat", "1.0", "alice", ""})->rule_id == "ext.copilot");
    CHECK(re.match_extension({"antigravity", "github.copilot", "1.0", "alice", ""})->rule_id == "ext.copilot");
    CHECK_FALSE(re.match_extension({"vscode", "ms-python.python", "1.0", "alice", ""}));
    CHECK(re.match_extension({"jetbrains", "ml-llm-plugin", "", "", ""})->rule_id == "ext.jb.ai");
    CHECK(re.match_port(11434)->rule_id == "port.ollama");
    CHECK_FALSE(re.match_port(22));
    CHECK(re.match_artifact_file("/home/a/m/llama.gguf", 10)->rule_id == "file.gguf");
    CHECK_FALSE(re.match_artifact_file("/home/a/small.safetensors", 1024));
    CHECK(re.match_artifact_file("/home/a/big.safetensors", 600ull * 1024 * 1024)->rule_id == "file.safetensors");

    AdapterInfo usb{"usb0", "", "rndis_host", "", {}, true, false, false, false};
    CHECK(re.classify_adapter(usb)->rule_id == "net.tether_usb");
    AdapterInfo wg{"wg0", "", "wireguard", "", {}, true, false, false, true};
    CHECK(re.classify_adapter(wg)->rule_id == "net.vpn_adapter");
    AdapterInfo eth{"enp3s0", "", "e1000e", "", {}, true, true, false, false};
    CHECK_FALSE(re.classify_adapter(eth));
    CHECK(re.second_route_rule()->rule_id == "net.second_route");

    DeviceInfo phone{"add", "usb", "usb_device", "18d1", "4ee7", "Pixel", ""};
    CHECK(re.match_device(phone)->rule_id == "dev.phone");
    DeviceInfo stick{"add", "usb", "usb_storage", "0781", "5567", "", ""};
    CHECK(re.match_device(stick)->rule_id == "dev.usb_storage");
}

TEST_CASE("policy defaults and JSON round trip") {
    auto test = Policy::default_for(Mode::test);
    auto acts = test.actions_for("proc.ollama", Severity::high);
    CHECK(acts == std::vector<Action>{Action::log, Action::warn, Action::alert, Action::kill});  // AI apps are closed in tests
    CHECK(test.suppress_ai_overview);
    auto always = Policy::default_for(Mode::always_on);
    CHECK(always.actions_for("x", Severity::critical) == std::vector<Action>{Action::log, Action::alert});  // never closes
    CHECK_FALSE(always.suppress_ai_overview);
    auto practice = Policy::default_for(Mode::practice);
    CHECK(practice.actions_for("x", Severity::high) == std::vector<Action>{Action::log, Action::alert});  // never closes
    CHECK_FALSE(practice.suppress_ai_overview);
    CHECK_FALSE(always.collect.keys);

    json j = {{"version", 7}, {"mode", "test"}, {"session_id", 3}, {"title_capture", "full"},
              {"collect", {{"keys", false}}}, {"intervals", {{"heartbeat_s", 1}}},
              {"actions", {{"rules", {{"proc.ollama", {"log", "kill", "alert"}}}}}},
              {"disabled_rules", {"vm.container"}},
              {"suppress_ai_overview", true}};
    auto p = Policy::from_json(j);
    CHECK(p.version == 7);
    CHECK(p.mode == Mode::test);
    CHECK(p.suppress_ai_overview);
    CHECK_FALSE(p.collect.keys);
    CHECK(p.collect.clipboard);                // inherited from the Test default
    CHECK(p.intervals.heartbeat_s == 2);       // clamped
    CHECK(p.actions_for("proc.ollama", Severity::high) == std::vector<Action>{Action::log, Action::kill, Action::alert});
    CHECK(p.actions_for("vm.container", Severity::low).empty());
    CHECK(p.filter_title("code", "secret.txt - code") == "secret.txt - code");
    auto again = Policy::from_json(p.to_json());
    CHECK(again.to_json() == p.to_json());

    Policy app_only = Policy::default_for(Mode::practice);
    CHECK(app_only.filter_title("firefox", "My private mail") == "firefox");
}

TEST_CASE("event queue persists, acks and keeps sequence monotonic") {
    auto dir = fs::temp_directory_path() / ("xgq-" + random_hex(4));
    auto db = (dir / "q.db").string();
    {
        EventQueue q(db);
        REQUIRE(q.ok());
        CHECK(q.push("a", {{"x", 1}}, 10) == 1);
        CHECK(q.push("b", {{"x", 2}}, 11) == 2);
        CHECK(q.push("c", {{"x", 3}}, 12) == 3);
        auto ev = q.peek(10);
        REQUIRE(ev.size() == 3);
        CHECK(ev[1].type == "b");
        CHECK(ev[1].data["x"] == 2);
        q.ack(2);
        CHECK(q.size() == 1);
        q.kv_set("policy", "{}");
    }
    {
        EventQueue q(db);  // reopen: survives restart
        CHECK(q.size() == 1);
        CHECK(q.kv_get("policy").value() == "{}");
        q.ack(3);
        CHECK(q.size() == 0);
        CHECK(q.push("d", json::object(), 13) == 4);  // never reuses sequence numbers
    }
    fs::remove_all(dir);
}

TEST_CASE("protocol batch and command validation") {
    std::vector<Event> evs;
    for (int i = 1; i <= 3; ++i) evs.push_back({i, 1000 + i, "process_start", {{"exe", "ollama"}}});
    size_t n = 0;
    auto b = protocol::build_batch("12", evs, {{"mode", "test"}}, &n);
    CHECK(n == 3);
    CHECK(b["events"].size() == 3);
    CHECK(b["pc_id"] == "12");

    auto ack = protocol::parse_batch_ack(R"({"ack_seq":3,"server_time_ms":5000,"policy_version":9,"isolated":true})");
    REQUIRE(ack);
    CHECK(ack->ack_seq == 3);
    CHECK(ack->isolated);
    CHECK_FALSE(protocol::parse_batch_ack("not json"));
    CHECK(protocol::clock_offset(1000, 1100, 2050) == 1000);

    CHECK(protocol::parse_command({{"id", "c1"}, {"type", "message"}, {"args", {{"text", "hi"}}}}));
    CHECK(protocol::parse_command({{"id", "c4"}, {"type", "screen_lease"}, {"args", {{"ttl_s", 30}}}}));
    CHECK_FALSE(protocol::parse_command({{"id", "c1"}, {"type", "rm -rf"}, {"args", json::object()}}));
    CHECK_FALSE(protocol::parse_command({{"id", "bad id!"}, {"type", "ping"}}));
    CHECK_FALSE(protocol::parse_command({{"id", "c2"}, {"type", "kill"}, {"args", json::object()}}));
    // The indicator follows the policy (mode + notice); there is no separate command for it.
    CHECK_FALSE(protocol::parse_command({{"id", "c3"}, {"type", "set_indicator"}, {"args", json::object()}}));
    CHECK(protocol::parse_command({{"id", 42}, {"type", "kill"}, {"args", {{"pid", 5}}}})->id == "42");
    // The CCC's live-view lease must pass the allow-list, or the helper never captures.
    CHECK(protocol::parse_command({{"id", "c4"}, {"type", "screen_lease"}, {"args", {{"ttl_s", 30}}}}));
    CHECK(protocol::parse_command({{"id", "c5"}, {"type", "process_lease"}, {"args", {{"ttl_s", 20}}}}));
}

TEST_CASE("evidence_snapshot command needs an alert id and a 32 lowercase hex nonce (F123)") {
    const std::string nonce(32, 'a');
    auto cmd = [](json args) { return protocol::parse_command({{"id", "e1"}, {"type", "evidence_snapshot"}, {"args", args}}); };
    CHECK(cmd({{"alert_id", 9}, {"nonce", "0123456789abcdef0123456789abcdef"}}));
    CHECK_FALSE(cmd({{"nonce", nonce}}));
    CHECK_FALSE(cmd({{"alert_id", 0}, {"nonce", nonce}}));
    CHECK_FALSE(cmd({{"alert_id", "9"}, {"nonce", nonce}}));
    CHECK_FALSE(cmd({{"alert_id", 9}}));
    CHECK_FALSE(cmd({{"alert_id", 9}, {"nonce", std::string(32, 'A')}}));        // uppercase
    CHECK_FALSE(cmd({{"alert_id", 9}, {"nonce", std::string(31, 'a')}}));
    CHECK_FALSE(cmd({{"alert_id", 9}, {"nonce", nonce.substr(0, 31) + "&"}}));  // never reaches the URL
    CHECK(protocol::evidence_upload_path(nonce, false) == "/api/agent/v1/evidence?nonce=" + nonce);
    CHECK(protocol::evidence_upload_path(nonce, true) == "/api/agent/v1/evidence?nonce=" + nonce + "&masked=1");
}

TEST_CASE("policy screen.auto_evidence is on only for a literal true (F123)") {
    CHECK_FALSE(Policy::from_json({{"mode", "test"}}).screen_auto_evidence);
    CHECK(Policy::from_json({{"mode", "test"}, {"screen", {{"auto_evidence", true}}}}).screen_auto_evidence);
    CHECK_FALSE(Policy::from_json({{"mode", "test"}, {"screen", {{"auto_evidence", "true"}}}}).screen_auto_evidence);
    CHECK_FALSE(Policy::from_json({{"mode", "test"}, {"screen", {{"auto_evidence", 1}}}}).screen_auto_evidence);
    const auto p = Policy::from_json({{"mode", "test"}, {"screen", {{"auto_evidence", true}}}});
    CHECK(Policy::from_json(p.to_json()).screen_auto_evidence);
}

TEST_CASE("policy screen.evidence_min_severity: low..critical, anything else keeps high (plan step 8)") {
    auto sev = [](const json& v) {
        return Policy::from_json({{"mode", "test"}, {"screen", {{"evidence_min_severity", v}}}}).screen_evidence_min_severity;
    };
    CHECK(Policy::from_json({{"mode", "test"}}).screen_evidence_min_severity == Severity::high);
    CHECK(sev("medium") == Severity::medium);
    CHECK(sev("critical") == Severity::critical);
    CHECK(sev("info") == Severity::high);
    CHECK(sev("HIGHEST") == Severity::high);
    CHECK(sev(2) == Severity::high);
    auto p = Policy::default_for(Mode::test);
    p.screen_evidence_min_severity = Severity::low;
    CHECK(Policy::from_json(p.to_json()).screen_evidence_min_severity == Severity::low);
}

TEST_CASE("server JSON with wrong types never throws (I-AGENT-13)") {
    // Ack fields of the wrong type fall back to defaults instead of throwing json::type_error.
    std::optional<protocol::BatchAck> ack;
    REQUIRE_NOTHROW(ack = protocol::parse_batch_ack(
                        R"({"ack_seq":3,"server_time_ms":"x","policy_version":[1],"signatures_version":7,"isolated":"yes"})"));
    REQUIRE(ack);
    CHECK(ack->server_time_ms == 0);
    CHECK(ack->policy_version == 0);
    CHECK(ack->signatures_version.empty());
    CHECK_FALSE(ack->isolated);
    // Command type/args of the wrong type are rejected, not thrown.
    CHECK_NOTHROW(protocol::parse_command({{"id", "c1"}, {"type", 5}}));
    CHECK_FALSE(protocol::parse_command({{"id", "c1"}, {"type", 5}}));
    CHECK_FALSE(protocol::parse_command({{"id", "c1"}, {"type", "ping"}, {"args", "x"}}));
    // jr helpers: type and range checked reads.
    const json j = {{"s", "v"}, {"n", 5}, {"neg", -2}, {"big", 18446744073709551615ULL}, {"f", 0.5}, {"b", true}};
    CHECK(jr::str(j, "n", "d") == "d");
    CHECK(jr::i64(j, "s", 7) == 7);
    CHECK(jr::i64(j, "big", 7) == 7);
    CHECK(jr::i64(j, "neg", 7, 0) == 7);
    CHECK(jr::i64(j, "n") == 5);
    CHECK(jr::num(j, "f", 0, 0, 1) == 0.5);
    CHECK(jr::boolean(j, "n", true));
    CHECK(jr::obj(j, "s").empty());
    CHECK(jr::str(json::array(), "s", "d") == "d");
    // Policy with a non-string mode does not throw.
    CHECK_NOTHROW(Policy::from_json({{"mode", 3}}));
}

TEST_CASE("key stats aggregate timing without key identity") {
    KeyStatsAggregator agg(5);
    const int64_t t0 = 1'000'000;
    for (int i = 0; i < 20; ++i) agg.on_key(t0 + i * 100, i % 10 == 9);
    CHECK_FALSE(agg.flush(t0 + 1000));
    auto w = agg.flush(t0 + 6000);
    REQUIRE(w);
    CHECK(w->keys == 20);
    CHECK(w->backspaces == 2);
    CHECK(w->iki_mean_ms == Catch::Approx(100.0));
    CHECK(w->bursts == 1);
    CHECK(w->backspace_ratio() == Catch::Approx(0.1));
    CHECK_FALSE(agg.flush(t0 + 20000));
}

TEST_CASE("clipboard text is reduced to features") {
    const std::string code = "#include <stdio.h>\nint main(void) {\n    for (int i = 0; i < 3; i++) {\n        printf(\"%d\\n\", i);\n    }\n    return 0;\n}\n";
    auto p = analyze_clipboard_text(code);
    CHECK(p.lines == 8);
    CHECK(p.looks_like_code);
    auto prose = analyze_clipboard_text("The quick brown fox jumps over the lazy dog. It was a sunny day in the lab.");
    CHECK_FALSE(prose.looks_like_code);
    CHECK(analyze_clipboard_text("héllo").chars == 5);
}

TEST_CASE("process tracker diffs snapshots") {
    ProcessTracker t;
    std::vector<ProcessInfo> s1{{1, 0, "/sbin/init", "init", "", "", 0, 5}, {10, 1, "/usr/bin/bash", "bash", "", "", 0, 7}};
    auto d1 = t.update(s1);
    CHECK(d1.started.size() == 2);  // first snapshot reports everything
    auto s2 = s1;
    s2.push_back({20, 10, "/usr/bin/ollama", "ollama", "", "", 0, 9});
    auto d2 = t.update(s2);
    REQUIRE(d2.started.size() == 1);
    CHECK(d2.started[0].pid == 20);
    auto d3 = t.update(s1);
    REQUIRE(d3.stopped.size() == 1);
    CHECK(d3.stopped[0].pid == 20);
    auto n1 = t.name_snapshot();
    CHECK(n1.count == 2);
    auto n2 = t.name_snapshot();
    CHECK(n2.hash == n1.hash);
    CHECK(n2.added.empty());
}

TEST_CASE("config round trip") {
    if (!can_save_secret_files()) SKIP("Windows: needs an elevated test run (agent.toml has an admin-only DACL)");
    auto path = (fs::temp_directory_path() / ("xg-" + random_hex(4) + ".toml")).string();
    Config c = Config::defaults();
    c.ccc_host = "192.168.10.2";
    c.pc_id = "17";
    c.token = "tok";
    REQUIRE(c.save(path));
    bool ok = false;
    auto d = Config::load(path, &ok);
    CHECK(ok);
    CHECK(d.ccc_host == "192.168.10.2");
    CHECK(d.enrolled());
    fs::remove(path);
}

TEST_CASE("config drops the old screen gateway token and address on save") {
    if (!can_save_secret_files()) SKIP("Windows: needs an elevated test run (agent.toml has an admin-only DACL)");
    auto path = (fs::temp_directory_path() / ("xg-" + random_hex(4) + ".toml")).string();
    {
        std::ofstream f(path);
        f << "[ccc]\nhost = \"10.0.0.2\"\n[screen]\nenabled = false\nport = 8082\n"
             "path = \"/agent\"\ntls = false\ntoken = \"old-shared-secret\"\n";
    }
    bool ok = false;
    auto c = Config::load(path, &ok);
    REQUIRE(ok);
    CHECK_FALSE(c.screen_enabled);
    REQUIRE(c.save(path));
    std::ifstream in(path);
    const std::string saved((std::istreambuf_iterator<char>(in)), std::istreambuf_iterator<char>());
    CHECK(saved.find("old-shared-secret") == std::string::npos);
    CHECK(saved.find("port = 8082") == std::string::npos);
    CHECK(Config::load(path, &ok).screen_enabled == false);
    fs::remove(path);
}

TEST_CASE("isolation range math keeps LAN and the CCC reachable") {
    using namespace xg::isolation;
    CHECK(parse_ipv4("192.168.0.51") == 0xC0A80033u);
    CHECK_FALSE(parse_ipv4("300.1.1.1"));
    CHECK_FALSE(parse_ipv4("1.2.3"));
    auto in_ranges = [](const std::vector<std::string>& rs, const std::string& ip) {
        const auto v = *parse_ipv4(ip);
        for (const auto& r : rs) {
            const auto dash = r.find('-');
            if (v >= *parse_ipv4(r.substr(0, dash)) && v <= *parse_ipv4(r.substr(dash + 1))) return true;
        }
        return false;
    };
    auto blocked = blocked_ipv4_ranges({});
    for (const char* lan : {"10.1.2.3", "172.16.0.1", "172.31.255.255", "192.168.0.51", "169.254.1.1", "127.0.0.1", "224.0.0.251", "255.255.255.255"})
        CHECK_FALSE(in_ranges(blocked, lan));
    for (const char* pub : {"8.8.8.8", "1.1.1.1", "140.82.114.22", "172.15.255.255", "172.32.0.1", "192.167.255.255", "192.169.0.1", "100.64.0.1"})
        CHECK(in_ranges(blocked, pub));
    auto carved = blocked_ipv4_ranges({"203.0.113.9", "not-an-ip"});
    CHECK_FALSE(in_ranges(carved, "203.0.113.9"));
    CHECK(in_ranges(carved, "203.0.113.8"));
    CHECK(in_ranges(carved, "203.0.113.10"));
}

TEST_CASE("is_public_ip and tunnel hints: only public destinations on listed ports") {
    using xg::isolation::is_public_ip;
    for (const char* pub : {"8.8.8.8", "198.51.100.7", "::ffff:140.82.114.22", "2001:4860:4860::8888", "2a00:1450::1"})
        CHECK(is_public_ip(pub));
    for (const char* lan : {"10.0.0.5", "192.168.1.10", "172.20.0.1", "127.0.0.1", "169.254.3.4", "::ffff:10.1.1.1",
                            "::1", "fe80::1", "fd00::5", "ff02::1", "200::1", "", "not-an-ip", "2001"})
        CHECK_FALSE(is_public_ip(lan));

    auto set = SignatureSet::from_json(test::sample_signatures());
    CHECK(set.web.tunnel.id == "net.tunnel_flow");
    CHECK(set.web.is_tunnel("198.51.100.7", 22));
    CHECK_FALSE(set.web.is_tunnel("198.51.100.7", 2222));
    CHECK_FALSE(set.web.is_tunnel("192.168.1.10", 22));

    // 80/443 and junk ports are dropped; an id outside net.* disables the rule.
    auto j = test::sample_signatures();
    j["web"]["tunnel"] = {{"id", "net.t"}, {"tcp_ports", json::array({443, 80, 0, 70000, "22", 1194})}};
    CHECK(SignatureSet::from_json(j).web.tunnel.tcp_ports == std::vector<uint16_t>{1194});
    j["web"]["tunnel"]["id"] = "proc.t";
    CHECK_FALSE(SignatureSet::from_json(j).web.is_tunnel("198.51.100.7", 1194));
}

TEST_CASE("artifact scan gives each root its own file budget and skips noisy cache dirs") {
    const fs::path base = fs::temp_directory_path() / ("xg-art-" + random_hex(4));
    const fs::path home = base / "home";
    const fs::path usb = base / "usb";
    fs::create_directories(home / ".cache/huge");
    fs::create_directories(home / ".antigravity/extensions");
    fs::create_directories(home / "docs");
    fs::create_directories(usb);

    // Exhaust > max_files inside home docs AND noise inside skipped dirs, plus a real model on usb root
    for (int i = 0; i < 6; ++i) write_file_atomic((home / "docs" / ("f" + std::to_string(i) + ".txt")).string(), "x");
    write_file_atomic((home / ".cache/huge/junk.txt").string(), "j");
    write_file_atomic((home / ".antigravity/extensions/cached.gguf").string(), "skipme");
    write_file_atomic((usb / "phi3.gguf").string(), "weights");

    json sig = test::sample_signatures();
    sig["artifacts"]["scan"] = {{"roots", {home.string(), usb.string()}}, {"max_depth", 4}, {"max_files", 4}, {"skip_dirs", json::array()}};
    RuleEngine re(SignatureSet::from_json(sig));
    std::atomic<bool> stop{false};
    const auto res = scan_artifacts(re, {home.string()}, stop);

    CHECK(res.truncated);  // home root hit max_files=4
    bool saw_usb = false, saw_skipped = false;
    for (const auto& a : res.found) {
        if (a.path == (usb / "phi3.gguf").string() && a.rule_id == "file.gguf") saw_usb = true;
        if (a.path.find(".antigravity") != std::string::npos) saw_skipped = true;
    }
    CHECK(saw_usb);
    CHECK_FALSE(saw_skipped);
    fs::remove_all(base);
}

TEST_CASE("Policy reload replaces work_dirs instead of accumulating stale directories") {
    json p1 = {
        {"version", 1},
        {"profile", "exam"},
        {"mode", "test"},
        {"work_dirs", {"/tmp/lab-a", "/tmp/lab-b"}},
    };
    const Policy first = Policy::from_json(p1);
    REQUIRE(first.work_dirs.size() == 2);

    json p2 = {
        {"version", 2},
        {"profile", "exam"},
        {"mode", "test"},
        {"work_dirs", {"/tmp/lab-c"}},
    };
    const Policy second = Policy::from_json(p2);
    REQUIRE(second.work_dirs.size() == 1);
    CHECK(second.work_dirs[0] == "/tmp/lab-c");
}

#ifndef _WIN32
#include <sys/stat.h>
TEST_CASE("write_file_atomic creates secrets 0600 from the start and leaves no temp file (I-AGENT-14)") {
    const fs::path dir = fs::temp_directory_path() / ("xgw-" + random_hex(4));
    fs::create_directories(dir);
    const auto old_mask = ::umask(0);  // a permissive umask must not widen anything
    const std::string secret = (dir / "agent.toml").string(), pub = (dir / "ca.crt").string();
    REQUIRE(write_file_atomic(secret, "token = \"x\"\n", FileMode::secret));
    REQUIRE(write_file_atomic(pub, "cert\n"));
    ::umask(old_mask);
    struct stat st{};
    REQUIRE(::stat(secret.c_str(), &st) == 0);
    CHECK((st.st_mode & 0777) == 0600);
    REQUIRE(::stat(pub.c_str(), &st) == 0);
    CHECK((st.st_mode & 0777) == 0644);
    // Overwrite keeps content atomic; a planted symlink at the old fixed temp name is never followed.
    fs::create_symlink("/etc/passwd", secret + ".tmp");
    REQUIRE(write_file_atomic(secret, "v2", FileMode::secret));
    CHECK(read_file(secret) == "v2");
    size_t files = 0;
    for (const auto& e : fs::directory_iterator(dir)) files += e.path().filename().string().find(".tmp.") != std::string::npos;
    CHECK(files == 0);
    fs::remove_all(dir);
}
#endif

#ifndef _WIN32
TEST_CASE("protect_secret_file narrows an existing file to owner-only (I-AGENT-2)") {
    const fs::path f = fs::temp_directory_path() / ("xg-sec-" + random_hex(4));
    REQUIRE(write_file_atomic(f.string(), "token"));  // shared: 0644
    REQUIRE(protect_secret_file(f.string()));
    CHECK((fs::status(f).permissions() & fs::perms::all) == (fs::perms::owner_read | fs::perms::owner_write));
    fs::remove(f);
}
#endif

TEST_CASE("make_private_temp_dir never reuses a directory (I-AGENT-24)") {
    const auto a = make_private_temp_dir("xg-test-scan");
    const auto b = make_private_temp_dir("xg-test-scan");
    REQUIRE_FALSE(a.empty());
    REQUIRE_FALSE(b.empty());
    CHECK(a != b);
    CHECK(fs::is_empty(a));
#ifndef _WIN32
    CHECK((fs::status(a).permissions() & fs::perms::all) == fs::perms::owner_all);
#endif
    fs::remove_all(a);
    fs::remove_all(b);
}

TEST_CASE("event queue hard cap evicts oldest non-tamper events when low-value ones are gone (I-AGENT-16)") {
    const fs::path dir = fs::temp_directory_path() / ("xgq-" + random_hex(4));
    fs::create_directories(dir);
    {
        EventQueue q((dir / "q.db").string(), 50, 1u << 30);
        q.emit(ev::tamper, {{"kind", "first"}});
        for (int i = 0; i < 500; ++i) q.emit(ev::paste, {{"chars", i}});
        CHECK(q.size() <= 60);
        auto evs = q.peek(100);
        REQUIRE_FALSE(evs.empty());
        CHECK(evs.front().type == ev::tamper);  // tamper evidence survives
        CHECK(evs.back().data["chars"] == 499);  // newest kept
    }
    {
        EventQueue q((dir / "b.db").string(), 100000, 20000);  // byte cap
        for (int i = 0; i < 300; ++i) q.emit(ev::paste, {{"pad", std::string(200, 'x')}});
        size_t bytes = 0;
        for (const auto& e : q.peek(1000)) bytes += e.data.dump().size();
        CHECK(bytes < 30000);
    }
    fs::remove_all(dir);
}

TEST_CASE("known model-store walk honours max_files and max_depth (I-AGENT-29)") {
    const fs::path home = fs::temp_directory_path() / ("xg-store-" + random_hex(4));
    fs::create_directories(home / ".ollama/models/a/b/c/d/e");
    for (int i = 0; i < 50; ++i) write_file_atomic((home / ".ollama/models" / ("blob" + std::to_string(i))).string(), "x");
    json sig = test::sample_signatures();
    sig["artifacts"]["rules"].push_back({{"id", "store.ollama"}, {"severity", "high"}, {"dirs", {"~/.ollama/models"}}});
    sig["artifacts"]["scan"] = {{"roots", json::array()}, {"max_depth", 2}, {"max_files", 10}, {"skip_dirs", json::array()}};
    RuleEngine re(SignatureSet::from_json(sig));
    std::atomic<bool> stop{false};
    const auto res = scan_artifacts(re, {home.string()}, stop);
    CHECK(res.truncated);
    CHECK(res.files_visited <= 11);
    bool found = false;
    for (const auto& a : res.found) found = found || a.rule_id == "store.ollama";
    CHECK(found);  // the store is still reported
    fs::remove_all(home);
}

TEST_CASE("default student notice states live screen viewing truthfully (I-AGENT-21)") {
    const auto n = Policy::default_for(Mode::test).notice_text;
    CHECK(n.find("view this screen live") != std::string::npos);
    CHECK(n.find("screen content is recorded") == std::string::npos);
}

TEST_CASE("signature bundle web hints: AI sites only in browsers, extension domains, net hints") {
    json sig = test::sample_signatures();
    sig["extensions"].push_back({{"id", "ext.jb.misc"}, {"ide", "jetbrains"}, {"ext_ids", {"tabnine", "codeium"}},
                                 {"id_domains", {{"tabnine", {"tabnine.com"}}}}});
    sig["extensions"][0]["domains"] = {"githubcopilot.com"};
    sig["web"] = json::parse(R"({
      "browsers": ["chrome", "firefox"],
      "browser_title_suffixes": [" - google chrome", " - mozilla firefox"],
      "ai_sites": [{"site": "Claude AI", "equals": ["claude"], "suffix": [" - claude"], "contains": ["claude.ai"]},
                   {"site": "ChatGPT", "contains": ["chatgpt"]},
                   {"site": "Broken"}],
      "telemetry_domains": ["telemetry"],
      "process_domains": {"Claude.exe": "API.anthropic.com"}})");
    std::string err;
    auto set = SignatureSet::from_json(sig, &err);
    REQUIRE(err.empty());
    CHECK(set.web.ai_sites.size() == 2);  // a site without patterns is dropped
    CHECK(set.web.process_domains.at("claude") == "api.anthropic.com");
    RuleEngine re(std::move(set));
    CHECK(re.match_ai_site("chrome.exe", "Claude - Google Chrome") == "Claude AI");
    CHECK(re.match_ai_site("firefox", "Refactor plan - Claude - Mozilla Firefox") == "Claude AI");
    CHECK(re.match_ai_site("chrome", "ChatGPT") == "ChatGPT");
    // I-AGENT-18: not every title with the word is an AI site, and non-browsers are never checked.
    CHECK_FALSE(re.match_ai_site("chrome", "Claude Debussy - Wikipedia - Google Chrome"));
    CHECK_FALSE(re.match_ai_site("code", "claude_notes.py - Visual Studio Code"));
    CHECK_FALSE(re.match_ai_site("code", "ChatGPT"));
    ExtensionInfo copilot{"vscode", "github.copilot", "1", "alice", "", false, ""};
    CHECK(re.extension_domains(copilot, "ext.copilot") == std::vector<std::string>{"githubcopilot.com"});
    ExtensionInfo tab{"jetbrains", "tabnine-intellij", "1", "alice", "", false, ""};
    CHECK(re.extension_domains(tab, "ext.jb.misc") == std::vector<std::string>{"tabnine.com"});
    ExtensionInfo cod{"jetbrains", "codeium", "1", "alice", "", false, ""};
    CHECK(re.extension_domains(cod, "ext.jb.misc").empty());
}

TEST_CASE("PAC URLs are only trusted as https on the CCC host (F97)") {
    CHECK(trusted_pac_url("https://192.168.10.2/proxy.pac", "192.168.10.2"));
    CHECK(trusted_pac_url("https://CCC.lab:443/proxy.pac", "ccc.lab"));
    CHECK(trusted_pac_url("https://[fd00::2]/proxy.pac", "fd00::2"));
    CHECK_FALSE(trusted_pac_url("http://192.168.10.2/proxy.pac", "192.168.10.2"));     // plain HTTP
    CHECK_FALSE(trusted_pac_url("https://evil.example/proxy.pac", "192.168.10.2"));    // other host
    CHECK_FALSE(trusted_pac_url("https://192.168.10.2@evil/p.pac", "192.168.10.2"));   // userinfo trick
    CHECK_FALSE(trusted_pac_url("https://192.168.10.2.evil/p.pac", "192.168.10.2"));
    CHECK_FALSE(trusted_pac_url("https://192.168.10.2:80x/p.pac", "192.168.10.2"));
    CHECK_FALSE(trusted_pac_url("https://192.168.10.2/p\".pac", "192.168.10.2"));
    CHECK_FALSE(trusted_pac_url("https://192.168.10.2/proxy.pac", ""));
    // Resolved IPs of a hostname CCC are also trusted (BUG-32), still requiring https and clean URL syntax.
    const std::vector<std::string> resolved = {"192.168.10.2", "fd00::2"};
    CHECK(trusted_pac_url("https://192.168.10.2/proxy.pac", "ccc.lab.edu", resolved));
    CHECK(trusted_pac_url("https://192.168.10.2:443/proxy.pac", "ccc.lab.edu", resolved));
    CHECK(trusted_pac_url("https://[FD00::2]/proxy.pac", "ccc.lab.edu", resolved));
    CHECK(trusted_pac_url("https://[fd00::2]/proxy.pac", "ccc.lab.edu", {"[fd00::2]"}));
    CHECK_FALSE(trusted_pac_url("http://192.168.10.2/proxy.pac", "ccc.lab.edu", resolved));
    CHECK_FALSE(trusted_pac_url("https://192.168.10.99/proxy.pac", "ccc.lab.edu", resolved));
    CHECK_FALSE(trusted_pac_url("https://192.168.10.2@evil/proxy.pac", "ccc.lab.edu", resolved));
    CHECK_FALSE(trusted_pac_url("https://192.168.10.2/proxy.pac", "", resolved));
}

TEST_CASE("copy source: focused file attached only to the same app") {
    const FocusLabel focus{"code", "main.cpp"};
    PasteInfo pi;
    pi.source_app = "code";
    CHECK(resolve_copy_source(pi, focus) == "code (main.cpp)");
    pi.source_app = "chrome";  // owner differs from the focused editor: no file from the editor
    CHECK(resolve_copy_source(pi, focus) == "chrome");
    pi.source_app = "";  // owner unknown: the focused window copied
    CHECK(resolve_copy_source(pi, focus) == "code (main.cpp)");
    CHECK(resolve_copy_source(pi, FocusLabel{}) == "");
}

TEST_CASE("paste route: source from matching copy, owner, or unknown") {
    CopyRecord last{"chrome", 812, 31, true, 0.8, 1000};
    PasteInfo pi;
    pi.chars = 812;
    pi.lines = 31;
    pi.target_app = "code";
    auto r = resolve_paste_route(pi, FocusLabel{"code", "a.py"}, last);
    CHECK(r.src == "chrome");
    CHECK(r.dst == "code (a.py)");

    // Focus state lags: the app focused at paste time wins, and gets no stale file.
    r = resolve_paste_route(pi, FocusLabel{"chrome", ""}, last);
    CHECK(r.dst == "code");
    r = resolve_paste_route(pi, FocusLabel{"firefox", "x.cpp"}, last);
    CHECK(r.dst == "code");

    // Clipboard changed since the recorded copy: the owner at paste time, never the older copy.
    pi.chars = 40;
    pi.lines = 1;
    pi.source_app = "gedit";
    CHECK(resolve_paste_route(pi, FocusLabel{}, last).src == "gedit");
    pi.source_app = "";
    CHECK(resolve_paste_route(pi, FocusLabel{}, last).src == "");

    // Copy and paste inside one editor keep both file labels.
    CopyRecord same{"code (a.cpp)", 10, 2, false, 0, 0};
    PasteInfo p2;
    p2.chars = 10;
    p2.lines = 2;
    p2.source_app = "code";
    p2.target_app = "code";
    r = resolve_paste_route(p2, FocusLabel{"code", "b.cpp"}, same);
    CHECK(r.src == "code (a.cpp)");
    CHECK(r.dst == "code (b.cpp)");
}

TEST_CASE("clipboard manager re-owning the last copy is not a new copy") {
    CopyRecord last{"code (main.cpp)", 120, 5, true, 0.7, 10'000};
    PasteInfo pi;
    pi.is_copy = true;
    pi.chars = 120;
    pi.lines = 5;
    pi.source_app = "gpaste-daemon";
    CHECK(is_clipboard_reown(pi, last, 10'300));
    CHECK_FALSE(is_clipboard_reown(pi, last, 13'000));  // too late: a real copy
    pi.source_app = "code";                              // same app copying again
    CHECK_FALSE(is_clipboard_reown(pi, last, 10'300));
    pi.source_app = "gpaste-daemon";
    pi.chars = 121;                                      // different content
    CHECK_FALSE(is_clipboard_reown(pi, last, 10'300));
}

TEST_CASE("EventQueue handles busy lock, corrupted seq_high_water, NULL text, WAL checkpoint, and open error (BUG-30)") {
    const fs::path dir = fs::temp_directory_path() / ("xg-eq30-" + random_hex(4));
    fs::create_directories(dir);
    const std::string db_path = (dir / "queue.db").string();

    // 1. Seed a DB with events, corrupted seq_high_water, and a table allowing NULL text to test null safety.
    {
        sqlite3* raw = nullptr;
        REQUIRE(sqlite3_open(db_path.c_str(), &raw) == SQLITE_OK);
        REQUIRE(sqlite3_exec(raw, "CREATE TABLE events(seq INTEGER PRIMARY KEY, ts INTEGER, type TEXT, data TEXT)",
                             nullptr, nullptr, nullptr) == SQLITE_OK);
        REQUIRE(sqlite3_exec(raw, "CREATE TABLE kv(k TEXT PRIMARY KEY, v TEXT)", nullptr, nullptr, nullptr) ==
                SQLITE_OK);
        REQUIRE(sqlite3_exec(raw, "INSERT INTO events(seq,ts,type,data) VALUES(5, 1000, NULL, NULL)", nullptr, nullptr,
                             nullptr) == SQLITE_OK);
        REQUIRE(sqlite3_exec(raw, "INSERT INTO kv(k,v) VALUES('seq_high_water','not-a-number')", nullptr, nullptr,
                             nullptr) == SQLITE_OK);
        REQUIRE(sqlite3_exec(raw, "INSERT INTO kv(k,v) VALUES('null_val', NULL)", nullptr, nullptr, nullptr) ==
                SQLITE_OK);
        sqlite3_close(raw);
    }

    // Reopening must not throw on corrupted seq_high_water, must resume at MAX(seq)+1, and handle NULL columns safely.
    {
        EventQueue q(db_path);
        REQUIRE(q.ok());
        CHECK(q.last_seq() == 5);
        auto rows = q.peek(10);
        REQUIRE(rows.size() == 1);
        CHECK(rows[0].seq == 5);
        CHECK(rows[0].type.empty());
        CHECK(rows[0].data.is_object());
        CHECK_FALSE(q.kv_get("null_val").has_value());

        // 2. Concurrent write lock held for 120 ms must be waited out by sqlite3_busy_timeout(5000).
        sqlite3* locker = nullptr;
        REQUIRE(sqlite3_open(db_path.c_str(), &locker) == SQLITE_OK);
        REQUIRE(sqlite3_exec(locker, "BEGIN IMMEDIATE", nullptr, nullptr, nullptr) == SQLITE_OK);
        std::thread unlocker([&] {
            std::this_thread::sleep_for(std::chrono::milliseconds(120));
            sqlite3_exec(locker, "COMMIT", nullptr, nullptr, nullptr);
            sqlite3_close(locker);
        });
        const int64_t seq = q.push("test.busy", {{"ok", true}}, 2000);
        unlocker.join();
        CHECK(seq == 6);

        // 3. Ack + WAL checkpoint truncates queue.db-wal cleanly.
        q.ack(6);
        CHECK(q.checkpoint());
        const fs::path wal = db_path + "-wal";
        if (fs::exists(wal)) CHECK(fs::file_size(wal) == 0);
    }

    // 4. Unopenable path (directory path used as DB file) reports ok() == false cleanly without crashing.
    {
        EventQueue bad(dir.string());
        CHECK_FALSE(bad.ok());
        CHECK(bad.push("x", {{"a", 1}}, 1) == 0);
        CHECK(bad.peek(5).empty());
        CHECK(bad.size() == 0);
    }

    std::error_code ec;
    fs::remove_all(dir, ec);
}

TEST_CASE("Policy::default_for kill_exempt protects critical Windows system executables (BUG-33)") {
    const Policy p = Policy::default_for(Mode::test);
    for (const char* name : {"svchost", "sihost", "taskhostw", "conhost", "ctfmon", "fontdrvhost",
                             "csrss", "lsass", "winlogon", "explorer", "xephyguard-agent", "xephyguard-helper"}) {
        CHECK(p.kill_exempt.contains(name));
    }
}

TEST_CASE("scan_artifacts deduplicates canonical paths, skips step-1 junctions/symlinks, and gates Windows drives (BUG-35)") {
    CHECK(is_windows_drive_root("D:\\"));
    CHECK(is_windows_drive_root("E:/"));
    CHECK(is_windows_drive_root("f:"));
    CHECK_FALSE(is_windows_drive_root("C:\\Users\\student"));
    CHECK_FALSE(is_windows_drive_root("/mnt"));
    CHECK_FALSE(is_windows_drive_root(""));

    const fs::path base = fs::temp_directory_path() / ("xg-art35-" + random_hex(4));
    const fs::path home = base / "home";
    const fs::path target_outside = base / "outside";
    fs::create_directories(home / ".ollama/models");
    fs::create_directories(home / "work");
    fs::create_directories(target_outside);
    write_file_atomic((home / ".ollama/models/blob1").string(), "12345");
    write_file_atomic((home / "work/local.gguf").string(), "weights");
    write_file_atomic((target_outside / "huge.bin").string(), std::string(4096, 'z'));

    // Try creating a nested junction/symlink inside the model store AND a junction/symlink as a store root.
    const fs::path nested_link = home / ".ollama/models/escape_link";
    const fs::path root_link = home / ".lmstudio/models";
    fs::create_directories(home / ".lmstudio");
    bool links_created = false;
#ifdef _WIN32
    {
        const std::string c1 = "cmd /c mklink /J \"" + nested_link.string() + "\" \"" + target_outside.string() + "\" >nul 2>&1";
        const std::string c2 = "cmd /c mklink /J \"" + root_link.string() + "\" \"" + target_outside.string() + "\" >nul 2>&1";
        links_created = (std::system(c1.c_str()) == 0) && (std::system(c2.c_str()) == 0);
    }
#else
    {
        std::error_code ec1, ec2;
        fs::create_directory_symlink(target_outside, nested_link, ec1);
        fs::create_directory_symlink(target_outside, root_link, ec2);
        links_created = !ec1 && !ec2;
    }
#endif

    json sig = test::sample_signatures();
    sig["artifacts"]["rules"].push_back(
        {{"id", "store.ollama"},
         {"severity", "high"},
         {"dirs", {"~/.ollama/models", "%USERPROFILE%\\.ollama\\models", "~/.ollama/./models/"}}});
    sig["artifacts"]["rules"].push_back(
        {{"id", "store.lmstudio"}, {"severity", "high"}, {"dirs", {"~/.lmstudio/models"}}});
    sig["artifacts"]["scan"] = {
        {"roots", {"~", "%USERPROFILE%", "D:\\", "E:\\", "F:\\"}},
        {"max_depth", 4},
        {"max_files", 200},
        {"skip_dirs", json::array()},
    };

    std::vector<std::string> queried_drives;
    RuleEngine re(SignatureSet::from_json(sig));
    std::atomic<bool> stop{false};
    const auto res = scan_artifacts(re, {home.string()}, stop, [&](const std::string& drv) {
        queried_drives.push_back(drv);
        return false;  // simulate fixed partitions
    });

    // D:\, E:\, F:\ were checked via the removability predicate and skipped.
    CHECK(queried_drives == std::vector<std::string>{"D:\\", "E:\\", "F:\\"});

    int ollama_hits = 0, lmstudio_hits = 0, gguf_hits = 0;
    uint64_t ollama_bytes = 0;
    for (const auto& a : res.found) {
        if (a.rule_id == "store.ollama") {
            ++ollama_hits;
            ollama_bytes = a.size_bytes;
        }
        if (a.rule_id == "store.lmstudio") ++lmstudio_hits;
        if (a.rule_id == "file.gguf") ++gguf_hits;
    }
    // Canonical dedup across "~" and "%USERPROFILE%" produces exactly one store hit and one gguf hit.
    CHECK(ollama_hits == 1);
    CHECK(gguf_hits == 1);
    if (links_created) {
        // Junction/symlink root was skipped completely, and nested junction/symlink was not followed into target_outside.
        CHECK(lmstudio_hits == 0);
        CHECK(ollama_bytes == 5);
    }

#ifdef _WIN32
    // Default Windows GetDriveTypeW must skip fixed system drive C:\ cleanly with zero files visited.
    json fixed_sig = test::sample_signatures();
    fixed_sig["artifacts"]["rules"] = json::array();
    fixed_sig["artifacts"]["scan"] = {{"roots", {"C:\\"}}, {"max_depth", 2}, {"max_files", 10}, {"skip_dirs", json::array()}};
    RuleEngine fixed_re(SignatureSet::from_json(fixed_sig));
    const auto fixed_res = scan_artifacts(fixed_re, {}, stop);
    CHECK(fixed_res.files_visited == 0);
    CHECK_FALSE(fixed_res.truncated);
#endif

    std::error_code ec;
    fs::remove(nested_link, ec);
    fs::remove(root_link, ec);
    fs::remove_all(base, ec);
}

TEST_CASE("KeyStatsAggregator uses monotonic steady timestamps for IKI and includes paste_chords in the same window (BUG-29)") {
    KeyStatsAggregator agg(5);
    // Steady clock advances monotonically while wall clock jumps backwards mid-window (NTP step).
    const int64_t s0 = 100'000;
    const int64_t wall_initial = 1'700'000'000'000LL;
    for (int i = 0; i < 10; ++i) {
        const int64_t wall = (i < 5) ? (wall_initial + i * 100) : (wall_initial - 3'600'000 + i * 100);
        agg.on_key(s0 + i * 100, i == 3, wall);
    }
    agg.on_paste_chord(s0 + 1200, wall_initial - 3'600'000);
    agg.on_paste_chord(s0 + 2200, wall_initial - 3'600'000);

    CHECK_FALSE(agg.flush(s0 + 4000, false, wall_initial));
    const auto w = agg.flush(s0 + 6000, false, wall_initial);
    REQUIRE(w);
    CHECK(w->keys == 10);
    CHECK(w->backspaces == 1);
    CHECK(w->paste_chords == 2);
    CHECK(w->iki_mean_ms == Catch::Approx(100.0));
    CHECK(w->bursts == 1);
    CHECK(w->window_start_ms == wall_initial);  // wall clock start preserved
    const json j = w->to_json();
    CHECK(j["paste_chords"] == 2);
    CHECK(keystats_from_helper(j)["paste_chords"] == 2);

    // Paste-chord-only window still flushes with keys=0, paste_chords=1 (no separate service row needed).
    agg.on_paste_chord(s0 + 10'500, wall_initial + 10'500);
    const auto w2 = agg.flush(s0 + 16'000, false, wall_initial + 16'000);
    REQUIRE(w2);
    CHECK(w2->keys == 0);
    CHECK(w2->paste_chords == 1);
}

TEST_CASE("isolation::blocked_ipv6_ranges carves public IPv6 CCC addresses out of 2000::/3 (BUG-31)") {
    CHECK(isolation::blocked_ipv6_ranges({}) == std::vector<std::string>{"2000::/3"});
    CHECK(isolation::blocked_ipv6_ranges({"192.168.1.10", "fe80::1", "fd00::1", "::1"}) ==
          std::vector<std::string>{"2000::/3"});

    const auto carved = isolation::blocked_ipv6_ranges({"2001:db8::10"});
    REQUIRE(carved.size() == 2);
    CHECK(carved[0] == "2000::-2001:db8::f");
    CHECK(carved[1] == "2001:db8::11-3fff:ffff:ffff:ffff:ffff:ffff:ffff:ffff");

    // Edge of global unicast space (2000::) produces a single remaining range.
    const auto edge = isolation::blocked_ipv6_ranges({"2000::"});
    REQUIRE(edge.size() == 1);
    CHECK(edge[0] == "2000::1-3fff:ffff:ffff:ffff:ffff:ffff:ffff:ffff");
}

TEST_CASE("log rotation backs off after a failed rename instead of thrashing every write (BUG-41)") {
    const fs::path dir = fs::temp_directory_path() / ("xg-log41-" + random_hex(4));
    fs::create_directories(dir);
    const fs::path log_file = dir / "agent.log";
    const fs::path blocker_dir = dir / "agent.log.1";
    // Making agent.log.1 a non-empty directory forces filesystem::rename(file, dir) to fail on Windows & POSIX.
    fs::create_directories(blocker_dir);
    write_file_atomic((blocker_dir / "keep").string(), "x");

    log::set_rotation_for_tests(64, 150);
    log::init(log_file.string(), log::Level::info, false);

    // 20 lines well past 64 bytes: only ONE rename attempt occurs during the 150 ms backoff window.
    for (int i = 0; i < 20; ++i) log::info("line {}", std::string(40, 'a'));
    CHECK(log::rotate_attempts_for_tests() == 1);

    // Clear the blocker, wait past backoff, write one more line -> rotation succeeds cleanly.
    std::error_code ec;
    fs::remove_all(blocker_dir, ec);
    std::this_thread::sleep_for(std::chrono::milliseconds(180));
    log::info("trigger rotation {}", std::string(40, 'b'));
    CHECK(log::rotate_attempts_for_tests() == 2);
    CHECK(fs::is_regular_file(blocker_dir, ec));

    // Restore default logger settings before removing temp files.
    log::init("", log::Level::info, true);
    log::set_rotation_for_tests(0, 0);
    fs::remove_all(dir, ec);
}
