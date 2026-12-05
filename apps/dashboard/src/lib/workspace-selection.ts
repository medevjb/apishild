import { deleteCookie, readCookie, writeCookie } from "@/lib/cookies";

/**
 * The selected organization / project / environment, persisted in cookies (not localStorage).
 * IDs are not secrets; every request is still authorized by the API, and an unknown or foreign
 * ID simply falls back to the first item the user can see.
 */
export const SELECTION_COOKIES = {
  organization: "apishield_org",
  project: "apishield_project",
  environment: "apishield_env",
} as const;

export interface Selection {
  organization: string | null;
  project: string | null;
  environment: string | null;
}

const listeners = new Set<() => void>();
let cached: { raw: string; value: Selection } | null = null;

export function subscribeSelection(listener: () => void): () => void {
  listeners.add(listener);
  return () => listeners.delete(listener);
}

export function getSelection(): Selection {
  const raw = typeof document === "undefined" ? "" : document.cookie;
  if (cached && cached.raw === raw) return cached.value;
  const value: Selection = {
    organization: readCookie(SELECTION_COOKIES.organization, raw),
    project: readCookie(SELECTION_COOKIES.project, raw),
    environment: readCookie(SELECTION_COOKIES.environment, raw),
  };
  cached = { raw, value };
  return value;
}

export const EMPTY_SELECTION: Selection = { organization: null, project: null, environment: null };

function notify() {
  listeners.forEach((listener) => listener());
}

export function selectOrganization(id: string): void {
  writeCookie(SELECTION_COOKIES.organization, id);
  deleteCookie(SELECTION_COOKIES.project);
  deleteCookie(SELECTION_COOKIES.environment);
  notify();
}

export function selectProject(id: string): void {
  writeCookie(SELECTION_COOKIES.project, id);
  deleteCookie(SELECTION_COOKIES.environment);
  notify();
}

export function selectEnvironment(id: string): void {
  writeCookie(SELECTION_COOKIES.environment, id);
  notify();
}

/** Picks the stored ID when it is still visible to the user, else the first available item. */
export function resolveSelected<T extends { id: string }>(items: readonly T[], storedId: string | null): T | null {
  if (items.length === 0) return null;
  return items.find((item) => item.id === storedId) ?? items[0];
}
