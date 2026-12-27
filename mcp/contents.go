package main

import "encoding/json"

// What the API of gllHub gives and takes, limited to what the tools use (docs/api-v2.openapi.yaml, in the site's repository).

type summary struct {
	Slug         string        `json:"slug"`
	Title        string        `json:"title"`
	Summary      *string       `json:"summary"`
	Language     string        `json:"language"`
	Translations []translation `json:"translations"`
	PublishedAt  string        `json:"published_at"`
}

type translation struct {
	Language string `json:"language"`
	Slug     string `json:"slug"`
}

type content struct {
	summary
	Body             *string                    `json:"body"`
	BodyFormat       string                     `json:"body_format"`
	OriginalRevision *string                    `json:"original_revision"`
	Fields           map[string]json.RawMessage `json:"fields,omitempty"`
}

type draftText struct {
	Type       string         `json:"type,omitempty"`
	Translates *translates    `json:"translates,omitempty"`
	Language   string         `json:"language"`
	Title      string         `json:"title"`
	Slug       string         `json:"slug,omitempty"`
	Summary    string         `json:"summary,omitempty"`
	Body       string         `json:"body,omitempty"`
	Fields     map[string]any `json:"fields,omitempty"`
}

type translates struct {
	Type     string `json:"type"`
	Slug     string `json:"slug"`
	Revision string `json:"revision"`
}

type draft struct {
	ID        string `json:"id"`
	State     string `json:"state"`
	Type      string `json:"type"`
	Language  string `json:"language"`
	Slug      string `json:"slug"`
	UpdatedAt string `json:"updated_at"`
}

type written struct {
	draft
	AlreadyThere bool `json:"already_there"`
}
