"use client";

import type { ReactNode } from "react";

import { Tooltip, TooltipContent, TooltipTrigger } from "@/components/ui/tooltip";
import { cn } from "@/lib/utils";

/**
 * One line, cut with an ellipsis when the column is narrower than the value. The full value stays in
 * the DOM (screen readers and copy/paste get all of it) and is shown in a tooltip on hover and on
 * keyboard focus (WCAG 1.4.13: dismissible with Escape, hoverable).
 */
export function TruncatedText({
  value,
  children,
  className,
  mono = false,
}: {
  value: string;
  children?: ReactNode;
  className?: string;
  mono?: boolean;
}) {
  const Tag = mono ? "code" : "span";
  return (
    <Tooltip>
      <TooltipTrigger asChild>
        <Tag
          tabIndex={0}
          className={cn(
            "block max-w-full truncate rounded-sm outline-none focus-visible:ring-2 focus-visible:ring-ring",
            mono && "font-mono",
            className,
          )}
        >
          {children ?? value}
        </Tag>
      </TooltipTrigger>
      <TooltipContent className={cn("max-w-md break-all", mono && "font-mono")}>{value}</TooltipContent>
    </Tooltip>
  );
}
