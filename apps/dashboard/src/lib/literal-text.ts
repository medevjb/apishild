/**
 * Untrusted text from the gateway or an imported document (paths, user agents, JWT subjects,
 * OpenAPI summaries; docs/API.md §15.6, TEL-04, FE-03, OAS-07) is rendered as React text nodes,
 * so HTML never becomes markup. This helper also makes invisible characters visible, so CR/LF
 * cannot fake extra lines, ANSI escapes cannot recolour a terminal it is copied to, and bidi
 * overrides cannot reorder what the reader sees.
 */

const NAMED: Record<string, string> = {
  "\r": "\\r",
  "\n": "\\n",
  "\t": "\\t",
  "\u001b": "\\x1b",
  "\u0000": "\\0",
};

// C0 controls, DEL, C1 controls, line/paragraph separators, bidi marks/overrides/isolates, BOM.
const INVISIBLE = new RegExp(
  "[" +
    "\\u0000-\\u001f\\u007f-\\u009f" +
    "\\u2028\\u2029" +
    "\\u200e\\u200f\\u202a-\\u202e\\u2066-\\u2069" +
    "\\ufeff" +
    "]",
  "g",
);

function escapeChar(char: string): string {
  const named = NAMED[char];
  if (named) return named;
  const code = char.codePointAt(0) ?? 0;
  return code <= 0xff ? `\\x${code.toString(16).padStart(2, "0")}` : `\\u${code.toString(16).padStart(4, "0")}`;
}

/** Replaces control and bidi characters with visible escapes (for example `\r`, `\n`, `\x1b`). */
export function toVisibleText(value: string): string {
  return value.replace(INVISIBLE, escapeChar);
}

/** True when `toVisibleText` would change the value (used to flag escaped text). */
export function hasInvisibleCharacters(value: string): boolean {
  INVISIBLE.lastIndex = 0;
  const found = INVISIBLE.test(value);
  INVISIBLE.lastIndex = 0;
  return found;
}
