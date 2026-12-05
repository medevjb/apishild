# syntax=docker/dockerfile:1
# apishield-probe standalone image (scratch + static binary). Used by the
# iptest client containers (`apishield-probe idle`). The Envoy and upstream
# images build the same source via a named build context `probe`.
# Build context: infrastructure/docker/probe
#   docker build -t apishield/probe:local infrastructure/docker/probe

FROM --platform=$BUILDPLATFORM golang:1.27.4-trixie AS build
ARG TARGETOS
ARG TARGETARCH
WORKDIR /src
COPY go.mod ./
COPY *.go ./
RUN --mount=type=cache,target=/root/.cache/go-build \
    CGO_ENABLED=0 GOOS=$TARGETOS GOARCH=$TARGETARCH \
    go build -trimpath -ldflags="-s -w -buildid=" -o /out/apishield-probe .

FROM scratch
COPY --from=build /out/apishield-probe /apishield-probe
USER 65532:65532
ENTRYPOINT ["/apishield-probe"]
CMD ["idle"]
