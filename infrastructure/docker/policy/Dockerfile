# syntax=docker/dockerfile:1
# APIShield policy service image (GATEWAY_CONTRACT §13.1, §13.6; ADR-0016).
# Build context: gateway/policy
#   docker build -f infrastructure/docker/policy/Dockerfile -t apishield/policy:local gateway/policy
# Compose: build: { context: ./gateway/policy, dockerfile: ../../infrastructure/docker/policy/Dockerfile }
#
# Final image: scratch + one static binary, USER 65532:65532 (same uid as the
# Envoy image), no shell, no TCP port. Works with read_only: true and no
# tmpfs: the only file it writes is the socket, inside the policy-socket volume.
#
# Target `redistest` (CI only, never deployed): the RL-U-02 / PS-08 real-Redis
# test binary (build tag redisintegration), run by gateway/envoy/ci/smoke.sh.

FROM --platform=$BUILDPLATFORM golang:1.27.4-trixie AS build
ARG TARGETOS
ARG TARGETARCH
ENV CGO_ENABLED=0
WORKDIR /src
COPY go.mod go.sum ./
RUN --mount=type=cache,target=/go/pkg/mod go mod download && go mod verify
COPY *.go ./
RUN --mount=type=cache,target=/go/pkg/mod --mount=type=cache,target=/root/.cache/go-build \
    GOOS=$TARGETOS GOARCH=$TARGETARCH \
    go build -trimpath -ldflags="-s -w -buildid=" -o /out/apishield-policy . \
 && GOOS=$TARGETOS GOARCH=$TARGETARCH \
    go test -c -tags redisintegration -trimpath -o /out/policy-redis.test .
# Mount-point directory for the policy-socket volume. Docker copies this
# directory's owner and mode into the EMPTY named volume on first mount
# ("copy-up"), so the service (65532) owns the socket directory without a
# root step. Envoy mounts the volume read-only with `nocopy: true`.
RUN install -d -m 0755 /out/run-policy

FROM scratch AS redistest
COPY --from=build /out/policy-redis.test /policy-redis.test
USER 65532:65532
ENTRYPOINT ["/policy-redis.test"]

FROM scratch AS runtime
COPY --from=build /out/apishield-policy /usr/local/bin/apishield-policy
COPY --from=build --chown=65532:65532 /out/run-policy /var/run/apishield-policy
USER 65532:65532
ENV APISHIELD_POLICY_SOCKET=/var/run/apishield-policy/policy.sock
STOPSIGNAL SIGTERM
ENTRYPOINT ["/usr/local/bin/apishield-policy"]
CMD []
