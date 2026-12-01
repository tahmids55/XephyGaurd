#include "win_common.hpp"

#include <aclapi.h>
#include <sddl.h>

#include <filesystem>
#include <vector>

#include "xg/log.hpp"
#include "xg/util.hpp"

namespace xg::win {

namespace fs = std::filesystem;

namespace {
// SYSTEM and Administrators full control, inherited by files/subfolders, cutting off inheritance from ProgramData.
constexpr const wchar_t* kUpdatesDirSddl = L"D:P(A;OICI;FA;;;SY)(A;OICI;FA;;;BA)";

struct OwnedSd {
    PSECURITY_DESCRIPTOR sd = nullptr;
    OwnedSd() { ConvertStringSecurityDescriptorToSecurityDescriptorW(kUpdatesDirSddl, SDDL_REVISION_1, &sd, nullptr); }
    ~OwnedSd() {
        if (sd) LocalFree(sd);
    }
    OwnedSd(const OwnedSd&) = delete;
    OwnedSd& operator=(const OwnedSd&) = delete;
};

bool is_reparse_point(const std::wstring& path) {
    const DWORD attrs = GetFileAttributesW(path.c_str());
    return attrs != INVALID_FILE_ATTRIBUTES && (attrs & FILE_ATTRIBUTE_REPARSE_POINT) != 0;
}

bool apply_admin_only_dacl(const std::wstring& path, std::string& err_out) {
    OwnedSd s;
    if (!s.sd) {
        err_out = "ConvertStringSecurityDescriptorToSecurityDescriptorW failed: " + last_error_text();
        return false;
    }
    BOOL present = FALSE, defaulted = FALSE;
    PACL dacl = nullptr;
    if (!GetSecurityDescriptorDacl(s.sd, &present, &dacl, &defaulted) || !present || !dacl) {
        err_out = "GetSecurityDescriptorDacl failed";
        return false;
    }
    std::wstring mutable_path = path;
    const DWORD rc = SetNamedSecurityInfoW(mutable_path.data(), SE_FILE_OBJECT,
                                           DACL_SECURITY_INFORMATION | PROTECTED_DACL_SECURITY_INFORMATION, nullptr,
                                           nullptr, dacl, nullptr);
    if (rc != ERROR_SUCCESS) {
        err_out = "SetNamedSecurityInfoW failed: " + last_error_text(rc);
        return false;
    }
    return true;
}

bool spawn_detached_process(const std::wstring& app, const std::wstring& cmdline, const std::wstring& work_dir,
                            DWORD flags, std::string& err_out) {
    auto try_create = [&](DWORD create_flags) -> DWORD {
        STARTUPINFOW si{};
        si.cb = sizeof si;
        PROCESS_INFORMATION pi{};
        std::vector<wchar_t> cmd_buf(cmdline.begin(), cmdline.end());
        cmd_buf.push_back(L'\0');
        const BOOL ok = CreateProcessW(app.c_str(), cmd_buf.data(), nullptr, nullptr, FALSE, create_flags, nullptr,
                                       work_dir.empty() ? nullptr : work_dir.c_str(), &si, &pi);
        if (!ok) return GetLastError();
        CloseHandle(pi.hThread);
        CloseHandle(pi.hProcess);
        return ERROR_SUCCESS;
    };

    DWORD rc = try_create(flags);
    if (rc == ERROR_ACCESS_DENIED && (flags & CREATE_BREAKAWAY_FROM_JOB) != 0) {
        // Fallback when running inside a Windows Job object that does not grant JOB_OBJECT_LIMIT_BREAKAWAY_OK.
        rc = try_create(flags & ~DWORD(CREATE_BREAKAWAY_FROM_JOB));
    }
    if (rc != ERROR_SUCCESS) {
        err_out = "CreateProcessW failed: " + last_error_text(rc);
        return false;
    }
    return true;
}

class WinAgentUpgrader final : public IAgentUpgrader {
public:
    WinAgentUpgrader(std::string base_dir, bool enforce_admin_acl, WinUpgradeSpawnFn spawner)
        : base_dir_(std::move(base_dir)), enforce_admin_acl_(enforce_admin_acl), spawner_(std::move(spawner)) {}

    bool prepare_staging_dir(std::string& dir_out, std::string& err_out) override {
        dir_out.clear();
        err_out.clear();
        if (base_dir_.empty()) {
            err_out = "base directory is empty";
            return false;
        }

        const std::wstring wbase = to_wide(base_dir_);
        const DWORD base_attrs = GetFileAttributesW(wbase.c_str());
        if (base_attrs == INVALID_FILE_ATTRIBUTES) {
            std::error_code ec;
            fs::create_directories(fs::path(base_dir_), ec);
            if (ec) {
                err_out = "cannot create base dir: " + ec.message();
                return false;
            }
        } else {
            if ((base_attrs & FILE_ATTRIBUTE_REPARSE_POINT) != 0) {
                err_out = "base directory is a reparse point";
                return false;
            }
            if ((base_attrs & FILE_ATTRIBUTE_DIRECTORY) == 0) {
                err_out = "base path is not a directory";
                return false;
            }
        }

        const std::string updates_dir = (fs::path(base_dir_) / "updates").string();
        const std::wstring wupdates = to_wide(updates_dir);
        const DWORD up_attrs = GetFileAttributesW(wupdates.c_str());
        if (up_attrs == INVALID_FILE_ATTRIBUTES) {
            OwnedSd sd;
            SECURITY_ATTRIBUTES sa{sizeof sa, enforce_admin_acl_ ? sd.sd : nullptr, FALSE};
            if (enforce_admin_acl_ && !sd.sd) {
                err_out = "cannot build staging security descriptor";
                return false;
            }
            if (!CreateDirectoryW(wupdates.c_str(), enforce_admin_acl_ ? &sa : nullptr)) {
                err_out = "CreateDirectoryW failed: " + last_error_text();
                return false;
            }
        } else {
            if ((up_attrs & FILE_ATTRIBUTE_REPARSE_POINT) != 0) {
                err_out = "staging directory is a reparse point";
                return false;
            }
            if ((up_attrs & FILE_ATTRIBUTE_DIRECTORY) == 0) {
                err_out = "staging path is not a directory";
                return false;
            }
        }

        if (enforce_admin_acl_ && !apply_admin_only_dacl(wupdates, err_out)) return false;

        // Clean stale regular installer files; reject unexpected subdirectories or reparse points inside staging_dir.
        const std::wstring pattern = wupdates + L"\\*";
        WIN32_FIND_DATAW fd{};
        HANDLE hf = FindFirstFileW(pattern.c_str(), &fd);
        if (hf != INVALID_HANDLE_VALUE) {
            do {
                const std::wstring name(fd.cFileName);
                if (name == L"." || name == L"..") continue;
                if ((fd.dwFileAttributes & FILE_ATTRIBUTE_REPARSE_POINT) != 0 ||
                    (fd.dwFileAttributes & FILE_ATTRIBUTE_DIRECTORY) != 0) {
                    FindClose(hf);
                    err_out = "unexpected directory or reparse point inside staging dir";
                    return false;
                }
                const std::wstring full = wupdates + L"\\" + name;
                DeleteFileW(full.c_str());
            } while (FindNextFileW(hf, &fd));
            FindClose(hf);
        }

        if (is_reparse_point(wbase) || is_reparse_point(wupdates)) {
            err_out = "reparse point detected after preparation";
            return false;
        }
        dir_out = updates_dir;
        return true;
    }

    bool launch_upgrade(const std::string& installer_path, const std::string& /*version*/,
                        std::string& err_out) override {
        err_out.clear();
        const std::wstring cmdline = build_windows_upgrade_cmdline(installer_path);
        if (cmdline.empty()) {
            err_out = "invalid installer path";
            return false;
        }
        const std::wstring winstaller = to_wide(installer_path);
        const DWORD attrs = GetFileAttributesW(winstaller.c_str());
        if (attrs == INVALID_FILE_ATTRIBUTES || (attrs & FILE_ATTRIBUTE_DIRECTORY) != 0 ||
            (attrs & FILE_ATTRIBUTE_REPARSE_POINT) != 0) {
            err_out = "installer missing or unsafe";
            return false;
        }

        const std::string updates_dir = (fs::path(base_dir_) / "updates").string();
        std::error_code ec1, ec2;
        const auto canon_updates = fs::weakly_canonical(fs::path(updates_dir), ec1);
        const auto canon_parent = fs::weakly_canonical(fs::path(installer_path).parent_path(), ec2);
        if (ec1 || ec2 || to_lower(canon_updates.string()) != to_lower(canon_parent.string())) {
            err_out = "installer is outside staging directory";
            return false;
        }

        const DWORD flags = CREATE_BREAKAWAY_FROM_JOB | DETACHED_PROCESS | CREATE_NO_WINDOW;
        const std::wstring work_dir = to_wide(updates_dir);
        if (spawner_) return spawner_(winstaller, cmdline, work_dir, flags, err_out);
        return spawn_detached_process(winstaller, cmdline, work_dir, flags, err_out);
    }

private:
    std::string base_dir_;
    bool enforce_admin_acl_ = true;
    WinUpgradeSpawnFn spawner_;
};

}  // namespace

std::wstring build_windows_upgrade_cmdline(const std::string& installer_path) {
    if (installer_path.empty()) return {};
    for (unsigned char c : installer_path) {
        if (c < 0x20 || c == '"' || c == '\r' || c == '\n') return {};
    }
    return L"\"" + to_wide(installer_path) + L"\" /S";
}

std::unique_ptr<IAgentUpgrader> make_agent_upgrader() {
    return std::make_unique<WinAgentUpgrader>(default_config_dir(), true, WinUpgradeSpawnFn{});
}

std::unique_ptr<IAgentUpgrader> make_agent_upgrader_for_tests(std::string base_dir, bool enforce_admin_acl,
                                                              WinUpgradeSpawnFn spawner) {
    return std::make_unique<WinAgentUpgrader>(std::move(base_dir), enforce_admin_acl, std::move(spawner));
}

}  // namespace xg::win
