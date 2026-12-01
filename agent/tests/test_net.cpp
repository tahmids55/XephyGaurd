#include <catch2/catch_test_macros.hpp>
#include <openssl/evp.h>
#include <openssl/pem.h>
#include <openssl/ssl.h>
#include <openssl/x509.h>
#include <openssl/x509v3.h>

#include <atomic>
#include <chrono>
#include <filesystem>
#include <fstream>
#include <thread>

#ifdef _WIN32
#include <winsock2.h>
#include <ws2tcpip.h>
#else
#include <arpa/inet.h>
#include <netinet/in.h>
#include <sys/resource.h>
#include <sys/socket.h>
#include <unistd.h>
#endif

#include "fakes.hpp"
#include "xg/agent.hpp"
#include "xg/crypto.hpp"
#include "xg/discovery.hpp"
#include "xg/http.hpp"
#include "xg/pusher.hpp"
#include "xg/util.hpp"
#include "xg/websocket.hpp"

using namespace xg;

TEST_CASE("websocket frame codec") {
    const uint8_t mk[4] = {1, 2, 3, 4};
    for (size_t len : {size_t(5), size_t(200), size_t(70000)}) {
        std::string payload(len, 'x');
        auto f = net::ws_encode_frame(net::WsOpcode::text, payload, true, mk);
        size_t consumed = 0;
        bool err = false;
        auto fr = net::ws_decode_frame(f, &consumed, &err);
        REQUIRE(fr);
        CHECK(consumed == f.size());
        CHECK(fr->payload == payload);
        CHECK(fr->fin);
        // Truncated input asks for more bytes instead of failing.
        CHECK_FALSE(net::ws_decode_frame(f.substr(0, f.size() - 1), &consumed, &err));
        CHECK_FALSE(err);
    }
    // RFC 6455 section 1.3 example
    CHECK(net::ws_accept_key("dGhlIHNhbXBsZSBub25jZQ==") == "s3pPLMBiTxaQ9kYGzzhZRbK+xOo=");
}

TEST_CASE("http response parsing") {
    net::HttpResponse r;
    size_t used = 0;
    std::string raw = "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: 2\r\n\r\n{}EXTRA";
    REQUIRE(net::parse_http_response(raw, r, &used));
    CHECK(r.status == 200);
    CHECK(r.body == "{}");
    CHECK(used == raw.size() - 5);
    std::string chunked = "HTTP/1.1 201 Created\r\nTransfer-Encoding: chunked\r\n\r\n4\r\nWiki\r\n5\r\npedia\r\n0\r\n\r\n";
    REQUIRE(net::parse_http_response(chunked, r, &used));
    CHECK(r.body == "Wikipedia");
    CHECK(r.status == 201);
    CHECK_FALSE(net::parse_http_response("HTTP/1.1 200 OK\r\nContent-Length: 10\r\n\r\nabc", r, &used));
}

TEST_CASE("http parsing rejects hostile responses without throwing or looping") {
    net::HttpResponse r;
    size_t used = 0;
    auto bad = [&](const std::string& raw) {
        bool malformed = false;
        bool ok = true;
        REQUIRE_NOTHROW(ok = net::parse_http_response(raw, r, &used, &malformed));
        CHECK_FALSE(ok);
        CHECK(malformed);
    };
    // Huge hex chunk size that would wrap pos + len + 2 (I-AGENT-4).
    bad("HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\nffffffffffffffff\r\nabc\r\n0\r\n\r\n");
    bad("HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\nfffffffffffffffffff\r\nabc\r\n");
    // Non-numeric lengths (I-AGENT-11: std::stoul used to throw).
    bad("HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\nzz\r\nabc\r\n");
    bad("HTTP/1.1 200 OK\r\nContent-Length: abc\r\n\r\n{}");
    bad("HTTP/1.1 200 OK\r\nContent-Length: -1\r\n\r\n{}");
    bad("HTTP/1.1 200 OK\r\nContent-Length: 99999999999999999999999\r\n\r\n{}");
    bad("HTTP/1.1 200 OK\r\nContent-Length: 999999999999\r\n\r\n{}");
    // Chunk data not followed by CRLF.
    bad("HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\n2\r\nabcd\r\n0\r\n\r\n");
    // Bad status lines.
    bad("HTTP/1.1 abc OK\r\nContent-Length: 0\r\n\r\n");
    bad("garbage line\r\nContent-Length: 0\r\n\r\n");
    // Header block that never ends.
    bad("HTTP/1.1 200 OK\r\nX: " + std::string(net::kMaxHeaderBytes + 10, 'a'));

    // Chunk extensions are accepted; an incomplete chunk asks for more data, not an error.
    bool malformed = true;
    REQUIRE(net::parse_http_response("HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\n3;x=1\r\nabc\r\n0\r\n\r\n", r,
                                     &used, &malformed));
    CHECK(r.body == "abc");
    CHECK_FALSE(net::parse_http_response("HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\n10\r\nabc", r, &used,
                                         &malformed));
    CHECK_FALSE(malformed);
}

TEST_CASE("crypto helpers") {
    CHECK(crypto::sha256_hex("abc") == "ba7816bf8f01cfea414140de5dae2223b00361a396177a9cb410ff61f20015ad");
    CHECK(crypto::base64_decode(crypto::base64_encode("hello world!")).value() == "hello world!");
    CHECK(crypto::base64_decode(crypto::base64_encode("ab")).value() == "ab");
    CHECK(net::pusher_auth_signature("key", "secret", "1234.5678", "private-pc.1") ==
          "key:" + crypto::hmac_sha256_hex("secret", "1234.5678:private-pc.1"));
}

TEST_CASE("signature bundle verification with a CA certificate") {
    // Build a throwaway self-signed CA and sign a bundle, as the CCC does with openssl_sign().
    EVP_PKEY* key = EVP_EC_gen("P-256");
    X509* cert = X509_new();
    X509_set_version(cert, 2);
    ASN1_INTEGER_set(X509_get_serialNumber(cert), 1);
    X509_gmtime_adj(X509_getm_notBefore(cert), 0);
    X509_gmtime_adj(X509_getm_notAfter(cert), 3600);
    X509_set_pubkey(cert, key);
    X509_NAME_add_entry_by_txt(X509_get_subject_name(cert), "CN", MBSTRING_ASC,
                               reinterpret_cast<const unsigned char*>("Test CA"), -1, -1, 0);
    X509_set_issuer_name(cert, X509_get_subject_name(cert));
    X509_sign(cert, key, EVP_sha256());
    BIO* b = BIO_new(BIO_s_mem());
    PEM_write_bio_X509(b, cert);
    char* d = nullptr;
    long n = BIO_get_mem_data(b, &d);
    const std::string pem(d, size_t(n));
    BIO_free(b);

    const std::string bundle = R"({"version":"v1"})";
    EVP_MD_CTX* ctx = EVP_MD_CTX_new();
    EVP_DigestSignInit(ctx, nullptr, EVP_sha256(), nullptr, key);
    size_t siglen = 0;
    EVP_DigestSign(ctx, nullptr, &siglen, reinterpret_cast<const unsigned char*>(bundle.data()), bundle.size());
    std::string sig(siglen, '\0');
    EVP_DigestSign(ctx, reinterpret_cast<unsigned char*>(sig.data()), &siglen,
                   reinterpret_cast<const unsigned char*>(bundle.data()), bundle.size());
    sig.resize(siglen);
    EVP_MD_CTX_free(ctx);

    CHECK(crypto::verify_signature(bundle, crypto::base64_encode(sig), pem));
    CHECK_FALSE(crypto::verify_signature(bundle + " ", crypto::base64_encode(sig), pem));
    CHECK(crypto::cert_fingerprint(pem)->size() == 64);
    CHECK(crypto::cert_seconds_left(pem).value() > 3000);
    X509_free(cert);
    EVP_PKEY_free(key);
}

TEST_CASE("discovery reply parsing") {
    auto r = net::parse_discovery_reply(
        R"({"service":"xephyguard-ccc","host":"192.168.10.2","api_port":8443,"ca_fingerprint":"AB12","lab":"Lab 3"})",
        "10.0.0.1");
    REQUIRE(r);
    CHECK(r->host == "192.168.10.2");
    CHECK(r->ca_fingerprint == "ab12");
    CHECK_FALSE(net::parse_discovery_reply(R"({"service":"other"})", "x"));
    // Wrong types from an unauthenticated LAN reply fall back instead of throwing.
    std::optional<net::DiscoveryResult> w;
    REQUIRE_NOTHROW(w = net::parse_discovery_reply(
                        R"({"service":"xephyguard-ccc","host":5,"api_port":"x","ca_fingerprint":[],"lab":{}})", "10.0.0.9"));
    REQUIRE(w);
    CHECK(w->host == "10.0.0.9");
    CHECK(w->api_port == 8443);
}

TEST_CASE("resolve_host_ips resolves IPv4 and bracketed IPv6 literals") {
    CHECK(net::resolve_host_ips("127.0.0.1") == std::vector<std::string>{"127.0.0.1"});
    CHECK(net::resolve_host_ips("[::1]") == std::vector<std::string>{"::1"});
    CHECK(net::resolve_host_ips("").empty());
}

#ifndef _WIN32
namespace {
// Local TCP server on 127.0.0.1 that runs `serve(fd)` for one connection.
struct OneShotServer {
    int lfd = -1;
    uint16_t port = 0;
    std::thread th;
    template <class F>
    explicit OneShotServer(F serve) {
        lfd = ::socket(AF_INET, SOCK_STREAM, 0);
        sockaddr_in a{};
        a.sin_family = AF_INET;
        a.sin_addr.s_addr = htonl(INADDR_LOOPBACK);
        ::bind(lfd, reinterpret_cast<sockaddr*>(&a), sizeof a);
        ::listen(lfd, 1);
        socklen_t al = sizeof a;
        ::getsockname(lfd, reinterpret_cast<sockaddr*>(&a), &al);
        port = ntohs(a.sin_port);
        th = std::thread([this, serve] {
            int c = ::accept(lfd, nullptr, nullptr);
            if (c < 0) return;
            char b[1024];
            (void)::recv(c, b, sizeof b, 0);
            serve(c);
            ::close(c);
        });
    }
    ~OneShotServer() {
        ::shutdown(lfd, SHUT_RDWR);
        th.join();
        ::close(lfd);
    }
};
}  // namespace

TEST_CASE("plain GET probe has a total deadline and a size cap") {
    SECTION("drip-feeding server is cut off after the total deadline (I-AGENT-12)") {
        std::atomic<bool> done{false};
        OneShotServer srv([&](int c) {
            const char hdr[] = "HTTP/1.1 200 OK\r\nX: ";
            ::send(c, hdr, sizeof hdr - 1, MSG_NOSIGNAL);
            for (int i = 0; i < 60 && !done; ++i) {
                ::send(c, "a", 1, MSG_NOSIGNAL);
                std::this_thread::sleep_for(std::chrono::milliseconds(50));
            }
        });
        const auto t0 = std::chrono::steady_clock::now();
        auto r = net::http_get_plain("127.0.0.1", srv.port, "/v1/models", 400, net::kProbeLimits);
        const auto ms = std::chrono::duration_cast<std::chrono::milliseconds>(std::chrono::steady_clock::now() - t0).count();
        done = true;
        CHECK(r.status == 0);
        CHECK(ms < 1500);
    }
    SECTION("oversized response is refused") {
        OneShotServer srv([](int c) {
            std::string big = "HTTP/1.1 200 OK\r\nContent-Length: 200000\r\n\r\n" + std::string(200000, 'x');
            ::send(c, big.data(), big.size(), MSG_NOSIGNAL);
        });
        auto r = net::http_get_plain("127.0.0.1", srv.port, "/", 400, net::kProbeLimits);
        CHECK(r.status == 0);
        CHECK(r.error == "response too large");
    }
    SECTION("normal small reply still parses") {
        OneShotServer srv([](int c) {
            const char ok[] = "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: 2\r\n\r\n{}";
            ::send(c, ok, sizeof ok - 1, MSG_NOSIGNAL);
        });
        auto r = net::http_get_plain("127.0.0.1", srv.port, "/", 400, net::kProbeLimits);
        CHECK(r.status == 200);
        CHECK(r.body == "{}");
    }
}

namespace {
std::string self_signed_ca_pem() {
    EVP_PKEY* key = EVP_EC_gen("P-256");
    X509* cert = X509_new();
    X509_set_version(cert, 2);
    ASN1_INTEGER_set(X509_get_serialNumber(cert), 1);
    X509_gmtime_adj(X509_getm_notBefore(cert), 0);
    X509_gmtime_adj(X509_getm_notAfter(cert), 3600);
    X509_set_pubkey(cert, key);
    X509_NAME_add_entry_by_txt(X509_get_subject_name(cert), "CN", MBSTRING_ASC,
                               reinterpret_cast<const unsigned char*>("Rogue CA"), -1, -1, 0);
    X509_set_issuer_name(cert, X509_get_subject_name(cert));
    X509_sign(cert, key, EVP_sha256());
    BIO* b = BIO_new(BIO_s_mem());
    PEM_write_bio_X509(b, cert);
    char* d = nullptr;
    long n = BIO_get_mem_data(b, &d);
    std::string pem(d, size_t(n));
    BIO_free(b);
    X509_free(cert);
    EVP_PKEY_free(key);
    return pem;
}
}  // namespace

TEST_CASE("enrollment never trusts a CA fingerprint from discovery (I-AGENT-3)") {
    // A discovery reply only sets the address.
    Config cfg = Config::defaults();
    net::DiscoveryResult d;
    d.host = "10.9.9.9";
    d.api_port = 9443;
    d.ca_fingerprint = "deadbeef";
    apply_discovery(cfg, d);
    CHECK(cfg.ccc_host == "10.9.9.9");
    CHECK(cfg.api_port == 9443);
    CHECK(cfg.ca_fingerprint.empty());

    // Without --ca-fingerprint or --trust-on-first-use, a downloaded CA is refused before anything is trusted.
    const auto dir = std::filesystem::temp_directory_path() / ("xge-" + random_hex(4));
    std::filesystem::create_directories(dir);
    const std::string pem = self_signed_ca_pem();
    OneShotServer srv([&](int c) {
        const std::string r = "HTTP/1.1 200 OK\r\nContent-Length: " + std::to_string(pem.size()) + "\r\n\r\n" + pem;
        ::send(c, r.data(), r.size(), MSG_NOSIGNAL);
    });
    cfg.ccc_host = "127.0.0.1";
    cfg.http_port = srv.port;
    cfg.ca_file = (dir / "ca.crt").string();
    cfg.data_dir = dir.string();
    test::FakeSystem sys;
    EnrollOptions o;
    o.key = "XG-TEST";
    o.wait = false;
    CHECK(enroll(cfg, (dir / "agent.toml").string(), o, sys) == 5);
    CHECK_FALSE(std::filesystem::exists(cfg.ca_file));
    std::filesystem::remove_all(dir);
}

TEST_CASE("WebSocketClient supports plain TCP binary duplex frames and extra headers") {
    int lfd = ::socket(AF_INET, SOCK_STREAM, 0);
    REQUIRE(lfd >= 0);
    int yes = 1;
    ::setsockopt(lfd, SOL_SOCKET, SO_REUSEADDR, &yes, sizeof yes);
    sockaddr_in addr{};
    addr.sin_family = AF_INET;
    addr.sin_addr.s_addr = htonl(INADDR_LOOPBACK);
    addr.sin_port = 0;
    REQUIRE(::bind(lfd, reinterpret_cast<sockaddr*>(&addr), sizeof addr) == 0);
    REQUIRE(::listen(lfd, 1) == 0);
    socklen_t alen = sizeof addr;
    REQUIRE(::getsockname(lfd, reinterpret_cast<sockaddr*>(&addr), &alen) == 0);
    const uint16_t port = ntohs(addr.sin_port);

    std::string seen_hdr;
    std::string seen_bin;
    std::thread srv([&]() {
        int cfd = ::accept(lfd, nullptr, nullptr);
        if (cfd < 0) return;
        std::string req;
        char buf[2048];
        while (req.find("\r\n\r\n") == std::string::npos) {
            ssize_t n = ::recv(cfd, buf, sizeof buf, 0);
            if (n <= 0) { ::close(cfd); return; }
            req.append(buf, size_t(n));
        }
        seen_hdr = req;
        auto pos = req.find("Sec-WebSocket-Key:");
        auto eol = req.find("\r\n", pos);
        std::string key = req.substr(pos + 18, eol - (pos + 18));
        while (!key.empty() && key.front() == ' ') key.erase(key.begin());
        std::string resp = "HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Accept: " +
                           net::ws_accept_key(key) + "\r\n\r\n";
        ::send(cfd, resp.data(), resp.size(), 0);

        const uint8_t nomask[4] = {0, 0, 0, 0};
        auto out_frame = net::ws_encode_frame(net::WsOpcode::binary, std::string("\x47\x58\x01\x04", 4), false, nomask);
        ::send(cfd, out_frame.data(), out_frame.size(), 0);

        std::string in_buf;
        for (int i = 0; i < 20; ++i) {
            ssize_t n = ::recv(cfd, buf, sizeof buf, 0);
            if (n <= 0) break;
            in_buf.append(buf, size_t(n));
            size_t consumed = 0;
            bool perr = false;
            if (auto fr = net::ws_decode_frame(in_buf, &consumed, &perr)) {
                if (fr->opcode == net::WsOpcode::binary) {
                    seen_bin = fr->payload;
                    break;
                }
                in_buf.erase(0, consumed);
            }
        }
        ::close(cfd);
    });

    net::WebSocketClient ws;
    net::TlsOptions opts;
    opts.timeout_ms = 2000;
    std::string err;
    REQUIRE(ws.connect("127.0.0.1", port, "/agent?stream_id=7", opts, &err,
                       {{"X-Agent-Token", "tok-xyz"}}, false));
    auto rx = ws.receive(1000);
    REQUIRE(rx.has_value());
    CHECK(*rx == std::string("\x47\x58\x01\x04", 4));
    const std::string payload = std::string("\x01\x02\x03\x04", 4);
    REQUIRE(ws.send_binary(payload.data(), payload.size()));
    ws.close();
    srv.join();
    ::close(lfd);

    CHECK(seen_hdr.find("X-Agent-Token: tok-xyz\r\n") != std::string::npos);
    CHECK(seen_bin == payload);
}
TEST_CASE("an interruptible WebSocket receive blocks without polling and interrupt() ends it") {
    int lfd = ::socket(AF_INET, SOCK_STREAM, 0);
    REQUIRE(lfd >= 0);
    sockaddr_in addr{};
    addr.sin_family = AF_INET;
    addr.sin_addr.s_addr = htonl(INADDR_LOOPBACK);
    REQUIRE(::bind(lfd, reinterpret_cast<sockaddr*>(&addr), sizeof addr) == 0);
    REQUIRE(::listen(lfd, 1) == 0);
    socklen_t alen = sizeof addr;
    REQUIRE(::getsockname(lfd, reinterpret_cast<sockaddr*>(&addr), &alen) == 0);
    const uint16_t port = ntohs(addr.sin_port);

    std::thread srv([&]() {  // completes the handshake, then stays silent until the client goes away
        int cfd = ::accept(lfd, nullptr, nullptr);
        if (cfd < 0) return;
        std::string req;
        char buf[2048];
        while (req.find("\r\n\r\n") == std::string::npos) {
            ssize_t n = ::recv(cfd, buf, sizeof buf, 0);
            if (n <= 0) { ::close(cfd); return; }
            req.append(buf, size_t(n));
        }
        auto pos = req.find("Sec-WebSocket-Key:");
        auto eol = req.find("\r\n", pos);
        std::string key = req.substr(pos + 18, eol - (pos + 18));
        while (!key.empty() && key.front() == ' ') key.erase(key.begin());
        std::string resp = "HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Accept: " +
                           net::ws_accept_key(key) + "\r\n\r\n";
        ::send(cfd, resp.data(), resp.size(), 0);
        while (::recv(cfd, buf, sizeof buf, 0) > 0) {}
        ::close(cfd);
    });

    net::WebSocketClient ws;
    net::TlsOptions opts;
    opts.timeout_ms = 2000;
    std::string err;
    REQUIRE(ws.connect("127.0.0.1", port, "/x", opts, &err, {}, false));

    long wakeups = -1;
    std::optional<std::string> rx;
    std::chrono::milliseconds took{0};
    std::thread rcv([&]() {
        rusage a{}, b{};
        getrusage(RUSAGE_THREAD, &a);
        const auto t0 = std::chrono::steady_clock::now();
        rx = ws.receive(10000, true);
        took = std::chrono::duration_cast<std::chrono::milliseconds>(std::chrono::steady_clock::now() - t0);
        getrusage(RUSAGE_THREAD, &b);
        wakeups = b.ru_nvcsw - a.ru_nvcsw;
    });
    std::this_thread::sleep_for(std::chrono::milliseconds(500));
    ws.interrupt();
    rcv.join();
    ws.close();
    srv.join();
    ::close(lfd);

    CHECK_FALSE(rx.has_value());
    CHECK(took.count() >= 400);   // it waited for the interrupt, it did not time out or spin out early
    CHECK(took.count() < 2000);   // and the interrupt ended it at once
    CHECK(wakeups <= 3);          // one blocking poll; 50 ms slices would show about 10 here
    CHECK_FALSE(ws.open());
}

#endif

namespace {

struct LocalTlsServerCtx {
    std::filesystem::path dir;
    std::string ca_path;
    SSL_CTX* ctx = nullptr;

    LocalTlsServerCtx() {
        net::net_init();
        dir = std::filesystem::temp_directory_path() /
              ("xg-tls-test-" + crypto::sha256_hex(crypto::random_bytes(8)).substr(0, 12));
        std::filesystem::create_directories(dir);
        ca_path = (dir / "ca.crt").string();

        EVP_PKEY* key = EVP_EC_gen("P-256");
        X509* cert = X509_new();
        X509_set_version(cert, 2);
        ASN1_INTEGER_set(X509_get_serialNumber(cert), 1);
        X509_gmtime_adj(X509_getm_notBefore(cert), -60);
        X509_gmtime_adj(X509_getm_notAfter(cert), 3600);
        X509_set_pubkey(cert, key);
        X509_NAME_add_entry_by_txt(X509_get_subject_name(cert), "CN", MBSTRING_ASC,
                                   reinterpret_cast<const unsigned char*>("127.0.0.1"), -1, -1, 0);
        X509_set_issuer_name(cert, X509_get_subject_name(cert));
        X509V3_CTX v3{};
        X509V3_set_ctx_nodb(&v3);
        X509V3_set_ctx(&v3, cert, cert, nullptr, nullptr, 0);
        auto add_ext = [&](int nid, const char* val) {
            if (X509_EXTENSION* ex = X509V3_EXT_conf_nid(nullptr, &v3, nid, val)) {
                X509_add_ext(cert, ex, -1);
                X509_EXTENSION_free(ex);
            }
        };
        add_ext(NID_basic_constraints, "critical,CA:TRUE");
        add_ext(NID_subject_alt_name, "IP:127.0.0.1");
        X509_sign(cert, key, EVP_sha256());

        BIO* bio = BIO_new(BIO_s_mem());
        PEM_write_bio_X509(bio, cert);
        char* d = nullptr;
        long n = BIO_get_mem_data(bio, &d);
        std::ofstream(ca_path, std::ios::binary).write(d, n);
        BIO_free(bio);

        ctx = SSL_CTX_new(TLS_server_method());
        SSL_CTX_set_min_proto_version(ctx, TLS1_3_VERSION);
        SSL_CTX_set_num_tickets(ctx, 2);
        SSL_CTX_use_certificate(ctx, cert);
        SSL_CTX_use_PrivateKey(ctx, key);
        X509_free(cert);
        EVP_PKEY_free(key);
    }

    ~LocalTlsServerCtx() {
        if (ctx) SSL_CTX_free(ctx);
        std::error_code ec;
        std::filesystem::remove_all(dir, ec);
    }
};

long long bind_loopback_listener(uint16_t* port_out) {
    net::net_init();
#ifdef _WIN32
    SOCKET lfd = ::socket(AF_INET, SOCK_STREAM, 0);
    if (lfd == INVALID_SOCKET) return -1;
#else
    int lfd = ::socket(AF_INET, SOCK_STREAM, 0);
    if (lfd < 0) return -1;
#endif
    sockaddr_in a{};
    a.sin_family = AF_INET;
    a.sin_addr.s_addr = htonl(INADDR_LOOPBACK);
    a.sin_port = 0;
    if (::bind(lfd, reinterpret_cast<sockaddr*>(&a), sizeof a) != 0 || ::listen(lfd, 4) != 0) {
        net::socket_close(static_cast<long long>(lfd));
        return -1;
    }
    socklen_t al = sizeof a;
    if (::getsockname(lfd, reinterpret_cast<sockaddr*>(&a), &al) != 0) {
        net::socket_close(static_cast<long long>(lfd));
        return -1;
    }
    *port_out = ntohs(a.sin_port);
    return static_cast<long long>(lfd);
}

bool complete_ws_handshake_ssl(SSL* ssl) {
    std::string req;
    char buf[2048];
    while (req.find("\r\n\r\n") == std::string::npos) {
        int n = SSL_read(ssl, buf, sizeof buf);
        if (n <= 0) return false;
        req.append(buf, size_t(n));
    }
    auto pos = req.find("Sec-WebSocket-Key:");
    if (pos == std::string::npos) return false;
    auto eol = req.find("\r\n", pos);
    std::string key = req.substr(pos + 18, eol - (pos + 18));
    while (!key.empty() && key.front() == ' ') key.erase(key.begin());
    std::string resp =
        "HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Accept: " +
        net::ws_accept_key(key) + "\r\n\r\n";
    return SSL_write(ssl, resp.data(), int(resp.size())) == int(resp.size());
}

}  // namespace

TEST_CASE("TlsConnection::read_some returns -2 on read timeout and non-blocking WANT_READ (BUG-11)") {
    LocalTlsServerCtx tls;
    uint16_t port = 0;
    long long lfd = bind_loopback_listener(&port);
    REQUIRE(lfd >= 0);

    std::atomic<bool> send_now{false};
    std::atomic<bool> done{false};
    std::thread srv([&] {
        auto cfd = ::accept(static_cast<decltype(::socket(0, 0, 0))>(lfd), nullptr, nullptr);
        if (static_cast<long long>(cfd) < 0) return;
        SSL* ssl = SSL_new(tls.ctx);
        SSL_set_fd(ssl, int(cfd));
        if (SSL_accept(ssl) == 1) {
            while (!send_now.load() && !done.load())
                std::this_thread::sleep_for(std::chrono::milliseconds(10));
            if (send_now.load()) SSL_write(ssl, "pong", 4);
            while (!done.load()) std::this_thread::sleep_for(std::chrono::milliseconds(10));
        }
        SSL_shutdown(ssl);
        SSL_free(ssl);
        net::socket_close(static_cast<long long>(cfd));
    });

    net::TlsConnection conn;
    net::TlsOptions opts;
    opts.ca_file = tls.ca_path;
    opts.timeout_ms = 2000;
    std::string err;
    REQUIRE(conn.connect("127.0.0.1", port, opts, &err));

    // Blocking read timeout returns -2 (not fatal -1).
    conn.set_read_timeout(80);
    char buf[32]{};
    CHECK(conn.read_some(buf, sizeof buf) == -2);

    // Non-blocking read returns -2 immediately, then delivers server payload once sent.
    REQUIRE(conn.set_nonblocking(true));
    const int64_t t0 = steady_ms();
    CHECK(conn.read_some(buf, sizeof buf) == -2);
    CHECK(steady_ms() - t0 < 200);

    send_now.store(true);
    REQUIRE(conn.wait_readable(1000));
    long n = -2;
    for (int i = 0; i < 20 && n == -2; ++i) {
        if (!conn.wait_readable(100)) continue;
        n = conn.read_some(buf, sizeof buf);
    }
    REQUIRE(n == 4);
    CHECK(std::string(buf, size_t(n)) == "pong");

    done.store(true);
    conn.close();
    srv.join();
    net::socket_close(lfd);
}

TEST_CASE("TLS 1.3 NewSessionTicket and KeyUpdate do not drop or stall idle WebSocketClient (BUG-11)") {
    LocalTlsServerCtx tls;
    uint16_t port = 0;
    long long lfd = bind_loopback_listener(&port);
    REQUIRE(lfd >= 0);

    std::atomic<bool> send_frame_now{false};
    std::atomic<bool> done{false};
    std::string server_received;
    std::thread srv([&] {
        auto cfd = ::accept(static_cast<decltype(::socket(0, 0, 0))>(lfd), nullptr, nullptr);
        if (static_cast<long long>(cfd) < 0) return;
        SSL* ssl = SSL_new(tls.ctx);
        SSL_set_fd(ssl, int(cfd));
        if (SSL_accept(ssl) == 1 && complete_ws_handshake_ssl(ssl)) {
            // Trigger TLS 1.3 KeyUpdate (non-application record, like NewSessionTicket) while link is idle.
            std::this_thread::sleep_for(std::chrono::milliseconds(30));
            SSL_key_update(ssl, SSL_KEY_UPDATE_REQUESTED);
            SSL_do_handshake(ssl);

            // Wait for client's concurrent binary frame while client receive() is active.
            std::string in_buf;
            char b[1024];
            for (int i = 0; i < 40; ++i) {
                int n = SSL_read(ssl, b, sizeof b);
                if (n <= 0) break;
                in_buf.append(b, size_t(n));
                size_t used = 0;
                bool perr = false;
                if (auto fr = net::ws_decode_frame(in_buf, &used, &perr)) {
                    if (fr->opcode == net::WsOpcode::binary) {
                        server_received = fr->payload;
                        break;
                    }
                    in_buf.erase(0, used);
                }
            }

            while (!send_frame_now.load() && !done.load())
                std::this_thread::sleep_for(std::chrono::milliseconds(10));
            if (send_frame_now.load()) {
                const uint8_t nomask[4] = {0, 0, 0, 0};
                auto f = net::ws_encode_frame(net::WsOpcode::binary, "after-keyupdate", false, nomask);
                SSL_write(ssl, f.data(), int(f.size()));
            }
            while (!done.load()) std::this_thread::sleep_for(std::chrono::milliseconds(10));
        }
        SSL_shutdown(ssl);
        SSL_free(ssl);
        net::socket_close(static_cast<long long>(cfd));
    });

    net::WebSocketClient ws;
    net::TlsOptions opts;
    opts.ca_file = tls.ca_path;
    opts.timeout_ms = 5000;
    std::string err;
    REQUIRE(ws.connect("127.0.0.1", port, "/screen-gw/agent", opts, &err, {}, true));

    // Concurrent send_binary must not stall behind an idle receive() processing TLS 1.3 post-handshake records.
    int64_t send_ms = -1;
    bool sent = false;
    std::thread sender([&] {
        std::this_thread::sleep_for(std::chrono::milliseconds(60));
        const int64_t t0 = steady_ms();
        sent = ws.send_binary("client-frame");
        send_ms = steady_ms() - t0;
    });

    auto idle = ws.receive(250, true);
    sender.join();
    CHECK_FALSE(idle.has_value());
    CHECK(ws.open());
    CHECK(sent);
    CHECK(send_ms >= 0);
    CHECK(send_ms < 1000);

    send_frame_now.store(true);
    auto rx = ws.receive(1500, true);
    REQUIRE(rx.has_value());
    CHECK(*rx == "after-keyupdate");
    CHECK(server_received == "client-frame");

    done.store(true);
    ws.close();
    srv.join();
    net::socket_close(lfd);
}

TEST_CASE("WebSocketClient::raw_wait_readable synchronizes safely with concurrent close and interrupt (BUG-24.6)") {
    LocalTlsServerCtx tls;
    std::atomic<bool> churn_stop{false};
    std::thread churner([&] {
        while (!churn_stop.load()) {
            auto s = ::socket(AF_INET, SOCK_STREAM, 0);
            if (static_cast<long long>(s) >= 0) net::socket_close(static_cast<long long>(s));
        }
    });

    for (int round = 0; round < 6; ++round) {
        const bool use_tls = (round % 2 == 0);
        const bool use_interrupt = (round % 3 == 0);
        uint16_t port = 0;
        long long lfd = bind_loopback_listener(&port);
        REQUIRE(lfd >= 0);

        std::atomic<bool> srv_done{false};
        std::thread srv([&] {
            auto cfd = ::accept(static_cast<decltype(::socket(0, 0, 0))>(lfd), nullptr, nullptr);
            if (static_cast<long long>(cfd) < 0) return;
            if (use_tls) {
                SSL* ssl = SSL_new(tls.ctx);
                SSL_set_fd(ssl, int(cfd));
                if (SSL_accept(ssl) == 1 && complete_ws_handshake_ssl(ssl)) {
                    while (!srv_done.load()) std::this_thread::sleep_for(std::chrono::milliseconds(5));
                }
                SSL_free(ssl);
            } else {
                std::string req;
                char buf[2048];
                while (req.find("\r\n\r\n") == std::string::npos) {
                    int n = ::recv(cfd, buf, sizeof buf, 0);
                    if (n <= 0) break;
                    req.append(buf, size_t(n));
                }
                auto pos = req.find("Sec-WebSocket-Key:");
                if (pos != std::string::npos) {
                    auto eol = req.find("\r\n", pos);
                    std::string key = req.substr(pos + 18, eol - (pos + 18));
                    while (!key.empty() && key.front() == ' ') key.erase(key.begin());
                    std::string resp =
                        "HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n"
                        "Sec-WebSocket-Accept: " +
                        net::ws_accept_key(key) + "\r\n\r\n";
                    ::send(cfd, resp.data(), int(resp.size()), 0);
                    while (!srv_done.load()) std::this_thread::sleep_for(std::chrono::milliseconds(5));
                }
            }
            net::socket_close(static_cast<long long>(cfd));
        });

        net::WebSocketClient ws;
        net::TlsOptions opts;
        opts.ca_file = tls.ca_path;
        opts.timeout_ms = 2000;
        std::string err;
        REQUIRE(ws.connect("127.0.0.1", port, "/x", opts, &err, {}, use_tls));

        std::optional<std::string> rx;
        int64_t rcv_ms = -1;
        std::thread rcv([&] {
            const int64_t t0 = steady_ms();
            rx = ws.receive(5000, true);
            rcv_ms = steady_ms() - t0;
        });

        std::this_thread::sleep_for(std::chrono::milliseconds(20));
        if (use_interrupt) ws.interrupt();
        ws.close();
        rcv.join();

        CHECK_FALSE(rx.has_value());
        CHECK_FALSE(ws.open());
        CHECK(rcv_ms >= 0);
        CHECK(rcv_ms < 1000);

        srv_done.store(true);
        srv.join();
        net::socket_close(lfd);
    }

    churn_stop.store(true);
    churner.join();
}

TEST_CASE("format_host_header brackets bare IPv6 literals and CSR handles UTF-8 hostnames (BUG-43)") {
    CHECK(net::format_host_header("ccc.lab.local", 8443) == "ccc.lab.local:8443");
    CHECK(net::format_host_header("192.168.10.2", 8443) == "192.168.10.2:8443");
    CHECK(net::format_host_header("2001:db8::10", 8443) == "[2001:db8::10]:8443");
    CHECK(net::format_host_header("::1", 80) == "[::1]:80");
    CHECK(net::format_host_header("[2001:db8::10]", 8443) == "[2001:db8::10]:8443");
    CHECK(net::format_host_header("2001:db8::10", 0) == "[2001:db8::10]");

    std::string key_pem, err;
    const auto csr = crypto::generate_key_and_csr_pem("Lab-PC-\xC3\x9Cmlaut-\xCE\xB1", &key_pem, &err);
    CHECK(err.empty());
    REQUIRE(csr.has_value());
    CHECK(csr->find("BEGIN CERTIFICATE REQUEST") != std::string::npos);
    CHECK(key_pem.find("BEGIN PRIVATE KEY") != std::string::npos);
}

TEST_CASE("HttpsClient::download_to_file streams Content-Length, chunked, and enforces caps (BUG-08.1)") {
    LocalTlsServerCtx tls;

    auto run_one = [&](const std::string& raw_response, size_t max_bytes, const std::string& filename) {
        uint16_t port = 0;
        long long lfd = bind_loopback_listener(&port);
        REQUIRE(lfd >= 0);

        std::string req_seen;
        std::thread srv([&] {
            auto cfd = ::accept(static_cast<decltype(::socket(0, 0, 0))>(lfd), nullptr, nullptr);
            if (static_cast<long long>(cfd) < 0) return;
            SSL* ssl = SSL_new(tls.ctx);
            SSL_set_fd(ssl, int(cfd));
            if (SSL_accept(ssl) == 1) {
                char b[2048];
                while (req_seen.find("\r\n\r\n") == std::string::npos) {
                    int n = SSL_read(ssl, b, sizeof b);
                    if (n <= 0) break;
                    req_seen.append(b, size_t(n));
                }
                size_t sent = 0;
                while (sent < raw_response.size()) {
                    const int chunk = int(std::min<size_t>(4096, raw_response.size() - sent));
                    int w = SSL_write(ssl, raw_response.data() + sent, chunk);
                    if (w <= 0) break;
                    sent += size_t(w);
                }
            }
            SSL_shutdown(ssl);
            SSL_free(ssl);
            net::socket_close(static_cast<long long>(cfd));
        });

        net::TlsOptions opts;
        opts.ca_file = tls.ca_path;
        opts.timeout_ms = 5000;
        net::HttpsClient client("127.0.0.1", port, opts);
        client.set_bearer("secret-tok");
        const std::string dest = (tls.dir / filename).string();
        auto res = client.download_to_file("/api/agent/v1/releases/" + filename, dest, max_bytes);
        srv.join();
        net::socket_close(lfd);
        return std::tuple{res, dest, req_seen};
    };

    SECTION("Content-Length streams exact payload and computes SHA-256") {
        std::string payload(50000, '\0');
        for (size_t i = 0; i < payload.size(); ++i) payload[i] = char((i * 31) & 0xff);
        const std::string resp = "HTTP/1.1 200 OK\r\nContent-Type: application/octet-stream\r\nContent-Length: " +
                                 std::to_string(payload.size()) + "\r\n\r\n" + payload;
        auto [res, dest, req_seen] = run_one(resp, 1024 * 1024, "XephyGuard-Setup-0.2.0.exe");
        REQUIRE(res.ok());
        CHECK(res.status == 200);
        CHECK(res.bytes == payload.size());
        CHECK(res.sha256 == crypto::sha256_hex(payload));
        CHECK(req_seen.find("Authorization: Bearer secret-tok\r\n") != std::string::npos);
        CHECK(crypto::sha256_file_hex(dest).value_or("") == res.sha256);
    }

    SECTION("chunked transfer-encoding streams and hashes correctly") {
        const std::string resp =
            "HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\n"
            "5\r\nHello\r\n7;ext=1\r\n, world\r\n0\r\n\r\n";
        auto [res, dest, _] = run_one(resp, 1024, "chunked.bin");
        REQUIRE(res.ok());
        CHECK(res.bytes == 12);
        CHECK(res.sha256 == crypto::sha256_hex("Hello, world"));
        CHECK(read_file(dest) == "Hello, world");
    }

    SECTION("oversized body is refused and partial file is removed") {
        const std::string payload(2048, 'Z');
        const std::string resp = "HTTP/1.1 200 OK\r\nContent-Length: 2048\r\n\r\n" + payload;
        auto [res, dest, _] = run_one(resp, 1024, "too-big.bin");
        CHECK_FALSE(res.ok());
        CHECK(res.error == "response too large");
        CHECK_FALSE(std::filesystem::exists(dest));
    }

    SECTION("non-200 status fails cleanly without creating destination file") {
        const std::string resp = "HTTP/1.1 404 Not Found\r\nContent-Length: 9\r\n\r\nnot found";
        auto [res, dest, _] = run_one(resp, 1024, "missing.bin");
        CHECK_FALSE(res.ok());
        CHECK(res.status == 404);
        CHECK_FALSE(std::filesystem::exists(dest));
    }
}
