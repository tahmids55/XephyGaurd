#include <catch2/catch_test_macros.hpp>
#include <openssl/evp.h>
#include <openssl/pem.h>

#include <chrono>
#include <filesystem>
#include <fstream>
#include <thread>

#include "fakes.hpp"
#include "xg/agent.hpp"
#include "xg/crypto.hpp"
#include "xg/upgrade.hpp"
#include "xg/util.hpp"

using namespace xg;
namespace fs = std::filesystem;

namespace {

struct ReleaseKeyPair {
    EVP_PKEY* key = nullptr;
    std::string pubkey_pem;

    ReleaseKeyPair() {
        key = EVP_EC_gen("P-256");
        REQUIRE(key != nullptr);
        BIO* bio = BIO_new(BIO_s_mem());
        REQUIRE(bio != nullptr);
        REQUIRE(PEM_write_bio_PUBKEY(bio, key) == 1);
        char* d = nullptr;
        long n = BIO_get_mem_data(bio, &d);
        pubkey_pem.assign(d, size_t(n));
        BIO_free(bio);
    }

    ~ReleaseKeyPair() {
        if (key) EVP_PKEY_free(key);
    }

    std::string sign_b64(const std::string& data) const {
        EVP_MD_CTX* ctx = EVP_MD_CTX_new();
        REQUIRE(ctx != nullptr);
        REQUIRE(EVP_DigestSignInit(ctx, nullptr, EVP_sha256(), nullptr, key) == 1);
        size_t slen = 0;
        REQUIRE(EVP_DigestSign(ctx, nullptr, &slen, reinterpret_cast<const unsigned char*>(data.data()), data.size()) ==
                1);
        std::string sig(slen, '\0');
        REQUIRE(EVP_DigestSign(ctx, reinterpret_cast<unsigned char*>(sig.data()), &slen,
                               reinterpret_cast<const unsigned char*>(data.data()), data.size()) == 1);
        sig.resize(slen);
        EVP_MD_CTX_free(ctx);
        return crypto::base64_encode(sig);
    }
};

struct TempDir {
    fs::path path;
    explicit TempDir(const std::string& tag) {
        path = fs::temp_directory_path() / ("xg-upg-" + tag + "-" + std::to_string(now_ms()));
        fs::create_directories(path);
    }
    ~TempDir() {
        std::error_code ec;
        fs::remove_all(path, ec);
    }
};

struct MemorySink : IEventSink {
    std::vector<Event> events;
    int64_t next_seq = 1;
    void emit(const std::string& type, json data) override {
        events.push_back(Event{next_seq++, now_ms(), type, std::move(data)});
    }
    std::optional<Event> last_command_result() const {
        for (auto it = events.rbegin(); it != events.rend(); ++it)
            if (it->type == ev::command_result) return *it;
        return std::nullopt;
    }
};

UpgradeRequest make_signed_request(const ReleaseKeyPair& kp, const std::string& version, const std::string& file,
                                   const std::string& payload, const std::string& platform) {
    const std::string sha = crypto::sha256_hex(payload);
    json m = {{"version", version},
              {"built", "2026-12-02T00:00:00Z"},
              {"files", {{file, {{"sha256", sha}, {"size", int64_t(payload.size())}, {"platform", platform}, {"arch", "x64"}}}}}};
    UpgradeRequest req;
    req.command_id = "cmd-99";
    req.version = version;
    req.file = file;
    req.sha256 = sha;
    req.manifest = m.dump();
    req.manifest_sig = kp.sign_b64(req.manifest);
    return req;
}

}  // namespace

TEST_CASE("semver parsing, comparison, and release filename allowlist (BUG-08.1)") {
    CHECK(compare_semver("0.1.0", "0.2.0").value() < 0);
    CHECK(compare_semver("0.2.0", "0.10.0").value() < 0);
    CHECK(compare_semver("1.0.0", "1.0.0").value() == 0);
    CHECK(compare_semver("1.2.3", "1.2.2").value() > 0);
    CHECK_FALSE(parse_semver("v0.2.0").has_value());
    CHECK_FALSE(parse_semver("0.2").has_value());
    CHECK_FALSE(parse_semver("0.2.0.1").has_value());
    CHECK_FALSE(parse_semver("0.2.0-rc1").has_value());
    CHECK_FALSE(parse_semver("-1.0.0").has_value());

    CHECK(is_valid_release_filename("XephyGuard-Setup-0.2.0.exe", true));
    CHECK_FALSE(is_valid_release_filename("XephyGuard-Setup-0.2.0.exe", false));
    CHECK_FALSE(is_valid_release_filename("../XephyGuard-Setup-0.2.0.exe", true));
    CHECK_FALSE(is_valid_release_filename("XephyGuard-Setup-0.2.0.exe.bat", true));
    CHECK_FALSE(is_valid_release_filename("evil.exe", true));

    CHECK(is_valid_release_filename("xephyguard-agent_0.2.0_amd64.deb", false));
    CHECK(is_valid_release_filename("xephyguard-agent_1.12.3_arm64.deb", false));
    CHECK_FALSE(is_valid_release_filename("xephyguard-agent_0.2.0_amd64.deb", true));
    CHECK_FALSE(is_valid_release_filename("xephyguard-agent_0.2.0_AMD64.deb", false));
    CHECK_FALSE(is_valid_release_filename("xephyguard-agent_0.2.0_amd64.rpm", false));
}

TEST_CASE("crypto::verify_signature_pubkey and Sha256Hasher (BUG-08.1)") {
    ReleaseKeyPair kp;
    ReleaseKeyPair other;
    const std::string data = R"({"version":"0.2.0"})";
    const std::string sig = kp.sign_b64(data);

    CHECK(crypto::verify_signature_pubkey(data, sig, kp.pubkey_pem));
    CHECK_FALSE(crypto::verify_signature_pubkey(data + " ", sig, kp.pubkey_pem));
    CHECK_FALSE(crypto::verify_signature_pubkey(data, sig, other.pubkey_pem));
    CHECK_FALSE(crypto::verify_signature_pubkey(data, "!!!not-base64!!!", kp.pubkey_pem));
    CHECK_FALSE(crypto::verify_signature_pubkey(data, sig, ""));

    crypto::Sha256Hasher hasher;
    REQUIRE(hasher.update("Hello, ", 7));
    REQUIRE(hasher.update("world!", 6));
    CHECK(hasher.finish_hex() == crypto::sha256_hex("Hello, world!"));
}

TEST_CASE("verify_upgrade_request enforces key, anti-downgrade, signature, and manifest consistency (BUG-08.1)") {
    ReleaseKeyPair kp;
    ReleaseKeyPair rogue;
    const std::string payload = "MZ-signed-installer-payload";
    const auto win_req = make_signed_request(kp, "0.2.0", "XephyGuard-Setup-0.2.0.exe", payload, "windows");
    const auto lin_req = make_signed_request(kp, "0.2.0", "xephyguard-agent_0.2.0_amd64.deb", payload, "linux");

    std::string reason;
    uint64_t expected_size = 0;

    // Valid Windows & Linux requests succeed.
    REQUIRE(verify_upgrade_request(win_req, "0.1.0", kp.pubkey_pem, true, reason, &expected_size));
    CHECK(reason.empty());
    CHECK(expected_size == payload.size());
    REQUIRE(verify_upgrade_request(lin_req, "0.1.0", kp.pubkey_pem, false, reason, &expected_size));
    CHECK(expected_size == payload.size());

    // Missing signing key fails closed.
    CHECK_FALSE(verify_upgrade_request(win_req, "0.1.0", "", true, reason));
    CHECK(reason == "no_signing_key");

    // Equal or older version rejected (anti-downgrade).
    CHECK_FALSE(verify_upgrade_request(win_req, "0.2.0", kp.pubkey_pem, true, reason));
    CHECK(reason == "downgrade_rejected");
    CHECK_FALSE(verify_upgrade_request(win_req, "0.3.0", kp.pubkey_pem, true, reason));
    CHECK(reason == "downgrade_rejected");

    // Wrong signing key or tampered manifest rejected.
    CHECK_FALSE(verify_upgrade_request(win_req, "0.1.0", rogue.pubkey_pem, true, reason));
    CHECK(reason == "bad_signature");
    auto tampered = win_req;
    tampered.manifest += " ";
    CHECK_FALSE(verify_upgrade_request(tampered, "0.1.0", kp.pubkey_pem, true, reason));
    CHECK(reason == "bad_signature");

    // Mismatched sha256 against signed manifest rejected.
    auto wrong_sha = win_req;
    wrong_sha.sha256 = std::string(64, '0');
    CHECK_FALSE(verify_upgrade_request(wrong_sha, "0.1.0", kp.pubkey_pem, true, reason));
    CHECK(reason == "manifest_mismatch");

    // Oversized manifest size field rejected.
    json huge_m = {{"version", "0.2.0"},
                   {"files", {{"XephyGuard-Setup-0.2.0.exe",
                               {{"sha256", win_req.sha256}, {"size", int64_t(kMaxUpgradeBytes + 1)}, {"platform", "windows"}}}}}};
    auto huge_req = win_req;
    huge_req.manifest = huge_m.dump();
    huge_req.manifest_sig = kp.sign_b64(huge_req.manifest);
    CHECK_FALSE(verify_upgrade_request(huge_req, "0.1.0", kp.pubkey_pem, true, reason));
    CHECK(reason == "manifest_mismatch");
}

TEST_CASE("Agent::handle_command upgrade verifies, downloads, checks test mode, and launches (BUG-08.1)") {
    TempDir tmp("agent");
    const std::string staging = (tmp.path / "updates").string();
    fs::create_directories(staging);

    ReleaseKeyPair kp;
    const std::string payload = "MZ-real-upgrade-bytes-0.2.0";
#ifdef _WIN32
    const std::string file = "XephyGuard-Setup-0.2.0.exe";
    const std::string platform = "windows";
#else
    const std::string file = "xephyguard-agent_0.2.0_amd64.deb";
    const std::string platform = "linux";
#endif
    const auto req = make_signed_request(kp, "0.2.0", file, payload, platform);

    auto make_cmd = [&](const UpgradeRequest& r) {
        protocol::Command c;
        c.id = r.command_id;
        c.type = "upgrade";
        c.args = {{"version", r.version},
                  {"file", r.file},
                  {"sha256", r.sha256},
                  {"manifest", r.manifest},
                  {"manifest_sig", r.manifest_sig}};
        return c;
    };

    Config cfg = Config::defaults();
    cfg.data_dir = (tmp.path / "data").string();
    fs::create_directories(cfg.data_dir);
    cfg.ccc_host = "127.0.0.1";
    cfg.pc_id = "7";
    cfg.token = "tok";

    ServicePlatform plat;
    plat.system = std::make_unique<test::FakeSystem>();
    auto upgrader = std::make_unique<test::FakeUpgrader>();
    auto* upg = upgrader.get();
    upg->staging_dir = staging;
    plat.upgrader = std::move(upgrader);

    Agent agent(cfg, (tmp.path / "agent.toml").string(), plat);
    MemorySink sink;
    agent.set_sink_for_tests(&sink);
    agent.set_version_for_tests("0.1.0");
    agent.set_release_public_key_for_tests(kp.pubkey_pem);

    std::string served_bytes = payload;
    agent.set_upgrade_downloader_for_tests(
        [&](const std::string& url_path, const std::string& dest, size_t, const std::atomic<bool>&) {
            CHECK(url_path == "/api/agent/v1/releases/" + file);
            std::ofstream f(dest, std::ios::binary | std::ios::trunc);
            f.write(served_bytes.data(), std::streamsize(served_bytes.size()));
            f.close();
            net::DownloadResult dl;
            dl.status = 200;
            dl.bytes = served_bytes.size();
            dl.sha256 = crypto::sha256_hex(served_bytes);
            return dl;
        });

    SECTION("blocked in test mode before any download") {
        agent.apply_policy(Policy::default_for(Mode::test));
        agent.handle_command(make_cmd(req));
        auto ev = sink.last_command_result();
        REQUIRE(ev.has_value());
        CHECK(ev->data["status"] == "error");
        CHECK(ev->data["detail"]["reason"] == "blocked_in_test_mode");
        CHECK(upg->prepare_calls == 0);
        CHECK(upg->launch_calls == 0);
    }

    SECTION("corrupted download rejected with sha256_mismatch and partial deleted") {
        served_bytes = "tampered-bytes-not-matching-manifest";
        agent.handle_command(make_cmd(req));
        agent.wait_upgrade_for_tests();
        auto ev = sink.last_command_result();
        REQUIRE(ev.has_value());
        CHECK(ev->data["status"] == "error");
        CHECK(ev->data["detail"]["reason"] == "sha256_mismatch");
        CHECK(upg->launch_calls == 0);
        CHECK_FALSE(fs::exists(fs::path(staging) / file));
    }

    SECTION("unsafe staging directory rejected") {
        upg->staging_ok = false;
        agent.handle_command(make_cmd(req));
        agent.wait_upgrade_for_tests();
        auto ev = sink.last_command_result();
        REQUIRE(ev.has_value());
        CHECK(ev->data["status"] == "error");
        CHECK(ev->data["detail"]["reason"] == "unsafe_staging_dir");
        CHECK(upg->launch_calls == 0);
    }

    SECTION("happy path downloads, verifies, launches detached installer, and reports launching") {
        agent.handle_command(make_cmd(req));
        agent.wait_upgrade_for_tests();
        auto ev = sink.last_command_result();
        REQUIRE(ev.has_value());
        CHECK(ev->data["status"] == "ok");
        CHECK(ev->data["detail"]["stage"] == "launching");
        CHECK(ev->data["detail"]["version"] == "0.2.0");
        CHECK(upg->launch_calls == 1);
        CHECK(upg->last_version == "0.2.0");
        CHECK(fs::path(upg->last_installer).filename().string() == file);
    }

    SECTION("entering test mode mid-download aborts launch and removes staged file") {
        std::atomic<bool> dl_started{false};
        std::atomic<bool> allow_finish{false};
        agent.set_upgrade_downloader_for_tests(
            [&](const std::string&, const std::string& dest, size_t, const std::atomic<bool>&) {
                dl_started.store(true);
                while (!allow_finish.load()) std::this_thread::sleep_for(std::chrono::milliseconds(5));
                std::ofstream f(dest, std::ios::binary | std::ios::trunc);
                f.write(payload.data(), std::streamsize(payload.size()));
                f.close();
                net::DownloadResult dl;
                dl.status = 200;
                dl.bytes = payload.size();
                dl.sha256 = crypto::sha256_hex(payload);
                return dl;
            });

        agent.handle_command(make_cmd(req));
        while (!dl_started.load()) std::this_thread::sleep_for(std::chrono::milliseconds(5));
        agent.apply_policy(Policy::default_for(Mode::test));
        allow_finish.store(true);
        agent.wait_upgrade_for_tests();

        auto ev = sink.last_command_result();
        REQUIRE(ev.has_value());
        CHECK(ev->data["status"] == "error");
        CHECK(ev->data["detail"]["reason"] == "blocked_in_test_mode");
        CHECK(upg->launch_calls == 0);
        CHECK_FALSE(fs::exists(fs::path(staging) / file));
    }
}
