"use client";

// Adapted from Studio Admin (MIT) — see THIRD_PARTY_NOTICES.md
// (src/app/(main)/dashboard/_components/sidebar/nav-user.tsx: avatar initials + account menu.)

import { LogOutIcon } from "lucide-react";

import { useTheme } from "@/components/theme-provider";
import { useWorkspace } from "@/components/workspace-provider";
import { Button } from "@/components/ui/button";
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuLabel,
  DropdownMenuRadioGroup,
  DropdownMenuRadioItem,
  DropdownMenuSeparator,
  DropdownMenuTrigger,
} from "@/components/ui/dropdown-menu";
import { ROLE_LABELS } from "@/lib/rbac";
import { THEME_MODES, parseThemeMode } from "@/lib/theme";

import { useSignOut } from "./use-sign-out";

export function initials(name: string): string {
  const parts = name.trim().split(/\s+/).filter(Boolean);
  if (parts.length === 0) return "?";
  const first = parts[0][0] ?? "";
  const last = parts.length > 1 ? (parts[parts.length - 1][0] ?? "") : "";
  return (first + last).toUpperCase();
}

const THEME_LABEL = { system: "System", light: "Light", dark: "Dark" } as const;

export function ProfileMenu() {
  const { me, role, organization } = useWorkspace();
  const { mode, setMode } = useTheme();
  const { signOut, pending } = useSignOut();

  return (
    <DropdownMenu>
      <DropdownMenuTrigger asChild>
        <Button
          type="button"
          variant="ghost"
          size="icon"
          className="rounded-full"
          aria-label={`Account menu for ${me.user.name}`}
        >
          <span
            aria-hidden
            className="flex size-7 items-center justify-center rounded-full bg-surface-3 text-2xs font-semibold"
          >
            {initials(me.user.name)}
          </span>
        </Button>
      </DropdownMenuTrigger>
      <DropdownMenuContent align="end" className="w-64">
        <DropdownMenuLabel className="font-normal">
          <span className="block text-xs text-text-muted">Signed in as</span>
          <span className="block truncate text-sm font-medium">{me.user.name}</span>
          <span className="block truncate text-xs text-text-muted">{me.user.email}</span>
          {role && organization ? (
            <span className="mt-1 block text-xs text-text-muted">
              {ROLE_LABELS[role]} in {organization.name}
            </span>
          ) : null}
        </DropdownMenuLabel>
        <DropdownMenuSeparator />
        <DropdownMenuLabel className="text-2xs text-text-muted">Theme</DropdownMenuLabel>
        <DropdownMenuRadioGroup value={mode} onValueChange={(value) => setMode(parseThemeMode(value))}>
          {THEME_MODES.map((m) => (
            <DropdownMenuRadioItem key={m} value={m}>
              {THEME_LABEL[m]}
            </DropdownMenuRadioItem>
          ))}
        </DropdownMenuRadioGroup>
        <DropdownMenuSeparator />
        <DropdownMenuItem
          disabled={pending}
          onSelect={(event) => {
            event.preventDefault();
            void signOut();
          }}
        >
          <LogOutIcon aria-hidden />
          {pending ? "Signing out…" : "Sign out"}
        </DropdownMenuItem>
      </DropdownMenuContent>
    </DropdownMenu>
  );
}
