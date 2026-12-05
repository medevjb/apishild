"use client";

import { zodResolver } from "@hookform/resolvers/zod";
import { Loader2Icon, RefreshCwIcon } from "lucide-react";
import { useState } from "react";
import { useForm } from "react-hook-form";

import { RequestId } from "@/components/feedback/copy-button";
import { Field, FormAlert, fieldA11y } from "@/components/forms/field";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import {
  Sheet,
  SheetContent,
  SheetDescription,
  SheetFooter,
  SheetHeader,
  SheetTitle,
} from "@/components/ui/sheet";
import { Textarea } from "@/components/ui/textarea";
import { ApiError, isApiError } from "@/lib/api/errors";
import { createResourceSchema, slugify, type CreateResourceValues } from "@/lib/validation";

export interface EditableResource {
  name: string;
  slug: string;
  description: string | null;
  version: number;
}

type FormValues = CreateResourceValues;

/**
 * Create/edit sheet shared by projects and environments (T1 template). Edits send the `version`
 * last read; a 409 `stale_version` shows a reload prompt instead of overwriting (docs/API.md §8).
 */
export function ResourceSheet({
  open,
  onOpenChange,
  mode,
  noun,
  context,
  initial,
  onSubmit,
  onReload,
}: {
  open: boolean;
  onOpenChange: (open: boolean) => void;
  mode: "create" | "edit";
  /** "project" | "environment" */
  noun: string;
  /** Where it is created, e.g. "in Acme" — shown in the header. */
  context: string;
  initial?: EditableResource;
  onSubmit: (values: FormValues, version: number | null) => Promise<void>;
  /** Fetches the latest copy after a stale-version conflict. */
  onReload?: () => Promise<EditableResource>;
}) {
  return (
    <Sheet open={open} onOpenChange={onOpenChange}>
      <SheetContent className="w-full gap-0 sm:max-w-[560px]">
        {open ? (
          <ResourceForm
            key={initial ? `${initial.slug}-${initial.version}` : "create"}
            mode={mode}
            noun={noun}
            context={context}
            initial={initial}
            onSubmit={onSubmit}
            onReload={onReload}
            onCancel={() => onOpenChange(false)}
          />
        ) : null}
      </SheetContent>
    </Sheet>
  );
}

function ResourceForm({
  mode,
  noun,
  context,
  initial,
  onSubmit,
  onReload,
  onCancel,
}: {
  mode: "create" | "edit";
  noun: string;
  context: string;
  initial?: EditableResource;
  onSubmit: (values: FormValues, version: number | null) => Promise<void>;
  onReload?: () => Promise<EditableResource>;
  onCancel: () => void;
}) {
  const [version, setVersion] = useState<number | null>(initial?.version ?? null);
  const [stale, setStale] = useState<ApiError | null>(null);
  const [failure, setFailure] = useState<ApiError | Error | null>(null);
  const [reloading, setReloading] = useState(false);
  const [slugTouched, setSlugTouched] = useState(mode === "edit");

  const form = useForm<FormValues>({
    // The slug is read-only when editing; its stored value always satisfies the schema.
    resolver: zodResolver(createResourceSchema),
    defaultValues: {
      name: initial?.name ?? "",
      slug: initial?.slug ?? "",
      description: initial?.description ?? "",
    },
    mode: "onBlur",
  });
  const {
    register,
    handleSubmit,
    setError,
    setValue,
    reset,
    formState: { errors, isSubmitting },
  } = form;

  const nameField = register("name", {
    onChange: (event: React.ChangeEvent<HTMLInputElement>) => {
      if (mode === "create" && !slugTouched) setValue("slug", slugify(event.target.value), { shouldValidate: false });
    },
  });

  const submit = handleSubmit(async (values) => {
    setFailure(null);
    setStale(null);
    try {
      await onSubmit(values, version);
    } catch (error) {
      if (isApiError(error) && error.code === "stale_version") {
        setStale(error);
        return;
      }
      if (isApiError(error) && error.status === 422 && Object.keys(error.fields).length > 0) {
        let mapped = false;
        for (const key of ["name", "slug", "description"] as const) {
          const message = error.fields[key]?.[0];
          if (message) {
            setError(key, { message }, { shouldFocus: !mapped });
            mapped = true;
          }
        }
        if (!mapped) setFailure(error);
        return;
      }
      if (isApiError(error) && error.code === "conflict" && mode === "create") {
        setError("slug", { message: error.message || "This slug is already taken." }, { shouldFocus: true });
        return;
      }
      setFailure(error instanceof Error ? error : new Error("Something went wrong."));
    }
  });

  const reload = async () => {
    if (!onReload) return;
    setReloading(true);
    try {
      const fresh = await onReload();
      reset({ name: fresh.name, slug: fresh.slug, description: fresh.description ?? "" });
      setVersion(fresh.version);
      setStale(null);
    } catch (error) {
      setFailure(error instanceof Error ? error : new Error("Could not reload."));
    } finally {
      setReloading(false);
    }
  };

  const title = mode === "create" ? `Create ${noun}` : `Edit ${noun}`;
  const idPrefix = `${noun}-${mode}`;

  return (
    <form onSubmit={submit} noValidate className="flex h-full flex-col">
      <SheetHeader className="border-b">
        <SheetTitle>{title}</SheetTitle>
        <SheetDescription>{context}</SheetDescription>
      </SheetHeader>
      <div className="flex-1 space-y-4 overflow-y-auto p-4">
        {stale ? (
          <div role="alert" className="space-y-2 rounded-md border border-warning/50 bg-warning-subtle p-3 text-sm">
            <p className="font-medium">This {noun} was changed by someone else.</p>
            <p className="text-text-muted">
              {stale.currentVersion
                ? `It is now at version ${stale.currentVersion}; you edited version ${version}. `
                : null}
              Reload to get the latest values, then reapply your changes. Your unsaved edits will be replaced.
            </p>
            {onReload ? (
              <Button type="button" variant="outline" size="sm" onClick={reload} disabled={reloading}>
                {reloading ? <Loader2Icon className="animate-spin" aria-hidden /> : <RefreshCwIcon aria-hidden />}
                Reload latest
              </Button>
            ) : null}
          </div>
        ) : null}
        {failure ? (
          <FormAlert title={`Could not ${mode === "create" ? "create" : "save"} the ${noun}`}>
            <p>{failure.message}</p>
            {isApiError(failure) && failure.requestId ? <RequestId id={failure.requestId} /> : null}
          </FormAlert>
        ) : null}

        <Field id={`${idPrefix}-name`} label="Name" error={errors.name?.message}>
          <Input {...fieldA11y(`${idPrefix}-name`, errors.name?.message)} autoComplete="off" {...nameField} />
        </Field>
        <Field
          id={`${idPrefix}-slug`}
          label="Slug"
          error={errors.slug?.message}
          hint={
            mode === "create"
              ? "Lower-case letters, numbers and hyphens, up to 40 characters. Cannot be changed later."
              : "The slug cannot be changed."
          }
        >
          <Input
            {...fieldA11y(
              `${idPrefix}-slug`,
              errors.slug?.message,
              "hint",
            )}
            className="font-mono"
            autoComplete="off"
            spellCheck={false}
            readOnly={mode === "edit"}
            aria-readonly={mode === "edit" ? true : undefined}
            {...register("slug", { onChange: () => setSlugTouched(true) })}
          />
        </Field>
        <Field id={`${idPrefix}-description`} label="Description" optional error={errors.description?.message}>
          <Textarea
            {...fieldA11y(`${idPrefix}-description`, errors.description?.message)}
            rows={3}
            {...register("description")}
          />
        </Field>
      </div>
      <SheetFooter className="flex-row justify-end gap-2 border-t">
        <Button type="button" variant="outline" onClick={onCancel} disabled={isSubmitting}>
          Cancel
        </Button>
        <Button type="submit" disabled={isSubmitting || reloading || Boolean(stale)}>
          {isSubmitting ? <Loader2Icon className="animate-spin" aria-hidden /> : null}
          {isSubmitting ? (mode === "create" ? "Creating…" : "Saving…") : mode === "create" ? "Create" : "Save changes"}
        </Button>
      </SheetFooter>
    </form>
  );
}
