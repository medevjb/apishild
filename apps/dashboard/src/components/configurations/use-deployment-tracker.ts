"use client";

import { useQueryClient } from "@tanstack/react-query";
import { useCallback, useEffect, useRef, useState } from "react";
import { toast } from "sonner";

import { api, deploymentPath, type AcceptedDeployment } from "@/lib/api/endpoints";
import type { Deployment } from "@/lib/api/types";
import { pollDeployment } from "@/lib/deployment-poller";
import { versionLabel } from "@/lib/format";
import { deploymentReasonText } from "@/lib/gateway-status";
import { queryKeys } from "@/lib/queries";

export interface TrackedDeployment {
  deployment: Deployment;
  phase: "polling" | "terminal" | "timeout" | "error";
  pollError: string | null;
}

/**
 * Follows one deployment (from a 202 or an in-flight deployment found on load) until it is
 * terminal, then refreshes history, deployments, nodes and validation.
 */
export function useDeploymentTracker(environmentId: string, environmentName: string) {
  const queryClient = useQueryClient();
  const [tracked, setTracked] = useState<TrackedDeployment | null>(null);
  const controller = useRef<AbortController | null>(null);

  useEffect(() => () => controller.current?.abort(), []);

  const refresh = useCallback(() => {
    void queryClient.invalidateQueries({ queryKey: queryKeys.configurations(environmentId) });
    void queryClient.invalidateQueries({ queryKey: queryKeys.deployments(environmentId) });
    void queryClient.invalidateQueries({ queryKey: queryKeys.gatewayNodes(environmentId) });
    void queryClient.invalidateQueries({ queryKey: queryKeys.validation(environmentId) });
  }, [queryClient, environmentId]);

  const track = useCallback(
    (accepted: AcceptedDeployment, options: { announce?: boolean } = {}) => {
      controller.current?.abort();
      const abort = new AbortController();
      controller.current = abort;
      const path = deploymentPath(accepted.location, accepted.deployment.id);
      setTracked({ deployment: accepted.deployment, phase: "polling", pollError: null });

      void pollDeployment({
        initial: accepted.deployment,
        initialRetryAfterSeconds: accepted.retryAfterSeconds,
        fetchDeployment: (signal) => api.pollDeployment(path, signal),
        signal: abort.signal,
        onUpdate: (deployment) =>
          setTracked((current) => (abort.signal.aborted ? current : { deployment, phase: "polling", pollError: null })),
        onTransientError: (_error, delayMs) =>
          setTracked((current) =>
            current
              ? { ...current, pollError: `Lost contact with the API; retrying in ${Math.round(delayMs / 1000)} s…` }
              : current,
          ),
      })
        .then((result) => {
          if (abort.signal.aborted) return;
          setTracked({ deployment: result.deployment, phase: result.outcome, pollError: null });
          refresh();
          if (options.announce === false || result.outcome !== "terminal") return;
          const d = result.deployment;
          const label = `${versionLabel(d.configuration_version_number)} in ${environmentName}`;
          if (d.state === "applied") toast.success(`Deployment applied: ${label} is live.`);
          else if (d.state === "failed")
            toast.error(`Deployment failed: ${label}. ${deploymentReasonText(d.reason) ?? ""}`, { duration: Infinity });
          else toast.info(`Deployment of ${label} was superseded by a newer publish.`);
        })
        .catch((error: unknown) => {
          if (abort.signal.aborted) return;
          setTracked((current) =>
            current
              ? {
                  ...current,
                  phase: "error",
                  pollError: `Could not follow the deployment: ${error instanceof Error ? error.message : "unknown error"}.`,
                }
              : current,
          );
          refresh();
        });
    },
    [environmentName, refresh],
  );

  const dismiss = useCallback(() => {
    controller.current?.abort();
    setTracked(null);
  }, []);

  return { tracked, track, dismiss };
}
