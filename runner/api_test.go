package main

import (
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"strings"
	"sync"
	"testing"
	"time"
	"unicode/utf8"
)

type fakeSandbox struct {
	mu    sync.Mutex
	calls []fakeCall
	fn    func(ctx context.Context, slot int, spec ExecSpec) (ExecResult, error)
}

type fakeCall struct {
	slot int
	spec ExecSpec
}

func (f *fakeSandbox) Run(ctx context.Context, slot int, spec ExecSpec) (ExecResult, error) {
	f.mu.Lock()
	f.calls = append(f.calls, fakeCall{slot: slot, spec: spec})
	fn := f.fn
	f.mu.Unlock()
	if fn != nil {
		return fn(ctx, slot, spec)
	}
	return ExecResult{Stdout: []byte("ok\n"), ExitCode: 0, WallTime: 12 * time.Millisecond}, nil
}

func (f *fakeSandbox) Close() error { return nil }

func newTestRunner(t *testing.T, sb Sandbox, slots int) *Runner {
	t.Helper()
	cfg := Config{
		WorkDir: t.TempDir(),
		Slots:   slots,
		GCC:     `/tools/mingw/bin/gcc.exe`,
		GXX:     `/tools/mingw/bin/g++.exe`,
		Python:  `/tools/python/python.exe`,
		Javac:   `/tools/jdk/bin/javac.exe`,
		Java:    `/tools/jdk/bin/java.exe`,
	}
	runtimes := []Runtime{
		{Language: "c", Version: "14.2.0", Aliases: []string{"gcc"}},
		{Language: "c++", Version: "14.2.0", Aliases: []string{"cpp", "g++"}},
		{Language: "python", Version: "3.13.17", Aliases: []string{"py", "python3"}},
		{Language: "java", Version: "21.0.5", Aliases: []string{}},
	}
	r, err := NewRunner(cfg, runtimes, sb)
	if err != nil {
		t.Fatalf("NewRunner: %v", err)
	}
	t.Cleanup(func() { _ = r.Close() })
	return r
}

func postJSON(t *testing.T, h http.Handler, path string, body any) *httptest.ResponseRecorder {
	t.Helper()
	raw, err := json.Marshal(body)
	if err != nil {
		t.Fatalf("marshal: %v", err)
	}
	req := httptest.NewRequest(http.MethodPost, path, bytes.NewReader(raw))
	req.Header.Set("Content-Type", "application/json")
	rec := httptest.NewRecorder()
	h.ServeHTTP(rec, req)
	return rec
}

func TestLoopbackAddr(t *testing.T) {
	valid := []string{"127.0.0.1:2000", "127.0.0.5:2000", "[::1]:2000", "localhost:2000"}
	for _, a := range valid {
		if !isLoopbackAddr(a) {
			t.Errorf("expected loopback for %q", a)
		}
	}
	invalid := []string{":2000", "0.0.0.0:2000", "192.168.1.10:2000", "[::]:2000", "example.com:2000", "bad"}
	for _, a := range invalid {
		if isLoopbackAddr(a) {
			t.Errorf("expected non-loopback for %q", a)
		}
	}
}

func TestRuntimesEndpoint(t *testing.T) {
	r := newTestRunner(t, &fakeSandbox{}, 2)
	rec := httptest.NewRecorder()
	r.Handler().ServeHTTP(rec, httptest.NewRequest(http.MethodGet, "/api/v2/runtimes", nil))
	if rec.Code != http.StatusOK {
		t.Fatalf("status=%d, want 200", rec.Code)
	}
	var got []Runtime
	if err := json.Unmarshal(rec.Body.Bytes(), &got); err != nil {
		t.Fatalf("decode: %v", err)
	}
	if len(got) != 4 {
		t.Fatalf("len(runtimes)=%d, want 4", len(got))
	}
	langs := map[string]bool{}
	for _, rt := range got {
		langs[rt.Language] = true
	}
	for _, want := range []string{"c", "c++", "python", "java"} {
		if !langs[want] {
			t.Errorf("missing runtime %q", want)
		}
	}
}

func TestExecuteCompiledLanguagesAllowCompileChildrenBlockRunChildren(t *testing.T) {
	cases := []struct {
		lang         string
		fileName     string
		wantLang     string
		hasComp      bool
		compChildren bool
		wantFlags    []string
	}{
		{"c", "main.c", "c", true, true, []string{"-static", "-lm"}},
		{"c++", "main.cpp", "c++", true, true, []string{"-static", "-std=c++17"}},
		{"cpp", "main.cpp", "c++", true, true, []string{"-static"}},
		{"java", "Main.java", "java", true, false, []string{"-J-XX:+UseSerialGC"}},
		{"python", "main.py", "python", false, false, []string{"-B", "-E", "-s", "-X", "utf8"}},
	}

	for _, tc := range cases {
		t.Run(tc.lang, func(t *testing.T) {
			sb := &fakeSandbox{}
			r := newTestRunner(t, sb, 2)
			rec := postJSON(t, r.Handler(), "/api/v2/execute", ExecuteRequest{
				Language:           tc.lang,
				Version:            "*",
				Files:              []SourceFile{{Name: tc.fileName, Content: "code"}},
				Stdin:              "hi\n",
				RunTimeout:         999999, // must clamp to 5000
				RunCPUTime:         999999, // must clamp to 3000
				RunMemoryLimit:     999999999999,
				CompileTimeout:     999999,
				CompileCPUTime:     999999,
				CompileMemoryLimit: 999999999999,
			})
			if rec.Code != http.StatusOK {
				t.Fatalf("status=%d body=%s", rec.Code, rec.Body.String())
			}
			var resp ExecuteResponse
			if err := json.Unmarshal(rec.Body.Bytes(), &resp); err != nil {
				t.Fatalf("decode: %v", err)
			}
			if resp.Language != tc.wantLang {
				t.Fatalf("language=%q want %q", resp.Language, tc.wantLang)
			}
			if tc.hasComp {
				if len(sb.calls) != 2 {
					t.Fatalf("calls=%d, want 2 (compile + run)", len(sb.calls))
				}
				cSpec := sb.calls[0].spec
				rSpec := sb.calls[1].spec
				wantMaxProc := MaxRunProcesses
				if tc.compChildren {
					wantMaxProc = MaxCompileProcesses
				}
				if cSpec.Limits.AllowChildProcesses != tc.compChildren || cSpec.Limits.MaxProcesses != wantMaxProc {
					t.Errorf("compile child policy = (%v, %d), want (%v, %d)",
						cSpec.Limits.AllowChildProcesses, cSpec.Limits.MaxProcesses, tc.compChildren, wantMaxProc)
				}
				if rSpec.Limits.AllowChildProcesses || rSpec.Limits.MaxProcesses != MaxRunProcesses {
					t.Errorf("run child policy = (%v, %d), want (false, %d)",
						rSpec.Limits.AllowChildProcesses, rSpec.Limits.MaxProcesses, MaxRunProcesses)
				}
				if cSpec.Limits.CPULimit != msDuration(MaxCompileCPUMS) || cSpec.Limits.MemoryBytes != MaxCompileMemoryBytes {
					t.Errorf("compile limits not clamped: %+v", cSpec.Limits)
				}
				if rSpec.Limits.CPULimit != msDuration(MaxRunCPUMS) || rSpec.Limits.WallLimit != msDuration(MaxRunWallMS) || rSpec.Limits.MemoryBytes != MaxRunMemoryBytes {
					t.Errorf("run limits not clamped: %+v", rSpec.Limits)
				}
				joined := strings.Join(cSpec.Args, " ")
				for _, f := range tc.wantFlags {
					if !strings.Contains(joined, f) {
						t.Errorf("compile args %q missing %q", joined, f)
					}
				}
			} else {
				if len(sb.calls) != 1 {
					t.Fatalf("calls=%d, want 1 (run only)", len(sb.calls))
				}
				rSpec := sb.calls[0].spec
				if rSpec.Limits.AllowChildProcesses || rSpec.Limits.MaxProcesses != MaxRunProcesses {
					t.Errorf("run child policy = (%v, %d), want (false, %d)",
						rSpec.Limits.AllowChildProcesses, rSpec.Limits.MaxProcesses, MaxRunProcesses)
				}
				joined := strings.Join(rSpec.Args, " ")
				for _, f := range tc.wantFlags {
					if !strings.Contains(joined, f) {
						t.Errorf("run args %q missing %q", joined, f)
					}
				}
			}
			// Slot contents must be cleaned after execution, while slot-0 itself remains.
			slotDir := slotDirPath(r.cfg.WorkDir, sb.calls[0].slot)
			entries, err := os.ReadDir(slotDir)
			if err != nil {
				t.Fatalf("slot dir missing after run: %v", err)
			}
			if len(entries) != 0 {
				t.Errorf("slot dir not cleaned: %v", entries)
			}
		})
	}
}

func TestExecuteCompileFailureStopsBeforeRunAndSetsNonZeroCode(t *testing.T) {
	cases := []struct {
		name       string
		compileRes ExecResult
		wantStatus string
	}{
		{
			name:       "syntax_error",
			compileRes: ExecResult{Stderr: []byte("main.c:1: error\n"), ExitCode: 1, Reason: StopNormal},
			wantStatus: "RE",
		},
		{
			name:       "compile_timeout",
			compileRes: ExecResult{Reason: StopCPULimit, Message: "CPU time limit exceeded"},
			wantStatus: "TO",
		},
	}

	for _, tc := range cases {
		t.Run(tc.name, func(t *testing.T) {
			sb := &fakeSandbox{
				fn: func(_ context.Context, _ int, _ ExecSpec) (ExecResult, error) {
					return tc.compileRes, nil
				},
			}
			r := newTestRunner(t, sb, 1)
			rec := postJSON(t, r.Handler(), "/api/v2/execute", ExecuteRequest{
				Language: "c",
				Version:  "*",
				Files:    []SourceFile{{Name: "main.c", Content: "bad"}},
			})
			if rec.Code != http.StatusOK {
				t.Fatalf("status=%d body=%s", rec.Code, rec.Body.String())
			}
			if len(sb.calls) != 1 {
				t.Fatalf("expected run stage to be skipped after failed compile, got %d calls", len(sb.calls))
			}
			var resp ExecuteResponse
			if err := json.Unmarshal(rec.Body.Bytes(), &resp); err != nil {
				t.Fatalf("decode: %v", err)
			}
			if resp.Compile == nil || resp.Run != nil {
				t.Fatalf("expected compile-only response, got compile=%v run=%v", resp.Compile, resp.Run)
			}
			if resp.Compile.Code == nil || *resp.Compile.Code == 0 {
				t.Fatalf("expected non-zero compile.code for PistonClient compatibility, got %v", resp.Compile.Code)
			}
			if resp.Compile.Status == nil || *resp.Compile.Status != tc.wantStatus {
				t.Fatalf("compile.status=%v want %q", resp.Compile.Status, tc.wantStatus)
			}
		})
	}
}

func TestExecuteRunStatusesAndOutputTruncation(t *testing.T) {
	bigUTF8 := bytes.Repeat([]byte("é"), 40000) // 80,000 bytes (> 64 KB)
	cases := []struct {
		name       string
		res        ExecResult
		wantStatus string
		wantCode   *int
	}{
		{"ok", ExecResult{Stdout: []byte("hi\n"), ExitCode: 0}, "", intPtr(0)},
		{"runtime_error", ExecResult{Stderr: []byte("err"), ExitCode: 2}, "RE", intPtr(2)},
		{"cpu_limit", ExecResult{Reason: StopCPULimit}, "TO", nil},
		{"wall_limit", ExecResult{Reason: StopWallLimit}, "TO", nil},
		{"stdout_limit", ExecResult{Stdout: bigUTF8, Reason: StopStdoutLimit}, "OL", nil},
		{"stderr_limit", ExecResult{Stderr: bigUTF8, Reason: StopStderrLimit}, "EL", nil},
		{"memory_limit", ExecResult{Reason: StopMemoryLimit}, "SG", nil},
		{"crash", ExecResult{Reason: StopCrash, Signal: "SIGSEGV"}, "SG", nil},
	}

	for _, tc := range cases {
		t.Run(tc.name, func(t *testing.T) {
			sb := &fakeSandbox{
				fn: func(_ context.Context, _ int, _ ExecSpec) (ExecResult, error) {
					return tc.res, nil
				},
			}
			r := newTestRunner(t, sb, 1)
			rec := postJSON(t, r.Handler(), "/api/v2/execute", ExecuteRequest{
				Language: "python",
				Version:  "*",
				Files:    []SourceFile{{Name: "main.py", Content: "print(1)"}},
			})
			if rec.Code != http.StatusOK {
				t.Fatalf("status=%d", rec.Code)
			}
			var resp ExecuteResponse
			if err := json.Unmarshal(rec.Body.Bytes(), &resp); err != nil {
				t.Fatalf("decode: %v", err)
			}
			if resp.Run == nil {
				t.Fatalf("missing run result")
			}
			gotStatus := ""
			if resp.Run.Status != nil {
				gotStatus = *resp.Run.Status
			}
			if gotStatus != tc.wantStatus {
				t.Errorf("status=%q want %q", gotStatus, tc.wantStatus)
			}
			if (resp.Run.Code == nil) != (tc.wantCode == nil) || (tc.wantCode != nil && *resp.Run.Code != *tc.wantCode) {
				t.Errorf("code=%v want %v", resp.Run.Code, tc.wantCode)
			}
			if len(resp.Run.Stdout) > OutputMaxBytes || len(resp.Run.Stderr) > OutputMaxBytes {
				t.Errorf("output exceeded cap: stdout=%d stderr=%d", len(resp.Run.Stdout), len(resp.Run.Stderr))
			}
			if !utf8.ValidString(resp.Run.Stdout) || !utf8.ValidString(resp.Run.Stderr) {
				t.Errorf("truncated output split UTF-8")
			}
		})
	}
}

func TestExecuteValidationAndErrors(t *testing.T) {
	r := newTestRunner(t, &fakeSandbox{}, 1)
	badRequests := []ExecuteRequest{
		{Language: "ruby", Version: "*", Files: []SourceFile{{Name: "a.rb", Content: "1"}}},
		{Language: "python", Version: "9.9.9", Files: []SourceFile{{Name: "main.py", Content: "1"}}},
		{Language: "python", Version: "*", Files: nil},
		{Language: "python", Version: "*", Files: []SourceFile{{Name: "../evil.py", Content: "1"}}},
		{Language: "python", Version: "*", Files: []SourceFile{{Name: `sub\main.py`, Content: "1"}}},
		{Language: "python", Version: "*", Files: []SourceFile{{Name: "CON.py", Content: "1"}}},
		{Language: "python", Version: "*", Files: []SourceFile{{Name: "main.py", Content: "1"}, {Name: "MAIN.PY", Content: "2"}}},
		{Language: "java", Version: "*", Files: []SourceFile{{Name: "123bad.java", Content: "class A{}"}}},
	}
	for i, br := range badRequests {
		rec := postJSON(t, r.Handler(), "/api/v2/execute", br)
		if rec.Code != http.StatusBadRequest {
			t.Errorf("case %d: status=%d want 400 body=%s", i, rec.Code, rec.Body.String())
		}
	}

	// Internal sandbox failure maps to HTTP 500.
	failSB := &fakeSandbox{
		fn: func(_ context.Context, _ int, _ ExecSpec) (ExecResult, error) {
			return ExecResult{}, errors.New("boom")
		},
	}
	rFail := newTestRunner(t, failSB, 1)
	rec := postJSON(t, rFail.Handler(), "/api/v2/execute", ExecuteRequest{
		Language: "python",
		Version:  "*",
		Files:    []SourceFile{{Name: "main.py", Content: "1"}},
	})
	if rec.Code != http.StatusInternalServerError {
		t.Errorf("sandbox error status=%d want 500", rec.Code)
	}
}

func TestSlotBusyReturns503OnContextTimeout(t *testing.T) {
	block := make(chan struct{})
	started := make(chan struct{})
	sb := &fakeSandbox{
		fn: func(_ context.Context, _ int, _ ExecSpec) (ExecResult, error) {
			select {
			case started <- struct{}{}:
			default:
			}
			<-block
			return ExecResult{ExitCode: 0}, nil
		},
	}
	r := newTestRunner(t, sb, 1)

	var wg sync.WaitGroup
	wg.Add(1)
	go func() {
		defer wg.Done()
		postJSON(t, r.Handler(), "/api/v2/execute", ExecuteRequest{
			Language: "python", Version: "*", Files: []SourceFile{{Name: "main.py", Content: "1"}},
		})
	}()
	<-started

	ctx, cancel := context.WithTimeout(context.Background(), 40*time.Millisecond)
	defer cancel()
	raw, _ := json.Marshal(ExecuteRequest{
		Language: "python", Version: "*", Files: []SourceFile{{Name: "main.py", Content: "1"}},
	})
	req := httptest.NewRequest(http.MethodPost, "/api/v2/execute", bytes.NewReader(raw)).WithContext(ctx)
	rec := httptest.NewRecorder()
	r.Handler().ServeHTTP(rec, req)
	close(block)
	wg.Wait()

	if rec.Code != http.StatusServiceUnavailable {
		t.Fatalf("busy status=%d want 503 body=%s", rec.Code, rec.Body.String())
	}
}

func TestTruncateUTF8(t *testing.T) {
	// 3-byte UTF-8 rune '€' (0xE2 0x82 0xAC)
	in := []byte("a€b")
	if got := string(truncateUTF8(in, 3)); got != "a" {
		t.Errorf("truncateUTF8(%q, 3) = %q, want %q", in, got, "a")
	}
	if got := string(truncateUTF8(in, 4)); got != "a€" {
		t.Errorf("truncateUTF8(%q, 4) = %q, want %q", in, got, "a€")
	}
	// Already cut mid-rune (as when readBounded stops at exact byte cap):
	partial := []byte{'a', 0xE2, 0x82}
	if got := string(truncateUTF8(partial, 3)); got != "a" {
		t.Errorf("truncateUTF8(partial, 3) = %q, want %q", got, "a")
	}
	// Avoid unused filepath import warning check: verify slotDirPath layout.
	if filepath.Base(slotDirPath("/work", 3)) != "slot-3" {
		t.Errorf("unexpected slot dir name")
	}
}
