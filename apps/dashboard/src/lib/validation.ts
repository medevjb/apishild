import { z } from "zod";

/** Form schemas mirroring docs/openapi.yaml constraints (client-side UX; the API re-validates). */

export const SLUG_PATTERN = /^[a-z0-9]([a-z0-9-]{0,38}[a-z0-9])?$/;

export const loginSchema = z.object({
  email: z
    .string()
    .trim()
    .min(1, "Enter your email address.")
    .max(254, "Email must be at most 254 characters.")
    .pipe(z.email("Enter a valid email address.")),
  password: z
    .string()
    .min(1, "Enter your password.")
    .max(1024, "Password must be at most 1024 characters."),
  remember: z.boolean(),
});
export type LoginValues = z.infer<typeof loginSchema>;

const name = z
  .string()
  .trim()
  .min(1, "Enter a name.")
  .max(120, "Name must be at most 120 characters.");

const slug = z
  .string()
  .trim()
  .min(1, "Enter a slug.")
  .max(40, "Slug must be at most 40 characters.")
  .regex(
    SLUG_PATTERN,
    "Use lower-case letters, numbers and hyphens; start and end with a letter or number.",
  );

const description = z.string().trim().max(1000, "Description must be at most 1000 characters.");

export const createResourceSchema = z.object({ name, slug, description });
export type CreateResourceValues = z.infer<typeof createResourceSchema>;

export const updateResourceSchema = z.object({ name, description });
export type UpdateResourceValues = z.infer<typeof updateResourceSchema>;

/** Suggests a slug from a name: "Payments API" → "payments-api". */
export function slugify(value: string): string {
  return value
    .normalize("NFKD")
    .replace(/[\u0300-\u036f]/g, "")
    .toLowerCase()
    .replace(/[^a-z0-9]+/g, "-")
    .replace(/^-+|-+$/g, "")
    .slice(0, 40)
    .replace(/-+$/g, "");
}

/** Empty description → null, as the API stores "no description" as null. */
export function toNullableDescription(value: string): string | null {
  const trimmed = value.trim();
  return trimmed === "" ? null : trimmed;
}
