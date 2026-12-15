"use client";

import { zodResolver } from "@hookform/resolvers/zod";
import { Loader2Icon } from "lucide-react";
import { useState } from "react";
import { useForm, type FieldPath } from "react-hook-form";

import { RequestId } from "@/components/feedback/copy-button";
import { Field, FormAlert, fieldA11y } from "@/components/forms/field";
import { StaleAlert } from "@/components/forms/stale-alert";
import { EnvironmentName } from "@/components/gateway/environment-gate";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Sheet, SheetContent, SheetDescription, SheetFooter, SheetHeader, SheetTitle } from "@/components/ui/sheet";
import { Textarea } from "@/components/ui/textarea";
import { ApiError, isApiError } from "@/lib/api/errors";
import { api } from "@/lib/api/endpoints";
import type { Consumer, Environment } from "@/lib/api/types";
import { describeGatewayError, mapFieldErrors, resolveFields } from "@/lib/form-errors";
import { toNullableDescription } from "@/lib/validation";
import { consumerSchema, type ConsumerFormValues } from "@/lib/validation-security";

/** Create/edit sheet for a consumer (name and description; keys are managed on its page). */
export function ConsumerSheet({
  open,
  onOpenChange,
  environment,
  consumer,
  onSaved,
}: {
  open: boolean;
  onOpenChange: (open: boolean) => void;
  environment: Environment;
  consumer?: Consumer;
  onSaved: (consumer: Consumer) => void;
}) {
  return (
    <Sheet open={open} onOpenChange={onOpenChange}>
      <SheetContent className="w-full gap-0 sm:max-w-[480px]">
        {open ? (
          <ConsumerForm
            key={consumer ? `${consumer.id}-${consumer.version}` : "create"}
            environment={environment}
            consumer={consumer}
            onSaved={onSaved}
            onCancel={() => onOpenChange(false)}
          />
        ) : null}
      </SheetContent>
    </Sheet>
  );
}

function ConsumerForm({
  environment,
  consumer: initial,
  onSaved,
  onCancel,
}: {
  environment: Environment;
  consumer?: Consumer;
  onSaved: (consumer: Consumer) => void;
  onCancel: () => void;
}) {
  const mode = initial ? "edit" : "create";
  const [consumer, setConsumer] = useState(initial);
  const [stale, setStale] = useState<ApiError | null>(null);
  const [failure, setFailure] = useState<unknown>(null);
  const [reloading, setReloading] = useState(false);
  const {
    register,
    handleSubmit,
    setError,
    reset,
    formState: { errors, isSubmitting },
  } = useForm<ConsumerFormValues>({
    resolver: zodResolver(consumerSchema),
    defaultValues: { name: initial?.name ?? "", description: initial?.description ?? "" },
    mode: "onBlur",
  });

  const submit = handleSubmit(async (values) => {
    setFailure(null);
    setStale(null);
    const body = { name: values.name.trim(), description: toNullableDescription(values.description) };
    try {
      const response = consumer
        ? await api.updateConsumer(consumer.id, { ...body, version: consumer.version })
        : await api.createConsumer(environment.id, body);
      onSaved(response.data);
    } catch (error) {
      if (isApiError(error) && error.code === "stale_version") {
        setStale(error);
        return;
      }
      if (isApiError(error) && error.code === "conflict") {
        setError("name", { message: error.message || "A consumer with this name already exists." }, { shouldFocus: true });
        return;
      }
      if (isApiError(error) && Object.keys(error.fields).length > 0) {
        const { mapped, unmapped } = mapFieldErrors(error, resolveFields("name", "description"));
        mapped.forEach(({ field, message }, index) =>
          setError(field as FieldPath<ConsumerFormValues>, { message }, { shouldFocus: index === 0 }),
        );
        if (unmapped.length > 0 || mapped.length === 0) setFailure(error);
        return;
      }
      setFailure(error);
    }
  });

  const reload = async () => {
    if (!consumer) return;
    setReloading(true);
    try {
      const fresh = (await api.getConsumer(consumer.id)).data;
      setConsumer(fresh);
      reset({ name: fresh.name, description: fresh.description ?? "" });
      setStale(null);
    } catch (error) {
      setFailure(error);
    } finally {
      setReloading(false);
    }
  };

  const id = `consumer-${mode}`;
  return (
    <form onSubmit={submit} noValidate className="flex h-full flex-col">
      <SheetHeader className="border-b">
        <SheetTitle>{mode === "create" ? "New consumer" : `Edit consumer ${initial?.name}`}</SheetTitle>
        <SheetDescription>
          {mode === "create" ? "A consumer is an API client that holds keys, in " : "In "}
          <EnvironmentName environment={environment} />. Consumers take effect without a publish.
        </SheetDescription>
      </SheetHeader>
      <div className="flex-1 space-y-4 overflow-y-auto p-4">
        {stale ? <StaleAlert what="consumer" error={stale} version={consumer?.version} reloading={reloading} onReload={reload} /> : null}
        {failure ? (
          <FormAlert title={`Could not ${mode === "create" ? "create" : "save"} the consumer`}>
            <p>{describeGatewayError(failure)}</p>
            {isApiError(failure) && failure.requestId ? <RequestId id={failure.requestId} /> : null}
          </FormAlert>
        ) : null}
        <Field id={`${id}-name`} label="Name" error={errors.name?.message} hint="Unique in this environment, for example mobile-app.">
          <Input {...fieldA11y(`${id}-name`, errors.name?.message, "hint")} autoComplete="off" {...register("name")} />
        </Field>
        <Field id={`${id}-description`} label="Description" optional error={errors.description?.message}>
          <Textarea {...fieldA11y(`${id}-description`, errors.description?.message)} rows={3} {...register("description")} />
        </Field>
      </div>
      <SheetFooter className="flex-row justify-end gap-2 border-t">
        <Button type="button" variant="outline" onClick={onCancel} disabled={isSubmitting}>
          Cancel
        </Button>
        <Button type="submit" disabled={isSubmitting || reloading || Boolean(stale)}>
          {isSubmitting ? <Loader2Icon className="animate-spin" aria-hidden /> : null}
          {isSubmitting ? (mode === "create" ? "Creating…" : "Saving…") : mode === "create" ? "Create consumer" : "Save changes"}
        </Button>
      </SheetFooter>
    </form>
  );
}
