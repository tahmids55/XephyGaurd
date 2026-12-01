#include "xg/http.hpp"

#include <charconv>
#include <cstring>
#include <filesystem>
#include <fstream>
#include <sstream>
#include <string_view>

#include "xg/crypto.hpp"
#include "xg/util.hpp"

#include <algorithm>
#include <cerrno>
#include <chrono>

#ifdef _WIN32
#include <winsock2.h>
#else
#include <poll.h>
#include <unistd.h>
#endif

namespace xg::net {

namespace {
// Parses an unsigned number in `s` (no sign, no spaces, base 10 or 16). Fails on empty, junk or overflow.
bool parse_size(std::string_view s, int base, size_t& out) {
    if (s.empty()) return false;
    const char* end = s.data() + s.size();
    auto [p, ec] = std::from_chars(s.data(), end, out, base);
    return ec == std::errc{} && p == end;
}
}  // namespace

bool parse_http_response(const std::string& raw, HttpResponse& out, size_t* consumed, bool* malformed) {
    bool bad_dummy = false;
    bool& bad = malformed ? *malformed : bad_dummy;
    bad = false;
    auto fail = [&] {
        bad = true;
        return false;
    };
    const size_t hdr_end = raw.find("\r\n\r\n");
    if (hdr_end == std::string::npos) return raw.size() > kMaxHeaderBytes ? fail() : false;
    if (hdr_end > kMaxHeaderBytes) return fail();
    std::istringstream hs(raw.substr(0, hdr_end));
    std::string line;
    std::getline(hs, line);
    if (!line.empty() && line.back() == '\r') line.pop_back();
    // HTTP/1.1 200 OK
    auto sp = line.find(' ');
    if (sp == std::string::npos || !line.starts_with("HTTP/")) return fail();
    size_t status = 0;
    if (!parse_size(std::string_view(line).substr(sp + 1, 3), 10, status) || status < 100 || status > 999) return fail();
    out.status = int(status);
    out.headers.clear();
    while (std::getline(hs, line)) {
        if (!line.empty() && line.back() == '\r') line.pop_back();
        auto c = line.find(':');
        if (c == std::string::npos) continue;
        out.headers[to_lower(trim(line.substr(0, c)))] = trim(line.substr(c + 1));
    }
    size_t pos = hdr_end + 4;
    auto te = out.headers.find("transfer-encoding");
    if (te != out.headers.end() && icontains(te->second, "chunked")) {
        std::string body;
        while (true) {
            size_t le = raw.find("\r\n", pos);
            if (le == std::string::npos) return (raw.size() - pos > 64) ? fail() : false;
            std::string_view size_line(raw.data() + pos, le - pos);
            if (auto semi = size_line.find(';'); semi != std::string_view::npos) size_line = size_line.substr(0, semi);
            while (!size_line.empty() && (size_line.back() == ' ' || size_line.back() == '\t')) size_line.remove_suffix(1);
            size_t len = 0;
            if (size_line.size() > 16 || !parse_size(size_line, 16, len) || len > kMaxBodyBytes) return fail();
            pos = le + 2;
            if (len == 0) {
                // Skip optional trailers up to the final CRLF.
                size_t end = raw.find("\r\n", pos);
                if (end == std::string::npos) return false;
                while (end != pos) {
                    pos = end + 2;
                    end = raw.find("\r\n", pos);
                    if (end == std::string::npos) return false;
                }
                pos += 2;
                break;
            }
            // Overflow-safe: compare against what is left instead of computing pos + len + 2.
            const size_t left = raw.size() - pos;
            if (left < 2 || len > left - 2) return false;
            if (raw.compare(pos + len, 2, "\r\n") != 0) return fail();
            if (body.size() + len > kMaxBodyBytes) return fail();
            body.append(raw, pos, len);
            pos += len + 2;
        }
        out.body = std::move(body);
    } else if (auto cl = out.headers.find("content-length"); cl != out.headers.end()) {
        size_t len = 0;
        if (!parse_size(cl->second, 10, len) || len > kMaxBodyBytes) return fail();
        if (raw.size() - pos < len) return false;
        out.body = raw.substr(pos, len);
        pos += len;
    } else if (out.status == 204 || out.status == 304 || (out.status >= 100 && out.status < 200)) {
        out.body.clear();
    } else {
        return false;  // read until close; caller handles
    }
    if (consumed) *consumed = pos;
    return true;
}

HttpsClient::HttpsClient(std::string host, uint16_t port, TlsOptions opts)
    : host_(std::move(host)), port_(port), opts_(std::move(opts)) {}
HttpsClient::~HttpsClient() = default;

void HttpsClient::reset() { conn_.reset(); }

HttpResponse HttpsClient::request(const std::string& method, const std::string& path, const std::string& body,
                                  const std::map<std::string, std::string>& headers) {
    // Retry once on a stale keep-alive connection.
    const bool reused = conn_ && conn_->is_open();
    HttpResponse r = do_request(method, path, body, headers);
    if (r.status == 0 && reused) {
        conn_.reset();
        r = do_request(method, path, body, headers);
    }
    return r;
}

std::string format_host_header(const std::string& host, uint16_t port) {
    const bool bare_ipv6 = host.find(':') != std::string::npos && (host.empty() || host.front() != '[');
    std::string out = bare_ipv6 ? ("[" + host + "]") : host;
    if (port != 0) out += ":" + std::to_string(port);
    return out;
}

HttpResponse HttpsClient::do_request(const std::string& method, const std::string& path, const std::string& body,
                                     const std::map<std::string, std::string>& headers) {
    HttpResponse resp;
    if (!conn_ || !conn_->is_open()) {
        conn_ = std::make_unique<TlsConnection>();
        if (!conn_->connect(host_, port_, opts_, &resp.error)) {
            conn_.reset();
            return resp;
        }
    }
    std::ostringstream req;
    req << method << ' ' << path << " HTTP/1.1\r\n"
        << "Host: " << format_host_header(host_, port_) << "\r\n"
        << "User-Agent: xephyguard-agent/" << XG_VERSION << "\r\n"
        << "Accept: application/json\r\n"
        << "Connection: keep-alive\r\n";
    if (!bearer_.empty()) req << "Authorization: Bearer " << bearer_ << "\r\n";
    for (const auto& [k, v] : headers) req << k << ": " << v << "\r\n";
    if (!body.empty() || method == "POST" || method == "PUT") {
        if (!headers.contains("Content-Type")) req << "Content-Type: application/json\r\n";
        req << "Content-Length: " << body.size() << "\r\n";
    }
    req << "\r\n" << body;
    const std::string s = req.str();
    if (!conn_->write_all(s.data(), s.size())) {
        resp.error = "write failed";
        conn_.reset();
        return resp;
    }
    std::string raw;
    char buf[16384];
    size_t consumed = 0;
    while (true) {
        bool malformed = false;
        if (parse_http_response(raw, resp, &consumed, &malformed)) break;
        if (malformed) {
            resp = HttpResponse{};
            resp.error = "malformed response";
            conn_.reset();
            return resp;
        }
        long n = conn_->read_some(buf, sizeof buf);
        if (n <= 0) {
            // Connection closed: accept "read until close" bodies.
            size_t he = raw.find("\r\n\r\n");
            if (n == 0 && he != std::string::npos) {
                HttpResponse tmp;
                std::string patched = raw;
                // Parse headers via a synthetic content-length.
                size_t blen = raw.size() - (he + 4);
                patched.insert(he, "\r\nContent-Length: " + std::to_string(blen));
                if (parse_http_response(patched, tmp, nullptr)) { resp = tmp; conn_.reset(); return resp; }
            }
            resp = HttpResponse{};
            resp.error = n == 0 ? "connection closed" : "read failed/timeout";
            conn_.reset();
            return resp;
        }
        raw.append(buf, size_t(n));
        if (raw.size() > 32 * 1024 * 1024) { resp = HttpResponse{}; resp.error = "response too large"; conn_.reset(); return resp; }
    }
    if (auto c = resp.headers.find("connection"); c != resp.headers.end() && icontains(c->second, "close")) conn_.reset();
    return resp;
}

DownloadResult HttpsClient::download_to_file(const std::string& path, const std::string& dest_path, size_t max_bytes,
                                             const std::atomic<bool>* stop) {
    DownloadResult res;
    TlsConnection conn;
    if (!conn.connect(host_, port_, opts_, &res.error)) return res;

    std::ostringstream req;
    req << "GET " << path << " HTTP/1.1\r\n"
        << "Host: " << format_host_header(host_, port_) << "\r\n"
        << "User-Agent: xephyguard-agent/" << XG_VERSION << "\r\n"
        << "Accept: application/octet-stream\r\n"
        << "Connection: close\r\n";
    if (!bearer_.empty()) req << "Authorization: Bearer " << bearer_ << "\r\n";
    req << "\r\n";
    const std::string req_str = req.str();
    if (!conn.write_all(req_str.data(), req_str.size())) {
        res.error = "write failed";
        return res;
    }

    // 1. Read HTTP response headers (bounded by kMaxHeaderBytes).
    std::string buf;
    char io_buf[16384];
    size_t hdr_end = std::string::npos;
    while ((hdr_end = buf.find("\r\n\r\n")) == std::string::npos) {
        if (stop && stop->load()) {
            res.error = "cancelled";
            return res;
        }
        if (buf.size() > kMaxHeaderBytes) {
            res.error = "headers too large";
            return res;
        }
        long n = conn.read_some(io_buf, sizeof io_buf);
        if (n <= 0) {
            res.error = n == 0 ? "connection closed before headers" : "read failed/timeout";
            return res;
        }
        buf.append(io_buf, size_t(n));
    }
    if (hdr_end > kMaxHeaderBytes) {
        res.error = "headers too large";
        return res;
    }

    // 2. Parse status line + response headers.
    std::istringstream hs(buf.substr(0, hdr_end));
    std::string line;
    std::getline(hs, line);
    if (!line.empty() && line.back() == '\r') line.pop_back();
    const size_t sp = line.find(' ');
    size_t status = 0;
    if (sp == std::string::npos || !line.starts_with("HTTP/") ||
        !parse_size(std::string_view(line).substr(sp + 1, 3), 10, status) || status < 100 || status > 999) {
        res.error = "malformed status line";
        return res;
    }
    res.status = int(status);
    std::map<std::string, std::string> headers;
    while (std::getline(hs, line)) {
        if (!line.empty() && line.back() == '\r') line.pop_back();
        const size_t c = line.find(':');
        if (c == std::string::npos) continue;
        headers[to_lower(trim(line.substr(0, c)))] = trim(line.substr(c + 1));
    }
    if (res.status < 200 || res.status >= 300) {
        res.error = "http " + std::to_string(res.status);
        return res;
    }

    const bool chunked = headers.contains("transfer-encoding") && icontains(headers["transfer-encoding"], "chunked");
    bool has_cl = false;
    size_t content_length = 0;
    if (!chunked && headers.contains("content-length")) {
        if (!parse_size(headers["content-length"], 10, content_length)) {
            res.error = "invalid content-length";
            return res;
        }
        if (content_length > max_bytes) {
            res.error = "response too large";
            return res;
        }
        has_cl = true;
    }

    // 3. Stream body directly to disk while computing SHA-256.
    std::ofstream out(dest_path, std::ios::binary | std::ios::trunc);
    if (!out) {
        res.error = "cannot open destination file";
        return res;
    }

    auto cleanup_fail = [&](std::string msg) {
        out.close();
        std::error_code ec;
        std::filesystem::remove(dest_path, ec);
        res.error = std::move(msg);
        res.bytes = 0;
        res.sha256.clear();
        return res;
    };

    crypto::Sha256Hasher hasher;
    uint64_t written = 0;
    auto write_bytes = [&](const char* data, size_t n) -> bool {
        if (n == 0) return true;
        if (n > max_bytes || written > max_bytes - n) {
            res.error = "response too large";
            return false;
        }
        out.write(data, std::streamsize(n));
        if (!out) {
            res.error = "disk write failed";
            return false;
        }
        if (!hasher.update(data, n)) {
            res.error = "sha256 failed";
            return false;
        }
        written += n;
        return true;
    };

    std::string leftover = buf.substr(hdr_end + 4);
    buf.clear();

    if (chunked) {
        auto read_more = [&](std::string& dst) -> bool {
            if (stop && stop->load()) {
                res.error = "cancelled";
                return false;
            }
            long n = conn.read_some(io_buf, sizeof io_buf);
            if (n <= 0) {
                res.error = n == 0 ? "truncated chunked body" : "read failed/timeout";
                return false;
            }
            dst.append(io_buf, size_t(n));
            return true;
        };

        while (true) {
            size_t le = std::string::npos;
            while ((le = leftover.find("\r\n")) == std::string::npos) {
                if (leftover.size() > 64) return cleanup_fail("malformed chunk header");
                if (!read_more(leftover)) return cleanup_fail(res.error);
            }
            std::string_view size_line(leftover.data(), le);
            if (auto semi = size_line.find(';'); semi != std::string_view::npos) size_line = size_line.substr(0, semi);
            while (!size_line.empty() && (size_line.back() == ' ' || size_line.back() == '\t')) size_line.remove_suffix(1);
            size_t chunk_len = 0;
            if (size_line.size() > 16 || !parse_size(size_line, 16, chunk_len) || chunk_len > max_bytes)
                return cleanup_fail("malformed chunk size");
            leftover.erase(0, le + 2);

            if (chunk_len == 0) {
                // Consume optional trailers ending with empty CRLF line.
                size_t trailers = 0;
                while (true) {
                    size_t te = std::string::npos;
                    while ((te = leftover.find("\r\n")) == std::string::npos) {
                        if (trailers + leftover.size() > 4096) return cleanup_fail("malformed chunk trailers");
                        if (!read_more(leftover)) return cleanup_fail(res.error);
                    }
                    leftover.erase(0, te + 2);
                    trailers += te + 2;
                    if (te == 0) break;
                }
                break;
            }

            size_t rem = chunk_len;
            if (!leftover.empty()) {
                const size_t take = std::min(rem, leftover.size());
                if (!write_bytes(leftover.data(), take)) return cleanup_fail(res.error);
                leftover.erase(0, take);
                rem -= take;
            }
            while (rem > 0) {
                if (stop && stop->load()) return cleanup_fail("cancelled");
                long n = conn.read_some(io_buf, std::min(sizeof io_buf, rem));
                if (n <= 0) return cleanup_fail(n == 0 ? "truncated chunk data" : "read failed/timeout");
                if (!write_bytes(io_buf, size_t(n))) return cleanup_fail(res.error);
                rem -= size_t(n);
            }
            while (leftover.size() < 2) {
                if (!read_more(leftover)) return cleanup_fail(res.error);
            }
            if (leftover[0] != '\r' || leftover[1] != '\n') return cleanup_fail("missing chunk CRLF");
            leftover.erase(0, 2);
        }
    } else if (has_cl) {
        if (!leftover.empty()) {
            const size_t take = std::min(leftover.size(), content_length);
            if (!write_bytes(leftover.data(), take)) return cleanup_fail(res.error);
            leftover.clear();
        }
        while (written < content_length) {
            if (stop && stop->load()) return cleanup_fail("cancelled");
            const size_t want = std::min(sizeof io_buf, size_t(content_length - written));
            long n = conn.read_some(io_buf, want);
            if (n <= 0) return cleanup_fail(n == 0 ? "truncated body" : "read failed/timeout");
            if (!write_bytes(io_buf, size_t(n))) return cleanup_fail(res.error);
        }
    } else {
        if (!leftover.empty()) {
            if (!write_bytes(leftover.data(), leftover.size())) return cleanup_fail(res.error);
            leftover.clear();
        }
        while (true) {
            if (stop && stop->load()) return cleanup_fail("cancelled");
            long n = conn.read_some(io_buf, sizeof io_buf);
            if (n == 0) break;
            if (n < 0) return cleanup_fail("read failed/timeout");
            if (!write_bytes(io_buf, size_t(n))) return cleanup_fail(res.error);
        }
    }

    out.flush();
    out.close();
    if (out.fail()) return cleanup_fail("disk flush failed");

    res.bytes = written;
    res.sha256 = hasher.finish_hex();
    if (res.sha256.empty()) return cleanup_fail("sha256 finalize failed");
    return res;
}

namespace {
// Waits until `s` is readable or `ms` passed. Returns false on timeout or error.
bool wait_readable(long long s, int ms) {
#ifdef _WIN32
    WSAPOLLFD p{static_cast<SOCKET>(s), POLLRDNORM, 0};
    return WSAPoll(&p, 1, ms) > 0;
#else
    pollfd p{int(s), POLLIN, 0};
    int r;
    do r = ::poll(&p, 1, ms);
    while (r < 0 && errno == EINTR);
    return r > 0;
#endif
}
}  // namespace

HttpResponse http_get_plain(const std::string& host, uint16_t port, const std::string& path, int timeout_ms,
                            const PlainGetLimits& lim) {
    HttpResponse resp;
    const auto started = std::chrono::steady_clock::now();
    auto remaining_ms = [&]() -> int {
        if (lim.total_ms <= 0) return timeout_ms;
        const auto used = std::chrono::duration_cast<std::chrono::milliseconds>(std::chrono::steady_clock::now() - started);
        const long long left = lim.total_ms - used.count();
        return left <= 0 ? 0 : int(std::min<long long>(left, timeout_ms));
    };
    long long s = tcp_connect(host, port, timeout_ms, &resp.error);
    if (s < 0) return resp;
    std::string req = "GET " + path + " HTTP/1.1\r\nHost: " + format_host_header(host, 0) + "\r\nConnection: close\r\nUser-Agent: xephyguard-agent\r\n\r\n";
#ifdef _WIN32
    ::send(static_cast<SOCKET>(s), req.data(), int(req.size()), 0);
#else
    (void)!::write(int(s), req.data(), req.size());
#endif
    std::string raw;
    char buf[8192];
    while (true) {
        // A local server that drips bytes must not hold the caller past the total deadline (I-AGENT-12).
        const int wait = remaining_ms();
        if (wait <= 0 || !wait_readable(s, wait)) {
            socket_close(s);
            resp = HttpResponse{};
            resp.error = "timeout";
            return resp;
        }
        const size_t room = lim.max_bytes > raw.size() ? lim.max_bytes - raw.size() : 0;
        const size_t want = std::min(sizeof buf, room);
        if (want == 0) {
            socket_close(s);
            resp = HttpResponse{};
            resp.error = "response too large";
            return resp;
        }
#ifdef _WIN32
        int n = ::recv(static_cast<SOCKET>(s), buf, int(want), 0);
#else
        long n = ::read(int(s), buf, want);
#endif
        if (n <= 0) break;
        raw.append(buf, size_t(n));
        size_t consumed;
        bool malformed = false;
        if (parse_http_response(raw, resp, &consumed, &malformed)) { socket_close(s); return resp; }
        if (malformed) {
            socket_close(s);
            resp = HttpResponse{};
            resp.error = "malformed response";
            return resp;
        }
    }
    socket_close(s);
    size_t he = raw.find("\r\n\r\n");
    if (he != std::string::npos) {
        raw.insert(he, "\r\nContent-Length: " + std::to_string(raw.size() - he - 4));
        if (parse_http_response(raw, resp, nullptr)) return resp;
    }
    resp = HttpResponse{};
    resp.error = "no HTTP response";
    return resp;
}

std::string probe_llm_api(const std::string& address, uint16_t port, const std::vector<std::string>& paths) {
    const std::string primary = (address == "::1") ? "::1" : "127.0.0.1";
    for (const auto& path : paths) {
        // The answering process is any local user's: one bad reply must not stop the other paths.
        HttpResponse r;
        try {
            r = http_get_plain(primary, port, path, 400, kProbeLimits);
            if (r.status == 0 && address == "::") r = http_get_plain("::1", port, path, 400, kProbeLimits);
        } catch (const std::exception&) {
            continue;
        }
        if ((r.status == 200 || r.status == 400 || r.status == 405 || r.status == 422) &&
            (icontains(r.headers["content-type"], "json") || r.body.starts_with("{")) &&
            (path.find("models") == std::string::npos || r.body.find("\"data\"") != std::string::npos ||
             r.body.find("\"models\"") != std::string::npos))
            return path;
    }
    return {};
}

}  // namespace xg::net
