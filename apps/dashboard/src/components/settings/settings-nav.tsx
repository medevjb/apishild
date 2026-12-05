"use client";

import Link from "next/link";
import { usePathname } from "next/navigation";

import { SETTINGS_SECTIONS } from "@/navigation/nav-items";
import { cn } from "@/lib/utils";

/** Settings sub-navigation: a left list at ≥1024px, horizontal tabs below (LAYOUT.md §4). */
export function SettingsNav() {
  const pathname = usePathname();
  return (
    <nav aria-label="Settings" className="lg:w-48 lg:shrink-0">
      <ul className="flex gap-1 overflow-x-auto border-b pb-px lg:flex-col lg:border-b-0">
        {SETTINGS_SECTIONS.map((section) => {
          const active = section.url === "/settings" ? pathname === "/settings" : pathname.startsWith(section.url);
          return (
            <li key={section.id}>
              <Link
                href={section.url}
                aria-current={active ? "page" : undefined}
                className={cn(
                  "block rounded-md px-3 py-1.5 text-dense whitespace-nowrap text-text-muted hover:bg-accent hover:text-foreground max-md:py-2.5",
                  active && "bg-accent font-medium text-foreground",
                )}
              >
                {section.title}
              </Link>
            </li>
          );
        })}
      </ul>
    </nav>
  );
}
