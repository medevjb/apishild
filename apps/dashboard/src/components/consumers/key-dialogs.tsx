"use client";

import { zodResolver } from "@hookform/resolvers/zod";
import { Loader2Icon } from "lucide-react";
import { useId, useState, type FormEvent } from "react";
import { useForm, type FieldPath } from "react-hook-form";

import { RequestId } from "@/components/feedback/copy-button";
import { Field, FormAlert, fieldA11y } from "@/components/forms/field";
import { Button } from "@/components/ui/button";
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
import type { ApiKey, Consumer } from "@/lib/api/types";
import { formatUtc } from "@/lib/format";
import { describeGatewayError, mapFieldErrors, resolveFields } from "@/lib/form-errors";
import {
  isoToLocalInput,
  localInputToIso,
  ROTATION_GRACE_MAX_MS,
  rotationGraceProblem,
  keyExpiryProblem,
} from "@/lib/security";
import { createKeySchema, type CreateKeyFormValues } from "@/lib/validation-security";

import type { RevealedKey } from "@/components/security/secret-reveal-dialog";

/**
 * Create and rotate dialogs. Both call the API directly (not through a cached mutation) and hand
 * the secret straight to `onRevealed`, so it exists only in the page's component state.
 */

export function CreateKeyDialog({
  consumer,
  open,
  onOpenChange,
  onRevealed,
}: {
  consumer: Consumer;
  open: boolean;
  onOpenChange: (open: boolean) => void;
  onRevealed: (revealed: RevealedKey) => void;
}) {
  return (
    <Dialog open={open} onOpenChange={onOpenChange}>
      <DialogContent className="sm:max-w-md">
        {open ? <CreateKeyForm consumer={consumer} onCancel={() => onOpenChange(false)} onRevealed={onRevealed} /> : null}
      </DialogContent>
    </Dialog>
  );
}

function CreateKeyForm({
  consumer,
  onCancel,
  onRevealed,
}: {
  consumer: Consumer;
  onCancel: () => void;
  onRevealed: (revealed: RevealedKey) => void;
}) {
  const [failure, setFailure] = useState<unknown>(null);
  const {
    register,
    handleSubmit,
    setError,
    formState: { errors, isSubmitting },
  } = useForm<CreateKeyFormValues>({
    resolver: zodResolver(createKeySchema),
    defaultValues: { name: "", expires_at: "" },
    mode: "onBlur",
  });

  const submit = handleSubmit(async (values) => {
    setFailure(null);
    try {
      const response = await api.createApiKey(consumer.id, {
        name: values.name.trim(),
        expires_at: localInputToIso(values.expires_at),
      });
      const { secret, name, prefix } = response.data;
      onRevealed({ secret, name, prefix, propagation: response.meta.propagation, action: "create" });
    } catch (error) {
      if (isApiError(error) && Object.keys(error.fields).length > 0) {
        const { mapped, unmapped } = mapFieldErrors(error, resolveFields("name", "expires_at"));
        mapped.forEach(({ field, message }, index) =>
          setError(field as FieldPath<CreateKeyFormValues>, { message }, { shouldFocus: index === 0 }),
        );
        if (unmapped.length > 0 || mapped.length === 0) setFailure(error);
        return;
      }
      setFailure(error);
    }
  });

  const id = "create-key";
  return (
    <form onSubmit={submit} noValidate className="grid gap-4">
      <DialogHeader>
        <DialogTitle>Create key</DialogTitle>
        <DialogDescription>
          A new API key for <strong className="text-foreground">{consumer.name}</strong>. The full key is shown once, right
          after it is created.
        </DialogDescription>
      </DialogHeader>
      {failure ? (
        <FormAlert title="Could not create the key">
          <p>{describeGatewayError(failure)}</p>
          {isApiError(failure) && failure.requestId ? <RequestId id={failure.requestId} /> : null}
        </FormAlert>
      ) : null}
      <Field id={`${id}-name`} label="Key name" error={errors.name?.message} hint="For example production or ci.">
        <Input {...fieldA11y(`${id}-name`, errors.name?.message, "hint")} autoComplete="off" {...register("name")} />
      </Field>
      <Field
        id={`${id}-expires`}
        label="Expires"
        optional
        error={errors.expires_at?.message}
        hint="Your local time. Leave empty for a key that does not expire."
      >
        <Input
          {...fieldA11y(`${id}-expires`, errors.expires_at?.message, "hint")}
          type="datetime-local"
          className="tabular-nums"
          {...register("expires_at")}
        />
      </Field>
      <DialogFooter>
        <Button type="button" variant="outline" onClick={onCancel} disabled={isSubmitting}>
          Cancel
        </Button>
        <Button type="submit" disabled={isSubmitting}>
          {isSubmitting ? <Loader2Icon className="animate-spin" aria-hidden /> : null}
          {isSubmitting ? "Creating…" : "Create key"}
        </Button>
      </DialogFooter>
    </form>
  );
}

export function RotateKeyDialog({
  apiKey,
  onOpenChange,
  onRevealed,
  onStateChanged,
}: {
  apiKey: ApiKey | null;
  onOpenChange: (open: boolean) => void;
  onRevealed: (revealed: RevealedKey) => void;
  /** The key is no longer rotatable (409): refresh the list. */
  onStateChanged: () => void;
}) {
  return (
    <Dialog open={apiKey !== null} onOpenChange={onOpenChange}>
      <DialogContent className="sm:max-w-lg">
        {apiKey ? (
          <RotateKeyForm
            key={apiKey.id}
            apiKey={apiKey}
            onCancel={() => onOpenChange(false)}
            onRevealed={onRevealed}
            onStateChanged={onStateChanged}
          />
        ) : null}
      </DialogContent>
    </Dialog>
  );
}

type Grace = "now" | "later";

function defaultGraceEnd(currentExpiry: string | null): string {
  const day = Date.now() + 24 * 60 * 60 * 1000;
  const end = currentExpiry ? Math.min(day, new Date(currentExpiry).getTime() - 60_000) : day;
  return isoToLocalInput(new Date(end).toISOString());
}

function RotateKeyForm({
  apiKey,
  onCancel,
  onRevealed,
  onStateChanged,
}: {
  apiKey: ApiKey;
  onCancel: () => void;
  onRevealed: (revealed: RevealedKey) => void;
  onStateChanged: () => void;
}) {
  const [name, setName] = useState(apiKey.name);
  const [grace, setGrace] = useState<Grace>("now");
  const [graceEnd, setGraceEnd] = useState(() => defaultGraceEnd(apiKey.expires_at));
  const [expiresAt, setExpiresAt] = useState("");
  const [maxGrace] = useState(() => isoToLocalInput(new Date(Date.now() + ROTATION_GRACE_MAX_MS).toISOString()));
  const [errors, setErrors] = useState<Partial<Record<"name" | "old_key_expires_at" | "expires_at", string>>>({});
  const [failure, setFailure] = useState<unknown>(null);
  const [pending, setPending] = useState(false);
  const id = useId();

  const submit = async (event: FormEvent) => {
    event.preventDefault();
    setFailure(null);
    const next: typeof errors = {};
    const trimmed = name.trim();
    if (trimmed.length === 0) next.name = "Enter a name.";
    else if (trimmed.length > 120) next.name = "Name must be at most 120 characters.";
    const graceIso = grace === "later" ? localInputToIso(graceEnd) : null;
    if (grace === "later") {
      const problem = rotationGraceProblem(graceIso, apiKey.expires_at);
      if (problem) next.old_key_expires_at = problem;
    }
    const expiryIso = localInputToIso(expiresAt);
    if (expiresAt && expiryIso === null) next.expires_at = "Enter a valid date and time.";
    else if (expiryIso) {
      const problem = keyExpiryProblem(expiryIso);
      if (problem) next.expires_at = problem;
    }
    setErrors(next);
    if (Object.keys(next).length > 0) {
      const first = Object.keys(next)[0];
      document.getElementById(`${id}-${first}`)?.focus();
      return;
    }
    setPending(true);
    try {
      const response = await api.rotateApiKey(apiKey.id, {
        name: trimmed,
        expires_at: expiryIso,
        old_key_expires_at: graceIso,
      });
      const { key, previous_key } = response.data;
      onRevealed({
        secret: key.secret,
        name: key.name,
        prefix: key.prefix,
        propagation: response.meta.propagation,
        action: "rotate",
        previous: previous_key,
      });
    } catch (error) {
      if (isApiError(error) && (error.code === "key_not_active" || error.code === "key_already_rotated")) {
        onStateChanged();
      }
      if (isApiError(error) && Object.keys(error.fields).length > 0) {
        const { mapped, unmapped } = mapFieldErrors(error, resolveFields("name", "old_key_expires_at", "expires_at"));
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
        <DialogTitle>Rotate key {apiKey.name}?</DialogTitle>
        <DialogDescription>
          Creates a new key for the same consumer and shows it once. Choose what happens to{" "}
          <code className="font-mono text-foreground">{apiKey.masked_key}</code>.
        </DialogDescription>
      </DialogHeader>
      {failure ? (
        <FormAlert title="Could not rotate the key">
          <p>{rotateErrorText(failure)}</p>
          {isApiError(failure) && failure.requestId ? <RequestId id={failure.requestId} /> : null}
        </FormAlert>
      ) : null}

      <fieldset className="space-y-2" aria-describedby={errors.old_key_expires_at ? `${id}-old_key_expires_at-error` : undefined}>
        <legend className="text-sm font-medium">Old key</legend>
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
            <span className="block text-xs text-text-muted">Requests with the old key are rejected right away.</span>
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
              Up to 7 days{apiKey.expires_at ? `, and not after its current expiry (${formatUtc(apiKey.expires_at)})` : ""}, so
              clients can switch to the new key.
            </span>
          </span>
        </label>
        {grace === "later" ? (
          <Field id={`${id}-old_key_expires_at`} label="Old key stops working at" error={errors.old_key_expires_at} hint="Your local time.">
            <Input
              {...fieldA11y(`${id}-old_key_expires_at`, errors.old_key_expires_at, "hint")}
              type="datetime-local"
              value={graceEnd}
              max={maxGrace}
              onChange={(event) => setGraceEnd(event.target.value)}
              className="tabular-nums"
            />
          </Field>
        ) : null}
      </fieldset>

      <div className="grid gap-4 sm:grid-cols-2">
        <Field id={`${id}-name`} label="New key name" error={errors.name}>
          <Input
            {...fieldA11y(`${id}-name`, errors.name)}
            value={name}
            onChange={(event) => setName(event.target.value)}
            autoComplete="off"
          />
        </Field>
        <Field id={`${id}-expires_at`} label="New key expires" optional error={errors.expires_at}>
          <Input
            {...fieldA11y(`${id}-expires_at`, errors.expires_at)}
            type="datetime-local"
            value={expiresAt}
            onChange={(event) => setExpiresAt(event.target.value)}
            className="tabular-nums"
          />
        </Field>
      </div>

      <DialogFooter>
        <Button type="button" variant="outline" onClick={onCancel} disabled={pending}>
          Cancel
        </Button>
        <Button type="submit" disabled={pending}>
          {pending ? <Loader2Icon className="animate-spin" aria-hidden /> : null}
          {pending ? "Rotating…" : "Rotate key"}
        </Button>
      </DialogFooter>
    </form>
  );
}

function rotateErrorText(error: unknown): string {
  if (isApiError(error) && error.code === "key_already_rotated") {
    return "This key was already rotated. Use the key that replaced it, or rotate that one.";
  }
  if (isApiError(error) && error.code === "key_not_active") {
    return `Only an active key can be rotated; this key is ${typeof error.details.status === "string" ? error.details.status : "no longer active"}.`;
  }
  return describeGatewayError(error);
}
