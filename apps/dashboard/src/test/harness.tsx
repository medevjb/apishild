import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { render } from "@testing-library/react";
import type { ReactElement } from "react";

import { TooltipProvider } from "@/components/ui/tooltip";
import { WorkspaceContext, type WorkspaceContextValue } from "@/components/workspace-provider";
import type {
  ApiKey,
  Consumer,
  CorsPolicy,
  Environment,
  IpPolicy,
  JwtIssuer,
  RateLimitPolicy,
  Role,
  Route,
  Service,
  WebhookSecret,
  WebhookSignaturePolicy,
} from "@/lib/api/types";

/** Test-only helpers: a fixed workspace (role + selected environment) and typed fixtures. */

export const ENV_ID = "0193a6b2-0000-7000-8000-00000000e001";
export const ORG_ID = "0193a6b2-0000-7000-8000-00000000a001";
const T = "2026-12-06T10:00:00Z";

export const environment: Environment = {
  id: ENV_ID,
  organization_id: ORG_ID,
  project_id: "0193a6b2-0000-7000-8000-00000000b001",
  name: "Staging",
  slug: "staging",
  description: null,
  gateway_hostname: "staging.shop.acme.localhost",
  version: 1,
  created_at: T,
  updated_at: T,
};

export function workspace(role: Role): WorkspaceContextValue {
  const organization = { id: ORG_ID, name: "Acme", slug: "acme" };
  const membership = { id: "m1", role, organization };
  return {
    me: {
      user: { id: "u1", name: "Ada", email: "ada@example.com", created_at: T, updated_at: T },
      memberships: [membership],
    },
    membership,
    organization,
    role,
    projects: [],
    projectsHasMore: false,
    projectsStatus: "success",
    projectsError: null,
    project: null,
    environments: [environment],
    environmentsHasMore: false,
    environmentsStatus: "success",
    environmentsError: null,
    environment,
    setOrganization: () => {},
    setProject: () => {},
    setEnvironment: () => {},
  };
}

export function renderWithWorkspace(ui: ReactElement, { role = "editor" as Role } = {}) {
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
  const result = render(
    <QueryClientProvider client={queryClient}>
      <WorkspaceContext value={workspace(role)}>
        <TooltipProvider>{ui}</TooltipProvider>
      </WorkspaceContext>
    </QueryClientProvider>,
  );
  return { ...result, queryClient };
}

export const page = <T,>(data: T[]) => ({ data, meta: { limit: 25, next_cursor: null, prev_cursor: null } });

export function consumer(overrides: Partial<Consumer> = {}): Consumer {
  return {
    id: "0193a6b2-0000-7000-8000-0000000c0001",
    organization_id: ORG_ID,
    environment_id: ENV_ID,
    name: "mobile-app",
    description: null,
    active_key_count: 1,
    version: 3,
    created_at: T,
    updated_at: T,
    ...overrides,
  };
}

export function apiKey(overrides: Partial<ApiKey> = {}): ApiKey {
  return {
    id: "0193a6b2-0000-7000-8000-0000000k0001",
    organization_id: ORG_ID,
    environment_id: ENV_ID,
    consumer_id: "0193a6b2-0000-7000-8000-0000000c0001",
    name: "production",
    prefix: "Xk3d9QaZ",
    masked_key: "ask_0000e001_Xk3d9QaZ_…",
    status: "active",
    expires_at: null,
    revoked_at: null,
    revoked_reason: null,
    rotated_from_key_id: null,
    rotated_to_key_id: null,
    created_by: { id: "u1", name: "Ada" },
    created_at: T,
    ...overrides,
  };
}

const policyBase = {
  organization_id: ORG_ID,
  environment_id: ENV_ID,
  description: null,
  route_count: 0,
  version: 2,
  created_at: T,
  updated_at: T,
};

export function rateLimitPolicy(overrides: Partial<RateLimitPolicy> = {}): RateLimitPolicy {
  return {
    ...policyBase,
    id: "0193a6b2-0000-7000-8000-0000000p0001",
    name: "per-consumer",
    type: "rate_limit",
    config: { requests: 100, window_seconds: 60, key_by: "consumer" },
    ...overrides,
  };
}

export function ipPolicy(overrides: Partial<IpPolicy> = {}): IpPolicy {
  return {
    ...policyBase,
    id: "0193a6b2-0000-7000-8000-0000000p0002",
    name: "office-only",
    type: "ip",
    config: { allow: ["10.0.0.0/8"], deny: [] },
    ...overrides,
  };
}

export function corsPolicy(overrides: Partial<CorsPolicy> = {}): CorsPolicy {
  return {
    ...policyBase,
    id: "0193a6b2-0000-7000-8000-0000000p0003",
    name: "web-app",
    type: "cors",
    config: {
      allow_origins: ["https://app.example.com"],
      allow_methods: ["GET", "POST"],
      allow_headers: ["content-type"],
      expose_headers: [],
      allow_credentials: false,
      max_age_seconds: 600,
    },
    ...overrides,
  };
}

export function webhookPolicy(overrides: Partial<WebhookSignaturePolicy> = {}): WebhookSignaturePolicy {
  return {
    ...policyBase,
    id: "0193a6b2-0000-7000-8000-0000000p0004",
    name: "github-hooks",
    type: "webhook_signature",
    config: { provider: "github", tolerance_seconds: null, max_body_bytes: 1_048_576 },
    active_secret_count: 1,
    ...overrides,
  };
}

export function webhookSecret(overrides: Partial<WebhookSecret> = {}): WebhookSecret {
  return {
    id: "0193a6b2-0000-7000-8000-0000000w0001",
    organization_id: ORG_ID,
    environment_id: ENV_ID,
    policy_id: "0193a6b2-0000-7000-8000-0000000p0004",
    fingerprint: "a1b2c3d4",
    source: "generated",
    status: "active",
    expires_at: null,
    revoked_at: null,
    revoked_reason: null,
    created_by: { id: "u1", name: "Ada" },
    created_at: T,
    ...overrides,
  };
}

export function issuer(overrides: Partial<JwtIssuer> = {}): JwtIssuer {
  return {
    id: "0193a6b2-0000-7000-8000-0000000j0001",
    organization_id: ORG_ID,
    environment_id: ENV_ID,
    name: "Auth0",
    description: null,
    issuer: "https://idp.example.com/",
    audiences: ["orders-api"],
    algorithms: ["RS256"],
    clock_skew_seconds: 60,
    jwks_source: "url",
    jwks_url: "https://idp.example.com/.well-known/jwks.json",
    jwks: { keys: [{ kty: "RSA", kid: "key-1", alg: "RS256", use: "sig", n: "abc", e: "AQAB" }] },
    jwks_digest: "a".repeat(64),
    jwks_key_count: 1,
    jwks_fetched_at: T,
    jwks_last_attempt_at: T,
    jwks_last_error: null,
    route_count: 0,
    version: 4,
    created_at: T,
    updated_at: T,
    ...overrides,
  };
}

export function service(overrides: Partial<Service> = {}): Service {
  return {
    id: "0193a6b2-0000-7000-8000-0000000s0001",
    organization_id: ORG_ID,
    environment_id: ENV_ID,
    name: "orders",
    description: null,
    protocol: "http1",
    connect_timeout_ms: 2000,
    request_timeout_ms: 15000,
    targets: [{ host: "upstream-rest", port: 8080, weight: 100 }],
    health_check: null,
    route_count: 0,
    version: 1,
    created_at: T,
    updated_at: T,
    ...overrides,
  } as Service;
}

export function route(overrides: Partial<Route> = {}): Route {
  return {
    id: "0193a6b2-0000-7000-8000-0000000r0001",
    organization_id: ORG_ID,
    environment_id: ENV_ID,
    service_id: "0193a6b2-0000-7000-8000-0000000s0001",
    name: "orders",
    description: null,
    methods: ["GET"],
    path_match: "prefix",
    path: "/v1",
    priority: 0,
    prefix_rewrite: null,
    auth: "none",
    jwt_issuer_id: null,
    policy_ids: [],
    retries: null,
    version: 5,
    created_at: T,
    updated_at: T,
    ...overrides,
  };
}
