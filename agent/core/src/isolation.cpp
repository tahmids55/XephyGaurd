#include "xg/isolation.hpp"

#include <algorithm>
#include <array>
#include <cctype>
#include <cstdio>
#include <utility>

namespace xg::isolation {

std::optional<uint32_t> parse_ipv4(const std::string& s) {
    uint32_t parts[4] = {0, 0, 0, 0};
    int idx = 0;
    size_t digits = 0;
    uint32_t cur = 0;
    for (char c : s) {
        if (c >= '0' && c <= '9') {
            cur = cur * 10 + uint32_t(c - '0');
            if (cur > 255 || ++digits > 3) return std::nullopt;
        } else if (c == '.') {
            if (digits == 0 || idx >= 3) return std::nullopt;
            parts[idx++] = cur;
            cur = 0;
            digits = 0;
        } else {
            return std::nullopt;
        }
    }
    if (digits == 0 || idx != 3) return std::nullopt;
    parts[3] = cur;
    return (parts[0] << 24) | (parts[1] << 16) | (parts[2] << 8) | parts[3];
}

std::string ipv4_to_string(uint32_t ip) {
    return std::to_string((ip >> 24) & 0xFF) + "." + std::to_string((ip >> 16) & 0xFF) + "." +
           std::to_string((ip >> 8) & 0xFF) + "." + std::to_string(ip & 0xFF);
}

namespace {
constexpr uint32_t ip(uint32_t a, uint32_t b, uint32_t c, uint32_t d) { return (a << 24) | (b << 16) | (c << 8) | d; }
}  // namespace

namespace {
// Everything except: 0/8, 10/8, 127/8, 169.254/16, 172.16/12, 192.168/16 and 224.0.0.0+ (multicast/broadcast).
const std::vector<std::pair<uint32_t, uint32_t>>& public_ipv4() {
    static const std::vector<std::pair<uint32_t, uint32_t>> r = {
        {ip(1, 0, 0, 0), ip(9, 255, 255, 255)},
        {ip(11, 0, 0, 0), ip(126, 255, 255, 255)},
        {ip(128, 0, 0, 0), ip(169, 253, 255, 255)},
        {ip(169, 255, 0, 0), ip(172, 15, 255, 255)},
        {ip(172, 32, 0, 0), ip(192, 167, 255, 255)},
        {ip(192, 169, 0, 0), ip(223, 255, 255, 255)},
    };
    return r;
}
}  // namespace

bool is_public_ip(const std::string& s) {
    std::string a = s;
    if (a.rfind("::ffff:", 0) == 0) a = a.substr(7);  // IPv4-mapped IPv6 from tcp6 sockets
    if (auto v = parse_ipv4(a)) {
        for (const auto& [lo, hi] : public_ipv4())
            if (*v >= lo && *v <= hi) return true;
        return false;
    }
    // IPv6 global unicast 2000::/3: the first group, a 4-digit hex number, starts with 2 or 3.
    const auto colon = a.find(':');
    if (colon != 4) return false;
    for (size_t i = 0; i < 4; ++i)
        if (!std::isxdigit(static_cast<unsigned char>(a[i]))) return false;
    return a[0] == '2' || a[0] == '3';
}

std::vector<std::string> blocked_ipv4_ranges(const std::vector<std::string>& exempt_ips) {
    std::vector<std::pair<uint32_t, uint32_t>> ranges = public_ipv4();
    std::vector<uint32_t> exempt;
    for (const auto& s : exempt_ips)
        if (auto v = parse_ipv4(s)) exempt.push_back(*v);
    std::sort(exempt.begin(), exempt.end());
    exempt.erase(std::unique(exempt.begin(), exempt.end()), exempt.end());

    for (uint32_t x : exempt) {
        std::vector<std::pair<uint32_t, uint32_t>> next;
        for (const auto& [lo, hi] : ranges) {
            if (x < lo || x > hi) {
                next.emplace_back(lo, hi);
                continue;
            }
            if (x > lo) next.emplace_back(lo, x - 1);
            if (x < hi) next.emplace_back(x + 1, hi);
        }
        ranges = std::move(next);
    }

    std::vector<std::string> out;
    for (const auto& [lo, hi] : ranges) out.push_back(ipv4_to_string(lo) + "-" + ipv4_to_string(hi));
    return out;
}

namespace {

struct Ipv6 {
    uint64_t hi = 0;
    uint64_t lo = 0;
    bool operator==(const Ipv6& o) const { return hi == o.hi && lo == o.lo; }
    bool operator<(const Ipv6& o) const { return hi < o.hi || (hi == o.hi && lo < o.lo); }
    bool operator<=(const Ipv6& o) const { return !(o < *this); }
    bool operator>(const Ipv6& o) const { return o < *this; }
};

Ipv6 ipv6_inc(Ipv6 v) {
    if (++v.lo == 0) ++v.hi;
    return v;
}

Ipv6 ipv6_dec(Ipv6 v) {
    if (v.lo == 0) --v.hi;
    --v.lo;
    return v;
}

std::optional<Ipv6> parse_ipv6(std::string s) {
    if (s.size() >= 2 && s.front() == '[' && s.back() == ']') s = s.substr(1, s.size() - 2);
    if (s.empty() || s.find(':') == std::string::npos || s.find('%') != std::string::npos) return std::nullopt;
    auto parse_side = [](const std::string& part, std::vector<uint16_t>& out) -> bool {
        if (part.empty()) return true;
        size_t pos = 0;
        while (pos <= part.size()) {
            const size_t next = part.find(':', pos);
            const std::string tok = (next == std::string::npos) ? part.substr(pos) : part.substr(pos, next - pos);
            if (tok.empty() || tok.size() > 4) return false;
            uint32_t val = 0;
            for (char c : tok) {
                val <<= 4;
                if (c >= '0' && c <= '9') val |= uint32_t(c - '0');
                else if (c >= 'a' && c <= 'f') val |= uint32_t(10 + c - 'a');
                else if (c >= 'A' && c <= 'F') val |= uint32_t(10 + c - 'A');
                else return false;
            }
            out.push_back(uint16_t(val));
            if (next == std::string::npos) break;
            pos = next + 1;
        }
        return true;
    };

    std::vector<uint16_t> left, right;
    const size_t dbl = s.find("::");
    std::array<uint16_t, 8> g{};
    if (dbl != std::string::npos) {
        if (s.find("::", dbl + 2) != std::string::npos) return std::nullopt;  // at most one "::"
        if (!parse_side(s.substr(0, dbl), left) || !parse_side(s.substr(dbl + 2), right)) return std::nullopt;
        if (left.size() + right.size() >= 8) return std::nullopt;
        for (size_t i = 0; i < left.size(); ++i) g[i] = left[i];
        for (size_t i = 0; i < right.size(); ++i) g[8 - right.size() + i] = right[i];
    } else {
        if (!parse_side(s, left) || left.size() != 8) return std::nullopt;
        for (size_t i = 0; i < 8; ++i) g[i] = left[i];
    }
    Ipv6 out;
    out.hi = (uint64_t(g[0]) << 48) | (uint64_t(g[1]) << 32) | (uint64_t(g[2]) << 16) | uint64_t(g[3]);
    out.lo = (uint64_t(g[4]) << 48) | (uint64_t(g[5]) << 32) | (uint64_t(g[6]) << 16) | uint64_t(g[7]);
    return out;
}

std::string ipv6_to_string(const Ipv6& v) {
    const std::array<uint16_t, 8> g = {
        uint16_t((v.hi >> 48) & 0xFFFF), uint16_t((v.hi >> 32) & 0xFFFF),
        uint16_t((v.hi >> 16) & 0xFFFF), uint16_t(v.hi & 0xFFFF),
        uint16_t((v.lo >> 48) & 0xFFFF), uint16_t((v.lo >> 32) & 0xFFFF),
        uint16_t((v.lo >> 16) & 0xFFFF), uint16_t(v.lo & 0xFFFF),
    };
    int best_pos = -1, best_len = 1;
    for (int i = 0; i < 8;) {
        if (g[i] != 0) { ++i; continue; }
        int j = i;
        while (j < 8 && g[j] == 0) ++j;
        if (j - i > best_len) { best_pos = i; best_len = j - i; }
        i = j;
    }
    std::string out;
    for (int i = 0; i < 8;) {
        if (i == best_pos) {
            out += "::";
            i += best_len;
            continue;
        }
        if (!out.empty() && out.back() != ':') out += ':';
        char buf[8];
        std::snprintf(buf, sizeof buf, "%x", unsigned(g[i]));
        out += buf;
        ++i;
    }
    return out;
}

}  // namespace

std::vector<std::string> blocked_ipv6_ranges(const std::vector<std::string>& exempt_ips) {
    constexpr Ipv6 kGlobalLo{0x2000000000000000ULL, 0x0000000000000000ULL};
    constexpr Ipv6 kGlobalHi{0x3fffffffffffffffULL, 0xffffffffffffffffULL};
    std::vector<Ipv6> exempt;
    for (const auto& s : exempt_ips) {
        if (auto v = parse_ipv6(s); v && kGlobalLo <= *v && *v <= kGlobalHi) exempt.push_back(*v);
    }
    if (exempt.empty()) return {blocked_ipv6_prefix()};

    std::sort(exempt.begin(), exempt.end());
    exempt.erase(std::unique(exempt.begin(), exempt.end()), exempt.end());

    std::vector<std::pair<Ipv6, Ipv6>> ranges = {{kGlobalLo, kGlobalHi}};
    for (const Ipv6& x : exempt) {
        std::vector<std::pair<Ipv6, Ipv6>> next;
        for (const auto& [lo, hi] : ranges) {
            if (x < lo || x > hi) {
                next.emplace_back(lo, hi);
                continue;
            }
            if (x > lo) next.emplace_back(lo, ipv6_dec(x));
            if (x < hi) next.emplace_back(ipv6_inc(x), hi);
        }
        ranges = std::move(next);
    }

    std::vector<std::string> out;
    out.reserve(ranges.size());
    for (const auto& [lo, hi] : ranges) {
        out.push_back(lo == hi ? ipv6_to_string(lo) : ipv6_to_string(lo) + "-" + ipv6_to_string(hi));
    }
    return out;
}

}  // namespace xg::isolation
