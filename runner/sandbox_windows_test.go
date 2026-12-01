//go:build windows

package main

import (
	"context"
	"fmt"
	"net/http"
	"net/http/httptest"
	"os"
	"os/exec"
	"path/filepath"
	"strings"
	"testing"
	"time"
	"unicode/utf8"
)

const testProbeSource = `package main

import (
	"fmt"
	"io"
	"net"
	"os"
	"os/exec"
	"strconv"
	"strings"
	"syscall"
	"time"
)

func main() {
	if len(os.Args) < 2 {
		os.Exit(2)
	}
	switch os.Args[1] {
	case "echo":
		in, _ := io.ReadAll(os.Stdin)
		os.Stdout.Write(in)
		fmt.Fprint(os.Stderr, "err-ok")
	case "exit42":
		os.Exit(42)
	case "readfile":
		b, err := os.ReadFile(os.Args[2])
		if err != nil {
			fmt.Fprintln(os.Stderr, err)
			os.Exit(1)
		}
		os.Stdout.Write(b)
	case "writefile":
		if err := os.WriteFile(os.Args[2], []byte("slot-ok"), 0o600); err != nil {
			fmt.Fprintln(os.Stderr, err)
			os.Exit(1)
		}
		fmt.Print("wrote")
	case "mktemp":
		f, err := os.CreateTemp("", "xg-ac-*")
		if err != nil {
			fmt.Fprintln(os.Stderr, err)
			os.Exit(1)
		}
		name := f.Name()
		_ = f.Close()
		fmt.Print(name)
	case "dial":
		conn, err := net.DialTimeout("tcp", os.Args[2], 2*time.Second)
		if err != nil {
			fmt.Fprintln(os.Stderr, err)
			os.Exit(1)
		}
		conn.Close()
		fmt.Print("connected")
	case "spawn":
		cmd := exec.Command(os.Args[2], os.Args[3:]...)
		cmd.Stdin = os.Stdin
		out, err := cmd.CombinedOutput()
		if err != nil {
			fmt.Fprintln(os.Stderr, err)
			os.Exit(1)
		}
		os.Stdout.Write(out)
	case "spawn-detached":
		cmd := exec.Command(os.Args[2], os.Args[3:]...)
		cmd.Stdin = os.Stdin
		cmd.SysProcAttr = &syscall.SysProcAttr{CreationFlags: 0x00000008}
		out, err := cmd.CombinedOutput()
		if err != nil {
			fmt.Fprintln(os.Stderr, err)
			os.Exit(1)
		}
		os.Stdout.Write(out)
	case "spin":
		var x uint64
		for {
			x++
			if x == 1<<63 {
				fmt.Println(x)
			}
		}
	case "sleep":
		ms, _ := strconv.Atoi(os.Args[2])
		time.Sleep(time.Duration(ms) * time.Millisecond)
		fmt.Print("slept")
	case "flood-stdout":
		chunk := strings.Repeat("é", 4096)
		for i := 0; i < 64; i++ {
			os.Stdout.WriteString(chunk)
		}
	case "flood-stderr":
		chunk := strings.Repeat("€", 4096)
		for i := 0; i < 64; i++ {
			os.Stderr.WriteString(chunk)
		}
	case "oom":
		mb, _ := strconv.Atoi(os.Args[2])
		b := make([]byte, mb*1024*1024)
		for j := 0; j < len(b); j += 4096 {
			b[j] = byte(j)
		}
		fmt.Printf("alloc=%d", len(b))
	case "console":
		k32 := syscall.NewLazyDLL("kernel32.dll")
		r1, _, _ := k32.NewProc("GetConsoleWindow").Call()
		fmt.Printf("hwnd=%d", r1)
	}
}
`

func grantDirToSID(t *testing.T, dir, sid, perm string) {
	t.Helper()
	cmd := exec.Command("icacls.exe", dir, "/grant", "*"+sid+":(OI)(CI)("+perm+")", "/Q")
	if out, err := cmd.CombinedOutput(); err != nil {
		t.Fatalf("icacls %s (%s): %v: %s", dir, sid, err, string(out))
	}
}

func buildProbeBinary(t *testing.T, binDir string) string {
	t.Helper()
	srcDir := t.TempDir()
	srcFile := filepath.Join(srcDir, "main.go")
	if err := os.WriteFile(srcFile, []byte(testProbeSource), 0o600); err != nil {
		t.Fatalf("write probe source: %v", err)
	}
	outExe := filepath.Join(binDir, "probe.exe")
	cmd := exec.Command("go", "build", "-o", outExe, srcFile)
	cmd.Env = append(os.Environ(), "CGO_ENABLED=0")
	if out, err := cmd.CombinedOutput(); err != nil {
		t.Fatalf("go build probe: %v\n%s", err, string(out))
	}
	return outExe
}

func TestWindowsLPACSandbox(t *testing.T) {
	prefix := fmt.Sprintf("XephyGuard.TestRunner.%d.%d", os.Getpid(), time.Now().UnixNano()%100000)
	sb, err := newWindowsLPACSandbox(prefix, 2)
	if err != nil {
		t.Fatalf("newWindowsLPACSandbox: %v", err)
	}
	t.Cleanup(func() {
		_ = sb.Close()
		for i := 0; i < 2; i++ {
			_ = deleteAppContainerProfile(slotProfileName(prefix, i))
		}
	})

	sid0 := sb.SlotSID(0)
	sid1 := sb.SlotSID(1)
	if !strings.HasPrefix(sid0, "S-1-15-2-") || !strings.HasPrefix(sid1, "S-1-15-2-") || sid0 == sid1 {
		t.Fatalf("unexpected slot SIDs: slot0=%q slot1=%q", sid0, sid1)
	}
	derived, err := DeriveSlotSIDs(prefix, 2)
	if err != nil || derived[0] != sid0 || derived[1] != sid1 {
		t.Fatalf("DeriveSlotSIDs mismatch: got=%v err=%v", derived, err)
	}

	root := t.TempDir()
	binDir := filepath.Join(root, "bin")
	slot0Dir := filepath.Join(root, "slot-0")
	slot1Dir := filepath.Join(root, "slot-1")
	secretDir := filepath.Join(root, "secret")
	for _, d := range []string{binDir, slot0Dir, slot1Dir, secretDir} {
		if err := os.MkdirAll(d, 0o700); err != nil {
			t.Fatalf("mkdir %s: %v", d, err)
		}
	}

	probe := buildProbeBinary(t, binDir)
	grantDirToSID(t, binDir, sid0, "RX")
	grantDirToSID(t, binDir, sid1, "RX")
	grantDirToSID(t, slot0Dir, sid0, "M")
	grantDirToSID(t, slot1Dir, sid1, "M")

	secretFile := filepath.Join(secretDir, "secret.txt")
	if err := os.WriteFile(secretFile, []byte("TOP-SECRET"), 0o600); err != nil {
		t.Fatalf("write secret: %v", err)
	}
	slot1Secret := filepath.Join(slot1Dir, "other-slot.txt")
	if err := os.WriteFile(slot1Secret, []byte("SLOT1-SECRET"), 0o600); err != nil {
		t.Fatalf("write slot1 secret: %v", err)
	}

	baseLimits := func(allowChild bool) Limits {
		maxProc := 1
		if allowChild {
			maxProc = 16
		}
		return Limits{
			CPULimit:            3 * time.Second,
			WallLimit:           5 * time.Second,
			MemoryBytes:         256 * 1024 * 1024,
			MaxProcesses:        maxProc,
			OutputMaxBytes:      OutputMaxBytes,
			AllowChildProcesses: allowChild,
		}
	}

	runProbe := func(t *testing.T, slot int, workDir string, lim Limits, stdin string, args ...string) ExecResult {
		t.Helper()
		res, err := sb.Run(context.Background(), slot, ExecSpec{
			App:     probe,
			Args:    append([]string{probe}, args...),
			WorkDir: workDir,
			Env:     baseEnv(workDir, ""),
			Stdin:   []byte(stdin),
			Limits:  lim,
		})
		if err != nil {
			t.Fatalf("sb.Run(%v): %v", args, err)
		}
		return res
	}

	t.Run("stdin_stdout_stderr_and_detached_console", func(t *testing.T) {
		res := runProbe(t, 0, slot0Dir, baseLimits(false), "hello-lpac\n", "echo")
		if res.Reason != StopNormal || res.ExitCode != 0 {
			t.Fatalf("unexpected result: %+v stderr=%q", res, string(res.Stderr))
		}
		if string(res.Stdout) != "hello-lpac\n" || string(res.Stderr) != "err-ok" {
			t.Fatalf("stdout=%q stderr=%q", string(res.Stdout), string(res.Stderr))
		}

		resCon := runProbe(t, 0, slot0Dir, baseLimits(false), "", "console")
		if resCon.ExitCode != 0 || string(resCon.Stdout) != "hwnd=0" {
			t.Fatalf("expected detached process (hwnd=0), got code=%d out=%q", resCon.ExitCode, string(resCon.Stdout))
		}
	})

	t.Run("nonzero_exit_code", func(t *testing.T) {
		res := runProbe(t, 0, slot0Dir, baseLimits(false), "", "exit42")
		if res.Reason != StopNormal || res.ExitCode != 42 {
			t.Fatalf("got reason=%v code=%d, want normal/42", res.Reason, res.ExitCode)
		}
	})

	t.Run("lpac_filesystem_isolation", func(t *testing.T) {
		// Slot 0 can write inside its own slot folder.
		ownFile := filepath.Join(slot0Dir, "own.txt")
		resOwn := runProbe(t, 0, slot0Dir, baseLimits(false), "", "writefile", ownFile)
		if resOwn.ExitCode != 0 || string(resOwn.Stdout) != "wrote" {
			t.Fatalf("slot 0 failed to write own dir: code=%d stderr=%q", resOwn.ExitCode, string(resOwn.Stderr))
		}
		// Slot 0 can create temp files via TEMP (rewritten by Windows AppContainer to <slot>\Packages\...\AC\Temp).
		resTmp := runProbe(t, 0, slot0Dir, baseLimits(false), "", "mktemp")
		if resTmp.ExitCode != 0 || !strings.HasPrefix(strings.ToLower(string(resTmp.Stdout)), strings.ToLower(slot0Dir)) {
			t.Fatalf("mktemp inside LPAC failed or escaped slot dir: code=%d out=%q err=%q",
				resTmp.ExitCode, string(resTmp.Stdout), string(resTmp.Stderr))
		}
		// Slot 0 cannot read a folder without its SID.
		resSec := runProbe(t, 0, slot0Dir, baseLimits(false), "", "readfile", secretFile)
		if resSec.ExitCode == 0 || strings.Contains(string(resSec.Stdout), "TOP-SECRET") {
			t.Fatalf("LPAC escaped to read secret file! stdout=%q", string(resSec.Stdout))
		}
		// Slot 0 cannot read slot 1's folder.
		resCross := runProbe(t, 0, slot0Dir, baseLimits(false), "", "readfile", slot1Secret)
		if resCross.ExitCode == 0 || strings.Contains(string(resCross.Stdout), "SLOT1-SECRET") {
			t.Fatalf("slot 0 read slot 1's file! stdout=%q", string(resCross.Stdout))
		}
	})

	t.Run("lpac_network_blocked", func(t *testing.T) {
		srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, _ *http.Request) {
			_, _ = w.Write([]byte("ok"))
		}))
		defer srv.Close()
		addr := strings.TrimPrefix(srv.URL, "http://")

		res := runProbe(t, 0, slot0Dir, baseLimits(false), "", "dial", addr)
		if res.ExitCode == 0 || strings.Contains(string(res.Stdout), "connected") {
			t.Fatalf("LPAC process reached loopback server %s!", addr)
		}
	})

	t.Run("child_process_policy_run_blocked_compile_allowed", func(t *testing.T) {
		resBlocked := runProbe(t, 0, slot0Dir, baseLimits(false), "", "spawn-detached", probe, "console")
		if resBlocked.ExitCode == 0 {
			t.Fatalf("run stage unexpectedly spawned child process: out=%q", string(resBlocked.Stdout))
		}

		resAllowed := runProbe(t, 0, slot0Dir, baseLimits(true), "", "spawn", probe, "console")
		if resAllowed.ExitCode != 0 || string(resAllowed.Stdout) != "hwnd=0" {
			t.Fatalf("compile stage failed to spawn child process: code=%d out=%q err=%q",
				resAllowed.ExitCode, string(resAllowed.Stdout), string(resAllowed.Stderr))
		}
	})

	t.Run("cpu_limit_polled_every_50ms", func(t *testing.T) {
		lim := baseLimits(false)
		lim.CPULimit = 250 * time.Millisecond
		lim.WallLimit = 4 * time.Second
		res := runProbe(t, 0, slot0Dir, lim, "", "spin")
		if res.Reason != StopCPULimit {
			t.Fatalf("reason=%v want StopCPULimit (cpu=%v wall=%v)", res.Reason, res.CPUTime, res.WallTime)
		}
		if res.WallTime > 2*time.Second {
			t.Fatalf("CPU limit killed too slowly: wall=%v", res.WallTime)
		}
	})

	t.Run("wall_clock_limit", func(t *testing.T) {
		lim := baseLimits(false)
		lim.CPULimit = 3 * time.Second
		lim.WallLimit = 300 * time.Millisecond
		res := runProbe(t, 0, slot0Dir, lim, "", "sleep", "3000")
		if res.Reason != StopWallLimit {
			t.Fatalf("reason=%v want StopWallLimit (wall=%v)", res.Reason, res.WallTime)
		}
	})

	t.Run("output_caps_stdout_and_stderr", func(t *testing.T) {
		resOut := runProbe(t, 0, slot0Dir, baseLimits(false), "", "flood-stdout")
		if resOut.Reason != StopStdoutLimit {
			t.Fatalf("stdout flood reason=%v want StopStdoutLimit", resOut.Reason)
		}
		stOut := toStageResult(resOut, false, OutputMaxBytes)
		if len(stOut.Stdout) > OutputMaxBytes || !utf8.ValidString(stOut.Stdout) {
			t.Fatalf("invalid capped stdout: len=%d valid=%v", len(stOut.Stdout), utf8.ValidString(stOut.Stdout))
		}

		resErr := runProbe(t, 0, slot0Dir, baseLimits(false), "", "flood-stderr")
		if resErr.Reason != StopStderrLimit {
			t.Fatalf("stderr flood reason=%v want StopStderrLimit", resErr.Reason)
		}
		stErr := toStageResult(resErr, false, OutputMaxBytes)
		if len(stErr.Stderr) > OutputMaxBytes || !utf8.ValidString(stErr.Stderr) {
			t.Fatalf("invalid capped stderr: len=%d valid=%v", len(stErr.Stderr), utf8.ValidString(stErr.Stderr))
		}
	})

	t.Run("job_memory_limit", func(t *testing.T) {
		lim := baseLimits(false)
		lim.MemoryBytes = 64 * 1024 * 1024
		res := runProbe(t, 0, slot0Dir, lim, "", "oom", "180")
		if res.Reason == StopWallLimit || res.Reason == StopCPULimit {
			t.Fatalf("expected memory failure, got timeout: reason=%v wall=%v stderr=%q", res.Reason, res.WallTime, string(res.Stderr))
		}
		if res.Reason == StopNormal && res.ExitCode == 0 {
			t.Fatalf("process allocated 180 MB inside 64 MB job limit! stdout=%q", string(res.Stdout))
		}
	})
}
