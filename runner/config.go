package main

import (
	"context"
	"net"
	"net/netip"
	"os"
	"os/exec"
	"regexp"
	"strings"
	"time"
)

// Hard ceilings matching F132 / PistonClient.php. Requests may lower limits, never raise them.
const (
	DefaultAddr          = "127.0.0.1:2000"
	DefaultSlots         = 8
	MaxSlots             = 32
	DefaultProfilePrefix = "XephyGuard.CodeRunner.Slot"

	MaxRunCPUMS           = 3000
	MaxRunWallMS          = 5000
	MaxRunMemoryBytes     = 256 * 1024 * 1024
	MaxRunProcesses       = 1
	MaxCompileCPUMS       = 10000
	MaxCompileWallMS      = 10000
	MaxCompileMemoryBytes = 512 * 1024 * 1024
	MaxCompileProcesses   = 64
	OutputMaxBytes        = 64 * 1024

	MinTimeMS      = 50
	MinMemoryBytes = 16 * 1024 * 1024

	MaxRequestBodyBytes = 2 * 1024 * 1024
	MaxFilesPerRequest  = 16
	MaxTotalSourceBytes = 1024 * 1024
	MaxStdinBytes       = 1024 * 1024
	MaxRunArgs          = 32
	MaxArgBytes         = 4096

	CPUPollInterval     = 50 * time.Millisecond
	versionProbeTimeout = 15 * time.Second
)

// Config holds the runner service configuration.
type Config struct {
	Addr          string
	WorkDir       string
	Slots         int
	ProfilePrefix string

	GCC    string
	GXX    string
	Python string
	Javac  string
	Java   string

	CVersion      string
	CPPVersion    string
	PythonVersion string
	JavaVersion   string
}

// Runtime describes an installed language runtime (Piston GET /api/v2/runtimes entry).
type Runtime struct {
	Language string   `json:"language"`
	Version  string   `json:"version"`
	Aliases  []string `json:"aliases"`
}

func clampInt(v, minVal, maxVal int) int {
	if v <= 0 || v > maxVal {
		return maxVal
	}
	if v < minVal {
		return minVal
	}
	return v
}

func clampInt64(v, minVal, maxVal int64) int64 {
	if v <= 0 || v > maxVal {
		return maxVal
	}
	if v < minVal {
		return minVal
	}
	return v
}

// isLoopbackAddr reports whether addr binds loopback only (127.0.0.0/8, ::1 or localhost).
func isLoopbackAddr(addr string) bool {
	host, _, err := net.SplitHostPort(addr)
	if err != nil || host == "" {
		return false
	}
	if host == "localhost" {
		return true
	}
	ip, err := netip.ParseAddr(host)
	return err == nil && ip.IsLoopback()
}

var semverRe = regexp.MustCompile(`\b(\d+\.\d+(?:\.\d+)?)\b`)

func detectVersion(exe string, args ...string) string {
	if exe == "" {
		return ""
	}
	// Once at startup. 15 s, not 3: the first java.exe / jvm.dll launch after install waits for Defender's scan,
	// and the 3 s probe was killed silently, so the installed runner reported Java as 0.0.0 (R.6).
	ctx, cancel := context.WithTimeout(context.Background(), versionProbeTimeout)
	defer cancel()
	out, err := exec.CommandContext(ctx, exe, args...).CombinedOutput()
	if err != nil && len(out) == 0 {
		return "0.0.0"
	}
	if m := semverRe.FindSubmatch(out); len(m) == 2 {
		ver := string(m[1])
		if strings.Count(ver, ".") == 1 {
			ver += ".0"
		}
		return ver
	}
	return "0.0.0"
}

func fileExists(path string) bool {
	if path == "" {
		return false
	}
	info, err := os.Stat(path)
	return err == nil && !info.IsDir()
}

// DiscoverRuntimes builds the runtime map from configured executable paths.
func DiscoverRuntimes(cfg Config) []Runtime {
	var out []Runtime
	if fileExists(cfg.GCC) {
		v := strings.TrimSpace(cfg.CVersion)
		if v == "" {
			v = detectVersion(cfg.GCC, "--version")
		}
		out = append(out, Runtime{Language: "c", Version: v, Aliases: []string{"gcc"}})
	}
	if fileExists(cfg.GXX) {
		v := strings.TrimSpace(cfg.CPPVersion)
		if v == "" {
			v = detectVersion(cfg.GXX, "--version")
		}
		out = append(out, Runtime{Language: "c++", Version: v, Aliases: []string{"cpp", "g++"}})
	}
	if fileExists(cfg.Python) {
		v := strings.TrimSpace(cfg.PythonVersion)
		if v == "" {
			v = detectVersion(cfg.Python, "--version")
		}
		out = append(out, Runtime{Language: "python", Version: v, Aliases: []string{"py", "python3"}})
	}
	if fileExists(cfg.Javac) && fileExists(cfg.Java) {
		v := strings.TrimSpace(cfg.JavaVersion)
		if v == "" {
			v = detectVersion(cfg.Java, "-version")
		}
		out = append(out, Runtime{Language: "java", Version: v, Aliases: []string{}})
	}
	return out
}
