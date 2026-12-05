// Adapted from Studio Admin (MIT) — see THIRD_PARTY_NOTICES.md
// (src/scripts/theme-boot.tsx and src/lib/preferences: cookie-persisted theme mode applied
// before hydration so the root layout stays static.)

export type ThemeMode = "system" | "light" | "dark";
export const THEME_MODES: readonly ThemeMode[] = ["system", "light", "dark"];
export const THEME_COOKIE = "apishield_theme";

export function parseThemeMode(value: string | null | undefined): ThemeMode {
  return value === "light" || value === "dark" || value === "system" ? value : "system";
}

export function resolveTheme(mode: ThemeMode, prefersDark: boolean): "light" | "dark" {
  if (mode === "system") return prefersDark ? "dark" : "light";
  return mode;
}

/** Applies a resolved theme to <html>: the `dark` class (tokens.css) and `color-scheme`. */
export function applyTheme(mode: ThemeMode, root: HTMLElement = document.documentElement): void {
  const prefersDark = window.matchMedia?.("(prefers-color-scheme: dark)").matches ?? false;
  const resolved = resolveTheme(mode, prefersDark);
  root.classList.toggle("dark", resolved === "dark");
  root.style.colorScheme = resolved;
  root.dataset.themeMode = mode;
}

/**
 * Inline script for <head>: reads the theme cookie and sets the class before first paint, avoiding
 * a flash of the wrong theme. No localStorage is used. Also applies the persisted sidebar state.
 */
export const THEME_BOOT_SCRIPT = `(function(){try{var d=document.documentElement;var m=(document.cookie.match(/(?:^|; )${THEME_COOKIE}=([^;]*)/)||[])[1];if(m!=="light"&&m!=="dark")m="system";var dark=m==="dark"||(m==="system"&&window.matchMedia&&window.matchMedia("(prefers-color-scheme: dark)").matches);d.classList.toggle("dark",dark);d.style.colorScheme=dark?"dark":"light";d.dataset.themeMode=m;}catch(e){}})();`;
