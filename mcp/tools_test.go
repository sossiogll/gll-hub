package main

import (
	"context"
	"encoding/json"
	"fmt"
	"net/http"
	"net/http/httptest"
	"reflect"
	"strings"
	"testing"
	"time"

	"github.com/modelcontextprotocol/go-sdk/mcp"
)

const token = "1|the-token"

// session is a client connected to the server, which talks to the API at the address.
func session(t *testing.T, address, token string) *mcp.ClientSession {
	t.Helper()
	h, err := newHub(address, token)
	if err != nil {
		t.Fatal(err)
	}
	server, err := newServer(h)
	if err != nil {
		t.Fatal(err)
	}
	here, there := mcp.NewInMemoryTransports()
	if _, err := server.Connect(t.Context(), there, nil); err != nil {
		t.Fatal(err)
	}
	client, err := mcp.NewClient(&mcp.Implementation{Name: "test", Version: "1"}, nil).Connect(t.Context(), here, nil)
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { _ = client.Close() })
	return client
}

type arguments = map[string]any

// call gives the text of the answer, and whether it is a failure.
func call(t *testing.T, s *mcp.ClientSession, tool string, in arguments) (string, bool) {
	t.Helper()
	result, err := s.CallTool(t.Context(), &mcp.CallToolParams{Name: tool, Arguments: in})
	if err != nil {
		return err.Error(), true
	}
	if len(result.Content) != 1 {
		t.Fatalf("%s: %d contents", tool, len(result.Content))
	}
	return result.Content[0].(*mcp.TextContent).Text, result.IsError
}

func answer(t *testing.T, s *mcp.ClientSession, tool string, in arguments) map[string]any {
	t.Helper()
	text, failed := call(t, s, tool, in)
	if failed {
		t.Fatalf("%s failed: %s", tool, text)
	}
	var value map[string]any
	if err := json.Unmarshal([]byte(text), &value); err != nil {
		t.Fatalf("%s: %v in %s", tool, err, text)
	}
	return value
}

func refusedWith(t *testing.T, s *mcp.ClientSession, code, tool string, in arguments) string {
	t.Helper()
	text, failed := call(t, s, tool, in)
	if !failed || !strings.HasPrefix(text, code+": ") {
		t.Fatalf("%s: wanted %s, got %s", tool, code, text)
	}
	return text
}

type request struct {
	method, uri, authorization string
	body                       map[string]any
}

// fake answers every request the same way, and remembers them.
func fake(t *testing.T, status int, body string) (string, *[]request) {
	t.Helper()
	var seen []request
	server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		var sent map[string]any
		_ = json.NewDecoder(r.Body).Decode(&sent)
		seen = append(seen, request{r.Method, r.URL.String(), r.Header.Get("Authorization"), sent})
		w.Header().Set("Retry-After", "7")
		w.Header().Set("Location", "/elsewhere")
		w.WriteHeader(status)
		fmt.Fprint(w, body)
	}))
	t.Cleanup(server.Close)
	return server.URL + "/api/v2", &seen
}

const aDraft = `{"id":"x","state":"draft","type":"book","language":"en","slug":"emma","updated_at":"2026-01-01T00:00:00+00:00"}`

var newBook = arguments{"type": "book", "language": "en", "key": "emma", "title": "Emma"}

func TestTheServerOffersWhatTheManifestDeclares(t *testing.T) {
	var declared struct {
		Limits struct {
			TimeoutSeconds   int `json:"timeout_seconds"`
			MaxResponseBytes int `json:"max_response_bytes"`
		} `json:"limits"`
		Tools []struct {
			Name        string `json:"name"`
			Description string `json:"description"`
			InputSchema any    `json:"input_schema"`
		} `json:"tools"`
	}
	if err := json.Unmarshal(manifestJSON, &declared); err != nil {
		t.Fatal(err)
	}
	offered, err := session(t, "http://localhost", token).ListTools(t.Context(), nil)
	if err != nil {
		t.Fatal(err)
	}
	if len(offered.Tools) != 5 || len(declared.Tools) != 5 {
		t.Fatalf("offered %d tools, declared %d", len(offered.Tools), len(declared.Tools))
	}
	byName := map[string]*mcp.Tool{}
	for _, tool := range offered.Tools {
		byName[tool.Name] = tool
	}
	for _, d := range declared.Tools {
		tool := byName[d.Name]
		if tool == nil || tool.Description != d.Description || !reflect.DeepEqual(tool.InputSchema, d.InputSchema) {
			t.Errorf("%s is not offered as declared: %+v", d.Name, tool)
		}
	}
	if time.Duration(declared.Limits.TimeoutSeconds)*time.Second <= callTimeout || declared.Limits.MaxResponseBytes <= maxResultBytes {
		t.Errorf("the limits of the manifest %+v leave no room to answer", declared.Limits)
	}
}

func TestItDoesNotStartWithoutAnAddressAndAToken(t *testing.T) {
	for _, c := range [][2]string{
		{"", token}, {"gllhub.example.com", token}, {"ftp://gllhub.example.com", token}, {"https://", token},
		{"https://me:secret@gllhub.example.com", token}, {"https://gllhub.example.com?a=b", token}, {"https://gllhub.example.com", ""},
	} {
		if _, err := newHub(c[0], c[1]); err == nil {
			t.Errorf("%q with token %q was accepted", c[0], c[1])
		} else if strings.Contains(err.Error(), "secret") {
			t.Errorf("the error repeats what it was given: %v", err)
		}
	}
}

func TestTheIdOfADraftNeverChanges(t *testing.T) {
	// If this fails, texts already written would get a second draft.
	if id := draftID("content", "book", "en", "emma"); id != "ed656c23-3fe3-5d95-a2d4-5bcc292eb6e8" {
		t.Errorf("got %s", id)
	}
	ids := map[string]bool{}
	for _, parts := range [][]string{
		{"content", "book", "en", "emma"}, {"content", "book", "it", "emma"}, {"content", "bookx", "en", "emma"},
		{"content", "book", "en", "emm", "a"}, {"translation", "book", "en", "emma"},
	} {
		ids[draftID(parts...)] = true
	}
	if len(ids) != 5 {
		t.Errorf("two texts share an id: %v", ids)
	}
}

func TestReadingSendsNoToken(t *testing.T) {
	address, seen := fake(t, 200, `{"data":[],"meta":{"page":2,"per_page":50,"total":51}}`)
	got := answer(t, session(t, address, token), "list_contents", arguments{"type": "book", "language": "it", "page": 2})
	if !reflect.DeepEqual(got, map[string]any{"contents": []any{}, "page": 2.0, "pages": 2.0, "total": 51.0}) {
		t.Errorf("got %v", got)
	}
	if want := (request{"GET", "/api/v2/entries/book?language=it&page=2&per_page=50", "", nil}); !reflect.DeepEqual((*seen)[0], want) {
		t.Errorf("sent %+v", (*seen)[0])
	}
}

func TestAContentGivesTheNamesOfItsFieldsOrTheValuesAskedFor(t *testing.T) {
	address, seen := fake(t, 200, `{"slug":"dune","title":"Dune","body":"<Spice>","original_revision":"r1","fields":{"pages":9,"isbn":"1"}}`)
	s := session(t, address, token)

	names := answer(t, s, "get_content", arguments{"type": "book", "slug": "dune", "language": "en"})
	if names["fields"] != nil || !reflect.DeepEqual(names["fields_with_a_value"], []any{"isbn", "pages"}) || names["original_revision"] != "r1" || names["body"] != "<Spice>" {
		t.Errorf("got %v", names)
	}
	values := answer(t, s, "get_content", arguments{"type": "book", "slug": "dune", "language": "en", "fields": []string{"isbn", "pages"}})
	if !reflect.DeepEqual(values["fields"], map[string]any{"isbn": "1", "pages": 9.0}) || values["fields_with_a_value"] != nil {
		t.Errorf("got %v", values)
	}
	if uri := (*seen)[1].uri; uri != "/api/v2/entries/book/dune?fields=isbn%2Cpages&language=en" {
		t.Errorf("asked %s", uri)
	}
}

func TestWritingSendsTheTokenAndTellsIfTheDraftWasThere(t *testing.T) {
	for status, there := range map[int]bool{201: false, 200: true} {
		address, seen := fake(t, status, aDraft)
		if got := answer(t, session(t, address, token), "write_content", newBook); got["already_there"] != there || got["id"] != "x" {
			t.Errorf("%d: got %v", status, got)
		}
		want := request{"PUT", "/api/v2/drafts/" + draftID("content", "book", "en", "emma"), "Bearer " + token, map[string]any{"type": "book", "language": "en", "title": "Emma"}}
		if !reflect.DeepEqual((*seen)[0], want) {
			t.Errorf("sent %+v", (*seen)[0])
		}
	}
}

func TestARefusalKeepsItsCodeAndSaysWhatToDo(t *testing.T) {
	for _, c := range []struct {
		status           int
		body, code, says string
	}{
		{409, `{"code":"draft_taken_over","message":"Theirs."}`, "draft_taken_over", "Theirs."},
		{422, `{"code":"invalid_draft","message":"Wrong.","violations":["one","two"]}`, "invalid_draft", "Wrong.\n- one\n- two"},
		{401, `{"code":"unauthenticated","message":"No."}`, "unauthenticated", "Do not try again."},
		{404, `{"code":"not_found","message":"None."}`, "not_found", "a program with another name"},
		{429, `{"code":"rate_limited","message":"Slow."}`, "rate_limited", "in 7 seconds"},
		{503, `{"code":"unavailable","message":"Down."}`, "unavailable", "will not be done twice"},
		{500, `<html>`, "unexpected_answer", "status 500"},
		{200, `<html>`, "unexpected_answer", "status 200"},
		{302, ``, "unexpected_answer", "status 302"},
	} {
		address, seen := fake(t, c.status, c.body)
		text := refusedWith(t, session(t, address, token), c.code, "write_content", newBook)
		if !strings.Contains(text, c.says) || strings.Contains(text, token) {
			t.Errorf("%d: got %s", c.status, text)
		}
		if len(*seen) != 1 {
			t.Errorf("%d: %d requests, it repeated or followed", c.status, len(*seen))
		}
	}
}

func TestNoAnswerIsNotARefusal(t *testing.T) {
	refusedWith(t, session(t, "http://127.0.0.1:1", token), "unavailable", "write_content", newBook)
}

func TestTooMuchToReadIsAnErrorAndNotACut(t *testing.T) {
	address, _ := fake(t, 200, `{"slug":"dune","body":"`+strings.Repeat("a", maxResultBytes)+`"}`)
	refusedWith(t, session(t, address, token), "answer_too_large", "get_content", arguments{"type": "book", "slug": "dune", "language": "en"})
	address, _ = fake(t, 200, strings.Repeat(" ", maxAnswerBytes+1))
	refusedWith(t, session(t, address, token), "answer_too_large", "get_content", arguments{"type": "book", "slug": "dune", "language": "en"})
}

func TestArgumentsOutsideTheManifestNeverReachGllhub(t *testing.T) {
	address, seen := fake(t, 200, aDraft)
	s := session(t, address, token)
	for _, c := range []struct {
		tool string
		in   arguments
	}{
		{"get_content", arguments{"type": "book", "slug": "../drafts", "language": "en"}},
		{"get_content", arguments{"type": "book", "slug": "dune?fields=x", "language": "en"}},
		{"get_content", arguments{"type": "book", "slug": "dune", "language": "en", "fields": []string{"a&b"}}},
		{"get_content", arguments{"type": "book", "slug": "dune", "language": "en", "fields": []string{}}},
		{"list_contents", arguments{"type": "book/x", "language": "en"}},
		{"list_contents", arguments{"type": "book", "language": "en", "page": 0}},
		{"write_content", arguments{"type": "book", "language": "en", "key": "Emma!", "title": "Emma"}},
		{"write_content", arguments{"type": "book", "language": "en", "title": "Emma"}},
		{"write_content", arguments{"type": "book", "language": "en", "key": "emma", "title": "Emma", "published": true}},
		{"write_translation", arguments{"type": "book", "slug_of_original": "dune", "language": "it", "title": "Duna"}},
		{"get_draft", arguments{"id": "../entries/book"}},
	} {
		if text, failed := call(t, s, c.tool, c.in); !failed {
			t.Errorf("%s accepted %v: %s", c.tool, c.in, text)
		}
	}
	if len(*seen) != 0 {
		t.Errorf("sent %+v", *seen)
	}
}

func TestACallThatIsLeftStopsTheRequest(t *testing.T) {
	stopped := make(chan struct{})
	server := httptest.NewServer(http.HandlerFunc(func(_ http.ResponseWriter, r *http.Request) {
		<-r.Context().Done()
		close(stopped)
	}))
	t.Cleanup(server.Close)
	h, err := newHub(server.URL, token)
	if err != nil {
		t.Fatal(err)
	}
	ctx, cancel := context.WithTimeout(t.Context(), 50*time.Millisecond)
	defer cancel()
	if _, err := h.draft(ctx, "x"); err == nil || !strings.HasPrefix(err.Error(), "unavailable: ") {
		t.Errorf("got %v", err)
	}
	select {
	case <-stopped:
	case <-time.After(5 * time.Second):
		t.Error("the request went on")
	}
}
