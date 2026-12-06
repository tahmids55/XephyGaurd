package main

import (
	"fmt"
	"os"
	"path/filepath"
	"regexp"
	"strings"
)

// SourceFile is a single file submitted in a Piston execute request.
type SourceFile struct {
	Name    string `json:"name"`
	Content string `json:"content"`
}

var (
	javaIdentRe     = regexp.MustCompile(`^[A-Za-z_][A-Za-z0-9_]*$`)
	windowsReserved = map[string]bool{
		"CON": true, "PRN": true, "AUX": true, "NUL": true,
		"COM1": true, "COM2": true, "COM3": true, "COM4": true, "COM5": true,
		"COM6": true, "COM7": true, "COM8": true, "COM9": true,
		"LPT1": true, "LPT2": true, "LPT3": true, "LPT4": true, "LPT5": true,
		"LPT6": true, "LPT7": true, "LPT8": true, "LPT9": true,
	}
)

// canonicalLanguage maps Piston language names and aliases to canonical names.
func canonicalLanguage(lang string) string {
	switch strings.ToLower(strings.TrimSpace(lang)) {
	case "c", "gcc":
		return "c"
	case "c++", "cpp", "g++":
		return "c++"
	case "python", "python3", "py":
		return "python"
	case "java":
		return "java"
	default:
		return ""
	}
}

func defaultFileName(lang string) string {
	switch lang {
	case "c":
		return "main.c"
	case "c++":
		return "main.cpp"
	case "python":
		return "main.py"
	case "java":
		return "Main.java"
	default:
		return "main.txt"
	}
}

// validateFileName rejects paths, traversal, control characters, and Windows device names.
func validateFileName(name string) error {
	if name == "" || len(name) > 128 {
		return fmt.Errorf("invalid file name")
	}
	if name == "." || name == ".." || strings.HasPrefix(name, ".") || strings.HasSuffix(name, ".") || strings.HasSuffix(name, " ") {
		return fmt.Errorf("invalid file name %q", name)
	}
	if strings.ContainsAny(name, `/\:*?"<>|`) {
		return fmt.Errorf("invalid characters in file name %q", name)
	}
	for i := 0; i < len(name); i++ {
		if name[i] < 0x20 || name[i] == 0x7f {
			return fmt.Errorf("control character in file name")
		}
	}
	stem := name
	if idx := strings.IndexByte(stem, '.'); idx >= 0 {
		stem = stem[:idx]
	}
	if windowsReserved[strings.ToUpper(stem)] {
		return fmt.Errorf("reserved file name %q", name)
	}
	return nil
}

func baseEnv(slotDir string, extraPath string) []string {
	env := make([]string, 0, 8)
	if sr := os.Getenv("SystemRoot"); sr != "" {
		env = append(env, "SystemRoot="+sr, "windir="+sr)
	}
	env = append(env,
		"LOCALAPPDATA="+slotDir,
		"TEMP="+slotDir,
		"TMP="+slotDir,
		"USERPROFILE="+slotDir,
	)
	if extraPath != "" {
		env = append(env, "PATH="+extraPath)
	}
	return env
}

func jvmHeapMB(memBytes int64, minMB, maxMB int64) int64 {
	mb := memBytes / (2 * 1024 * 1024)
	if mb < minMB {
		return minMB
	}
	if mb > maxMB {
		return maxMB
	}
	return mb
}

// buildStages produces the optional compile spec and required run spec for a job.
func buildStages(cfg Config, lang, slotDir string, files []string, req ExecuteRequest) (compileSpec *ExecSpec, runSpec ExecSpec, err error) {
	compileLimits := Limits{
		CPULimit:            msDuration(clampInt(req.CompileCPUTime, MinTimeMS, MaxCompileCPUMS)),
		WallLimit:           msDuration(clampInt(req.CompileTimeout, MinTimeMS, MaxCompileWallMS)),
		MemoryBytes:         clampInt64(req.CompileMemoryLimit, MinMemoryBytes, MaxCompileMemoryBytes),
		MaxProcesses:        MaxCompileProcesses,
		OutputMaxBytes:      OutputMaxBytes,
		AllowChildProcesses: true,
	}
	runLimits := Limits{
		CPULimit:            msDuration(clampInt(req.RunCPUTime, MinTimeMS, MaxRunCPUMS)),
		WallLimit:           msDuration(clampInt(req.RunTimeout, MinTimeMS, MaxRunWallMS)),
		MemoryBytes:         clampInt64(req.RunMemoryLimit, MinMemoryBytes, MaxRunMemoryBytes),
		MaxProcesses:        MaxRunProcesses,
		OutputMaxBytes:      OutputMaxBytes,
		AllowChildProcesses: false,
	}

	switch lang {
	case "c":
		sources := matchingSources(slotDir, files, ".c")
		if len(sources) == 0 {
			sources = []string{filepath.Join(slotDir, files[0])}
		}
		exe := filepath.Join(slotDir, "main.exe")
		cArgs := append([]string{cfg.GCC, "-O2", "-static", "-o", exe}, sources...)
		cArgs = append(cArgs, "-lm")
		compileSpec = &ExecSpec{
			App:     cfg.GCC,
			Args:    cArgs,
			WorkDir: slotDir,
			Env:     baseEnv(slotDir, filepath.Dir(cfg.GCC)),
			Limits:  compileLimits,
		}
		runSpec = ExecSpec{
			App:     exe,
			Args:    append([]string{exe}, req.Args...),
			WorkDir: slotDir,
			Env:     baseEnv(slotDir, ""),
			Stdin:   []byte(req.Stdin),
			Limits:  runLimits,
		}

	case "c++":
		sources := matchingSources(slotDir, files, ".cpp", ".cc", ".cxx")
		if len(sources) == 0 {
			sources = []string{filepath.Join(slotDir, files[0])}
		}
		exe := filepath.Join(slotDir, "main.exe")
		cArgs := append([]string{cfg.GXX, "-O2", "-std=c++17", "-static", "-o", exe}, sources...)
		compileSpec = &ExecSpec{
			App:     cfg.GXX,
			Args:    cArgs,
			WorkDir: slotDir,
			Env:     baseEnv(slotDir, filepath.Dir(cfg.GXX)),
			Limits:  compileLimits,
		}
		runSpec = ExecSpec{
			App:     exe,
			Args:    append([]string{exe}, req.Args...),
			WorkDir: slotDir,
			Env:     baseEnv(slotDir, ""),
			Stdin:   []byte(req.Stdin),
			Limits:  runLimits,
		}

	case "python":
		script := filepath.Join(slotDir, files[0])
		rArgs := append([]string{cfg.Python, "-B", "-E", "-s", "-X", "utf8", script}, req.Args...)
		runSpec = ExecSpec{
			App:     cfg.Python,
			Args:    rArgs,
			WorkDir: slotDir,
			Env:     baseEnv(slotDir, filepath.Dir(cfg.Python)),
			Stdin:   []byte(req.Stdin),
			Limits:  runLimits,
		}

	case "java":
		sources := matchingSources(slotDir, files, ".java")
		if len(sources) == 0 {
			return nil, ExecSpec{}, fmt.Errorf("java requires a .java source file")
		}
		mainClass := strings.TrimSuffix(filepath.Base(sources[0]), ".java")
		if !javaIdentRe.MatchString(mainClass) {
			return nil, ExecSpec{}, fmt.Errorf("invalid java main class name %q", mainClass)
		}
		cxmx := jvmHeapMB(compileLimits.MemoryBytes, 32, 256)
		cArgs := []string{
			cfg.Javac,
			"-J-Xms16m", fmt.Sprintf("-J-Xmx%dm", cxmx),
			"-J-XX:+UseSerialGC", "-J-XX:ActiveProcessorCount=1",
			"-J-XX:ReservedCodeCacheSize=32m", "-J-XX:CompressedClassSpaceSize=32m",
			"-encoding", "UTF-8", "-d", slotDir,
		}
		cArgs = append(cArgs, sources...)
		compileSpec = &ExecSpec{
			App:     cfg.Javac,
			Args:    cArgs,
			WorkDir: slotDir,
			Env:     baseEnv(slotDir, filepath.Dir(cfg.Javac)),
			Limits: Limits{
				CPULimit:            compileLimits.CPULimit,
				WallLimit:           compileLimits.WallLimit,
				MemoryBytes:         compileLimits.MemoryBytes,
				MaxProcesses:        MaxRunProcesses,
				OutputMaxBytes:      compileLimits.OutputMaxBytes,
				AllowChildProcesses: false,
			},
		}
		rxmx := jvmHeapMB(runLimits.MemoryBytes, 16, 128)
		rArgs := []string{
			cfg.Java,
			"-Xms16m", fmt.Sprintf("-Xmx%dm", rxmx),
			"-XX:+UseSerialGC", "-XX:ActiveProcessorCount=1",
			"-XX:ReservedCodeCacheSize=32m", "-XX:CompressedClassSpaceSize=32m",
			"-Dfile.encoding=UTF-8", "-cp", slotDir, mainClass,
		}
		rArgs = append(rArgs, req.Args...)
		runSpec = ExecSpec{
			App:     cfg.Java,
			Args:    rArgs,
			WorkDir: slotDir,
			Env:     baseEnv(slotDir, filepath.Dir(cfg.Java)),
			Stdin:   []byte(req.Stdin),
			Limits:  runLimits,
		}

	default:
		return nil, ExecSpec{}, fmt.Errorf("unsupported language %q", lang)
	}
	return compileSpec, runSpec, nil
}

func matchingSources(slotDir string, names []string, exts ...string) []string {
	var out []string
	for _, n := range names {
		lower := strings.ToLower(n)
		for _, ext := range exts {
			if strings.HasSuffix(lower, ext) {
				out = append(out, filepath.Join(slotDir, n))
				break
			}
		}
	}
	return out
}
