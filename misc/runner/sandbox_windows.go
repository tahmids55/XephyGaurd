//go:build windows

package main

import (
	"context"
	"fmt"
	"os"
	"path/filepath"
	"runtime"
	"sort"
	"strings"
	"sync"
	"time"
	"unicode/utf16"
	"unsafe"

	"golang.org/x/sys/windows"
)

const (
	// Win32 ProcThreadAttribute constants not yet exported in x/sys/windows.
	procThreadAttributeSecurityCapabilities         = 0x00020009
	procThreadAttributeChildProcessPolicy           = 0x0002000E
	procThreadAttributeAllApplicationPackagesPolicy = 0x0002000F

	processCreationChildProcessRestricted       uint32 = 1
	processCreationAllApplicationPackagesOptOut uint32 = 1

	hresultAlreadyExists uintptr = 0x800700B7

	statusAccessViolation     uint32 = 0xC0000005
	statusNoMemory            uint32 = 0xC0000017
	statusIllegalInstruction  uint32 = 0xC000001D
	statusFloatDivideByZero   uint32 = 0xC000008E
	statusFloatInvalidOp      uint32 = 0xC0000090
	statusIntegerDivideByZero uint32 = 0xC0000094
	statusStackOverflow       uint32 = 0xC00000FD
	statusCommitmentLimit     uint32 = 0xC000012D
	statusFatalAppExit        uint32 = 0x40000015
)

var (
	modUserenv    = windows.NewLazySystemDLL("userenv.dll")
	modKernelbase = windows.NewLazySystemDLL("kernelbase.dll")
	modUser32     = windows.NewLazySystemDLL("user32.dll")

	procCreateAppContainerProfile     = modUserenv.NewProc("CreateAppContainerProfile")
	procDeriveAppContainerSidFromName = modUserenv.NewProc("DeriveAppContainerSidFromAppContainerName")
	procDeleteAppContainerProfile     = modUserenv.NewProc("DeleteAppContainerProfile")
	procDeriveCapabilitySidsFromName  = modKernelbase.NewProc("DeriveCapabilitySidsFromName")
	procGetProcessWindowStation       = modUser32.NewProc("GetProcessWindowStation")
	procGetThreadDesktop              = modUser32.NewProc("GetThreadDesktop")
	procGetUserObjectInformationW     = modUser32.NewProc("GetUserObjectInformationW")
	procOpenDesktopW                  = modUser32.NewProc("OpenDesktopW")
	procCloseDesktop                  = modUser32.NewProc("CloseDesktop")
)

type securityCapabilities struct {
	AppContainerSid *windows.SID
	Capabilities    *windows.SIDAndAttributes
	CapabilityCount uint32
	Reserved        uint32
}

type jobObjectBasicAccountingInformation struct {
	TotalUserTime             int64
	TotalKernelTime           int64
	ThisPeriodTotalUserTime   int64
	ThisPeriodTotalKernelTime int64
	TotalPageFaultCount       uint32
	TotalProcesses            uint32
	ActiveProcesses           uint32
	TotalTerminatedProcesses  uint32
}

// WindowsLPACSandbox runs each job inside its slot's registered LPAC AppContainer
// (registryRead capability only) and a per-execution Job Object with 50 ms CPU polling.
type WindowsLPACSandbox struct {
	profilePrefix string
	slotNames     []string
	slotSIDs      []*windows.SID
	capSIDs       []*windows.SID
	desktopName   string
}

// NewPlatformSandbox registers (or reuses) one AppContainer profile per slot and derives
// the registryRead capability SID required for LPAC processes.
func NewPlatformSandbox(profilePrefix string, slots int) (Sandbox, error) {
	return newWindowsLPACSandbox(profilePrefix, slots)
}

func newWindowsLPACSandbox(profilePrefix string, slots int) (*WindowsLPACSandbox, error) {
	if slots <= 0 || slots > MaxSlots {
		return nil, fmt.Errorf("invalid slot count %d", slots)
	}
	capSIDs, err := deriveCapabilitySIDs("registryRead")
	if err != nil {
		return nil, fmt.Errorf("derive registryRead capability: %w", err)
	}
	slotNames := make([]string, slots)
	slotSIDs := make([]*windows.SID, slots)
	for i := 0; i < slots; i++ {
		name := slotProfileName(profilePrefix, i)
		sid, err := ensureAppContainerProfile(name)
		if err != nil {
			return nil, fmt.Errorf("slot %d profile %q: %w", i, name, err)
		}
		slotNames[i] = name
		slotSIDs[i] = sid
	}
	desktop := prepareSandboxDesktop(slotSIDs)
	return &WindowsLPACSandbox{
		profilePrefix: profilePrefix,
		slotNames:     slotNames,
		slotSIDs:      slotSIDs,
		capSIDs:       capSIDs,
		desktopName:   desktop,
	}, nil
}

// DeriveSlotSIDs deterministically derives the AppContainer SID string for each slot without
// modifying profile registration state.
func DeriveSlotSIDs(profilePrefix string, slots int) ([]string, error) {
	out := make([]string, slots)
	for i := 0; i < slots; i++ {
		sid, err := deriveAppContainerSID(slotProfileName(profilePrefix, i))
		if err != nil {
			return nil, fmt.Errorf("slot %d: %w", i, err)
		}
		out[i] = sid.String()
	}
	return out, nil
}

// SlotSID returns the AppContainer SID string for slot i.
func (s *WindowsLPACSandbox) SlotSID(slot int) string {
	if slot < 0 || slot >= len(s.slotSIDs) || s.slotSIDs[slot] == nil {
		return ""
	}
	return s.slotSIDs[slot].String()
}

func (s *WindowsLPACSandbox) Close() error { return nil }

func ensureAppContainerProfile(name string) (*windows.SID, error) {
	namePtr, err := windows.UTF16PtrFromString(name)
	if err != nil {
		return nil, err
	}
	descPtr, err := windows.UTF16PtrFromString("XephyGuard native code runner slot")
	if err != nil {
		return nil, err
	}
	var rawSID *windows.SID
	hr, _, _ := procCreateAppContainerProfile.Call(
		uintptr(unsafe.Pointer(namePtr)),
		uintptr(unsafe.Pointer(namePtr)),
		uintptr(unsafe.Pointer(descPtr)),
		0,
		0,
		uintptr(unsafe.Pointer(&rawSID)),
	)
	if hr == 0 {
		defer windows.FreeSid(rawSID)
		return rawSID.Copy()
	}
	if hr == hresultAlreadyExists {
		return deriveAppContainerSID(name)
	}
	return nil, fmt.Errorf("CreateAppContainerProfile failed: HRESULT 0x%08X", uint32(hr))
}

func deriveAppContainerSID(name string) (*windows.SID, error) {
	namePtr, err := windows.UTF16PtrFromString(name)
	if err != nil {
		return nil, err
	}
	var rawSID *windows.SID
	hr, _, _ := procDeriveAppContainerSidFromName.Call(
		uintptr(unsafe.Pointer(namePtr)),
		uintptr(unsafe.Pointer(&rawSID)),
	)
	if hr != 0 {
		return nil, fmt.Errorf("DeriveAppContainerSidFromAppContainerName failed: HRESULT 0x%08X", uint32(hr))
	}
	defer windows.FreeSid(rawSID)
	return rawSID.Copy()
}

func deleteAppContainerProfile(name string) error {
	namePtr, err := windows.UTF16PtrFromString(name)
	if err != nil {
		return err
	}
	hr, _, _ := procDeleteAppContainerProfile.Call(uintptr(unsafe.Pointer(namePtr)))
	if hr != 0 {
		return fmt.Errorf("DeleteAppContainerProfile failed: HRESULT 0x%08X", uint32(hr))
	}
	return nil
}

func deriveCapabilitySIDs(capName string) ([]*windows.SID, error) {
	capPtr, err := windows.UTF16PtrFromString(capName)
	if err != nil {
		return nil, err
	}
	var (
		groupSIDs  **windows.SID
		groupCount uint32
		capSIDs    **windows.SID
		capCount   uint32
	)
	r1, _, callErr := procDeriveCapabilitySidsFromName.Call(
		uintptr(unsafe.Pointer(capPtr)),
		uintptr(unsafe.Pointer(&groupSIDs)),
		uintptr(unsafe.Pointer(&groupCount)),
		uintptr(unsafe.Pointer(&capSIDs)),
		uintptr(unsafe.Pointer(&capCount)),
	)
	if r1 == 0 {
		return nil, fmt.Errorf("DeriveCapabilitySidsFromName(%q): %w", capName, callErr)
	}
	defer freeLocalSIDArray(groupSIDs, groupCount)
	defer freeLocalSIDArray(capSIDs, capCount)

	if capCount == 0 || capSIDs == nil {
		return nil, fmt.Errorf("DeriveCapabilitySidsFromName(%q) returned no capability SIDs", capName)
	}
	raw := unsafe.Slice(capSIDs, capCount)
	out := make([]*windows.SID, 0, capCount)
	for _, s := range raw {
		if s == nil {
			continue
		}
		cp, err := s.Copy()
		if err != nil {
			return nil, err
		}
		out = append(out, cp)
	}
	if len(out) == 0 {
		return nil, fmt.Errorf("DeriveCapabilitySidsFromName(%q) returned only nil SIDs", capName)
	}
	return out, nil
}

func freeLocalSIDArray(arr **windows.SID, count uint32) {
	if arr == nil {
		return
	}
	if count > 0 {
		for _, s := range unsafe.Slice(arr, count) {
			if s != nil {
				_, _ = windows.LocalFree(windows.Handle(unsafe.Pointer(s)))
			}
		}
	}
	_, _ = windows.LocalFree(windows.Handle(unsafe.Pointer(arr)))
}

func createJobForLimits(lim Limits) (windows.Handle, error) {
	job, err := windows.CreateJobObject(nil, nil)
	if err != nil {
		return 0, fmt.Errorf("CreateJobObject: %w", err)
	}
	var ext windows.JOBOBJECT_EXTENDED_LIMIT_INFORMATION
	ext.BasicLimitInformation.LimitFlags = windows.JOB_OBJECT_LIMIT_KILL_ON_JOB_CLOSE |
		windows.JOB_OBJECT_LIMIT_DIE_ON_UNHANDLED_EXCEPTION |
		windows.JOB_OBJECT_LIMIT_ACTIVE_PROCESS
	ext.BasicLimitInformation.ActiveProcessLimit = uint32(max(1, lim.MaxProcesses))
	if lim.MemoryBytes > 0 {
		ext.BasicLimitInformation.LimitFlags |= windows.JOB_OBJECT_LIMIT_JOB_MEMORY
		ext.JobMemoryLimit = uintptr(lim.MemoryBytes)
	}
	if _, err := windows.SetInformationJobObject(
		job,
		windows.JobObjectExtendedLimitInformation,
		uintptr(unsafe.Pointer(&ext)),
		uint32(unsafe.Sizeof(ext)),
	); err != nil {
		_ = windows.CloseHandle(job)
		return 0, fmt.Errorf("SetInformationJobObject(ExtendedLimit): %w", err)
	}

	ui := windows.JOBOBJECT_BASIC_UI_RESTRICTIONS{
		UIRestrictionsClass: windows.JOB_OBJECT_UILIMIT_DESKTOP |
			windows.JOB_OBJECT_UILIMIT_DISPLAYSETTINGS |
			windows.JOB_OBJECT_UILIMIT_EXITWINDOWS |
			windows.JOB_OBJECT_UILIMIT_GLOBALATOMS |
			windows.JOB_OBJECT_UILIMIT_HANDLES |
			windows.JOB_OBJECT_UILIMIT_READCLIPBOARD |
			windows.JOB_OBJECT_UILIMIT_SYSTEMPARAMETERS |
			windows.JOB_OBJECT_UILIMIT_WRITECLIPBOARD,
	}
	if _, err := windows.SetInformationJobObject(
		job,
		windows.JobObjectBasicUIRestrictions,
		uintptr(unsafe.Pointer(&ui)),
		uint32(unsafe.Sizeof(ui)),
	); err != nil {
		_ = windows.CloseHandle(job)
		return 0, fmt.Errorf("SetInformationJobObject(UIRestrictions): %w", err)
	}
	return job, nil
}

func queryJobCPU(job windows.Handle) (time.Duration, error) {
	var acct jobObjectBasicAccountingInformation
	err := windows.QueryInformationJobObject(
		job,
		windows.JobObjectBasicAccountingInformation,
		uintptr(unsafe.Pointer(&acct)),
		uint32(unsafe.Sizeof(acct)),
		nil,
	)
	if err != nil {
		return 0, err
	}
	ticks := acct.TotalUserTime + acct.TotalKernelTime
	if ticks < 0 {
		ticks = 0
	}
	return time.Duration(ticks) * 100 * time.Nanosecond, nil
}

func queryJobPeakMemory(job windows.Handle) int64 {
	var ext windows.JOBOBJECT_EXTENDED_LIMIT_INFORMATION
	err := windows.QueryInformationJobObject(
		job,
		windows.JobObjectExtendedLimitInformation,
		uintptr(unsafe.Pointer(&ext)),
		uint32(unsafe.Sizeof(ext)),
		nil,
	)
	if err != nil {
		return 0
	}
	return int64(ext.PeakJobMemoryUsed)
}

func createInheritablePipe(childReads bool) (parentEnd, childEnd windows.Handle, err error) {
	var r, w windows.Handle
	if err := windows.CreatePipe(&r, &w, nil, 0); err != nil {
		return 0, 0, err
	}
	if childReads {
		parentEnd, childEnd = w, r
	} else {
		parentEnd, childEnd = r, w
	}
	if err := windows.SetHandleInformation(childEnd, windows.HANDLE_FLAG_INHERIT, windows.HANDLE_FLAG_INHERIT); err != nil {
		_ = windows.CloseHandle(r)
		_ = windows.CloseHandle(w)
		return 0, 0, err
	}
	return parentEnd, childEnd, nil
}

func createEnvBlock(env []string) []uint16 {
	if len(env) == 0 {
		return []uint16{0, 0}
	}
	sorted := make([]string, 0, len(env))
	for _, entry := range env {
		if entry == "" || strings.IndexByte(entry, 0) >= 0 {
			continue
		}
		sorted = append(sorted, entry)
	}
	if len(sorted) == 0 {
		return []uint16{0, 0}
	}
	// CreateProcessW requires Unicode environment blocks sorted case-insensitively by name.
	sort.Slice(sorted, func(i, j int) bool {
		ki, _, _ := strings.Cut(sorted[i], "=")
		kj, _, _ := strings.Cut(sorted[j], "=")
		return strings.ToUpper(ki) < strings.ToUpper(kj)
	})
	var out []uint16
	for _, entry := range sorted {
		out = append(out, utf16.Encode([]rune(entry))...)
		out = append(out, 0)
	}
	out = append(out, 0)
	return out
}

// Run executes spec inside slot's LPAC AppContainer and a dedicated Job Object.
// Wall-clock timing begins immediately after the process is launched (ResumeThread) so Windows
// Defender scanning of freshly compiled binaries during CreateProcessW does not consume run time.
func (s *WindowsLPACSandbox) Run(ctx context.Context, slot int, spec ExecSpec) (ExecResult, error) {
	if slot < 0 || slot >= len(s.slotSIDs) {
		return ExecResult{}, fmt.Errorf("invalid slot %d", slot)
	}
	slotSID := s.slotSIDs[slot]

	// CreateProcessW rewrites TEMP/TMP of an AppContainer process to %LOCALAPPDATA%\Packages\<moniker>\AC\Temp.
	// Since LOCALAPPDATA is pointed at the slot folder, create that directory inside the slot so compilers
	// (gcc/g++) can create temp files without touching any folder outside the slot.
	acTemp := filepath.Join(spec.WorkDir, "Packages", strings.ToLower(s.slotNames[slot]), "AC", "Temp")
	if err := os.MkdirAll(acTemp, 0o700); err != nil {
		return ExecResult{}, fmt.Errorf("create AppContainer temp dir: %w", err)
	}

	job, err := createJobForLimits(spec.Limits)
	if err != nil {
		return ExecResult{}, err
	}
	defer windows.CloseHandle(job)

	stdinParent, stdinChild, err := createInheritablePipe(true)
	if err != nil {
		return ExecResult{}, fmt.Errorf("stdin pipe: %w", err)
	}
	stdoutParent, stdoutChild, err := createInheritablePipe(false)
	if err != nil {
		_ = windows.CloseHandle(stdinParent)
		_ = windows.CloseHandle(stdinChild)
		return ExecResult{}, fmt.Errorf("stdout pipe: %w", err)
	}
	stderrParent, stderrChild, err := createInheritablePipe(false)
	if err != nil {
		_ = windows.CloseHandle(stdinParent)
		_ = windows.CloseHandle(stdinChild)
		_ = windows.CloseHandle(stdoutParent)
		_ = windows.CloseHandle(stdoutChild)
		return ExecResult{}, fmt.Errorf("stderr pipe: %w", err)
	}

	closeChildPipes := func() {
		if stdinChild != 0 {
			_ = windows.CloseHandle(stdinChild)
			stdinChild = 0
		}
		if stdoutChild != 0 {
			_ = windows.CloseHandle(stdoutChild)
			stdoutChild = 0
		}
		if stderrChild != 0 {
			_ = windows.CloseHandle(stderrChild)
			stderrChild = 0
		}
	}
	closeParentPipes := func() {
		if stdinParent != 0 {
			_ = windows.CloseHandle(stdinParent)
			stdinParent = 0
		}
		if stdoutParent != 0 {
			_ = windows.CloseHandle(stdoutParent)
			stdoutParent = 0
		}
		if stderrParent != 0 {
			_ = windows.CloseHandle(stderrParent)
			stderrParent = 0
		}
	}

	capAttrs := make([]windows.SIDAndAttributes, len(s.capSIDs))
	for i, sid := range s.capSIDs {
		capAttrs[i] = windows.SIDAndAttributes{
			Sid:        sid,
			Attributes: windows.SE_GROUP_ENABLED,
		}
	}
	secCaps := securityCapabilities{
		AppContainerSid: slotSID,
		Capabilities:    &capAttrs[0],
		CapabilityCount: uint32(len(capAttrs)),
	}
	lpacPolicy := processCreationAllApplicationPackagesOptOut
	childPolicy := processCreationChildProcessRestricted
	inheritHandles := []windows.Handle{stdinChild, stdoutChild, stderrChild}

	attrCount := uint32(3)
	if !spec.Limits.AllowChildProcesses {
		attrCount = 4
	}
	attrList, err := windows.NewProcThreadAttributeList(attrCount)
	if err != nil {
		closeChildPipes()
		closeParentPipes()
		return ExecResult{}, fmt.Errorf("NewProcThreadAttributeList: %w", err)
	}
	defer attrList.Delete()

	if err := attrList.Update(procThreadAttributeSecurityCapabilities, unsafe.Pointer(&secCaps), unsafe.Sizeof(secCaps)); err != nil {
		closeChildPipes()
		closeParentPipes()
		return ExecResult{}, fmt.Errorf("UpdateProcThreadAttribute(SecurityCapabilities): %w", err)
	}
	if err := attrList.Update(procThreadAttributeAllApplicationPackagesPolicy, unsafe.Pointer(&lpacPolicy), unsafe.Sizeof(lpacPolicy)); err != nil {
		closeChildPipes()
		closeParentPipes()
		return ExecResult{}, fmt.Errorf("UpdateProcThreadAttribute(LPAC): %w", err)
	}
	if err := attrList.Update(windows.PROC_THREAD_ATTRIBUTE_HANDLE_LIST, unsafe.Pointer(&inheritHandles[0]), uintptr(len(inheritHandles))*unsafe.Sizeof(inheritHandles[0])); err != nil {
		closeChildPipes()
		closeParentPipes()
		return ExecResult{}, fmt.Errorf("UpdateProcThreadAttribute(HandleList): %w", err)
	}
	if !spec.Limits.AllowChildProcesses {
		if err := attrList.Update(procThreadAttributeChildProcessPolicy, unsafe.Pointer(&childPolicy), unsafe.Sizeof(childPolicy)); err != nil {
			closeChildPipes()
			closeParentPipes()
			return ExecResult{}, fmt.Errorf("UpdateProcThreadAttribute(ChildProcessPolicy): %w", err)
		}
	}

	appPtr, err := windows.UTF16PtrFromString(spec.App)
	if err != nil {
		closeChildPipes()
		closeParentPipes()
		return ExecResult{}, err
	}
	cmdPtr, err := windows.UTF16PtrFromString(windows.ComposeCommandLine(spec.Args))
	if err != nil {
		closeChildPipes()
		closeParentPipes()
		return ExecResult{}, err
	}
	dirPtr, err := windows.UTF16PtrFromString(spec.WorkDir)
	if err != nil {
		closeChildPipes()
		closeParentPipes()
		return ExecResult{}, err
	}
	envBlock := createEnvBlock(spec.Env)

	var si windows.StartupInfoEx
	si.Cb = uint32(unsafe.Sizeof(si))
	var desktopPtr *uint16
	if s.desktopName != "" {
		if dp, derr := windows.UTF16PtrFromString(s.desktopName); derr == nil {
			desktopPtr = dp
			si.Desktop = desktopPtr
		}
	}
	si.Flags = windows.STARTF_USESTDHANDLES
	si.StdInput = stdinChild
	si.StdOutput = stdoutChild
	si.StdErr = stderrChild
	si.ProcThreadAttributeList = attrList.List()

	var pi windows.ProcessInformation
	consoleFlag := uint32(windows.DETACHED_PROCESS)
	if spec.Limits.AllowChildProcesses {
		// DETACHED_PROCESS gives the parent no console, causing console-subsystem children
		// spawned with flags=0 (like gcc -> cc1/as/ld) to fail console init (0xC0000142) under LPAC.
		// CREATE_NO_WINDOW attaches a hidden console that children inherit without touching a desktop.
		consoleFlag = windows.CREATE_NO_WINDOW
	}
	creationFlags := uint32(windows.EXTENDED_STARTUPINFO_PRESENT|
		windows.CREATE_SUSPENDED|
		windows.CREATE_UNICODE_ENVIRONMENT) | consoleFlag

	err = windows.CreateProcess(
		appPtr,
		cmdPtr,
		nil,
		nil,
		true,
		creationFlags,
		&envBlock[0],
		dirPtr,
		&si.StartupInfo,
		&pi,
	)
	runtime.KeepAlive(capAttrs)
	runtime.KeepAlive(s.capSIDs)
	runtime.KeepAlive(slotSID)
	runtime.KeepAlive(secCaps)
	runtime.KeepAlive(lpacPolicy)
	runtime.KeepAlive(childPolicy)
	runtime.KeepAlive(inheritHandles)
	runtime.KeepAlive(envBlock)
	runtime.KeepAlive(desktopPtr)
	closeChildPipes()
	if err != nil {
		closeParentPipes()
		return ExecResult{}, fmt.Errorf("CreateProcess(%q): %w", spec.App, err)
	}
	defer windows.CloseHandle(pi.Process)

	if err := windows.AssignProcessToJobObject(job, pi.Process); err != nil {
		_ = windows.TerminateProcess(pi.Process, 1)
		_ = windows.CloseHandle(pi.Thread)
		closeParentPipes()
		return ExecResult{}, fmt.Errorf("AssignProcessToJobObject: %w", err)
	}

	// Transfer parent pipe ownership to os.File handles.
	stdinFile := os.NewFile(uintptr(stdinParent), "stdin")
	stdoutFile := os.NewFile(uintptr(stdoutParent), "stdout")
	stderrFile := os.NewFile(uintptr(stderrParent), "stderr")
	stdinParent, stdoutParent, stderrParent = 0, 0, 0

	outputCap := spec.Limits.OutputMaxBytes
	if outputCap <= 0 {
		outputCap = OutputMaxBytes
	}

	exceededCh := make(chan StopReason, 2)
	notifyExceed := func(reason StopReason) {
		select {
		case exceededCh <- reason:
		default:
		}
	}

	var (
		ioWG           sync.WaitGroup
		stdoutBuf      []byte
		stderrBuf      []byte
		stdoutExceeded bool
		stderrExceeded bool
	)

	ioWG.Add(3)
	go func() {
		defer ioWG.Done()
		defer stdinFile.Close()
		if len(spec.Stdin) > 0 {
			_, _ = stdinFile.Write(spec.Stdin)
		}
	}()
	go func() {
		defer ioWG.Done()
		defer stdoutFile.Close()
		stdoutBuf, stdoutExceeded = readBounded(stdoutFile, outputCap, func() { notifyExceed(StopStdoutLimit) })
	}()
	go func() {
		defer ioWG.Done()
		defer stderrFile.Close()
		stderrBuf, stderrExceeded = readBounded(stderrFile, outputCap, func() { notifyExceed(StopStderrLimit) })
	}()

	if _, err := windows.ResumeThread(pi.Thread); err != nil {
		_ = windows.CloseHandle(pi.Thread)
		_ = windows.TerminateJobObject(job, 1)
		ioWG.Wait()
		return ExecResult{}, fmt.Errorf("ResumeThread: %w", err)
	}
	_ = windows.CloseHandle(pi.Thread)

	// Start wall-clock timing after launch (DECISIONS #41).
	launchedAt := time.Now()

	procDone := make(chan struct{})
	go func() {
		_, _ = windows.WaitForSingleObject(pi.Process, windows.INFINITE)
		close(procDone)
	}()

	wallLimit := spec.Limits.WallLimit
	if wallLimit <= 0 {
		wallLimit = msDuration(MaxRunWallMS)
	}
	wallTimer := time.NewTimer(wallLimit)
	defer wallTimer.Stop()

	cpuTicker := time.NewTicker(CPUPollInterval)
	defer cpuTicker.Stop()

	reason := StopNormal
	var wallElapsed time.Duration

monitor:
	for {
		select {
		case <-procDone:
			wallElapsed = time.Since(launchedAt)
			break monitor
		case r := <-exceededCh:
			reason = r
			_ = windows.TerminateJobObject(job, 1)
			<-procDone
			wallElapsed = time.Since(launchedAt)
			break monitor
		case <-cpuTicker.C:
			if spec.Limits.CPULimit > 0 {
				if cpu, qerr := queryJobCPU(job); qerr == nil && cpu >= spec.Limits.CPULimit {
					reason = StopCPULimit
					_ = windows.TerminateJobObject(job, 1)
					<-procDone
					wallElapsed = time.Since(launchedAt)
					break monitor
				}
			}
		case <-wallTimer.C:
			reason = StopWallLimit
			_ = windows.TerminateJobObject(job, 1)
			<-procDone
			wallElapsed = time.Since(launchedAt)
			break monitor
		case <-ctx.Done():
			reason = StopCanceled
			_ = windows.TerminateJobObject(job, 1)
			<-procDone
			wallElapsed = time.Since(launchedAt)
			break monitor
		}
	}

	// Ensure any child processes in the job are gone so stdout/stderr pipes hit EOF immediately.
	_ = windows.TerminateJobObject(job, 1)
	ioWG.Wait()

	cpuTotal, _ := queryJobCPU(job)
	peakMem := queryJobPeakMemory(job)

	var exitCode uint32
	_ = windows.GetExitCodeProcess(pi.Process, &exitCode)

	res := ExecResult{
		Stdout:    stdoutBuf,
		Stderr:    stderrBuf,
		CPUTime:   cpuTotal,
		WallTime:  wallElapsed,
		PeakBytes: peakMem,
		Reason:    reason,
	}

	if res.Reason == StopNormal {
		switch {
		case stdoutExceeded:
			res.Reason = StopStdoutLimit
		case stderrExceeded:
			res.Reason = StopStderrLimit
		case spec.Limits.CPULimit > 0 && cpuTotal > spec.Limits.CPULimit:
			res.Reason = StopCPULimit
		default:
			classifyExitCode(exitCode, &res)
		}
	}

	return res, nil
}

func classifyExitCode(code uint32, res *ExecResult) {
	switch code {
	case 0:
		res.ExitCode = 0
	case statusNoMemory, statusCommitmentLimit:
		res.Reason = StopMemoryLimit
		res.Signal = "SIGKILL"
		res.Message = "Memory limit exceeded"
	case statusAccessViolation:
		res.Reason = StopCrash
		res.Signal = "SIGSEGV"
		res.Message = "Segmentation fault"
	case statusStackOverflow:
		res.Reason = StopCrash
		res.Signal = "SIGSEGV"
		res.Message = "Stack overflow"
	case statusIntegerDivideByZero, statusFloatDivideByZero, statusFloatInvalidOp:
		res.Reason = StopCrash
		res.Signal = "SIGFPE"
		res.Message = "Floating point exception"
	case statusIllegalInstruction:
		res.Reason = StopCrash
		res.Signal = "SIGILL"
		res.Message = "Illegal instruction"
	case statusFatalAppExit:
		res.Reason = StopCrash
		res.Signal = "SIGABRT"
		res.Message = "Aborted"
	default:
		if code >= 0xC0000000 {
			res.Reason = StopCrash
			res.Signal = "SIGKILL"
			res.Message = fmt.Sprintf("Process terminated abnormally (0x%08X)", code)
			return
		}
		res.ExitCode = int(code)
	}
}

func userObjectName(h windows.Handle) string {
	const uoiName = 2
	buf := make([]uint16, 256)
	var needed uint32
	r1, _, _ := procGetUserObjectInformationW.Call(
		uintptr(h), uoiName, uintptr(unsafe.Pointer(&buf[0])), uintptr(len(buf)*2), uintptr(unsafe.Pointer(&needed)),
	)
	if r1 == 0 {
		return ""
	}
	return windows.UTF16ToString(buf)
}

// prepareSandboxDesktop ensures DLLs that link user32.dll (e.g. JDK's jli.dll / jvm.dll) do not
// abort with STATUS_DLL_INIT_FAILED (0xC0000142) inside LPAC.
//   - On an alternate WinSta0 desktop whose DACL excludes LPAC, point StartupInfo.Desktop at WinSta0\Default
//     (when openable), which grants ALL RESTRICTED APPLICATION PACKAGES minimal connect access while the
//     Job Object's JOB_OBJECT_UILIMIT_* flags block all UI / clipboard / desktop interaction.
//   - In a Session 0 service window station (Service-0x0-...), grant the slot SIDs minimal connect access on
//     the service's own non-interactive window station and desktop (best-effort; verified in R.6).
func prepareSandboxDesktop(slotSIDs []*windows.SID) string {
	wsRaw, _, _ := procGetProcessWindowStation.Call()
	dtRaw, _, _ := procGetThreadDesktop.Call(uintptr(windows.GetCurrentThreadId()))
	ws := windows.Handle(wsRaw)
	dt := windows.Handle(dtRaw)
	wsName := userObjectName(ws)
	dtName := userObjectName(dt)

	if strings.EqualFold(wsName, "WinSta0") {
		if !strings.EqualFold(dtName, "Default") {
			if defPtr, err := windows.UTF16PtrFromString("Default"); err == nil {
				const desktopReadObjects = 0x0001
				h, _, _ := procOpenDesktopW.Call(uintptr(unsafe.Pointer(defPtr)), 0, 0, desktopReadObjects)
				if h != 0 {
					_, _, _ = procCloseDesktop.Call(h)
					return `WinSta0\Default`
				}
			}
		}
		return ""
	}

	// Non-WinSta0 (Session 0 Windows service): grant minimal non-interactive connect rights to the
	// slot SIDs on our own private window station and desktop so user32.dll DllMain can initialize.
	const (
		winstaAccess  = 0x00020031 // READ_CONTROL | WINSTA_ENUMDESKTOPS | WINSTA_ACCESSGLOBALATOMS | WINSTA_READATTRIBUTES
		desktopAccess = 0x00020041 // READ_CONTROL | DESKTOP_READOBJECTS | DESKTOP_WRITEOBJECTS
	)
	if ws != 0 {
		grantKernelObjectSIDs(ws, slotSIDs, winstaAccess)
	}
	if dt != 0 {
		grantKernelObjectSIDs(dt, slotSIDs, desktopAccess)
	}
	return ""
}

func grantKernelObjectSIDs(h windows.Handle, sids []*windows.SID, access windows.ACCESS_MASK) {
	sd, err := windows.GetSecurityInfo(h, windows.SE_WINDOW_OBJECT, windows.DACL_SECURITY_INFORMATION)
	if err != nil {
		return
	}
	oldDACL, _, err := sd.DACL()
	if err != nil {
		return
	}
	entries := make([]windows.EXPLICIT_ACCESS, len(sids))
	for i, sid := range sids {
		entries[i] = windows.EXPLICIT_ACCESS{
			AccessPermissions: access,
			AccessMode:        windows.GRANT_ACCESS,
			Inheritance:       windows.NO_INHERITANCE,
			Trustee: windows.TRUSTEE{
				TrusteeForm:  windows.TRUSTEE_IS_SID,
				TrusteeType:  windows.TRUSTEE_IS_USER,
				TrusteeValue: windows.TrusteeValueFromSID(sid),
			},
		}
	}
	newDACL, err := windows.ACLFromEntries(entries, oldDACL)
	if err != nil {
		return
	}
	_ = windows.SetSecurityInfo(h, windows.SE_WINDOW_OBJECT, windows.DACL_SECURITY_INFORMATION, nil, nil, newDACL, nil)
}
