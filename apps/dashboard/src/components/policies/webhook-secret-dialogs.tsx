"use client";

import { CheckIcon, CircleAlertIcon, CopyIcon, Loader2Icon, TriangleAlertIcon } from "lucide-react";
import { useId, useState, type FormEvent } from "react";

import { RequestId } from "@/components/feedback/copy-button";
import { describeMutationError } from "@/components/feedback/toast-error";
import { Field, FormAlert, fieldA11y } from "@/components/forms/field";
import { PropagationNotice } from "@/components/security/propagation-notice";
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
import { Input } from "@/components/ui/input";
import { isApiError } from "@/lib/api/errors";
import { api } from "@/lib/api/endpoints";
import type { CreateWebhookSecretRequest, Propagation, WebhookProvider, WebhookSecret, WebhookSignaturePolicy } from "@/lib/api/types";
import { describeGatewayError, mapFieldErrors, resolveFields } from "@/lib/form-errors";
import {
  isoToLocalInput,
  localInputToIso,
  providerCanGenerate,
  ROTATION_GRACE_MAX_MS,
  WEBHOOK_PROVIDER_LABELS,
} from "@/lib/security";
import { webhookGraceProblem, webhookSecretProblem } from "@/lib/validation-security";

/** A server-generated value, shown once. Lives only in the panel's component state, never in a cache. */
export interface RevealedWebhookSecret {
  value: string;
  fingerprint: string;
  provider: WebhookProvider;
  propagation: Propagation;
}

const PASTE_HELP: Record<WebhookProvider, string> = {
  github: "Paste the secret you entered in the GitHub webhook settings.",
  stripe: "Paste the endpoint's signing secret from the Stripe dashboard (it starts with whsec_).",
  slack: "Paste the Signing Secret from your Slack app's Basic Information page.",
  standard_webhooks: "Paste the sender's signing secret (whsec_ followed by base64).",
};

const LIMIT_TEXT =
  "A policy can have at most 2 active signing secrets. Revoke the secret that is still in its grace period first, or revoke the current secret immediately instead of keeping it.";

type Method = "paste" | "generate";
type Grace = "now" | "later";
type FieldName = "secret" | "generate" | "previous_expires_at";

/**
 * Add (no active secret) or rotate (an active one exists) a signing secret. Calls the API directly
 * (not through a cached mutation), so the value is never stored by the query client. The form is
 * unmounted when the dialog closes, which drops a pasted value from state.
 */
export function AddWebhookSecretDialog({
  policy,
  open,
  onOpenChange,
  onAdded,
  onLimitReached,
}: {
  policy: WebhookSignaturePolicy;
  open: boolean;
  onOpenChange: (open: boolean) => void;
  onAdded: (result: { secret: WebhookSecret; value: string | null; propagation: Propagation }) => void;
  /** 422 `limit_exceeded`: the policy's secret count changed; refresh it. */
  onLimitReached: () => void;
}) {
  return (
    <Dialog open={open} onOpenChange={onOpenChange}>
      <DialogContent className="sm:max-w-lg">
        {open ? (
          <AddSecretForm policy={policy} onCancel={() => onOpenChange(false)} onAdded={onAdded} onLimitReached={onLimitReached} />
        ) : null}
      </DialogContent>
    </Dialog>
  );
}

function defaultGraceEnd(): string {
  return isoToLocalInput(new Date(Date.now() + 24 * 60 * 60 * 1000).toISOString());
}

function AddSecretForm({
  policy,
  onCancel,
  onAdded,
  onLimitReached,
}: {
  policy: WebhookSignaturePolicy;
  onCancel: () => void;
  onAdded: (result: { secret: WebhookSecret; value: string | null; propagation: Propagation }) => void;
  onLimitReached: () => void;
}) {
  const provider = policy.config.provider;
  const canGenerate = providerCanGenerate(provider);
  const rotating = policy.active_secret_count > 0;
  const [method, setMethod] = useState<Method>(canGenerate ? "generate" : "paste");
  const [secret, setSecret] = useState("");
  const [grace, setGrace] = useState<Grace>("now");
  const [graceEnd, setGraceEnd] = useState(defaultGraceEnd);
  const [maxGrace] = useState(() => isoToLocalInput(new Date(Date.now() + ROTATION_GRACE_MAX_MS).toISOString()));
  const [errors, setErrors] = useState<Partial<Record<FieldName, string>>>({});
  const [failure, setFailure] = useState<unknown>(null);
  const [pending, setPending] = useState(false);
  const id = useId();
  const providerName = WEBHOOK_PROVIDER_LABELS[provider];

  const submit = async (event: FormEvent) => {
    event.preventDefault();
    setFailure(null);
    const next: typeof errors = {};
    if (method === "paste") {
      const problem = webhookSecretProblem(provider, secret);
      if (problem) next.secret = problem;
    }
    const graceIso = rotating && grace === "later" ? localInputToIso(graceEnd) : null;
    if (rotating && grace === "later") {
      const problem = webhookGraceProblem(graceIso);
      if (problem) next.previous_expires_at = problem;
    }
    setErrors(next);
    if (Object.keys(next).length > 0) {
      const first = Object.keys(next)[0];
      document.getElementById(`${id}-${first}`)?.focus();
      return;
    }
    const body: CreateWebhookSecretRequest = method === "generate" ? { generate: true } : { secret };
    if (rotating) body.previous_expires_at = graceIso;
    setPending(true);
    try {
      const response = await api.createWebhookSecret(policy.id, body);
      // Keep only metadata; a generated value goes straight to the one-time reveal.
      const { secret: generated, ...metadata } = response.data;
      setSecret("");
      onAdded({
        secret: metadata,
        value: method === "generate" && typeof generated === "string" ? generated : null,
        propagation: response.meta.propagation,
      });
    } catch (error) {
      if (isApiError(error) && error.code === "limit_exceeded") {
        onLimitReached();
        setFailure(error);
      } else if (isApiError(error) && Object.keys(error.fields).length > 0) {
        const { mapped, unmapped } = mapFieldErrors(error, resolveFields("secret", "generate", "previous_expires_at"));
        setErrors(Object.fromEntries(mapped.map((m) => [m.field, m.message])));
        if (unmapped.length > 0 || mapped.length === 0) setFailure(error);
      } else {
        setFailure(error);
      }
    } finally {
      setPending(false);
    }
  };

  return (
    <form onSubmit={submit} noValidate className="grid gap-4">
      <DialogHeader>
        <DialogTitle>{rotating ? "Rotate signing secret" : "Add signing secret"}</DialogTitle>
        <DialogDescription>
          {rotating
            ? `Adds a new ${providerName} signing secret to ${policy.name}. Choose what happens to the current one.`
            : `Adds the secret ${providerName} signs deliveries with to ${policy.name}.`}
        </DialogDescription>
      </DialogHeader>
      {failure ? (
        <FormAlert title={rotating ? "Could not rotate the secret" : "Could not add the secret"}>
          <p>{addErrorText(failure)}</p>
          {isApiError(failure) && failure.requestId ? <RequestId id={failure.requestId} /> : null}
        </FormAlert>
      ) : null}

      <fieldset className="space-y-2" aria-describedby={errors.generate ? `${id}-generate-error` : undefined}>
        <legend className="text-sm font-medium">Secret</legend>
        {canGenerate ? (
          <label className="flex items-start gap-2 rounded-md border p-3 text-sm">
            <input
              id={`${id}-generate`}
              type="radio"
              name={`${id}-method`}
              value="generate"
              checked={method === "generate"}
              onChange={() => setMethod("generate")}
              className="mt-1 accent-[var(--primary)]"
            />
            <span>
              <span className="font-medium">Generate a secret</span>
              <span className="block text-xs text-text-muted">
                APIShield creates a random secret and shows it once, so you can enter it in {providerName}.
              </span>
            </span>
          </label>
        ) : (
          <p className="text-xs text-text-muted">{providerName} issues the signing secret itself, so it cannot be generated here.</p>
        )}
        <label className="flex items-start gap-2 rounded-md border p-3 text-sm">
          <input
            type="radio"
            name={`${id}-method`}
            value="paste"
            checked={method === "paste"}
            onChange={() => setMethod("paste")}
            className="mt-1 accent-[var(--primary)]"
          />
          <span>
            <span className="font-medium">Paste a secret</span>
            <span className="block text-xs text-text-muted">{PASTE_HELP[provider]} It is never shown back.</span>
          </span>
        </label>
        {errors.generate ? (
          <p id={`${id}-generate-error`} className="flex items-start gap-1 text-xs text-danger">
            <CircleAlertIcon className="mt-px size-3.5 shrink-0" aria-hidden />
            {errors.generate}
          </p>
        ) : null}
        {method === "paste" ? (
          <Field id={`${id}-secret`} label="Signing secret" error={errors.secret}>
            <Input
              {...fieldA11y(`${id}-secret`, errors.secret)}
              type="password"
              value={secret}
              onChange={(event) => setSecret(event.target.value)}
              autoComplete="off"
              spellCheck={false}
              autoCapitalize="none"
              autoCorrect="off"
              data-1p-ignore
              data-lpignore="true"
              className="font-mono"
            />
          </Field>
        ) : null}
      </fieldset>

      {rotating ? (
        <fieldset className="space-y-2" aria-describedby={errors.previous_expires_at ? `${id}-previous_expires_at-error` : undefined}>
          <legend className="text-sm font-medium">Current secret</legend>
          <label className="flex items-start gap-2 rounded-md border p-3 text-sm">
            <input
              type="radio"
              name={`${id}-grace`}
              value="now"
              checked={grace === "now"}
              onChange={() => setGrace("now")}
              className="mt-1 accent-[var(--primary)]"
            />
            <span>
              <span className="font-medium">Revoke immediately</span>
              <span className="block text-xs text-text-muted">Deliveries signed with the current secret are rejected right away.</span>
            </span>
          </label>
          <label className="flex items-start gap-2 rounded-md border p-3 text-sm">
            <input
              type="radio"
              name={`${id}-grace`}
              value="later"
              checked={grace === "later"}
              onChange={() => setGrace("later")}
              className="mt-1 accent-[var(--primary)]"
            />
            <span>
              <span className="font-medium">Keep it working for a grace period</span>
              <span className="block text-xs text-text-muted">
                Up to 7 days, while you switch {providerName} to the new secret. At most 2 secrets can be active at once.
              </span>
            </span>
          </label>
          {grace === "later" ? (
            <Field
              id={`${id}-previous_expires_at`}
              label="Current secret stops working at"
              error={errors.previous_expires_at}
              hint="Your local time. More than 1 minute and at most 7 days from now."
            >
              <Input
                {...fieldA11y(`${id}-previous_expires_at`, errors.previous_expires_at, "hint")}
                type="datetime-local"
                value={graceEnd}
                max={maxGrace}
                onChange={(event) => setGraceEnd(event.target.value)}
                className="tabular-nums"
              />
            </Field>
          ) : null}
        </fieldset>
      ) : null}

      <DialogFooter>
        <Button type="button" variant="outline" onClick={onCancel} disabled={pending}>
          Cancel
        </Button>
        <Button type="submit" disabled={pending}>
          {pending ? <Loader2Icon className="animate-spin" aria-hidden /> : null}
          {pending ? "Saving…" : rotating ? "Rotate secret" : "Add secret"}
        </Button>
      </DialogFooter>
    </form>
  );
}

function addErrorText(error: unknown): string {
  if (isApiError(error) && error.code === "limit_exceeded") return LIMIT_TEXT;
  if (isApiError(error) && error.code === "rate_limited") return describeMutationError(error, "add the secret");
  return describeGatewayError(error);
}

const REVEAL_HELP: Record<WebhookProvider, string> = {
  github: "Enter it as the Secret of the webhook in GitHub (repository or organization settings, Webhooks).",
  stripe: "Stripe issues its own secrets.",
  slack: "Slack issues its own secrets.",
  standard_webhooks: "Configure it as the signing secret of the sending application.",
};

/**
 * One-time reveal of a generated signing secret. Closing requires the acknowledgement, and the
 * parent drops the value from state on close.
 */
export function WebhookSecretRevealDialog({ revealed, onClose }: { revealed: RevealedWebhookSecret | null; onClose: () => void }) {
  return (
    <Dialog
      open={revealed !== null}
      onOpenChange={(open) => {
        // Closing is only possible through "Done" after the acknowledgement.
        if (!open) return;
      }}
    >
      {revealed ? <RevealContent key={revealed.fingerprint} revealed={revealed} onClose={onClose} /> : null}
    </Dialog>
  );
}

function RevealContent({ revealed, onClose }: { revealed: RevealedWebhookSecret; onClose: () => void }) {
  const [acknowledged, setAcknowledged] = useState(false);
  const [copyState, setCopyState] = useState<"idle" | "copied" | "failed">("idle");
  const valueId = useId();
  const ackId = useId();

  const copy = async () => {
    try {
      await navigator.clipboard.writeText(revealed.value);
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
        <DialogTitle>Copy the new signing secret</DialogTitle>
        <DialogDescription>
          Secret <code className="font-mono text-foreground">{revealed.fingerprint}</code> was generated.
        </DialogDescription>
      </DialogHeader>

      <div className="flex items-start gap-2 rounded-md border border-warning/50 bg-warning-subtle p-3 text-sm">
        <TriangleAlertIcon className="mt-0.5 size-4 shrink-0 text-warning" aria-hidden />
        <p>
          <strong>This is the only time the secret is shown. You won&apos;t see it again.</strong> Copy it now. If you lose it,
          rotate the secret.
        </p>
      </div>

      <div className="space-y-1.5">
        <p id={valueId} className="text-xs font-medium text-text-muted">
          Signing secret
        </p>
        <div className="flex items-start gap-2 rounded-md border bg-surface-2 p-2">
          <code
            data-testid="webhook-secret-value"
            aria-labelledby={valueId}
            className="min-w-0 flex-1 font-mono text-dense break-all select-all"
          >
            {revealed.value}
          </code>
        </div>
        <div className="flex flex-wrap items-center gap-2">
          <Button type="button" size="sm" variant="outline" onClick={copy}>
            {copyState === "copied" ? <CheckIcon aria-hidden /> : <CopyIcon aria-hidden />}
            Copy secret
          </Button>
          <span role="status" className="text-xs text-text-muted">
            {copyState === "copied"
              ? "Copied to the clipboard."
              : copyState === "failed"
                ? "Could not copy automatically. Select the secret and copy it manually."
                : ""}
          </span>
        </div>
        <p className="text-xs text-text-muted">{REVEAL_HELP[revealed.provider]}</p>
      </div>

      <PropagationNotice propagation={revealed.propagation} action="create" subject="secret" />

      <label htmlFor={ackId} className="flex items-start gap-2 text-sm">
        <Checkbox
          id={ackId}
          checked={acknowledged}
          onCheckedChange={(checked) => setAcknowledged(checked === true)}
          className="mt-0.5"
        />
        I have copied this secret and stored it safely.
      </label>

      <DialogFooter>
        <Button type="button" disabled={!acknowledged} onClick={onClose}>
          Done
        </Button>
      </DialogFooter>
    </DialogContent>
  );
}
