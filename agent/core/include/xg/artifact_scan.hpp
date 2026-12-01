#pragma once
#include <atomic>
#include <functional>
#include <string>
#include <string_view>
#include <vector>

#include "xg/rules.hpp"
#include "xg/types.hpp"

namespace xg {

struct ArtifactScanResult {
    std::vector<ArtifactInfo> found;
    uint64_t files_visited = 0;
    bool truncated = false;
};

/// Returns true if `p` is a bare Windows drive root such as "D:\\", "E:/", or "F:".
bool is_windows_drive_root(std::string_view p);

/// Optional predicate deciding whether a bare Windows drive root is removable (defaults to
/// GetDriveTypeW == DRIVE_REMOVABLE on Windows, false on non-Windows).
using DriveRemovableFn = std::function<bool(const std::string&)>;

/// Portable (std::filesystem) scan for local model weights and model stores.
/// `homes` are the user home directories that "~" / %USERPROFILE% expand to.
ArtifactScanResult scan_artifacts(const RuleEngine& rules, const std::vector<std::string>& homes,
                                  const std::atomic<bool>& stop, DriveRemovableFn is_removable_drive = {});

}  // namespace xg
