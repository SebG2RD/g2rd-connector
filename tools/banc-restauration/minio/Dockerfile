# MinIO n'est plus publié en image ni en binaire (dl.min.io répond 410, le 26/12/2026) : le banc le compile
# depuis les sources publiques, au commit épinglé ci-dessous. Image locale seulement, jamais publiée.
FROM golang:1.25-alpine AS build
RUN apk add --no-cache git
ENV CGO_ENABLED=0 GOBIN=/out
RUN go install github.com/minio/minio@v0.0.0-20260212201848-7aac2a2c5b7c

FROM alpine:3
COPY --from=build /out/minio /usr/local/bin/minio
EXPOSE 9000
ENTRYPOINT ["/usr/local/bin/minio"]
