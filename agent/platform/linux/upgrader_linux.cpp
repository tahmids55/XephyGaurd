#include "linux_common.hpp"

#include <dirent.h>
#include <sys/stat.h>
#include <unistd.h>

#include <cerrno>
#include <cstring>
#include <filesystem>

#include "xg/util.hpp"

namespace xg::lnx {

namespace fs = std::filesystem;

namespace {

std::string sanitize_unit_version(const std::string& version) {
    std::string out;
    out.reserve(version.size());
    for (unsigned char c : version) {
        if ((c >= '0' && c <= '9') || (c >= 'a' && c <= 'z') || (c >= 'A' && c <= 'Z')) out.push_back(char(c));
        else out.push_back('_');
    }
    return out.empty() ? "next" : out;
}

std::string find_systemd_run() {
    if (::access("/usr/bin/systemd-run", X_OK) == 0) return "/usr/bin/systemd-run";
    if (::access("/bin/systemd-run", X_OK) == 0) return "/bin/systemd-run";
    return {};
}

class LinuxAgentUpgrader final : public IAgentUpgrader {
public:
    explicit LinuxAgentUpgrader(std::string base_dir, bool enforce_root = true)
        : base_dir_(std::move(base_dir)), enforce_root_(enforce_root) {}

    bool prepare_staging_dir(std::string& dir_out, std::string& err_out) override {
        dir_out.clear();
        err_out.clear();
        if (base_dir_.empty()) {
            err_out = "base directory is empty";
            return false;
        }

        struct stat st{};
        if (::lstat(base_dir_.c_str(), &st) != 0) {
            if (errno != ENOENT) {
                err_out = std::string("lstat base dir failed: ") + std::strerror(errno);
                return false;
            }
            std::error_code ec;
            fs::create_directories(fs::path(base_dir_), ec);
            if (ec || ::lstat(base_dir_.c_str(), &st) != 0) {
                err_out = "cannot create base directory";
                return false;
            }
        }
        if (S_ISLNK(st.st_mode) || !S_ISDIR(st.st_mode)) {
            err_out = "base directory is a symlink or not a directory";
            return false;
        }

        const std::string updates_dir = (fs::path(base_dir_) / "updates").string();
        if (::lstat(updates_dir.c_str(), &st) != 0) {
            if (errno != ENOENT) {
                err_out = std::string("lstat staging dir failed: ") + std::strerror(errno);
                return false;
            }
            if (::mkdir(updates_dir.c_str(), 0700) != 0) {
                err_out = std::string("mkdir staging dir failed: ") + std::strerror(errno);
                return false;
            }
            if (::lstat(updates_dir.c_str(), &st) != 0) {
                err_out = "lstat after mkdir failed";
                return false;
            }
        }
        if (S_ISLNK(st.st_mode) || !S_ISDIR(st.st_mode)) {
            err_out = "staging directory is a symlink or not a directory";
            return false;
        }
        if (enforce_root_ && st.st_uid != 0) {
            err_out = "staging directory is not owned by root";
            return false;
        }
        if (::chmod(updates_dir.c_str(), 0700) != 0) {
            err_out = std::string("chmod 0700 staging dir failed: ") + std::strerror(errno);
            return false;
        }

        // Clean stale regular files; refuse unexpected symlinks or subdirectories.
        DIR* dp = ::opendir(updates_dir.c_str());
        if (!dp) {
            err_out = std::string("opendir staging dir failed: ") + std::strerror(errno);
            return false;
        }
        while (const dirent* ent = ::readdir(dp)) {
            const std::string name(ent->d_name);
            if (name == "." || name == "..") continue;
            const std::string full = updates_dir + "/" + name;
            struct stat est{};
            if (::lstat(full.c_str(), &est) != 0 || S_ISLNK(est.st_mode) || S_ISDIR(est.st_mode)) {
                ::closedir(dp);
                err_out = "unexpected symlink or directory inside staging dir";
                return false;
            }
            ::unlink(full.c_str());
        }
        ::closedir(dp);

        dir_out = updates_dir;
        return true;
    }

    bool launch_upgrade(const std::string& installer_path, const std::string& version,
                        std::string& err_out) override {
        err_out.clear();
        struct stat st{};
        if (::lstat(installer_path.c_str(), &st) != 0 || S_ISLNK(st.st_mode) || !S_ISREG(st.st_mode)) {
            err_out = "installer missing or not a regular file";
            return false;
        }

        const std::string updates_dir = (fs::path(base_dir_) / "updates").string();
        std::error_code ec1, ec2;
        const auto canon_updates = fs::weakly_canonical(fs::path(updates_dir), ec1);
        const auto canon_parent = fs::weakly_canonical(fs::path(installer_path).parent_path(), ec2);
        if (ec1 || ec2 || canon_updates != canon_parent) {
            err_out = "installer is outside staging directory";
            return false;
        }

        const std::string systemd_run = find_systemd_run();
        if (systemd_run.empty()) {
            err_out = "systemd-run not found";
            return false;
        }
        if (::access("/usr/bin/dpkg", X_OK) != 0) {
            err_out = "/usr/bin/dpkg not found";
            return false;
        }

        const auto argv = build_linux_upgrade_argv(systemd_run, installer_path, version);
        const int rc = run_program(argv);
        if (rc != 0) {
            err_out = "systemd-run failed with exit code " + std::to_string(rc);
            return false;
        }
        return true;
    }

private:
    std::string base_dir_;
    bool enforce_root_ = true;
};

}  // namespace

std::vector<std::string> build_linux_upgrade_argv(const std::string& systemd_run_path,
                                                  const std::string& installer_path, const std::string& version) {
    return {
        systemd_run_path,
        "--unit=xephyguard-upgrade-" + sanitize_unit_version(version),
        "--collect",
        "--no-block",
        "/usr/bin/dpkg",
        "-i",
        installer_path,
    };
}

std::unique_ptr<IAgentUpgrader> make_agent_upgrader() {
    return std::make_unique<LinuxAgentUpgrader>(default_data_dir(), true);
}

}  // namespace xg::lnx
