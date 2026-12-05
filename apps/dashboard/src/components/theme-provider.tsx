"use client";

// Adapted from Studio Admin (MIT) — see THIRD_PARTY_NOTICES.md
// (theme switching: light / dark / system, persisted in a cookie rather than localStorage.)

import { useCallback, useEffect, useSyncExternalStore } from "react";

import { readCookie, writeCookie } from "@/lib/cookies";
import { THEME_COOKIE, applyTheme, parseThemeMode, type ThemeMode } from "@/lib/theme";

const listeners = new Set<() => void>();

function subscribe(listener: () => void) {
  listeners.add(listener);
  return () => listeners.delete(listener);
}

const getSnapshot = (): ThemeMode => parseThemeMode(readCookie(THEME_COOKIE));
const getServerSnapshot = (): ThemeMode => "system";

/** Theme mode from the `apishield_theme` cookie; the boot script already applied it pre-paint. */
export function useTheme(): { mode: ThemeMode; setMode: (mode: ThemeMode) => void } {
  const mode = useSyncExternalStore(subscribe, getSnapshot, getServerSnapshot);

  const setMode = useCallback((next: ThemeMode) => {
    writeCookie(THEME_COOKIE, next);
    applyTheme(next);
    listeners.forEach((listener) => listener());
  }, []);

  return { mode, setMode };
}

/** Follows OS theme changes while the mode is "system". Render once near the root. */
export function SystemThemeListener() {
  const { mode } = useTheme();
  useEffect(() => {
    if (mode !== "system") return;
    const media = window.matchMedia("(prefers-color-scheme: dark)");
    const onChange = () => applyTheme("system");
    media.addEventListener("change", onChange);
    return () => media.removeEventListener("change", onChange);
  }, [mode]);
  return null;
}
