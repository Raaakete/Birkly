package main

import "testing"

func TestAppleScriptQuote_escapesBackslashesAndQuotes(t *testing.T) {
	const raw = `foo\"bar\`
	got := appleScriptQuote(raw)
	want := `"foo\\\"bar\\"`
	if got != want {
		t.Fatalf("appleScriptQuote(%q) = %q, want %q", raw, got, want)
	}
}