// Work-folder activity via ReadDirectoryChangesW (overlapped, one thread per root). No content is read.
#include <algorithm>
#include <atomic>
#include <filesystem>
#include <map>
#include <set>
#include <thread>

#include "win_common.hpp"
#include "xg/util.hpp"

namespace xg::win {
namespace {
namespace fs = std::filesystem;

constexpr size_t kMaxInitialEntries = 10000;
constexpr int kMaxInitialDepth = 8;
constexpr size_t kMaxTrackedFiles = 50000;

bool is_reparse_point(const fs::path& p) {
    const DWORD attrs = GetFileAttributesW(p.c_str());
    return attrs != INVALID_FILE_ATTRIBUTES && (attrs & FILE_ATTRIBUTE_REPARSE_POINT) != 0;
}

class FileWatcher final : public IFileWatcher {
public:
    FileWatcher() : stop_ev_(CreateEventW(nullptr, TRUE, FALSE, nullptr)) {}
    ~FileWatcher() override {
        stop();
        if (stop_ev_) {
            CloseHandle(stop_ev_);
            stop_ev_ = nullptr;
        }
    }

    bool watch(const std::vector<std::string>& dirs, std::function<void(const FileActivity&)> cb) override {
        stop();
        if (stop_ev_) ResetEvent(stop_ev_);
        running_ = true;
        std::set<std::string> seen;
        for (const auto& d : dirs) {
            std::error_code ec;
            const fs::path raw = fs::path(to_wide(d));
            if (!fs::is_directory(raw, ec) || ec) continue;
            fs::path canon = fs::weakly_canonical(raw, ec);
            if (ec) canon = raw.lexically_normal();
            const std::string root = to_utf8(canon.wstring());
            const std::string key = to_lower(root);
            if (!seen.insert(key).second) continue;
            threads_.emplace_back([this, root, canon, cb] { loop(root, canon, cb); });
        }
        return !threads_.empty();
    }

    void stop() override {
        running_ = false;
        if (stop_ev_) SetEvent(stop_ev_);
        for (auto& t : threads_) t.join();
        threads_.clear();
    }

private:
    void loop(const std::string& root, const fs::path& root_path, const std::function<void(const FileActivity&)>& cb) {
        HANDLE dir = CreateFileW(root_path.c_str(), FILE_LIST_DIRECTORY,
                                 FILE_SHARE_READ | FILE_SHARE_WRITE | FILE_SHARE_DELETE, nullptr, OPEN_EXISTING,
                                 FILE_FLAG_BACKUP_SEMANTICS | FILE_FLAG_OVERLAPPED, nullptr);
        if (dir == INVALID_HANDLE_VALUE) return;
        std::map<std::string, int64_t> sizes;
        int64_t total_bytes = 0;
        std::error_code ec;
        size_t visited = 0;
        for (auto it = fs::recursive_directory_iterator(root_path, fs::directory_options::skip_permission_denied, ec);
             running_ && !ec && it != fs::recursive_directory_iterator(); it.increment(ec)) {
            if (++visited > kMaxInitialEntries) break;
            const fs::path p = it->path();
            std::error_code e2;
            if (is_reparse_point(p) || it->is_symlink(e2)) {
                it.disable_recursion_pending();
                continue;
            }
            if (it.depth() >= kMaxInitialDepth) {
                it.disable_recursion_pending();
            }
            if (it->is_regular_file(e2) && !e2) {
                const auto sz = it->file_size(e2);
                if (!e2) {
                    const int64_t s = int64_t(sz);
                    const std::string key = to_lower(to_utf8(p.lexically_normal().wstring()));
                    if (sizes.size() < kMaxTrackedFiles) {
                        sizes[key] = s;
                    }
                    total_bytes += s;
                }
            }
        }
        alignas(DWORD) BYTE buf[32 * 1024];
        OVERLAPPED ov{};
        ov.hEvent = CreateEventW(nullptr, TRUE, FALSE, nullptr);
        if (!ov.hEvent) {
            CloseHandle(dir);
            return;
        }
        while (running_) {
            ResetEvent(ov.hEvent);
            if (!ReadDirectoryChangesW(dir, buf, sizeof buf, TRUE,
                                       FILE_NOTIFY_CHANGE_FILE_NAME | FILE_NOTIFY_CHANGE_LAST_WRITE | FILE_NOTIFY_CHANGE_SIZE,
                                       nullptr, &ov, nullptr))
                break;
            HANDLE waits[2] = {ov.hEvent, stop_ev_};
            const DWORD w = stop_ev_ ? WaitForMultipleObjects(2, waits, FALSE, INFINITE)
                                     : WaitForSingleObject(ov.hEvent, INFINITE);
            DWORD n = 0;
            if (w != WAIT_OBJECT_0 || !running_) {
                // Wait for cancelled IRP to finish before releasing stack-allocated buf/ov (BUG-17).
                CancelIoEx(dir, &ov);
                GetOverlappedResult(dir, &ov, &n, TRUE);
                break;
            }
            if (!GetOverlappedResult(dir, &ov, &n, FALSE) || n == 0) continue;
            for (auto* fni = reinterpret_cast<FILE_NOTIFY_INFORMATION*>(buf);;) {
                const std::wstring wrel(fni->FileName, fni->FileNameLength / sizeof(WCHAR));
                const std::string rel = to_utf8(wrel);
                const fs::path full_path = (root_path / fs::path(wrel)).lexically_normal();
                const std::string key = to_lower(to_utf8(full_path.wstring()));
                const auto name = path_basename(rel);
                if (!name.starts_with(".") && !name.ends_with("~") && !name.ends_with(".tmp")) {
                    FileActivity a;
                    a.dir = root;
                    auto dot = name.rfind('.');
                    a.file_ext = dot == std::string::npos ? "" : to_lower(name.substr(dot + 1, 8));
                    const auto sit = sizes.find(key);
                    const int64_t old = sit != sizes.end() ? sit->second : 0;
                    std::error_code e2;
                    const bool exists = !is_reparse_point(full_path) && fs::is_regular_file(full_path, e2) && !e2;
                    if (fni->Action == FILE_ACTION_REMOVED || fni->Action == FILE_ACTION_RENAMED_OLD_NAME) {
                        a.action = "deleted";
                        a.size_delta = -old;
                        total_bytes = std::max<int64_t>(0, total_bytes - old);
                        if (sit != sizes.end()) sizes.erase(sit);
                    } else if (exists) {
                        const auto sz = fs::file_size(full_path, e2);
                        if (!e2) {
                            const int64_t now = int64_t(sz);
                            a.action = fni->Action == FILE_ACTION_ADDED ? "created" : "modified";
                            a.size_delta = now - old;
                            total_bytes = std::max<int64_t>(0, total_bytes + (now - old));
                            if (sit != sizes.end()) {
                                sit->second = now;
                            } else if (sizes.size() < kMaxTrackedFiles) {
                                sizes.emplace(key, now);
                            }
                        }
                    }
                    if (!a.action.empty()) {
                        a.total_bytes = uint64_t(total_bytes);
                        cb(a);
                    }
                }
                if (!fni->NextEntryOffset) break;
                fni = reinterpret_cast<FILE_NOTIFY_INFORMATION*>(reinterpret_cast<BYTE*>(fni) + fni->NextEntryOffset);
            }
        }
        CloseHandle(ov.hEvent);
        CloseHandle(dir);
    }

    HANDLE stop_ev_ = nullptr;
    std::atomic<bool> running_{false};
    std::vector<std::thread> threads_;
};

}  // namespace

std::unique_ptr<IFileWatcher> make_file_watcher() { return std::make_unique<FileWatcher>(); }

}  // namespace xg::win
