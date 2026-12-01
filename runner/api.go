package main

import (
	"encoding/json"
	"errors"
	"io"
	"log"
	"net/http"
)

// ExecuteRequest matches the Piston v2 POST /api/v2/execute payload sent by PistonClient.php.
type ExecuteRequest struct {
	Language           string       `json:"language"`
	Version            string       `json:"version"`
	Files              []SourceFile `json:"files"`
	Stdin              string       `json:"stdin"`
	Args               []string     `json:"args"`
	RunTimeout         int          `json:"run_timeout"`
	RunCPUTime         int          `json:"run_cpu_time"`
	RunMemoryLimit     int64        `json:"run_memory_limit"`
	CompileTimeout     int          `json:"compile_timeout"`
	CompileCPUTime     int          `json:"compile_cpu_time"`
	CompileMemoryLimit int64        `json:"compile_memory_limit"`
}

// ExecuteResponse matches the Piston v2 POST /api/v2/execute response consumed by PistonClient.php.
type ExecuteResponse struct {
	Language string       `json:"language"`
	Version  string       `json:"version"`
	Compile  *StageResult `json:"compile,omitempty"`
	Run      *StageResult `json:"run,omitempty"`
}

// Handler returns the HTTP handler for the Piston-compatible runner API.
func (r *Runner) Handler() http.Handler {
	mux := http.NewServeMux()
	mux.HandleFunc("/health", r.handleHealth)
	mux.HandleFunc("/api/v2/runtimes", r.handleRuntimes)
	mux.HandleFunc("/api/v2/execute", r.handleExecute)
	return mux
}

func (r *Runner) handleHealth(w http.ResponseWriter, req *http.Request) {
	if req.Method != http.MethodGet {
		writeJSON(w, http.StatusMethodNotAllowed, map[string]string{"message": "method not allowed"})
		return
	}
	writeJSON(w, http.StatusOK, map[string]string{"status": "ok"})
}

func (r *Runner) handleRuntimes(w http.ResponseWriter, req *http.Request) {
	if req.Method != http.MethodGet {
		writeJSON(w, http.StatusMethodNotAllowed, map[string]string{"message": "method not allowed"})
		return
	}
	rts := r.Runtimes()
	if rts == nil {
		rts = []Runtime{}
	}
	writeJSON(w, http.StatusOK, rts)
}

func (r *Runner) handleExecute(w http.ResponseWriter, req *http.Request) {
	if req.Method != http.MethodPost {
		writeJSON(w, http.StatusMethodNotAllowed, map[string]string{"message": "method not allowed"})
		return
	}
	req.Body = http.MaxBytesReader(w, req.Body, MaxRequestBodyBytes)
	dec := json.NewDecoder(req.Body)

	var body ExecuteRequest
	if err := dec.Decode(&body); err != nil {
		var maxErr *http.MaxBytesError
		if errors.As(err, &maxErr) {
			writeJSON(w, http.StatusRequestEntityTooLarge, map[string]string{"message": "request body too large"})
			return
		}
		writeJSON(w, http.StatusBadRequest, map[string]string{"message": "invalid JSON request body"})
		return
	}
	if err := dec.Decode(&struct{}{}); err != io.EOF {
		writeJSON(w, http.StatusBadRequest, map[string]string{"message": "unexpected trailing data in JSON body"})
		return
	}

	resp, err := r.Execute(req.Context(), body)
	if err != nil {
		switch {
		case errors.Is(err, ErrBadRequest):
			writeJSON(w, http.StatusBadRequest, map[string]string{"message": err.Error()})
		case errors.Is(err, ErrRunnerBusy):
			writeJSON(w, http.StatusServiceUnavailable, map[string]string{"message": err.Error()})
		default:
			log.Printf("[runner] internal execute error: %v", err)
			writeJSON(w, http.StatusInternalServerError, map[string]string{"message": "code runner internal error"})
		}
		return
	}
	writeJSON(w, http.StatusOK, resp)
}

func writeJSON(w http.ResponseWriter, status int, v any) {
	w.Header().Set("Content-Type", "application/json; charset=utf-8")
	w.WriteHeader(status)
	_ = json.NewEncoder(w).Encode(v)
}
