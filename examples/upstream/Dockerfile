# syntax=docker/dockerfile:1
# APIShield sample upstream (rest | graphql | webhook), scratch + static binary.
# Build context: examples/upstream, plus the named context `probe`:
#   docker build --build-context probe=infrastructure/docker/probe \
#     -t apishield/upstream:local examples/upstream
# Compose: build.additional_contexts: { probe: ./infrastructure/docker/probe }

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
WORKDIR /src/upstream
COPY go.mod ./
COPY *.go ./
RUN --mount=type=cache,target=/root/.cache/go-build \
    GOOS=$TARGETOS GOARCH=$TARGETARCH \
    go build -trimpath -ldflags="-s -w -buildid=" -o /out/upstream .

FROM scratch
COPY --from=build /out/upstream /upstream
COPY --from=build /out/apishield-probe /apishield-probe
# No files are written at runtime: works with read_only: true and no tmpfs.
USER 65532:65532
ENV UPSTREAM_ADDR=:8080
EXPOSE 8080
STOPSIGNAL SIGTERM
ENTRYPOINT ["/upstream"]
