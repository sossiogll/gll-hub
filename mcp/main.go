// Command gllhub-mcp lets a program that speaks MCP read gllHub and write drafts in it, over standard input and output.
//
// It can do only what the API of gllHub allows (docs/adr/0007): nothing here publishes, whoever asks.
package main

import (
	"context"
	"fmt"
	"os"

	"github.com/modelcontextprotocol/go-sdk/mcp"
)

func main() {
	if err := run(context.Background()); err != nil {
		fmt.Fprintln(os.Stderr, "gllhub-mcp:", err)
		os.Exit(1)
	}
}

func run(ctx context.Context) error {
	hub, err := newHub(os.Getenv("GLLHUB_API_URL"), os.Getenv("GLLHUB_TOKEN"))
	if err != nil {
		return err
	}
	server, err := newServer(hub)
	if err != nil {
		return err
	}
	return server.Run(ctx, &mcp.StdioTransport{})
}
