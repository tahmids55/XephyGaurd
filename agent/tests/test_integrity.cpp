// Install manifest check: paths with spaces ("C:\Program Files\XephyGuard\...", as the NSIS installer writes them).
#include <catch2/catch_test_macros.hpp>
#include <openssl/evp.h>
#include <openssl/pem.h>
#include <openssl/x509.h>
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

TEST_CASE("check_cert_expiry_warning flags expiring and expired client certificates via cert_seconds_left (BUG-38)") {
    auto make_cert_with_offset = [](long not_before_off, long not_after_off) {
        EVP_PKEY* key = EVP_EC_gen("P-256");
        X509* cert = X509_new();
        X509_set_version(cert, 2);
        ASN1_INTEGER_set(X509_get_serialNumber(cert), 1);
        X509_gmtime_adj(X509_getm_notBefore(cert), not_before_off);
        X509_gmtime_adj(X509_getm_notAfter(cert), not_after_off);
        X509_set_pubkey(cert, key);
        X509_NAME_add_entry_by_txt(X509_get_subject_name(cert), "CN", MBSTRING_ASC,
                                   reinterpret_cast<const unsigned char*>("lab-pc-1"), -1, -1, 0);
        X509_set_issuer_name(cert, X509_get_subject_name(cert));
        X509_sign(cert, key, EVP_sha256());
        BIO* bio = BIO_new(BIO_s_mem());
        PEM_write_bio_X509(bio, cert);
        char* data = nullptr;
        const long len = BIO_get_mem_data(bio, &data);
        std::string pem(data, size_t(len));
        BIO_free(bio);
        X509_free(cert);
        EVP_PKEY_free(key);
        return pem;
    };

    bool expired = false;
    // Healthy cert (180 days left) -> no warning.
    CHECK_FALSE(check_cert_expiry_warning(make_cert_with_offset(-60, 180L * 86400L), "agent.crt", &expired).has_value());
    CHECK_FALSE(expired);

    // Expiring soon (10 days left) -> warning, not expired.
    const auto soon = check_cert_expiry_warning(make_cert_with_offset(-60, 10L * 86400L), "agent.crt", &expired);
    REQUIRE(soon.has_value());
    CHECK_FALSE(expired);
    CHECK(soon->find("expires in") != std::string::npos);

    // Expired cert -> error, expired=true.
    const auto past = check_cert_expiry_warning(make_cert_with_offset(-3600, -60), "agent.crt", &expired);
    REQUIRE(past.has_value());
    CHECK(expired);
    CHECK(past->find("has expired") != std::string::npos);
}

TEST_CASE("check_integrity emits manifest_missing tamper when manifest.sha256 is missing or empty (BUG-39)") {
    const fs::path dir = fs::temp_directory_path() / ("xgi-miss-" + random_hex(4));
    fs::create_directories(dir);
    const std::string helper = (dir / "xephyguard-helper.exe").string();
    REQUIRE(write_file_atomic(helper, "helper binary"));

    auto has_manifest_missing = [](const std::vector<json>& t, const std::string& reason) {
        for (const auto& d : t)
            if (d.value("kind", "") == "manifest_missing" && d.value("reason", "") == reason) return true;
        return false;
    };

    SECTION("empty manifest reports manifest_missing with reason=empty") {
        CHECK(has_manifest_missing(tamper_kinds_after_start(dir, helper, "\n   \n"), "empty"));
    }

    SECTION("missing manifest file reports manifest_missing with reason=missing") {
        ServicePlatform plat;
        plat.system = std::make_unique<test::FakeSystem>();
        Config cfg = Config::defaults();
        cfg.data_dir = dir.string();
        cfg.ca_file = (dir / "ca.crt").string();
        cfg.manifest_file = (dir / "does-not-exist.sha256").string();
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
        std::vector<json> tampers;
        for (const auto& e : sink.events)
            if (e.type == ev::tamper) tampers.push_back(e.data);
        CHECK(has_manifest_missing(tampers, "missing"));
    }

    fs::remove_all(dir);
}
