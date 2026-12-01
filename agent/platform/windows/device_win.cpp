// USB device arrival/removal via Session 0-safe CM_Register_Notification (cfgmgr32.dll),
// plus SetupAPI enumeration of already-connected USB devices and removable disks with parent VID/PID resolution.
#include "win_common.hpp"  // must precede other Windows SDK headers
#include <cfgmgr32.h>
#include <initguid.h>
#include <setupapi.h>
#include <usbiodef.h>
#include <winioctl.h>

#include <atomic>
#include <cctype>
#include <cstddef>
#include <map>
#include <mutex>
#include <optional>
#include <set>
#include <vector>

#include "xg/crypto.hpp"
#include "xg/util.hpp"

namespace xg::win {
namespace {

bool is_hex4(const std::string& s, size_t pos) {
    if (pos + 4 > s.size()) return false;
    for (size_t i = 0; i < 4; ++i) {
        if (!std::isxdigit(static_cast<unsigned char>(s[pos + i]))) return false;
    }
    return true;
}

bool extract_vid_pid(const std::string& text, std::string& vid_out, std::string& pid_out) {
    const auto lo = to_lower(text);
    const auto vpos = lo.find("vid_");
    const auto ppos = lo.find("pid_");
    bool found = false;
    if (vid_out.empty() && vpos != std::string::npos && is_hex4(lo, vpos + 4)) {
        vid_out = lo.substr(vpos + 4, 4);
        found = true;
    }
    if (pid_out.empty() && ppos != std::string::npos && is_hex4(lo, ppos + 4)) {
        pid_out = lo.substr(ppos + 4, 4);
        found = true;
    }
    return found || (!vid_out.empty() && !pid_out.empty());
}

std::string symbolic_link_to_instance_id(const std::string& sym_link) {
    std::string s = sym_link;
    if (s.rfind("\\\\?\\", 0) == 0 || s.rfind("\\\\.\\", 0) == 0) s.erase(0, 4);
    const size_t guid_pos = s.find("#{");
    if (guid_pos != std::string::npos) s.erase(guid_pos);
    for (char& c : s) {
        if (c == '#') c = '\\';
    }
    return s;
}

void resolve_vid_pid_from_devinst(DEVINST dev_inst, std::string& vid_out, std::string& pid_out) {
    if (!dev_inst || (!vid_out.empty() && !pid_out.empty())) return;
    DEVINST cur = dev_inst;
    for (int depth = 0; depth < 6 && (vid_out.empty() || pid_out.empty()); ++depth) {
        wchar_t id_buf[MAX_DEVICE_ID_LEN]{};
        if (CM_Get_Device_IDW(cur, id_buf, MAX_DEVICE_ID_LEN, 0) == CR_SUCCESS) {
            extract_vid_pid(to_utf8(id_buf), vid_out, pid_out);
            if (!vid_out.empty() && !pid_out.empty()) break;
        }
        DEVINST parent = 0;
        if (CM_Get_Parent(&parent, cur, 0) != CR_SUCCESS || parent == 0 || parent == cur) break;
        cur = parent;
    }
}

void resolve_vid_pid_from_sym_link(const std::string& sym_link, std::string& vid_out, std::string& pid_out) {
    if (!vid_out.empty() && !pid_out.empty()) return;
    const std::string inst_id = symbolic_link_to_instance_id(sym_link);
    if (inst_id.empty()) return;
    std::wstring wide_id = to_wide(inst_id);
    DEVINST dev_inst = 0;
    if (CM_Locate_DevNodeW(&dev_inst, wide_id.data(), CM_LOCATE_DEVNODE_NORMAL) != CR_SUCCESS) {
        if (CM_Locate_DevNodeW(&dev_inst, wide_id.data(), CM_LOCATE_DEVNODE_PHANTOM) != CR_SUCCESS) return;
    }
    resolve_vid_pid_from_devinst(dev_inst, vid_out, pid_out);
}

std::optional<DeviceInfo> parse_device_path(const std::string& name, const char* action, const GUID& cls) {
    // \\?\USB#VID_18D1&PID_4EE7#SERIAL#{guid}  or  \\?\USBSTOR#Disk&Ven_...#...
    DeviceInfo d;
    d.action = action;
    d.subsystem = "usb";
    const auto up = to_lower(name);
    extract_vid_pid(up, d.vendor_id, d.product_id);
    auto parts = split(name, '#');
    if (parts.size() >= 3) d.serial_hash = crypto::sha256_hex(parts[2]).substr(0, 16);
    if (IsEqualGUID(cls, GUID_DEVINTERFACE_DISK)) {
        if (up.find("usbstor") == std::string::npos) return std::nullopt;  // internal disks
        d.devclass = "usb_storage";
        d.model = parts.size() >= 2 ? parts[1] : "";
    } else {
        d.devclass = "usb_device";
    }
    return d;
}

class DeviceMonitor final : public IDeviceMonitor {
public:
    ~DeviceMonitor() override { stop(); }

    std::vector<DeviceInfo> scan() override {
        std::vector<DeviceInfo> out;
        std::set<std::string> seen_keys;
        for (const GUID& g : {GUID_DEVINTERFACE_DISK, GUID_DEVINTERFACE_USB_DEVICE}) {
            HDEVINFO hdi = SetupDiGetClassDevsW(&g, nullptr, nullptr, DIGCF_PRESENT | DIGCF_DEVICEINTERFACE);
            if (hdi == INVALID_HANDLE_VALUE) continue;
            SP_DEVICE_INTERFACE_DATA ifd{};
            ifd.cbSize = sizeof ifd;
            for (DWORD idx = 0; SetupDiEnumDeviceInterfaces(hdi, nullptr, &g, idx, &ifd); ++idx) {
                DWORD req = 0;
                SetupDiGetDeviceInterfaceDetailW(hdi, &ifd, nullptr, 0, &req, nullptr);
                if (req < sizeof(SP_DEVICE_INTERFACE_DETAIL_DATA_W) || req > 16384) continue;
                std::vector<BYTE> buf(req);
                auto* det = reinterpret_cast<SP_DEVICE_INTERFACE_DETAIL_DATA_W*>(buf.data());
                det->cbSize = sizeof(SP_DEVICE_INTERFACE_DETAIL_DATA_W);
                SP_DEVINFO_DATA dev_info{};
                dev_info.cbSize = sizeof dev_info;
                if (!SetupDiGetDeviceInterfaceDetailW(hdi, &ifd, det, req, nullptr, &dev_info)) continue;
                const std::string path = to_utf8(det->DevicePath);
                auto d = parse_device_path(path, "present", g);
                if (!d) continue;
                if (d->devclass == "usb_storage" && (d->vendor_id.empty() || d->product_id.empty())) {
                    resolve_vid_pid_from_devinst(dev_info.DevInst, d->vendor_id, d->product_id);
                    if (!d->vendor_id.empty() || !d->product_id.empty()) cache_vid_pid(path, d->vendor_id, d->product_id);
                }
                const std::string key = d->devclass + ":" + d->vendor_id + ":" + d->product_id + ":" + d->serial_hash;
                if (seen_keys.insert(key).second) out.push_back(std::move(*d));
            }
            SetupDiDestroyDeviceInfoList(hdi);
        }
        return out;
    }

    bool start(std::function<void(const DeviceInfo&)> cb) override {
        stop();
        cb_ = std::move(cb);
        stopped_.store(false);
        std::vector<HCMNOTIFICATION> registered;
        for (const GUID& g : {GUID_DEVINTERFACE_USB_DEVICE, GUID_DEVINTERFACE_DISK}) {
            CM_NOTIFY_FILTER filter{};
            filter.cbSize = sizeof(filter);
            filter.FilterType = CM_NOTIFY_FILTER_TYPE_DEVICEINTERFACE;
            filter.u.DeviceInterface.ClassGuid = g;
            HCMNOTIFICATION h = nullptr;
            if (CM_Register_Notification(&filter, this, &DeviceMonitor::cm_callback, &h) == CR_SUCCESS && h) {
                registered.push_back(h);
            }
        }
        {
            std::lock_guard lk(mu_);
            handles_ = std::move(registered);
            return !handles_.empty();
        }
    }

    void stop() override {
        stopped_.store(true);
        std::vector<HCMNOTIFICATION> to_close;
        {
            std::lock_guard lk(mu_);
            to_close = std::move(handles_);
        }
        // Unregister outside mu_: CM_Unregister_Notification blocks until any in-flight callback finishes.
        for (HCMNOTIFICATION h : to_close) {
            if (h) CM_Unregister_Notification(h);
        }
        cb_ = nullptr;
    }

private:
    static DWORD CALLBACK cm_callback(HCMNOTIFICATION /*hNotify*/, PVOID ctx, CM_NOTIFY_ACTION action,
                                      PCM_NOTIFY_EVENT_DATA data, DWORD data_size) {
        auto* self = static_cast<DeviceMonitor*>(ctx);
        if (!self || self->stopped_.load() || !data) return ERROR_SUCCESS;
        if (action != CM_NOTIFY_ACTION_DEVICEINTERFACEARRIVAL && action != CM_NOTIFY_ACTION_DEVICEINTERFACEREMOVAL)
            return ERROR_SUCCESS;
        if (data->FilterType != CM_NOTIFY_FILTER_TYPE_DEVICEINTERFACE) return ERROR_SUCCESS;
        const size_t link_off = offsetof(CM_NOTIFY_EVENT_DATA, u.DeviceInterface.SymbolicLink);
        if (data_size < link_off + sizeof(WCHAR)) return ERROR_SUCCESS;
        const size_t max_chars = (data_size - link_off) / sizeof(WCHAR);
        const wchar_t* sym = data->u.DeviceInterface.SymbolicLink;
        const size_t len = wcsnlen(sym, max_chars);
        if (len == 0) return ERROR_SUCCESS;
        self->handle(to_utf8(std::wstring(sym, len)), action == CM_NOTIFY_ACTION_DEVICEINTERFACEARRIVAL,
                     data->u.DeviceInterface.ClassGuid);
        return ERROR_SUCCESS;
    }

    void cache_vid_pid(const std::string& path, const std::string& vid, const std::string& pid) {
        std::lock_guard lk(cache_mu_);
        if (vid_pid_cache_.size() >= 256) vid_pid_cache_.clear();
        vid_pid_cache_[to_lower(path)] = {vid, pid};
    }

    void handle(const std::string& name, bool arrival, const GUID& cls) {
        auto d = parse_device_path(name, arrival ? "add" : "remove", cls);
        if (!d) return;
        if (d->devclass == "usb_storage" && (d->vendor_id.empty() || d->product_id.empty())) {
            resolve_vid_pid_from_sym_link(name, d->vendor_id, d->product_id);
            if (d->vendor_id.empty() && d->product_id.empty()) {
                std::lock_guard lk(cache_mu_);
                if (auto it = vid_pid_cache_.find(to_lower(name)); it != vid_pid_cache_.end()) {
                    d->vendor_id = it->second.first;
                    d->product_id = it->second.second;
                }
            } else if (arrival) {
                cache_vid_pid(name, d->vendor_id, d->product_id);
            }
            if (!arrival) {
                std::lock_guard lk(cache_mu_);
                vid_pid_cache_.erase(to_lower(name));
            }
        }
        if (!stopped_.load() && cb_) cb_(*d);
    }

    std::function<void(const DeviceInfo&)> cb_;
    std::atomic<bool> stopped_{true};
    std::mutex mu_;
    std::vector<HCMNOTIFICATION> handles_;
    std::mutex cache_mu_;
    std::map<std::string, std::pair<std::string, std::string>> vid_pid_cache_;
};

}  // namespace

std::string device_path_to_instance_id_for_tests(const std::string& sym_link) {
    return symbolic_link_to_instance_id(sym_link);
}

bool extract_usb_vid_pid_for_tests(const std::string& id, std::string& vid, std::string& pid) {
    return extract_vid_pid(id, vid, pid);
}

std::optional<DeviceInfo> parse_usbstor_with_parent_for_tests(const std::string& sym_link, const char* action,
                                                              const std::string& parent_dev_id) {
    auto d = parse_device_path(sym_link, action, GUID_DEVINTERFACE_DISK);
    if (d && (d->vendor_id.empty() || d->product_id.empty())) {
        extract_vid_pid(parent_dev_id, d->vendor_id, d->product_id);
    }
    return d;
}

std::unique_ptr<IDeviceMonitor> make_device_monitor() { return std::make_unique<DeviceMonitor>(); }

}  // namespace xg::win
