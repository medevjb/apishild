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

// Phase 2: gateway resources
export type Service = Schemas["Service"];
export type UpstreamTarget = Schemas["UpstreamTarget"];
export type UpstreamTargetInput = Schemas["UpstreamTargetInput"];
export type CreateServiceRequest = Schemas["CreateServiceRequest"];
export type UpdateServiceRequest = Schemas["UpdateServiceRequest"];
export type Route = Schemas["Route"];
export type RouteMethod = Schemas["RouteMethods"][number];
export type PathMatch = Schemas["PathMatch"];
export type CreateRouteRequest = Schemas["CreateRouteRequest"];
export type UpdateRouteRequest = Schemas["UpdateRouteRequest"];
export type ConfigurationVersion = Schemas["ConfigurationVersion"];
export type ConfigurationVersionDetail = Schemas["ConfigurationVersionDetail"];
export type ConfigurationSpec = Schemas["ConfigurationSpec"];
export type ServiceSnapshot = Schemas["ServiceSnapshot"];
export type RouteSnapshot = Schemas["RouteSnapshot"];
export type ConfigurationDiff = Schemas["ConfigurationDiff"];
export type FieldChange = Schemas["FieldChange"];
export type ResourceChange = Schemas["ResourceChange"];
export type DiffSide = Schemas["DiffSide"];
export type ConfigurationProblem = Schemas["ConfigurationProblem"];
export type ConfigurationValidation = Schemas["ConfigurationValidation"];
export type PublishConfigurationRequest = Schemas["PublishConfigurationRequest"];
export type RollbackConfigurationRequest = Schemas["RollbackConfigurationRequest"];
export type Deployment = Schemas["Deployment"];
export type DeploymentState = Schemas["DeploymentState"];
export type DeploymentReason = Schemas["DeploymentReason"];
export type GatewayNodeStatus = Schemas["GatewayNodeStatus"];
export type GatewayNodeHealth = Schemas["GatewayNodeHealth"];
export type DestinationReason = Schemas["DestinationReason"];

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
