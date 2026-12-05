"use client";

// Adapted from Studio Admin (MIT) — see THIRD_PARTY_NOTICES.md
// (src/app/(main)/dashboard/_components/header/search-dialog.tsx: cmdk dialog over the navigation
// model with a keyboard shortcut.)

import { LogOutIcon, MonitorIcon, MoonIcon, SearchIcon, SunIcon } from "lucide-react";
import { useRouter } from "next/navigation";
import { useEffect, useState } from "react";

import { useTheme } from "@/components/theme-provider";
import { useWorkspace } from "@/components/workspace-provider";
import { Button } from "@/components/ui/button";
import {
  Command,
  CommandDialog,
  CommandEmpty,
  CommandGroup,
  CommandInput,
  CommandItem,
  CommandList,
  CommandSeparator,
} from "@/components/ui/command";
import { NAV_GROUPS, SETTINGS_SECTIONS } from "@/navigation/nav-items";

import { useSignOut } from "./use-sign-out";

function isTypingTarget(target: EventTarget | null): boolean {
  if (!(target instanceof HTMLElement)) return false;
  return target.isContentEditable || ["INPUT", "TEXTAREA", "SELECT"].includes(target.tagName);
}

export function CommandPalette() {
  const [open, setOpen] = useState(false);
  const router = useRouter();
  const { setMode } = useTheme();
  const { environments, environment, setEnvironment } = useWorkspace();
  const { signOut } = useSignOut();

  useEffect(() => {
    const onKeyDown = (event: KeyboardEvent) => {
      if (event.key.toLowerCase() === "k" && (event.metaKey || event.ctrlKey)) {
        event.preventDefault();
        setOpen((value) => !value);
      } else if (event.key === "/" && !isTypingTarget(event.target)) {
        event.preventDefault();
        setOpen(true);
      }
    };
    document.addEventListener("keydown", onKeyDown);
    return () => document.removeEventListener("keydown", onKeyDown);
  }, []);

  const run = (action: () => void) => {
    setOpen(false);
    action();
  };

  return (
    <>
      <Button
        type="button"
        variant="outline"
        onClick={() => setOpen(true)}
        className="h-8 w-60 justify-start gap-2 px-2.5 font-normal text-text-muted max-lg:w-8 max-lg:justify-center max-lg:px-0 max-md:size-10"
        aria-label="Search or jump to… (Ctrl+K)"
        aria-keyshortcuts="Control+K Meta+K /"
      >
        <SearchIcon aria-hidden />
        <span className="flex-1 text-left text-dense max-lg:hidden">Search or jump to…</span>
        <kbd className="rounded-sm border bg-surface-2 px-1 font-sans text-2xs max-lg:hidden">Ctrl K</kbd>
      </Button>
      <CommandDialog
        open={open}
        onOpenChange={setOpen}
        title="Command palette"
        description="Jump to a page, switch environment or run an action."
        className="top-[15vh] sm:max-w-xl"
      >
        <Command>
          <CommandInput placeholder="Search pages and actions…" aria-label="Search pages and actions" />
          <CommandList>
            <CommandEmpty>No results.</CommandEmpty>
            <CommandGroup heading="Navigate">
              {NAV_GROUPS.flatMap((group) => group.items).map((item) => {
                const Icon = item.icon;
                return (
                  <CommandItem
                    key={item.id}
                    value={`navigate ${item.title}`}
                    disabled={!item.url}
                    onSelect={() => item.url && run(() => router.push(item.url!))}
                  >
                    <Icon aria-hidden />
                    <span className="flex-1">{item.title}</span>
                    {!item.url ? (
                      <span className="text-2xs text-text-muted">Phase {item.availableInPhase}</span>
                    ) : null}
                  </CommandItem>
                );
              })}
              {SETTINGS_SECTIONS.filter((s) => s.id !== "general").map((section) => (
                <CommandItem
                  key={section.id}
                  value={`navigate settings ${section.title}`}
                  onSelect={() => run(() => router.push(section.url))}
                >
                  <span className="flex-1">Settings / {section.title}</span>
                </CommandItem>
              ))}
            </CommandGroup>
            {environments.length > 0 ? (
              <>
                <CommandSeparator />
                <CommandGroup heading="Switch environment">
                  {environments.map((env) => (
                    <CommandItem
                      key={env.id}
                      value={`environment ${env.name} ${env.slug}`}
                      onSelect={() => run(() => setEnvironment(env.id))}
                    >
                      <span className="flex-1">{env.name}</span>
                      {env.id === environment?.id ? <span className="text-2xs text-text-muted">Current</span> : null}
                    </CommandItem>
                  ))}
                </CommandGroup>
              </>
            ) : null}
            <CommandSeparator />
            <CommandGroup heading="Actions">
              <CommandItem value="theme light" onSelect={() => run(() => setMode("light"))}>
                <SunIcon aria-hidden /> Use light theme
              </CommandItem>
              <CommandItem value="theme dark" onSelect={() => run(() => setMode("dark"))}>
                <MoonIcon aria-hidden /> Use dark theme
              </CommandItem>
              <CommandItem value="theme system" onSelect={() => run(() => setMode("system"))}>
                <MonitorIcon aria-hidden /> Use system theme
              </CommandItem>
              <CommandItem value="sign out log out" onSelect={() => run(() => void signOut())}>
                <LogOutIcon aria-hidden /> Sign out
              </CommandItem>
            </CommandGroup>
          </CommandList>
        </Command>
      </CommandDialog>
    </>
  );
}
