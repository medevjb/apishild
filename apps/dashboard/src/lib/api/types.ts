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

// Phase 3: security and traffic
export type Consumer = Schemas["Consumer"];
export type CreateConsumerRequest = Schemas["CreateConsumerRequest"];
export type UpdateConsumerRequest = Schemas["UpdateConsumerRequest"];
export type ApiKey = Schemas["ApiKey"];
export type ApiKeyWithSecret = Schemas["ApiKeyWithSecret"];
export type ApiKeyStatus = Schemas["ApiKeyStatus"];
export type ApiKeyMutationMeta = Schemas["ApiKeyMutationMeta"];
export type Propagation = ApiKeyMutationMeta["propagation"];
export type CreateApiKeyRequest = Schemas["CreateApiKeyRequest"];
export type RotateApiKeyRequest = Schemas["RotateApiKeyRequest"];
export type Policy = Schemas["Policy"];
export type PolicyType = Schemas["PolicyType"];
export type RateLimitPolicy = Schemas["RateLimitPolicy"];
export type IpPolicy = Schemas["IpPolicy"];
export type CorsPolicy = Schemas["CorsPolicy"];
export type RateLimitConfig = Schemas["RateLimitConfig"];
export type IpPolicyConfig = Schemas["IpPolicyConfig"];
export type CorsPolicyConfig = Schemas["CorsPolicyConfig"];
export type CorsMethod = CorsPolicyConfig["allow_methods"][number];
// Phase 6 module 1: webhook signing (ADR-0019)
export type WebhookSignaturePolicy = Schemas["WebhookSignaturePolicy"];
export type WebhookSignatureConfig = Schemas["WebhookSignatureConfig"];
export type WebhookProvider = Schemas["WebhookProvider"];
export type WebhookSecret = Schemas["WebhookSecret"];
export type WebhookSecretWithValue = Schemas["WebhookSecretWithValue"];
export type WebhookSecretStatus = Schemas["WebhookSecretStatus"];
export type CreateWebhookSecretRequest = Schemas["CreateWebhookSecretRequest"];
export type CreatePolicyRequest = Schemas["CreatePolicyRequest"];
export type UpdatePolicyRequest = Schemas["UpdatePolicyRequest"];
export type JwtIssuer = Schemas["JwtIssuer"];
export type JwtAlgorithm = Schemas["JwtAlgorithm"];
export type JwksSource = Schemas["JwksSource"];
export type JwksFetchReason = Schemas["JwksFetchReason"];
export type JwksInput = Schemas["JwksInput"];
export type Jwk = Schemas["Jwk"];
export type CreateJwtIssuerRequest = Schemas["CreateJwtIssuerRequest"];
export type UpdateJwtIssuerRequest = Schemas["UpdateJwtIssuerRequest"];
export type RouteAuth = Schemas["RouteAuth"];
export type RouteRetries = Schemas["RouteRetries"];
export type HealthCheck = Schemas["HealthCheck"];
export type PolicySnapshot = Schemas["PolicySnapshot"];
export type JwtIssuerSnapshot = Schemas["JwtIssuerSnapshot"];

// Phase 4: telemetry, audit, OpenAPI import
export type StatusClass = Schemas["StatusClass"];
export type LoggedMethod = Schemas["LoggedMethod"];
export type RouteRef = Schemas["RouteRef"];
export type ServiceRef = Schemas["ServiceRef"];
export type TelemetryStatus = Schemas["TelemetryStatus"];
export type RequestLog = Schemas["RequestLog"];
export type RequestLogListMeta = Schemas["RequestLogListMeta"];
export type MetricGranularity = Schemas["MetricGranularity"];
export type Percentile = Schemas["Percentile"];
export type PercentileSet = Schemas["PercentileSet"];
export type StatusClassCounts = Schemas["StatusClassCounts"];
export type MetricTotals = Schemas["MetricTotals"];
export type MetricPoint = Schemas["MetricPoint"];
export type MetricSeries = Schemas["MetricSeries"];
export type MetricGroup = Schemas["MetricGroup"];
export type EnvironmentMetrics = Schemas["EnvironmentMetrics"];
export type AuditActor = Schemas["AuditActor"];
export type AuditLogSummary = Schemas["AuditLogSummary"];
export type AuditLog = Schemas["AuditLog"];
export type OpenApiDocumentFormat = Schemas["OpenApiDocumentFormat"];
export type OpenApiImportPreviewRequest = Schemas["OpenApiImportPreviewRequest"];
export type OpenApiImportApplyRequest = Schemas["OpenApiImportApplyRequest"];
export type OpenApiImportPreview = Schemas["OpenApiImportPreview"];
export type OpenApiImportResult = Schemas["OpenApiImportResult"];
export type ProposedRoute = Schemas["ProposedRoute"];
export type ProposedRouteStatus = Schemas["ProposedRouteStatus"];
export type ImportProblem = Schemas["ImportProblem"];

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
