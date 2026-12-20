# syntax=docker/dockerfile:1

FROM golang:1.27-alpine AS build
WORKDIR /src

COPY go.mod go.sum ./
RUN go mod download

COPY . .
RUN CGO_ENABLED=0 go build -trimpath -ldflags="-s -w" -o /out/baander-cast-companion ./cmd/baander-cast-companion

FROM alpine:3.22
RUN apk add --no-cache ca-certificates \
    && addgroup -S companion \
    && adduser -S -G companion -H -u 65532 companion
COPY --from=build /out/baander-cast-companion /usr/local/bin/baander-cast-companion
USER companion
ENTRYPOINT ["/usr/local/bin/baander-cast-companion"]
CMD ["run"]
