package main

import (
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net/http"
	"net/url"
	"strings"
)

// Far above any content; an answer beyond it is refused, never cut.
const maxAnswerBytes = 8 << 20

// hub is the API of one gllHub.
type hub struct {
	address string
	token   string
	client  *http.Client
}

func newHub(address, token string) (*hub, error) {
	parsed, err := url.Parse(address)
	if err != nil || (parsed.Scheme != "https" && parsed.Scheme != "http") || parsed.Host == "" ||
		parsed.User != nil || parsed.RawQuery != "" || parsed.Fragment != "" {
		return nil, errors.New("GLLHUB_API_URL must be the address of the API, such as https://gllhub.example.com/api/v2")
	}
	if token == "" {
		return nil, errors.New("GLLHUB_TOKEN is missing: a person makes one in gllHub, in System > Programs")
	}
	return &hub{
		address: strings.TrimSuffix(address, "/"),
		token:   token,
		// The API never redirects: following one would take the token, or a text, to another address.
		client: &http.Client{CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse }},
	}, nil
}

// refusal is a failure as the model reads it: the stable code of gllHub, and what to do about it.
type refusal struct {
	Code       string   `json:"code"`
	Message    string   `json:"message"`
	Violations []string `json:"violations,omitempty"`
}

func (r *refusal) Error() string {
	text := r.Code + ": " + r.Message
	for _, violation := range r.Violations {
		text += "\n- " + violation
	}
	return text
}

func unavailable(why string) error {
	return &refusal{Code: "unavailable", Message: why + " Try the same call again later: it will not be done twice."}
}

// read asks for what any reader can see. It sends no token, so it goes on working when the token has expired.
func (h *hub) read(ctx context.Context, path string, query url.Values, into any) error {
	_, err := h.do(ctx, http.MethodGet, path+"?"+query.Encode(), nil, false, into)
	return err
}

// draft asks where a draft is.
func (h *hub) draft(ctx context.Context, id string) (*draft, error) {
	var d draft
	_, err := h.do(ctx, http.MethodGet, "/drafts/"+id, nil, true, &d)
	return &d, err
}

// write stores the draft, and tells whether it was already there.
func (h *hub) write(ctx context.Context, id string, text any) (*written, error) {
	body, err := json.Marshal(text)
	if err != nil {
		return nil, err
	}
	var w written
	status, err := h.do(ctx, http.MethodPut, "/drafts/"+id, body, true, &w.draft)
	w.AlreadyThere = status == http.StatusOK
	return &w, err
}

func (h *hub) do(ctx context.Context, method, path string, body []byte, asProgram bool, into any) (int, error) {
	request, err := http.NewRequestWithContext(ctx, method, h.address+path, bytes.NewReader(body))
	if err != nil {
		return 0, err
	}
	request.Header.Set("Accept", "application/json")
	if body != nil {
		request.Header.Set("Content-Type", "application/json")
	}
	if asProgram {
		request.Header.Set("Authorization", "Bearer "+h.token)
	}
	response, err := h.client.Do(request)
	if err != nil {
		return 0, unavailable("gllHub did not answer.")
	}
	defer response.Body.Close()

	answer, err := io.ReadAll(io.LimitReader(response.Body, maxAnswerBytes+1))
	switch {
	case err != nil:
		return 0, unavailable("The answer of gllHub was interrupted.")
	case len(answer) > maxAnswerBytes:
		return 0, &refusal{Code: "answer_too_large", Message: "gllHub answered with more than can be read here."}
	case response.StatusCode != http.StatusOK && response.StatusCode != http.StatusCreated:
		return response.StatusCode, refused(response, answer)
	}
	if err := json.Unmarshal(answer, into); err != nil {
		return response.StatusCode, unexpected(response)
	}
	return response.StatusCode, nil
}

// refused is the refusal of gllHub, with what only this side knows how to say.
func refused(response *http.Response, answer []byte) error {
	var r refusal
	if err := json.Unmarshal(answer, &r); err != nil || r.Code == "" {
		return unexpected(response)
	}
	switch r.Code {
	case "unauthenticated":
		r.Message = "gllHub does not accept the token: it is missing, expired or revoked. Do not try again. A person makes a new one in gllHub, on the page System, Programs, with the same name."
	case "rate_limited":
		if seconds := response.Header.Get("Retry-After"); seconds != "" {
			r.Message += " Try again in " + seconds + " seconds."
		}
	case "unavailable":
		return unavailable("gllHub is not working now.")
	}
	return &r
}

func unexpected(response *http.Response) error {
	return &refusal{Code: "unexpected_answer", Message: fmt.Sprintf("What answered (status %d) is not the API of gllHub: a person has to check its address.", response.StatusCode)}
}
