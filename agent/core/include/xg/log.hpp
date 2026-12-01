#pragma once
#include <cstdint>
#include <format>
#include <string>
#include <string_view>

namespace xg::log {

enum class Level { debug = 0, info = 1, warn = 2, error = 3 };

void init(const std::string& file_path, Level level, bool also_stderr);
void set_level(Level level);
Level parse_level(std::string_view s);
void write(Level level, std::string_view msg);
/// Test helpers for log rotation backoff (BUG-41).
void set_rotation_for_tests(std::uintmax_t max_bytes, int64_t initial_backoff_ms);
int rotate_attempts_for_tests();

template <class... Args>
void debug(std::format_string<Args...> f, Args&&... a) { write(Level::debug, std::format(f, std::forward<Args>(a)...)); }
template <class... Args>
void info(std::format_string<Args...> f, Args&&... a) { write(Level::info, std::format(f, std::forward<Args>(a)...)); }
template <class... Args>
void warn(std::format_string<Args...> f, Args&&... a) { write(Level::warn, std::format(f, std::forward<Args>(a)...)); }
template <class... Args>
void error(std::format_string<Args...> f, Args&&... a) { write(Level::error, std::format(f, std::forward<Args>(a)...)); }

}  // namespace xg::log
