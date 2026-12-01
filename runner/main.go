package main

import (
	"context"
	"flag"
	"fmt"
	"log"
	"net/http"
	"os"
	"os/signal"
	"path/filepath"
	"strconv"
	"strings"
	"syscall"
	"time"
)

func envOrDefault(key, def string) string {
	if v := strings.TrimSpace(os.Getenv(key)); v != "" {
		return v
	}
	return def
}

func envIntOrDefault(key string, def int) int {
	v := strings.TrimSpace(os.Getenv(key))
	if v == "" {
		return def
	}
	n, err := strconv.Atoi(v)
	if err != nil {
		return def
	}
	return n
}

func main() {
	defaultWork := filepath.Join(os.TempDir(), "xephyguard-runner-slots")

	var cfg Config
	var printSIDs bool

	flag.StringVar(&cfg.Addr, "addr", envOrDefault("XG_RUNNER_ADDR", DefaultAddr), "Loopback HTTP listen address")
	flag.StringVar(&cfg.WorkDir, "work-dir", envOrDefault("XG_RUNNER_WORK_DIR", defaultWork), "Parent directory containing slot-0..slot-N folders")
	flag.IntVar(&cfg.Slots, "slots", envIntOrDefault("XG_RUNNER_SLOTS", DefaultSlots), "Number of concurrent runner slots (1..32)")
	flag.StringVar(&cfg.ProfilePrefix, "profile-prefix", envOrDefault("XG_RUNNER_PROFILE_PREFIX", DefaultProfilePrefix), "AppContainer profile name prefix")

	flag.StringVar(&cfg.GCC, "gcc", envOrDefault("XG_RUNNER_GCC", ""), "Path to gcc.exe")
	flag.StringVar(&cfg.GXX, "gxx", envOrDefault("XG_RUNNER_GXX", ""), "Path to g++.exe")
	flag.StringVar(&cfg.Python, "python", envOrDefault("XG_RUNNER_PYTHON", ""), "Path to python.exe")
	flag.StringVar(&cfg.Javac, "javac", envOrDefault("XG_RUNNER_JAVAC", ""), "Path to javac.exe")
	flag.StringVar(&cfg.Java, "java", envOrDefault("XG_RUNNER_JAVA", ""), "Path to java.exe")

	flag.StringVar(&cfg.CVersion, "c-version", envOrDefault("XG_RUNNER_C_VERSION", ""), "Override C runtime version")
	flag.StringVar(&cfg.CPPVersion, "cpp-version", envOrDefault("XG_RUNNER_CPP_VERSION", ""), "Override C++ runtime version")
	flag.StringVar(&cfg.PythonVersion, "python-version", envOrDefault("XG_RUNNER_PYTHON_VERSION", ""), "Override Python runtime version")
	flag.StringVar(&cfg.JavaVersion, "java-version", envOrDefault("XG_RUNNER_JAVA_VERSION", ""), "Override Java runtime version")
	flag.BoolVar(&printSIDs, "print-sids", false, "Print derived AppContainer SIDs for each slot and exit")
	flag.Parse()

	if cfg.Slots <= 0 || cfg.Slots > MaxSlots {
		log.Fatalf("-slots must be between 1 and %d (got %d)", MaxSlots, cfg.Slots)
	}

	if printSIDs {
		sids, err := DeriveSlotSIDs(cfg.ProfilePrefix, cfg.Slots)
		if err != nil {
			log.Fatalf("derive slot SIDs: %v", err)
		}
		for i, sid := range sids {
			fmt.Printf("slot-%d %s\n", i, sid)
		}
		return
	}

	if !isLoopbackAddr(cfg.Addr) {
		log.Fatalf("-addr must bind loopback only (got %q)", cfg.Addr)
	}

	sb, err := NewPlatformSandbox(cfg.ProfilePrefix, cfg.Slots)
	if err != nil {
		log.Fatalf("initialize sandbox: %v", err)
	}

	runtimes := DiscoverRuntimes(cfg)
	runner, err := NewRunner(cfg, runtimes, sb)
	if err != nil {
		_ = sb.Close()
		log.Fatalf("initialize runner: %v", err)
	}
	defer runner.Close()

	srv := &http.Server{
		Addr:              cfg.Addr,
		Handler:           runner.Handler(),
		ReadHeaderTimeout: 10 * time.Second,
		IdleTimeout:       120 * time.Second,
	}

	sigCh := make(chan os.Signal, 1)
	signal.Notify(sigCh, os.Interrupt, syscall.SIGTERM)
	go func() {
		<-sigCh
		ctx, cancel := context.WithTimeout(context.Background(), 5*time.Second)
		defer cancel()
		_ = srv.Shutdown(ctx)
	}()

	log.Printf("XephyGuard Code Runner listening on %s (%d slots, %d runtimes)", cfg.Addr, cfg.Slots, len(runtimes))
	if err := srv.ListenAndServe(); err != nil && err != http.ErrServerClosed {
		log.Fatalf("runner server failed: %v", err)
	}
}
