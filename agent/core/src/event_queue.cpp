#include "xg/event_queue.hpp"

#include <algorithm>
#include <chrono>
#include <filesystem>
#include <thread>

#include <sqlite3.h>

#include "xg/log.hpp"
#include "xg/util.hpp"

namespace xg {
namespace {

constexpr int kBusyTimeoutMs = 5000;
constexpr int64_t kReopenBackoffMs = 5000;
constexpr int64_t kCheckpointIntervalMs = 5 * 60 * 1000;
constexpr size_t kCheckpointEveryAcks = 100;

std::string col_text(sqlite3_stmt* st, int col) {
    const unsigned char* p = sqlite3_column_text(st, col);
    if (!p) return {};
    const int n = sqlite3_column_bytes(st, col);
    return n > 0 ? std::string(reinterpret_cast<const char*>(p), size_t(n)) : std::string{};
}

}  // namespace

EventQueue::EventQueue(const std::string& db_path, size_t max_rows, size_t max_bytes)
    : db_path_(db_path), max_rows_(max_rows), max_bytes_(max_bytes) {
    std::lock_guard lk(mu_);
    open_locked(3);
}

EventQueue::~EventQueue() {
    std::lock_guard lk(mu_);
    if (db_) {
        if (db_path_ != ":memory:") exec_locked("PRAGMA wal_checkpoint(TRUNCATE)");
        sqlite3_close(db_);
        db_ = nullptr;
    }
}

bool EventQueue::open_locked(int attempts) {
    if (db_) return true;
    last_open_attempt_ms_ = steady_ms();
    std::error_code ec;
    if (db_path_ != ":memory:") {
        const auto parent = std::filesystem::path(db_path_).parent_path();
        if (!parent.empty()) std::filesystem::create_directories(parent, ec);
    }
    for (int i = 0; i < std::max(1, attempts); ++i) {
        sqlite3* candidate = nullptr;
        const int rc = sqlite3_open(db_path_.c_str(), &candidate);
        if (rc != SQLITE_OK || !candidate) {
            const std::string msg = candidate ? sqlite3_errmsg(candidate) : sqlite3_errstr(rc);
            if (candidate) sqlite3_close(candidate);
            if (i + 1 < attempts) {
                std::this_thread::sleep_for(std::chrono::milliseconds(50));
                continue;
            }
            log::error("queue: cannot open {}: {}", db_path_, msg);
            return false;
        }
        db_ = candidate;
        sqlite3_busy_timeout(db_, kBusyTimeoutMs);
        const bool schema_ok =
            exec_locked("PRAGMA journal_mode=WAL") &&
            exec_locked("PRAGMA synchronous=NORMAL") &&
            exec_locked(
                "CREATE TABLE IF NOT EXISTS events(seq INTEGER PRIMARY KEY, ts INTEGER NOT NULL, type TEXT NOT NULL, "
                "data TEXT NOT NULL)") &&
            exec_locked("CREATE TABLE IF NOT EXISTS kv(k TEXT PRIMARY KEY, v TEXT NOT NULL)");
        if (!schema_ok) {
            sqlite3_close(db_);
            db_ = nullptr;
            if (i + 1 < attempts) {
                std::this_thread::sleep_for(std::chrono::milliseconds(50));
                continue;
            }
            log::error("queue: failed to initialize schema for {}", db_path_);
            return false;
        }
        // Sequence survives restarts AND acks (events table may be empty): keep the high-water mark in kv.
        int64_t hw = 0;
        if (auto v = kv_get_locked("seq_high_water")) {
            try {
                size_t idx = 0;
                const long long parsed = std::stoll(*v, &idx);
                if (idx == v->size() && parsed > 0) hw = parsed;
                else log::warn("queue: ignoring invalid seq_high_water '{}'", v->substr(0, 64));
            } catch (const std::exception&) {
                log::warn("queue: ignoring corrupted seq_high_water '{}'", v->substr(0, 64));
            }
        }
        sqlite3_stmt* st = nullptr;
        if (sqlite3_prepare_v2(db_, "SELECT COALESCE(MAX(seq),0) FROM events", -1, &st, nullptr) == SQLITE_OK &&
            sqlite3_step(st) == SQLITE_ROW) {
            hw = std::max<int64_t>(hw, sqlite3_column_int64(st, 0));
        }
        sqlite3_finalize(st);
        next_seq_ = std::max<int64_t>(next_seq_, hw + 1);
        last_ckpt_ms_ = steady_ms();
        return true;
    }
    return false;
}

bool EventQueue::ensure_open_locked() {
    if (db_) return true;
    const int64_t now = steady_ms();
    if (last_open_attempt_ms_ != 0 && now - last_open_attempt_ms_ < kReopenBackoffMs) return false;
    if (open_locked(1)) {
        log::info("queue: reopened {}", db_path_);
        return true;
    }
    return false;
}

bool EventQueue::exec_locked(const char* sql) {
    if (!db_) return false;
    char* err = nullptr;
    if (sqlite3_exec(db_, sql, nullptr, nullptr, &err) != SQLITE_OK) {
        log::error("queue: sql error: {}", err ? err : "?");
        sqlite3_free(err);
        return false;
    }
    return true;
}

void EventQueue::maybe_checkpoint_locked(bool force) {
    if (!db_ || db_path_ == ":memory:") return;
    const int64_t now = steady_ms();
    if (!force && acks_since_ckpt_ < kCheckpointEveryAcks && (now - last_ckpt_ms_) < kCheckpointIntervalMs) return;
    acks_since_ckpt_ = 0;
    last_ckpt_ms_ = now;
    exec_locked("PRAGMA wal_checkpoint(TRUNCATE)");
}

bool EventQueue::checkpoint() {
    std::lock_guard lk(mu_);
    if (!ensure_open_locked()) return false;
    if (db_path_ == ":memory:") return true;
    acks_since_ckpt_ = 0;
    last_ckpt_ms_ = steady_ms();
    return exec_locked("PRAGMA wal_checkpoint(TRUNCATE)");
}

void EventQueue::emit(const std::string& type, json data) { push(type, data, now_ms()); }

int64_t EventQueue::push(const std::string& type, const json& data, int64_t ts_ms) {
    std::lock_guard lk(mu_);
    if (!ensure_open_locked()) return 0;
    sqlite3_stmt* st = nullptr;
    if (sqlite3_prepare_v2(db_, "INSERT INTO events(seq,ts,type,data) VALUES(?,?,?,?)", -1, &st, nullptr) != SQLITE_OK) {
        log::error("queue: prepare push failed: {}", sqlite3_errmsg(db_));
        return 0;
    }
    const int64_t seq = next_seq_;
    const std::string payload = data.dump();
    sqlite3_bind_int64(st, 1, seq);
    sqlite3_bind_int64(st, 2, ts_ms);
    sqlite3_bind_text(st, 3, type.c_str(), -1, SQLITE_TRANSIENT);
    sqlite3_bind_text(st, 4, payload.c_str(), int(payload.size()), SQLITE_TRANSIENT);
    const int rc = sqlite3_step(st);
    sqlite3_finalize(st);
    if (rc != SQLITE_DONE) {
        log::error("queue: push failed (rc {}): {}", rc, sqlite3_errmsg(db_));
        return 0;
    }
    ++next_seq_;
    const size_t cap_every = std::clamp<size_t>(max_rows_ / 10, 1, 1000);
    bytes_since_cap_ += payload.size();
    if (++pushes_since_cap_ >= cap_every || bytes_since_cap_ >= std::max<size_t>(1, max_bytes_ / 10)) {
        pushes_since_cap_ = 0;
        bytes_since_cap_ = 0;
        enforce_cap();
    }
    return seq;
}

std::vector<Event> EventQueue::peek(size_t limit) {
    std::lock_guard lk(mu_);
    std::vector<Event> out;
    if (!ensure_open_locked()) return out;
    sqlite3_stmt* st = nullptr;
    if (sqlite3_prepare_v2(db_, "SELECT seq,ts,type,data FROM events ORDER BY seq LIMIT ?", -1, &st, nullptr) !=
        SQLITE_OK) {
        log::error("queue: prepare peek failed: {}", sqlite3_errmsg(db_));
        return out;
    }
    sqlite3_bind_int64(st, 1, int64_t(limit));
    while (sqlite3_step(st) == SQLITE_ROW) {
        Event e;
        e.seq = sqlite3_column_int64(st, 0);
        e.ts_ms = sqlite3_column_int64(st, 1);
        e.type = col_text(st, 2);
        const std::string raw = col_text(st, 3);
        e.data = raw.empty() ? json::object() : json::parse(raw, nullptr, false);
        if (e.data.is_discarded()) e.data = json::object();
        out.push_back(std::move(e));
    }
    sqlite3_finalize(st);
    return out;
}

void EventQueue::ack(int64_t upto) {
    std::lock_guard lk(mu_);
    if (!ensure_open_locked()) return;
    sqlite3_stmt* st = nullptr;
    if (sqlite3_prepare_v2(db_, "DELETE FROM events WHERE seq <= ?", -1, &st, nullptr) == SQLITE_OK) {
        sqlite3_bind_int64(st, 1, upto);
        if (sqlite3_step(st) != SQLITE_DONE) log::error("queue: ack delete failed: {}", sqlite3_errmsg(db_));
        sqlite3_finalize(st);
    } else {
        log::error("queue: prepare ack delete failed: {}", sqlite3_errmsg(db_));
    }
    st = nullptr;
    if (sqlite3_prepare_v2(db_, "INSERT INTO kv(k,v) VALUES('seq_high_water',?) ON CONFLICT(k) DO UPDATE SET v=excluded.v",
                           -1, &st, nullptr) == SQLITE_OK) {
        const std::string hw = std::to_string(next_seq_ - 1);
        sqlite3_bind_text(st, 1, hw.c_str(), -1, SQLITE_TRANSIENT);
        if (sqlite3_step(st) != SQLITE_DONE) log::error("queue: ack high-water failed: {}", sqlite3_errmsg(db_));
        sqlite3_finalize(st);
    }
    ++acks_since_ckpt_;
    maybe_checkpoint_locked();
}

size_t EventQueue::size() {
    std::lock_guard lk(mu_);
    if (!ensure_open_locked()) return 0;
    sqlite3_stmt* st = nullptr;
    if (sqlite3_prepare_v2(db_, "SELECT COUNT(*) FROM events", -1, &st, nullptr) != SQLITE_OK) return 0;
    size_t n = sqlite3_step(st) == SQLITE_ROW ? size_t(sqlite3_column_int64(st, 0)) : 0;
    sqlite3_finalize(st);
    return n;
}

int64_t EventQueue::last_seq() {
    std::lock_guard lk(mu_);
    return next_seq_ - 1;
}

void EventQueue::enforce_cap() {
    // Called with mu_ held. When the CCC has been unreachable for very long, drop the oldest low-value
    // events first (heartbeat-like samples). If that is not enough (e.g. a flood of paste/window events
    // injected over IPC, I-AGENT-16), drop the oldest events of any type except tamper evidence.
    auto scalar = [&](const char* sql) -> int64_t {
        sqlite3_stmt* st = nullptr;
        int64_t v = 0;
        if (sqlite3_prepare_v2(db_, sql, -1, &st, nullptr) == SQLITE_OK && sqlite3_step(st) == SQLITE_ROW)
            v = sqlite3_column_int64(st, 0);
        sqlite3_finalize(st);
        return v;
    };
    auto drop = [&](const char* sql, int64_t limit) {
        sqlite3_stmt* st = nullptr;
        if (sqlite3_prepare_v2(db_, sql, -1, &st, nullptr) != SQLITE_OK) return;
        sqlite3_bind_int64(st, 1, limit);
        sqlite3_step(st);
        sqlite3_finalize(st);
    };
    auto excess = [&]() -> int64_t {
        const int64_t n = scalar("SELECT COUNT(*) FROM events");
        const int64_t bytes = scalar("SELECT COALESCE(SUM(LENGTH(data)),0) FROM events");
        int64_t rows = std::max<int64_t>(0, n - int64_t(max_rows_));
        if (bytes > int64_t(max_bytes_) && n > 0) {
            const int64_t avg = std::max<int64_t>(1, bytes / n);
            rows = std::max(rows, (bytes - int64_t(max_bytes_)) / avg + 1);
        }
        return rows;
    };
    int64_t over = excess();
    if (over <= 0) return;
    drop("DELETE FROM events WHERE seq IN (SELECT seq FROM events WHERE type IN "
         "('key_stats','gpu_sample','window_focus','file_activity','process_snapshot') ORDER BY seq LIMIT ?)",
         over);
    log::warn("queue: cap reached, dropped up to {} low-value events", over);
    over = excess();
    if (over > 0) {
        drop("DELETE FROM events WHERE seq IN (SELECT seq FROM events WHERE type <> 'tamper' ORDER BY seq LIMIT ?)", over);
        log::warn("queue: hard cap reached, dropped up to {} oldest non-tamper events", over);
    }
    maybe_checkpoint_locked(true);
}

void EventQueue::kv_set(const std::string& k, const std::string& v) {
    std::lock_guard lk(mu_);
    if (!ensure_open_locked()) return;
    sqlite3_stmt* st = nullptr;
    if (sqlite3_prepare_v2(db_, "INSERT INTO kv(k,v) VALUES(?,?) ON CONFLICT(k) DO UPDATE SET v=excluded.v", -1, &st,
                           nullptr) != SQLITE_OK) {
        log::error("queue: prepare kv_set failed: {}", sqlite3_errmsg(db_));
        return;
    }
    sqlite3_bind_text(st, 1, k.c_str(), -1, SQLITE_TRANSIENT);
    sqlite3_bind_text(st, 2, v.c_str(), int(v.size()), SQLITE_TRANSIENT);
    if (sqlite3_step(st) != SQLITE_DONE) log::error("queue: kv_set failed: {}", sqlite3_errmsg(db_));
    sqlite3_finalize(st);
}

std::optional<std::string> EventQueue::kv_get_locked(const std::string& k) {
    if (!db_) return std::nullopt;
    sqlite3_stmt* st = nullptr;
    if (sqlite3_prepare_v2(db_, "SELECT v FROM kv WHERE k=?", -1, &st, nullptr) != SQLITE_OK) return std::nullopt;
    sqlite3_bind_text(st, 1, k.c_str(), -1, SQLITE_TRANSIENT);
    std::optional<std::string> out;
    if (sqlite3_step(st) == SQLITE_ROW) {
        if (sqlite3_column_type(st, 0) != SQLITE_NULL) out = col_text(st, 0);
    }
    sqlite3_finalize(st);
    return out;
}

std::optional<std::string> EventQueue::kv_get(const std::string& k) {
    std::lock_guard lk(mu_);
    if (!ensure_open_locked()) return std::nullopt;
    return kv_get_locked(k);
}

}  // namespace xg
