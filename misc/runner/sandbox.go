package main

import (
	"context"
	"errors"
	"io"
	"time"
	"unicode/utf8"
)

// ErrUnsupportedPlatform is returned on non-Windows hosts where LPAC sandboxing is unavailable.
var ErrUnsupportedPlatform = errors.New("native Windows LPAC sandbox is only supported on Windows")

// StopReason classifies why a sandboxed stage ended.
type StopReason int

const (
	StopNormal StopReason = iota
	StopCPULimit
	StopWallLimit
	StopStdoutLimit
	StopStderrLimit
	StopMemoryLimit
	StopCrash
	StopCanceled
)

// Limits describes the resource limits for a single compile or run stage.
type Limits struct {
	CPULimit            time.Duration
	WallLimit           time.Duration
	MemoryBytes         int64
	MaxProcesses        int
	OutputMaxBytes      int
	AllowChildProcesses bool
}

// ExecSpec describes one process execution inside a slot's sandbox.
type ExecSpec struct {
	App     string
	Args    []string
	WorkDir string
	Env     []string
	Stdin   []byte
	Limits  Limits
}

// ExecResult is the low-level outcome of one sandboxed process execution.
type ExecResult struct {
	Stdout    []byte
	Stderr    []byte
	ExitCode  int
	Signal    string
	Reason    StopReason
	Message   string
	CPUTime   time.Duration
	WallTime  time.Duration
	PeakBytes int64
}

// Sandbox runs processes inside slot-scoped isolation.
type Sandbox interface {
	Run(ctx context.Context, slot int, spec ExecSpec) (ExecResult, error)
	Close() error
}

// StageResult is the Piston-compatible compile or run object in POST /api/v2/execute responses.
type StageResult struct {
	Stdout   string  `json:"stdout"`
	Stderr   string  `json:"stderr"`
	Output   string  `json:"output"`
	Code     *int    `json:"code"`
	Signal   *string `json:"signal"`
	Message  *string `json:"message"`
	Status   *string `json:"status"`
	CPUTime  int64   `json:"cpu_time"`
	WallTime int64   `json:"wall_time"`
	Memory   int64   `json:"memory"`
}

func msDuration(ms int) time.Duration {
	return time.Duration(ms) * time.Millisecond
}

func strPtr(s string) *string {
	return &s
}

func intPtr(v int) *int {
	return &v
}

// toStageResult converts an ExecResult into a Piston-compatible StageResult.
// For a failed compile stage, PistonClient checks ($compile['code'] ?? 0) !== 0, so a killed or
// timed-out compile still carries a non-zero code (1) alongside status/signal/message.
func toStageResult(res ExecResult, isCompile bool, outputCap int) StageResult {
	stdout := string(truncateUTF8(res.Stdout, outputCap))
	stderr := string(truncateUTF8(res.Stderr, outputCap))
	combined := string(truncateUTF8([]byte(stdout+stderr), outputCap))

	st := StageResult{
		Stdout:   stdout,
		Stderr:   stderr,
		Output:   combined,
		CPUTime:  res.CPUTime.Milliseconds(),
		WallTime: res.WallTime.Milliseconds(),
		Memory:   res.PeakBytes,
	}

	switch res.Reason {
	case StopCPULimit:
		st.Status = strPtr("TO")
		st.Signal = strPtr("SIGKILL")
		st.Message = strPtr(nonEmpty(res.Message, "CPU time limit exceeded"))
		if isCompile {
			st.Code = intPtr(1)
		}
	case StopWallLimit:
		st.Status = strPtr("TO")
		st.Signal = strPtr("SIGKILL")
		st.Message = strPtr(nonEmpty(res.Message, "Time limit exceeded"))
		if isCompile {
			st.Code = intPtr(1)
		}
	case StopStdoutLimit:
		st.Status = strPtr("OL")
		st.Signal = strPtr("SIGKILL")
		st.Message = strPtr(nonEmpty(res.Message, "stdout length exceeded"))
		if isCompile {
			st.Code = intPtr(1)
		}
	case StopStderrLimit:
		st.Status = strPtr("EL")
		st.Signal = strPtr("SIGKILL")
		st.Message = strPtr(nonEmpty(res.Message, "stderr length exceeded"))
		if isCompile {
			st.Code = intPtr(1)
		}
	case StopMemoryLimit:
		st.Status = strPtr("SG")
		st.Signal = strPtr("SIGKILL")
		st.Message = strPtr(nonEmpty(res.Message, "Memory limit exceeded"))
		if isCompile {
			st.Code = intPtr(1)
		}
	case StopCrash:
		st.Status = strPtr("SG")
		st.Signal = strPtr(nonEmpty(res.Signal, "SIGKILL"))
		if res.Message != "" {
			st.Message = strPtr(res.Message)
		}
		if isCompile {
			st.Code = intPtr(1)
		}
	case StopCanceled:
		st.Status = strPtr("SG")
		st.Signal = strPtr("SIGKILL")
		st.Message = strPtr("Execution canceled")
		if isCompile {
			st.Code = intPtr(1)
		}
	default:
		st.Code = intPtr(res.ExitCode)
		if res.ExitCode != 0 {
			st.Status = strPtr("RE")
		}
	}
	return st
}

func nonEmpty(s, fallback string) string {
	if s != "" {
		return s
	}
	return fallback
}

// truncateUTF8 cuts b to at most maxBytes and drops any trailing incomplete UTF-8 rune.
func truncateUTF8(b []byte, maxBytes int) []byte {
	if maxBytes <= 0 {
		return nil
	}
	if len(b) > maxBytes {
		b = b[:maxBytes]
	}
	limit := max(0, len(b)-utf8.UTFMax)
	for i := len(b) - 1; i >= limit; i-- {
		if utf8.RuneStart(b[i]) {
			if !utf8.FullRune(b[i:]) {
				return b[:i]
			}
			break
		}
	}
	return b
}

// readBounded reads up to limit bytes from r. If r produces more than limit bytes, it invokes
// onExceed once and then drains r to EOF so the writer does not stall before termination.
func readBounded(r io.Reader, limit int, onExceed func()) ([]byte, bool) {
	if limit <= 0 {
		_, _ = io.Copy(io.Discard, r)
		return nil, false
	}
	buf := make([]byte, 0, min(limit, 4096))
	tmp := make([]byte, 4096)
	exceeded := false
	for {
		n, err := r.Read(tmp)
		if n > 0 {
			if !exceeded {
				rem := limit - len(buf)
				if n <= rem {
					buf = append(buf, tmp[:n]...)
				} else {
					buf = append(buf, tmp[:rem]...)
					exceeded = true
					if onExceed != nil {
						onExceed()
					}
				}
			}
		}
		if err != nil {
			break
		}
	}
	return buf, exceeded
}
