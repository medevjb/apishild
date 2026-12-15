"use client";

import { CheckIcon, CopyIcon, TriangleAlertIcon } from "lucide-react";
import { useId, useState } from "react";

import { Button } from "@/components/ui/button";
import { Checkbox } from "@/components/ui/checkbox";
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from "@/components/ui/dialog";
import type { ApiKey, Propagation } from "@/lib/api/types";
import { formatUtc } from "@/lib/format";

import { PropagationNotice } from "./propagation-notice";

/** What the reveal dialog shows. Lives only in the parent's component state, never in a cache. */
export interface RevealedKey {
  secret: string;
  name: string;
  prefix: string;
  propagation: Propagation;
  action: "create" | "rotate";
  /** The old key after a rotation (revoked now, or active until its shortened expiry). */
  previous?: Pick<ApiKey, "name" | "masked_key" | "status" | "expires_at">;
}

/**
 * One-time reveal of a new API key (FR-05, DESIGN_SYSTEM "one-time secret reveal with explicit
 * acknowledgement"). The secret is rendered only here; closing requires the acknowledgement and
 * the parent drops the secret from state on close.
 */
export function SecretRevealDialog({ revealed, onClose }: { revealed: RevealedKey | null; onClose: () => void }) {
  return (
    <Dialog
      open={revealed !== null}
      onOpenChange={(open) => {
        // Closing is only possible through "Done" after the acknowledgement.
        if (!open) return;
      }}
    >
      {revealed ? <RevealContent key={revealed.prefix} revealed={revealed} onClose={onClose} /> : null}
    </Dialog>
  );
}

function RevealContent({ revealed, onClose }: { revealed: RevealedKey; onClose: () => void }) {
  const [acknowledged, setAcknowledged] = useState(false);
  const [copyState, setCopyState] = useState<"idle" | "copied" | "failed">("idle");
  const secretId = useId();
  const ackId = useId();

  const copy = async () => {
    try {
      await navigator.clipboard.writeText(revealed.secret);
      setCopyState("copied");
    } catch {
      setCopyState("failed");
    }
  };

  return (
    <DialogContent
      showCloseButton={false}
      className="sm:max-w-lg"
      onEscapeKeyDown={(event) => {
        if (!acknowledged) event.preventDefault();
        else onClose();
      }}
      onInteractOutside={(event) => event.preventDefault()}
    >
      <DialogHeader>
        <DialogTitle>{revealed.action === "rotate" ? "Copy the new key" : "Copy your new API key"}</DialogTitle>
        <DialogDescription>
          Key <strong className="text-foreground">{revealed.name}</strong> was {revealed.action === "rotate" ? "rotated" : "created"}.
        </DialogDescription>
      </DialogHeader>

      <div className="flex items-start gap-2 rounded-md border border-warning/50 bg-warning-subtle p-3 text-sm">
        <TriangleAlertIcon className="mt-0.5 size-4 shrink-0 text-warning" aria-hidden />
        <p>
          <strong>This is the only time the key is shown.</strong> APIShield keeps only a digest, so nobody can show it
          again. Copy it now and store it in a secret manager. If you lose it, rotate the key.
        </p>
      </div>

      <div className="space-y-1.5">
        <p id={secretId} className="text-xs font-medium text-text-muted">
          API key
        </p>
        <div className="flex items-start gap-2 rounded-md border bg-surface-2 p-2">
          <code
            data-testid="api-key-secret"
            aria-labelledby={secretId}
            className="min-w-0 flex-1 font-mono text-dense break-all select-all"
          >
            {revealed.secret}
          </code>
        </div>
        <div className="flex flex-wrap items-center gap-2">
          <Button type="button" size="sm" variant="outline" onClick={copy}>
            {copyState === "copied" ? <CheckIcon aria-hidden /> : <CopyIcon aria-hidden />}
            Copy key
          </Button>
          <span role="status" className="text-xs text-text-muted">
            {copyState === "copied"
              ? "Copied to the clipboard."
              : copyState === "failed"
                ? "Could not copy automatically. Select the key and copy it manually."
                : ""}
          </span>
        </div>
        <p className="text-xs text-text-muted">
          Send it to the gateway in the <code className="font-mono">X-API-Key</code> header.
        </p>
      </div>

      {revealed.previous ? (
        <p className="text-sm text-text-muted">
          The previous key <code className="font-mono text-foreground">{revealed.previous.masked_key}</code>{" "}
          {revealed.previous.status === "active" && revealed.previous.expires_at
            ? `keeps working until ${formatUtc(revealed.previous.expires_at)}.`
            : "was revoked."}
        </p>
      ) : null}

      <PropagationNotice propagation={revealed.propagation} action={revealed.action} />

      <label htmlFor={ackId} className="flex items-start gap-2 text-sm">
        <Checkbox
          id={ackId}
          checked={acknowledged}
          onCheckedChange={(checked) => setAcknowledged(checked === true)}
          className="mt-0.5"
        />
        I have copied this key and stored it safely.
      </label>

      <DialogFooter>
        <Button type="button" disabled={!acknowledged} onClick={onClose}>
          Done
        </Button>
      </DialogFooter>
    </DialogContent>
  );
}
