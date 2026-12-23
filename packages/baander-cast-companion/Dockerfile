# syntax=docker/dockerfile:1

FROM golang:1.27-alpine@sha256:8a75a689dd0c842764e6df05ff6d8a06fd2c2824f3668352f747bef28e6b39fa AS build
WORKDIR /src

COPY go.mod go.sum ./
RUN go mod download

COPY . .
RUN CGO_ENABLED=0 go build -trimpath -ldflags="-s -w" -o /out/baander-cast-companion ./cmd/baander-cast-companion

FROM alpine:3.22@sha256:49340b346798875b5592e5d420241f2f9cfba5f47e62ebb1446a1b34734e898f
RUN apk add --no-cache ca-certificates \
    && addgroup -S companion \
    && adduser -S -G companion -H -u 65532 companion
COPY --from=build /out/baander-cast-companion /usr/local/bin/baander-cast-companion
USER companion
ENTRYPOINT ["/usr/local/bin/baander-cast-companion"]
CMD ["run"]
