package main

import (
	"context"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"strings"
	"time"
)

var (
	ErrRunnerBusy = errors.New("all runner slots are busy")
	ErrBadRequest = errors.New("bad request")
)

type badRequestError struct {
	msg string
}

func (e badRequestError) Error() string { return e.msg }
func (e badRequestError) Unwrap() error { return ErrBadRequest }

// Runner manages execution slots, per-slot work directories, and sandboxed stages.
type Runner struct {
	cfg      Config
	runtimes []Runtime
	byLang   map[string]Runtime
	sandbox  Sandbox
	slots    chan int
}

// NewRunner creates a Runner with cfg.Slots slots and ensures slot directories exist.
func NewRunner(cfg Config, runtimes []Runtime, sandbox Sandbox) (*Runner, error) {
	if cfg.Slots <= 0 {
		cfg.Slots = DefaultSlots
	}
	if cfg.Slots > MaxSlots {
		cfg.Slots = MaxSlots
	}
	if cfg.WorkDir == "" {
		return nil, errors.New("work directory is required")
	}
	if err := os.MkdirAll(cfg.WorkDir, 0o700); err != nil {
		return nil, fmt.Errorf("create work dir: %w", err)
	}
	slots := make(chan int, cfg.Slots)
	for i := 0; i < cfg.Slots; i++ {
		dir := slotDirPath(cfg.WorkDir, i)
		if err := os.MkdirAll(dir, 0o700); err != nil {
			return nil, fmt.Errorf("create slot dir %d: %w", i, err)
		}
		slots <- i
	}
	byLang := make(map[string]Runtime, len(runtimes))
	for _, rt := range runtimes {
		byLang[rt.Language] = rt
	}
	return &Runner{
		cfg:      cfg,
		runtimes: runtimes,
		byLang:   byLang,
		sandbox:  sandbox,
		slots:    slots,
	}, nil
}

func slotDirPath(workDir string, slot int) string {
	return filepath.Join(workDir, fmt.Sprintf("slot-%d", slot))
}

func slotProfileName(prefix string, slot int) string {
	if prefix == "" {
		prefix = DefaultProfilePrefix
	}
	return fmt.Sprintf("%s.%d", prefix, slot)
}

// Runtimes returns a copy of the available runtimes.
func (r *Runner) Runtimes() []Runtime {
	out := make([]Runtime, len(r.runtimes))
	copy(out, r.runtimes)
	return out
}

// Close releases sandbox resources.
func (r *Runner) Close() error {
	if r.sandbox != nil {
		return r.sandbox.Close()
	}
	return nil
}

// Execute validates req, acquires a slot, runs compile (if needed) and run inside the slot sandbox,
// and cleans the slot contents before releasing it.
func (r *Runner) Execute(ctx context.Context, req ExecuteRequest) (ExecuteResponse, error) {
	lang := canonicalLanguage(req.Language)
	if lang == "" {
		return ExecuteResponse{}, badRequestError{fmt.Sprintf("unsupported language %q", req.Language)}
	}
	rt, ok := r.byLang[lang]
	if !ok {
		return ExecuteResponse{}, badRequestError{fmt.Sprintf("runtime %q is not installed", lang)}
	}
	ver := strings.TrimSpace(req.Version)
	if ver != "" && ver != "*" && ver != rt.Version {
		return ExecuteResponse{}, badRequestError{fmt.Sprintf("%s-%s runtime is unknown", lang, ver)}
	}

	files, err := validateRequestFiles(lang, req)
	if err != nil {
		return ExecuteResponse{}, badRequestError{err.Error()}
	}

	var slot int
	select {
	case slot = <-r.slots:
	case <-ctx.Done():
		return ExecuteResponse{}, ErrRunnerBusy
	}
	defer func() {
		r.slots <- slot
	}()

	slotDir := slotDirPath(r.cfg.WorkDir, slot)
	if err := ensureRealDir(slotDir); err != nil {
		return ExecuteResponse{}, fmt.Errorf("slot %d dir check: %w", slot, err)
	}
	if err := cleanDirContents(slotDir); err != nil {
		return ExecuteResponse{}, fmt.Errorf("clean slot %d before run: %w", slot, err)
	}
	defer func() {
		_ = cleanDirContents(slotDir)
	}()

	names := make([]string, 0, len(files))
	for _, f := range files {
		dest := filepath.Join(slotDir, f.Name)
		if err := os.WriteFile(dest, []byte(f.Content), 0o600); err != nil {
			return ExecuteResponse{}, fmt.Errorf("write source %q: %w", f.Name, err)
		}
		names = append(names, f.Name)
	}

	compileSpec, runSpec, err := buildStages(r.cfg, lang, slotDir, names, req)
	if err != nil {
		return ExecuteResponse{}, badRequestError{err.Error()}
	}

	resp := ExecuteResponse{
		Language: rt.Language,
		Version:  rt.Version,
	}

	if compileSpec != nil {
		cRes, err := r.sandbox.Run(ctx, slot, *compileSpec)
		if err != nil {
			return ExecuteResponse{}, fmt.Errorf("compile sandbox error: %w", err)
		}
		cStage := toStageResult(cRes, true, OutputMaxBytes)
		resp.Compile = &cStage
		if cStage.Code == nil || *cStage.Code != 0 {
			return resp, nil
		}
	}

	rRes, err := r.sandbox.Run(ctx, slot, runSpec)
	if err != nil {
		return ExecuteResponse{}, fmt.Errorf("run sandbox error: %w", err)
	}
	rStage := toStageResult(rRes, false, OutputMaxBytes)
	resp.Run = &rStage
	return resp, nil
}

func validateRequestFiles(lang string, req ExecuteRequest) ([]SourceFile, error) {
	if len(req.Files) == 0 {
		return nil, errors.New("files must contain at least one file")
	}
	if len(req.Files) > MaxFilesPerRequest {
		return nil, fmt.Errorf("at most %d files allowed", MaxFilesPerRequest)
	}
	if len(req.Stdin) > MaxStdinBytes {
		return nil, errors.New("stdin exceeds size limit")
	}
	if len(req.Args) > MaxRunArgs {
		return nil, fmt.Errorf("at most %d args allowed", MaxRunArgs)
	}
	for _, a := range req.Args {
		if len(a) > MaxArgBytes || strings.IndexByte(a, 0) >= 0 {
			return nil, errors.New("invalid run argument")
		}
	}

	seen := make(map[string]bool, len(req.Files))
	totalBytes := 0
	out := make([]SourceFile, 0, len(req.Files))
	for i, f := range req.Files {
		name := strings.TrimSpace(f.Name)
		if name == "" && i == 0 {
			name = defaultFileName(lang)
		}
		if err := validateFileName(name); err != nil {
			return nil, err
		}
		key := strings.ToLower(name)
		if seen[key] {
			return nil, fmt.Errorf("duplicate file name %q", name)
		}
		seen[key] = true
		totalBytes += len(f.Content)
		if totalBytes > MaxTotalSourceBytes {
			return nil, errors.New("source files exceed size limit")
		}
		out = append(out, SourceFile{Name: name, Content: f.Content})
	}
	return out, nil
}

func ensureRealDir(dir string) error {
	info, err := os.Lstat(dir)
	if err != nil {
		return err
	}
	if info.Mode()&os.ModeSymlink != 0 {
		return fmt.Errorf("refusing symlink directory %q", dir)
	}
	if !info.IsDir() {
		return fmt.Errorf("not a directory %q", dir)
	}
	return nil
}

// cleanDirContents removes all entries inside dir without removing dir itself, so per-slot ACLs
// set by setup on the slot folder remain intact. Brief retry handles transient Windows AV locks.
func cleanDirContents(dir string) error {
	var lastErr error
	for attempt := 0; attempt < 6; attempt++ {
		entries, err := os.ReadDir(dir)
		if err != nil {
			return err
		}
		lastErr = nil
		for _, e := range entries {
			if err := os.RemoveAll(filepath.Join(dir, e.Name())); err != nil {
				lastErr = err
			}
		}
		if lastErr == nil {
			return nil
		}
		time.Sleep(25 * time.Millisecond)
	}
	return lastErr
}
