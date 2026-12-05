"use client";

// Adapted from Studio Admin (MIT) — see THIRD_PARTY_NOTICES.md
// (src/app/(main)/auth/_components/login-form.tsx: react-hook-form + zod sign-in form.)

import { zodResolver } from "@hookform/resolvers/zod";
import { useQueryClient } from "@tanstack/react-query";
import { Loader2Icon } from "lucide-react";
import { useState } from "react";
import { useForm } from "react-hook-form";

import { Field, FormAlert, fieldA11y } from "@/components/forms/field";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { api } from "@/lib/api/endpoints";
import { describeLoginError, type LoginErrorView } from "@/lib/login-errors";
import { queryKeys } from "@/lib/queries";
import { safeNextPath } from "@/lib/safe-next";
import { loginSchema, type LoginValues } from "@/lib/validation";

export function LoginForm() {
  const queryClient = useQueryClient();
  const [failure, setFailure] = useState<LoginErrorView | null>(null);
  const {
    register,
    handleSubmit,
    setError,
    setFocus,
    formState: { errors, isSubmitting },
  } = useForm<LoginValues>({
    resolver: zodResolver(loginSchema),
    defaultValues: { email: "", password: "", remember: false },
    mode: "onBlur",
    reValidateMode: "onChange",
  });

  const onSubmit = handleSubmit(async (values) => {
    setFailure(null);
    try {
      // Fresh CSRF cookie + session before login (Sanctum SPA flow, ADR-0006).
      await api.csrfCookie();
      const response = await api.login({
        email: values.email,
        password: values.password,
        remember: values.remember,
      });
      queryClient.clear();
      queryClient.setQueryData(queryKeys.me, response.data);
      const next = safeNextPath(new URLSearchParams(window.location.search).get("next"));
      // Full navigation so the session-gated proxy sees the regenerated cookie.
      window.location.assign(next);
    } catch (error) {
      const view = describeLoginError(error);
      setFailure(view);
      if (view.fields.email) setError("email", { message: view.fields.email });
      if (view.fields.password) setError("password", { message: view.fields.password });
      setFocus(view.fields.email ? "email" : "password");
    }
  });

  return (
    <form onSubmit={onSubmit} noValidate className="space-y-4" aria-describedby={failure ? "login-error" : undefined}>
      {failure ? (
        <div id="login-error">
          <FormAlert title={failure.summary}>{failure.detail}</FormAlert>
        </div>
      ) : null}
      <Field id="email" label="Email" error={errors.email?.message}>
        <Input
          {...fieldA11y("email", errors.email?.message)}
          type="email"
          autoComplete="username"
          inputMode="email"
          autoFocus
          className="max-md:h-10"
          {...register("email")}
        />
      </Field>
      <Field id="password" label="Password" error={errors.password?.message}>
        <Input
          {...fieldA11y("password", errors.password?.message)}
          type="password"
          autoComplete="current-password"
          className="max-md:h-10"
          {...register("password")}
        />
      </Field>
      <label className="flex items-center gap-2 text-sm">
        <input type="checkbox" className="size-4 accent-(--primary)" {...register("remember")} />
        Keep me signed in
      </label>
      <Button type="submit" className="h-9 w-full max-md:h-10" disabled={isSubmitting}>
        {isSubmitting ? <Loader2Icon className="animate-spin" aria-hidden /> : null}
        {isSubmitting ? "Signing in…" : "Sign in"}
      </Button>
    </form>
  );
}
