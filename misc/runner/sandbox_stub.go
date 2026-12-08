//go:build !windows

package main

import "context"

type unsupportedSandbox struct{}

func NewPlatformSandbox(profilePrefix string, slots int) (Sandbox, error) {
	return &unsupportedSandbox{}, ErrUnsupportedPlatform
}

func DeriveSlotSIDs(profilePrefix string, slots int) ([]string, error) {
	return nil, ErrUnsupportedPlatform
}

func (u *unsupportedSandbox) Run(ctx context.Context, slot int, spec ExecSpec) (ExecResult, error) {
	return ExecResult{}, ErrUnsupportedPlatform
}

func (u *unsupportedSandbox) Close() error { return nil }
