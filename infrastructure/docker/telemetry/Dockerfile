# syntax=docker/dockerfile:1
# APIShield telemetry receiver image (GATEWAY_CONTRACT §14.10; ADR-0017).
# Build context: gateway/telemetry
#   docker build -f infrastructure/docker/telemetry/Dockerfile -t apishield/telemetry:local gateway/telemetry
# Compose: build: { context: ./gateway/telemetry, dockerfile: ../../infrastructure/docker/telemetry/Dockerfile }
#
# Final image: scratch + one static binary, USER 65532:65532 (same uid as the
# Envoy and policy images), no shell, no TCP port. Works with read_only: true
# and no tmpfs: the only files it writes are the two sockets, inside the
# telemetry-socket volume.
# Healthcheck: ["CMD", "/usr/local/bin/apishield-telemetry", "healthcheck"].
#
# Target `pgtest` (CI only, never deployed): the TEL-14 / TEL-19 real-Postgres
# test binary (build tag pgintegration), run by gateway/envoy/ci/smoke-p4.sh.

FROM --platform=$BUILDPLATFORM golang:1.27.4-trixie AS build
ARG TARGETOS
ARG TARGETARCH
ENV CGO_ENABLED=0
WORKDIR /src
COPY go.mod go.sum ./
RUN --mount=type=cache,target=/go/pkg/mod go mod download && go mod verify
COPY *.go ./
COPY testdata ./testdata
RUN --mount=type=cache,target=/go/pkg/mod --mount=type=cache,target=/root/.cache/go-build \
    GOOS=$TARGETOS GOARCH=$TARGETARCH \
    go build -trimpath -ldflags="-s -w -buildid=" -o /out/apishield-telemetry . \
 && GOOS=$TARGETOS GOARCH=$TARGETARCH \
    go test -c -tags pgintegration -trimpath -o /out/telemetry-pg.test .
# Mount-point directory for the telemetry-socket volume. Docker copies this
# directory's owner and mode into the EMPTY named volume on first mount
# ("copy-up"), so the receiver (65532) owns the socket directory without a
# root step. Envoy mounts the volume read-only with `nocopy: true`.
RUN install -d -m 0755 /out/run-telemetry

FROM scratch AS pgtest
COPY --from=build /out/telemetry-pg.test /telemetry-pg.test
USER 65532:65532
ENTRYPOINT ["/telemetry-pg.test"]

FROM scratch AS runtime
COPY --from=build /out/apishield-telemetry /usr/local/bin/apishield-telemetry
COPY --from=build --chown=65532:65532 /out/run-telemetry /var/run/apishield-telemetry
USER 65532:65532
STOPSIGNAL SIGTERM
ENTRYPOINT ["/usr/local/bin/apishield-telemetry"]
CMD []
