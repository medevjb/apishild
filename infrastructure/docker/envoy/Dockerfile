# syntax=docker/dockerfile:1
# APIShield Envoy gateway image (GATEWAY_CONTRACT §1, §3; ADR-0015).
# Build context: infrastructure/docker/envoy, plus two named contexts:
#   docker build \
#     --build-context gateway=gateway/envoy \
#     --build-context probe=infrastructure/docker/probe \
#     -t apishield/envoy:local infrastructure/docker/envoy
#
# Base is distroless (no shell): node id / cluster / log level are read from
# ENVOY_NODE_ID / ENVOY_CLUSTER / ENVOY_LOG_LEVEL by apishield-envoy-launcher,
# which then execve()s Envoy (see launcher/main.go).

FROM --platform=$BUILDPLATFORM golang:1.27.4-trixie AS build
ARG TARGETOS
ARG TARGETARCH
ENV CGO_ENABLED=0
WORKDIR /src/probe
COPY --from=probe go.mod ./
COPY --from=probe *.go ./
RUN --mount=type=cache,target=/root/.cache/go-build \
    GOOS=$TARGETOS GOARCH=$TARGETARCH \
    go build -trimpath -ldflags="-s -w -buildid=" -o /out/apishield-probe .
WORKDIR /src/launcher
COPY launcher/go.mod ./
COPY launcher/*.go ./
RUN --mount=type=cache,target=/root/.cache/go-build \
    GOOS=$TARGETOS GOARCH=$TARGETARCH \
    go build -trimpath -ldflags="-s -w -buildid=" -o /out/apishield-envoy-launcher .
# Mount-point directory for the envoy-admin volume. Docker copies this
# directory's owner and mode into the EMPTY named volume on first mount
# ("copy-up"), so Envoy (65532) owns the socket directory without any root
# step at runtime. Every other mounter of envoy-admin must use `nocopy: true`.
RUN install -d -m 0755 /out/run-apishield

FROM envoyproxy/envoy:distroless-v1.40.2
COPY --from=gateway bootstrap.json /etc/apishield/envoy/bootstrap.json
COPY --from=build /out/apishield-probe /usr/local/bin/apishield-probe
COPY --from=build /out/apishield-envoy-launcher /usr/local/bin/apishield-envoy-launcher
COPY --from=build --chown=65532:65532 /out/run-apishield /var/run/apishield
USER 65532:65532
ENV ENVOY_NODE_ID=apishield-gateway-1 \
    ENVOY_CLUSTER=apishield-gateway \
    ENVOY_LOG_LEVEL=info
EXPOSE 8080
STOPSIGNAL SIGTERM
ENTRYPOINT ["/usr/local/bin/apishield-envoy-launcher"]
CMD []
