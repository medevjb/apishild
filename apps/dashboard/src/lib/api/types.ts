import type { components, operations } from "./schema";

type Schemas = components["schemas"];

export type Role = Schemas["Role"];
export type User = Schemas["User"];
export type MeResponse = Schemas["MeResponse"];
export type Me = MeResponse["data"];
export type MeMembership = Schemas["MeMembership"];
export type Organization = Schemas["Organization"];
export type Membership = Schemas["Membership"];
export type Project = Schemas["Project"];
export type Environment = Schemas["Environment"];
export type CursorMeta = Schemas["CursorMeta"];

export type LoginRequest = Schemas["LoginRequest"];
export type UpdateMembershipRequest = Schemas["UpdateMembershipRequest"];
export type CreateProjectRequest = Schemas["CreateProjectRequest"];
export type UpdateProjectRequest = Schemas["UpdateProjectRequest"];
export type CreateEnvironmentRequest = Schemas["CreateEnvironmentRequest"];
export type UpdateEnvironmentRequest = Schemas["UpdateEnvironmentRequest"];

/** JSON body of the given operation's response for `status`. */
export type ResponseBody<
  Op extends keyof operations,
  Status extends keyof operations[Op]["responses"],
> = operations[Op]["responses"][Status] extends { content: { "application/json": infer Body } }
  ? Body
  : never;

/** Query parameters accepted by the given operation. */
export type QueryOf<Op extends keyof operations> = operations[Op]["parameters"] extends {
  query?: infer Q;
}
  ? NonNullable<Q>
  : never;

export interface Page<T> {
  data: T[];
  meta: CursorMeta;
}
