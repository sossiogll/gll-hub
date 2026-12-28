package main

import (
	"bytes"
	"context"
	_ "embed"
	"encoding/json"
	"errors"
	"fmt"
	"maps"
	"net/url"
	"slices"
	"strconv"
	"strings"
	"time"

	"github.com/modelcontextprotocol/go-sdk/mcp"
)

const (
	perPage = 50
	// Less than the manifest gives a call, so what went wrong is said here and not guessed by whoever stops the program.
	callTimeout = 17 * time.Second
	// What the manifest allows, less the envelope the answer travels in.
	maxResultBytes = 250_000
)

// The tools are written once, in the manifest: what a person approves is what the server offers.
//
//go:embed manifest.json
var manifestJSON []byte

type manifest struct {
	Tools []struct {
		Name        string          `json:"name"`
		Description string          `json:"description"`
		InputSchema json.RawMessage `json:"input_schema"`
	} `json:"tools"`
}

func newServer(h *hub) (*mcp.Server, error) {
	var m manifest
	if err := json.Unmarshal(manifestJSON, &m); err != nil {
		return nil, fmt.Errorf("manifest.json: %w", err)
	}
	register := map[string]func(*mcp.Server, *mcp.Tool){
		"list_contents":     tool(h.listContents),
		"get_content":       tool(h.getContent),
		"write_content":     tool(h.writeContent),
		"write_translation": tool(h.writeTranslation),
		"get_draft":         tool(h.getDraft),
	}
	server := mcp.NewServer(&mcp.Implementation{Name: "gllhub", Version: "1"}, nil)
	for _, t := range m.Tools {
		add := register[t.Name]
		if add == nil {
			return nil, fmt.Errorf("manifest.json: no code for the tool %q", t.Name)
		}
		add(server, &mcp.Tool{Name: t.Name, Description: t.Description, InputSchema: t.InputSchema})
	}
	return server, nil
}

// tool puts one time limit and one form of answer around what a tool does. The SDK checks the arguments against the
// schema of the manifest before.
func tool[In any](do func(context.Context, In) (any, error)) func(*mcp.Server, *mcp.Tool) {
	return func(server *mcp.Server, t *mcp.Tool) {
		mcp.AddTool(server, t, func(ctx context.Context, _ *mcp.CallToolRequest, in In) (*mcp.CallToolResult, any, error) {
			ctx, cancel := context.WithTimeout(ctx, callTimeout)
			defer cancel()
			answer, err := do(ctx, in)
			if err != nil {
				return nil, nil, err
			}
			text, err := asText(answer)
			if err != nil {
				return nil, nil, err
			}
			return &mcp.CallToolResult{Content: []mcp.Content{&mcp.TextContent{Text: text}}}, nil, nil
		})
	}
}

func asText(answer any) (string, error) {
	var text bytes.Buffer
	encoder := json.NewEncoder(&text)
	encoder.SetEscapeHTML(false)
	if err := encoder.Encode(answer); err != nil {
		return "", err
	}
	// It travels as a string inside another JSON document, where its quotes take more room.
	sent, err := json.Marshal(text.String())
	if err != nil {
		return "", err
	}
	if len(sent) > maxResultBytes {
		return "", &refusal{Code: "answer_too_large", Message: "This is more than one answer can hold: ask for fewer fields."}
	}
	return strings.TrimSuffix(text.String(), "\n"), nil
}

type listArguments struct {
	Type     string `json:"type"`
	Language string `json:"language"`
	Page     int    `json:"page"`
}

type contentList struct {
	Contents []summary `json:"contents"`
	Page     int       `json:"page"`
	Pages    int       `json:"pages"`
	Total    int       `json:"total"`
}

func (h *hub) listContents(ctx context.Context, in listArguments) (any, error) {
	page := max(in.Page, 1)
	var answer struct {
		Data []summary `json:"data"`
		Meta struct {
			Total int `json:"total"`
		} `json:"meta"`
	}
	query := url.Values{"language": {in.Language}, "page": {strconv.Itoa(page)}, "per_page": {strconv.Itoa(perPage)}}
	if err := h.read(ctx, "/entries/"+in.Type, query, &answer); err != nil {
		return nil, err
	}
	return contentList{answer.Data, page, (answer.Meta.Total + perPage - 1) / perPage, answer.Meta.Total}, nil
}

type contentArguments struct {
	Type     string   `json:"type"`
	Slug     string   `json:"slug"`
	Language string   `json:"language"`
	Fields   []string `json:"fields"`
}

type namedFields struct {
	content
	FieldsWithAValue []string `json:"fields_with_a_value"`
}

func (h *hub) getContent(ctx context.Context, in contentArguments) (any, error) {
	query := url.Values{"language": {in.Language}}
	if len(in.Fields) > 0 {
		query.Set("fields", strings.Join(in.Fields, ","))
	}
	var c content
	if err := h.read(ctx, "/entries/"+in.Type+"/"+in.Slug, query, &c); err != nil {
		return nil, err
	}
	if len(in.Fields) > 0 {
		return c, nil
	}
	names := slices.AppendSeq([]string{}, maps.Keys(c.Fields))
	slices.Sort(names)
	c.Fields = nil
	return namedFields{c, names}, nil
}

type text struct {
	Type     string         `json:"type"`
	Language string         `json:"language"`
	Title    string         `json:"title"`
	Slug     string         `json:"slug"`
	Summary  string         `json:"summary"`
	Body     string         `json:"body"`
	Fields   map[string]any `json:"fields"`
}

func (t text) draft() draftText {
	return draftText{Language: t.Language, Title: t.Title, Slug: t.Slug, Summary: t.Summary, Body: t.Body, Fields: t.Fields}
}

type newContentArguments struct {
	text
	Key string `json:"key"`
}

func (h *hub) writeContent(ctx context.Context, in newContentArguments) (any, error) {
	draft := in.draft()
	draft.Type = in.Type
	return h.writeOwn(ctx, draftID("content", in.Type, in.Language, in.Key), draft)
}

type translationArguments struct {
	text
	SlugOfOriginal string `json:"slug_of_original"`
	Revision       string `json:"revision"`
}

func (h *hub) writeTranslation(ctx context.Context, in translationArguments) (any, error) {
	// A content has an address in each language: the id comes from what they share, or two addresses would be two drafts.
	var original struct {
		Key string `json:"translation_key"`
	}
	if err := h.read(ctx, "/entries/"+in.Type+"/"+in.SlugOfOriginal, url.Values{"language": {in.Language}}, &original); err != nil {
		return nil, err
	}
	if original.Key == "" {
		return nil, &refusal{Code: "not_translatable", Message: "gllHub does not say which content this is, so it cannot be translated."}
	}
	draft := in.draft()
	draft.Translates = &translates{Type: in.Type, Slug: in.SlugOfOriginal, Revision: in.Revision}
	return h.writeOwn(ctx, draftID("translation", in.Type, original.Key, in.Language), draft)
}

// writeOwn explains the one refusal that only makes sense knowing how the ids are made.
func (h *hub) writeOwn(ctx context.Context, id string, draft draftText) (any, error) {
	w, err := h.write(ctx, id, draft)
	var r *refusal
	if errors.As(err, &r) && r.Code == "not_found" {
		r.Message += " If it does exist, the draft was written by a program with another name."
	}
	return w, err
}

type draftArguments struct {
	ID string `json:"id"`
}

func (h *hub) getDraft(ctx context.Context, in draftArguments) (any, error) {
	return h.draft(ctx, in.ID)
}
