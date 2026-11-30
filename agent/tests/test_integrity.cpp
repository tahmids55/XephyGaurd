// Install manifest check: paths with spaces ("C:\Program Files\XephyGuard\...", as the NSIS installer writes them).
#include <catch2/catch_test_macros.hpp>
#include <atomic>
#include <filesystem>
#include <thread>

#include "fakes.hpp"
#include "xg/agent.hpp"
#include "xg/crypto.hpp"
#include "xg/util.hpp"

using namespace xg;
namespace fs = std::filesystem;

namespace {
std::vector<json> tamper_kinds_after_start(const fs::path& dir, const std::string& helper, const std::string& manifest) {
    REQUIRE(write_file_atomic((dir / "manifest.sha256").string(), manifest));
    ServicePlatform plat;
    plat.system = std::make_unique<test::FakeSystem>();
    Config cfg = Config::defaults();
    cfg.data_dir = dir.string();
    cfg.ca_file = (dir / "ca.crt").string();
    cfg.manifest_file = (dir / "manifest.sha256").string();
    cfg.helper_path = helper;
    VectorSink sink;
    {
        Agent agent(cfg, (dir / "agent.toml").string(), plat);
        agent.set_sink_for_tests(&sink);
        std::atomic<bool> stop{false};
        std::thread t([&] { agent.run(stop); });
        std::this_thread::sleep_for(std::chrono::milliseconds(200));
        stop = true;
        t.join();
    }
    std::vector<json> out;
    for (const auto& e : sink.events)
        if (e.type == ev::tamper) out.push_back(e.data);
    return out;
}

bool has_mismatch(const std::vector<json>& t, const std::string& path) {
    for (const auto& d : t)
        if (d.value("kind", "") == "binary_hash_mismatch" && d.value("path", "") == path) return true;
    return false;
}
}  // namespace

TEST_CASE("manifest check finds a replaced binary whose path has spaces") {
    const fs::path dir = fs::temp_directory_path() / ("xgi-" + random_hex(4)) / "Program Files" / "XephyGuard";
    fs::create_directories(dir);
    const std::string helper = (dir / "xephyguard-helper.exe").string();
    REQUIRE(write_file_atomic(helper, "replaced binary"));
    const auto real = *crypto::sha256_file_hex(helper);
    const std::string wrong(64, 'a');

    SECTION("wrong hash (two spaces, as sha256sum and the installer write it) is reported") {
        CHECK(has_mismatch(tamper_kinds_after_start(dir, helper, wrong + "  " + helper + "\r\n"), helper));
    }
    SECTION("uppercase hash that matches is not reported") {
        std::string upper = real;
        for (auto& c : upper) c = char(std::toupper(static_cast<unsigned char>(c)));
        CHECK_FALSE(has_mismatch(tamper_kinds_after_start(dir, helper, upper + "  " + helper + "\n"), helper));
    }
#ifdef _WIN32
    SECTION("Windows: the path compares case-insensitively") {
        CHECK(has_mismatch(tamper_kinds_after_start(dir, helper, wrong + "  " + to_lower(helper) + "\n"), helper));
    }
#endif
    fs::remove_all(dir.parent_path().parent_path());
}
