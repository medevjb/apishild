import { describe, expect, it } from "vitest";

import { createResourceSchema, loginSchema, slugify, toNullableDescription, updateResourceSchema } from "./validation";

describe("loginSchema", () => {
  it("accepts a valid email and password", () => {
    expect(loginSchema.safeParse({ email: " a@example.test ", password: "x", remember: false }).success).toBe(true);
  });
  it("rejects missing and malformed values with readable messages", () => {
    const result = loginSchema.safeParse({ email: "nope", password: "", remember: false });
    expect(result.success).toBe(false);
    const messages = result.error!.issues.map((i) => i.message);
    expect(messages).toContain("Enter a valid email address.");
    expect(messages).toContain("Enter your password.");
  });
  it("enforces the contract's max lengths", () => {
    const long = `${"a".repeat(250)}@x.io`;
    expect(loginSchema.safeParse({ email: long, password: "x", remember: false }).success).toBe(false);
    expect(loginSchema.safeParse({ email: "a@b.io", password: "x".repeat(1025), remember: false }).success).toBe(false);
  });
});

describe("createResourceSchema", () => {
  const valid = { name: "Payments", slug: "payments", description: "" };
  it("accepts a valid resource", () => {
    expect(createResourceSchema.safeParse(valid).success).toBe(true);
  });
  it.each(["Payments", "-pay", "pay-", "pay_ments", "a".repeat(41), ""])("rejects slug %j", (slug) => {
    expect(createResourceSchema.safeParse({ ...valid, slug }).success).toBe(false);
  });
  it.each(["a", "dev", "staging-2", "a".repeat(40)])("accepts slug %j", (slug) => {
    expect(createResourceSchema.safeParse({ ...valid, slug }).success).toBe(true);
  });
  it("limits name and description length", () => {
    expect(createResourceSchema.safeParse({ ...valid, name: "x".repeat(121) }).success).toBe(false);
    expect(createResourceSchema.safeParse({ ...valid, name: "   " }).success).toBe(false);
    expect(createResourceSchema.safeParse({ ...valid, description: "x".repeat(1001) }).success).toBe(false);
  });
  it("update schema has no slug", () => {
    expect(updateResourceSchema.safeParse({ name: "N", description: "" }).success).toBe(true);
  });
});

describe("slugify", () => {
  it("builds a contract-valid slug from a name", () => {
    expect(slugify("Payments API")).toBe("payments-api");
    expect(slugify("  Café — Staging #2 ")).toBe("cafe-staging-2");
    expect(slugify("x".repeat(60))).toHaveLength(40);
  });
});

describe("toNullableDescription", () => {
  it("maps blank to null", () => {
    expect(toNullableDescription("  ")).toBeNull();
    expect(toNullableDescription(" hi ")).toBe("hi");
  });
});
