FROM golang:1.27.5@sha256:69a66737734b5ce5a8fd0d5f4a6f2cfa052d4c5771d9617947b0603680551deb AS base
WORKDIR /src
COPY go.mod go.sum ./
RUN go mod download
COPY . .

FROM base AS build
RUN CGO_ENABLED=0 go build -trimpath -ldflags="-s -w" -o /gllhub-mcp .

FROM base AS test
RUN unformatted="$(gofmt -l .)"; test -z "$unformatted" || { echo "not gofmt-formatted:"; echo "$unformatted"; exit 1; }
RUN go vet ./... && go vet -tags live ./...
RUN go test -race ./...

FROM scratch AS final
COPY --from=base /etc/ssl/certs/ca-certificates.crt /etc/ssl/certs/ca-certificates.crt
COPY --from=build /gllhub-mcp /gllhub-mcp
USER 65534:65534
ENTRYPOINT ["/gllhub-mcp"]
