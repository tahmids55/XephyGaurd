#include "xg/keystats.hpp"

#include <algorithm>
#include <cmath>
#include <numeric>

namespace xg {

json KeyStatsWindow::to_json() const {
    auto r = [](double v) { return std::round(v * 10.0) / 10.0; };
    return json{{"window_start", window_start_ms}, {"window_s", window_s}, {"keys", keys}, {"backspaces", backspaces},
                {"paste_chords", paste_chords}, {"backspace_ratio", r(backspace_ratio() * 100.0) / 100.0},
                {"iki_mean", r(iki_mean_ms)}, {"iki_median", r(iki_median_ms)}, {"iki_p90", r(iki_p90_ms)},
                {"iki_std", r(iki_std_ms)}, {"bursts", bursts}, {"max_pause", max_pause_ms}};
}

json keystats_from_helper(const json& m) {
    struct Field { const char* name; double lo, hi; bool integer; };
    static constexpr Field kFields[] = {
        {"window_start", 0, 9007199254740992.0, true}, {"window_s", 1, 3600, true},
        {"keys", 0, 100000, true},                     {"backspaces", 0, 100000, true},
        {"backspace_ratio", 0, 1, false},              {"iki_mean", 0, 3600000, false},
        {"iki_median", 0, 3600000, false},             {"iki_p90", 0, 3600000, false},
        {"iki_std", 0, 3600000, false},                {"bursts", 0, 100000, true},
        {"max_pause", 0, 3600000, true},               {"paste_chords", 0, 100000, true}};
    json out = json::object();
    if (!m.is_object()) return out;
    for (const auto& f : kFields) {
        auto it = m.find(f.name);
        if (it == m.end() || !it->is_number()) continue;
        const double v = it->get<double>();
        if (v != v) continue;  // NaN
        const double c = std::clamp(v, f.lo, f.hi);
        if (f.integer) out[f.name] = int64_t(c);
        else out[f.name] = c;
    }
    return out;
}

void KeyStatsAggregator::open_window_if_needed(int64_t steady_t, int64_t wall_ms) {
    if (start_ != 0) return;
    start_ = steady_t >= 0 ? (steady_t - (steady_t % window_ms_)) : steady_t;
    wall_start_ = (wall_ms > 0) ? (wall_ms - (steady_t - start_)) : start_;
}

void KeyStatsAggregator::on_key(int64_t steady_t, bool is_backspace, int64_t wall_ms) {
    if (!times_.empty() && steady_t < times_.back().first) steady_t = times_.back().first;
    open_window_if_needed(steady_t, wall_ms);
    times_.emplace_back(steady_t, is_backspace);
    last_key_ = steady_t;
}

void KeyStatsAggregator::on_paste_chord(int64_t steady_t, int64_t wall_ms) {
    if (!paste_chords_.empty() && steady_t < paste_chords_.back()) steady_t = paste_chords_.back();
    open_window_if_needed(steady_t, wall_ms);
    paste_chords_.push_back(steady_t);
}

std::optional<KeyStatsWindow> KeyStatsAggregator::flush(int64_t steady_now, bool force, int64_t wall_now) {
    if (start_ == 0) return std::nullopt;
    if (!force && steady_now < start_ + window_ms_) return std::nullopt;
    KeyStatsWindow w;
    w.window_start_ms = wall_start_;
    w.window_s = window_s_;
    // Keys and paste chords belonging to the closed window; anything later stays for the next window.
    const int64_t end = force ? INT64_MAX : start_ + window_ms_;
    auto split = std::partition_point(times_.begin(), times_.end(), [&](const auto& k) { return k.first < end; });
    std::vector<int64_t> in;
    for (auto it = times_.begin(); it != split; ++it) {
        in.push_back(it->first);
        if (it->second) ++w.backspaces;
    }
    times_.erase(times_.begin(), split);

    auto p_split = std::partition_point(paste_chords_.begin(), paste_chords_.end(), [&](int64_t t) { return t < end; });
    w.paste_chords = uint32_t(std::distance(paste_chords_.begin(), p_split));
    paste_chords_.erase(paste_chords_.begin(), p_split);

    w.keys = uint32_t(in.size());
    if (in.size() >= 2) {
        std::vector<double> iki;
        iki.reserve(in.size() - 1);
        for (size_t i = 1; i < in.size(); ++i) iki.push_back(double(std::max<int64_t>(0, in[i] - in[i - 1])));
        const double mean = std::accumulate(iki.begin(), iki.end(), 0.0) / double(iki.size());
        double var = 0;
        for (double v : iki) var += (v - mean) * (v - mean);
        w.iki_mean_ms = mean;
        w.iki_std_ms = std::sqrt(var / double(iki.size()));
        std::vector<double> sorted = iki;
        std::sort(sorted.begin(), sorted.end());
        w.iki_median_ms = sorted[sorted.size() / 2];
        w.iki_p90_ms = sorted[std::min(sorted.size() - 1, size_t(double(sorted.size()) * 0.9))];
        w.max_pause_ms = int64_t(sorted.back());
        int run = 1;
        for (double v : iki) {
            if (v < 120.0) { ++run; }
            else { if (run >= 8) ++w.bursts; run = 1; }
        }
        if (run >= 8) ++w.bursts;
    }
    if (times_.empty() && paste_chords_.empty()) {
        start_ = 0;
        wall_start_ = 0;
    } else {
        int64_t next_t = INT64_MAX;
        if (!times_.empty()) next_t = std::min(next_t, times_.front().first);
        if (!paste_chords_.empty()) next_t = std::min(next_t, paste_chords_.front());
        const int64_t new_start = next_t >= 0 ? (next_t - (next_t % window_ms_)) : next_t;
        if (wall_now > 0) wall_start_ = wall_now - (steady_now - new_start);
        else if (wall_start_ != start_) wall_start_ += (new_start - start_);
        else wall_start_ = new_start;
        start_ = new_start;
    }
    if (w.keys == 0 && w.paste_chords == 0) return std::nullopt;
    return w;
}

}  // namespace xg
