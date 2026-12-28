//go:build live

package main

import (
	"encoding/json"
	"net/http"
	"os"
	"strings"
	"sync"
	"testing"
)

// These tests talk to the real API, started by live/serve.sh. GLLHUB_LIVE is its address, and without it they fail:
// skipping would look like passing.

type library struct {
	Slug, Token, Expired, Other string
}

func live(t *testing.T, path string, into any) {
	t.Helper()
	address := os.Getenv("GLLHUB_LIVE")
	if address == "" {
		t.Fatal("GLLHUB_LIVE is not set: start live/serve.sh")
	}
	response, err := http.Get(address + path)
	if err != nil {
		t.Fatal(err)
	}
	defer response.Body.Close()
	if response.StatusCode != http.StatusOK {
		t.Fatalf("%s: status %d", path, response.StatusCode)
	}
	if err := json.NewDecoder(response.Body).Decode(into); err != nil {
		t.Fatal(err)
	}
}

func newLibrary(t *testing.T) (library, func(token string) func(tool string, in arguments) map[string]any) {
	t.Helper()
	var l library
	live(t, "/live/new", &l)
	return l, func(token string) func(string, arguments) map[string]any {
		s := session(t, os.Getenv("GLLHUB_LIVE")+"/api/v2", token)
		return func(tool string, in arguments) map[string]any { return answer(t, s, tool, in) }
	}
}

type person struct {
	Title, Body string
	ToReview    bool `json:"to_review"`
	Versions    int
}

func does(t *testing.T, what string, draft map[string]any) (p person) {
	t.Helper()
	live(t, "/live/person/"+what+"/"+draft["id"].(string), &p)
	return p
}

func translationOf(slug string, revision any) arguments {
	return arguments{"type": "book", "slug_of_original": slug, "revision": revision, "language": "it", "title": "Duna", "body": "Spezia", "fields": arguments{"claim": "Chi la controlla"}}
}

func TestLiveATranslationFromReadingToPublishing(t *testing.T) {
	l, as := newLibrary(t)
	do := as(l.Token)

	read := do("get_content", arguments{"type": "book", "slug": l.Slug, "language": "en", "fields": []string{"claim"}})
	if read["body"] != "Spice" || read["fields"].(map[string]any)["claim"] != "Who controls it" {
		t.Fatalf("read %v", read)
	}
	text := translationOf(l.Slug, read["original_revision"])
	first := do("write_translation", text)
	text["body"] = "Spezia, corretta"
	second := do("write_translation", text)
	if first["already_there"] != false || second["already_there"] != true || first["id"] != second["id"] || first["state"] != "draft" {
		t.Fatalf("first %v, second %v", first, second)
	}
	if again := do("get_content", arguments{"type": "book", "slug": l.Slug, "language": "it"}); again["language"] != "en" {
		t.Errorf("readers already see the draft: %v", again)
	}

	if p := does(t, "publish", first); p.Body != "Spezia, corretta" || p.ToReview || p.Versions != 2 {
		t.Errorf("published %+v", p)
	}
	if state := do("get_draft", arguments{"id": first["id"]}); state["state"] != "published" {
		t.Errorf("got %v", state)
	}
	if again := do("get_content", arguments{"type": "book", "slug": l.Slug, "language": "it"}); again["body"] != "Spezia, corretta" {
		t.Errorf("readers see %v", again)
	}
	// The content now has a second address, and it is still the same draft: a person's.
	text["slug_of_original"] = first["slug"]
	refusedWith(t, session(t, os.Getenv("GLLHUB_LIVE")+"/api/v2", l.Token), "draft_taken_over", "write_translation", text)
}

func TestLiveANewContent(t *testing.T) {
	l, as := newLibrary(t)
	do := as(l.Token)
	book := arguments{"type": "book", "language": "en", "key": l.Slug, "title": "Emma", "body": "Handsome", "fields": arguments{"isbn": "1", "related": []arguments{{"type": "book", "slug": l.Slug}}}}

	first, second := do("write_content", book), do("write_content", book)
	if first["already_there"] != false || second["already_there"] != true || first["id"] != second["id"] {
		t.Errorf("first %v, second %v", first, second)
	}
	list := do("list_contents", arguments{"type": "book", "language": "en"})
	for _, c := range list["contents"].([]any) {
		if c.(map[string]any)["slug"] == first["slug"] {
			t.Errorf("the draft is in the list: %v", c)
		}
	}
	if list["total"].(float64) < 1 {
		t.Errorf("listed %v", list)
	}
}

func TestLiveWhatGllhubRefuses(t *testing.T) {
	l, as := newLibrary(t)
	do, api := as(l.Token), os.Getenv("GLLHUB_LIVE")+"/api/v2"
	mine := session(t, api, l.Token)
	book := func(key string) arguments {
		return arguments{"type": "book", "language": "en", "key": l.Slug + "-" + key, "title": "Emma", "fields": arguments{"isbn": "1"}}
	}

	saved := do("write_content", book("saved"))
	does(t, "save", saved)
	refusedWith(t, mine, "draft_taken_over", "write_content", book("saved"))

	revision := do("get_content", arguments{"type": "book", "slug": l.Slug, "language": "en"})["original_revision"]
	does(t, "discard", do("write_translation", translationOf(l.Slug, revision)))
	refusedWith(t, mine, "discarded", "write_translation", translationOf(l.Slug, revision))

	english := translationOf(l.Slug, revision)
	english["language"] = "en"
	refusedWith(t, mine, "language_taken", "write_translation", english)
	refusedWith(t, mine, "not_found", "write_translation", translationOf(l.Slug+"-missing", revision))

	wrong := book("wrong")
	wrong["fields"] = arguments{"cover": "x.png", "nothing": 1}
	if text := refusedWith(t, mine, "invalid_draft", "write_content", wrong); strings.Count(text, "\n- ") != 3 {
		t.Errorf("not every violation is there: %s", text)
	}

	// Another program does not see the draft, nor writes over it.
	do("write_content", book("mine"))
	other := session(t, api, l.Other)
	refusedWith(t, other, "not_found", "write_content", book("mine"))
	refusedWith(t, other, "not_found", "get_draft", arguments{"id": saved["id"]})
}

func TestLiveAnExpiredTokenStopsWritingAndNotReading(t *testing.T) {
	l, _ := newLibrary(t)
	s := session(t, os.Getenv("GLLHUB_LIVE")+"/api/v2", l.Expired)
	refusedWith(t, s, "unauthenticated", "write_content", arguments{"type": "book", "language": "en", "key": "emma", "title": "Emma"})
	answer(t, s, "get_content", arguments{"type": "book", "slug": l.Slug, "language": "en"})
}

func TestLiveATranslationOfATextThatChangedIsToReview(t *testing.T) {
	l, as := newLibrary(t)
	do := as(l.Token)
	revision := do("get_content", arguments{"type": "book", "slug": l.Slug, "language": "en"})["original_revision"]
	if p := does(t, "rewrite-original", do("write_translation", translationOf(l.Slug, revision))); !p.ToReview {
		t.Errorf("got %+v", p)
	}
}

func TestLiveTheSameTextFromManyAtOnceIsOneDraft(t *testing.T) {
	l, as := newLibrary(t)
	revision := as(l.Token)("get_content", arguments{"type": "book", "slug": l.Slug, "language": "en"})["original_revision"]
	const writers = 6
	texts := make([]string, writers)
	var wait sync.WaitGroup
	for i := range writers {
		s := session(t, os.Getenv("GLLHUB_LIVE")+"/api/v2", l.Token)
		wait.Go(func() {
			text, failed := call(t, s, "write_translation", translationOf(l.Slug, revision))
			if failed {
				t.Errorf("writer %d: %s", i, text)
			}
			texts[i] = text
		})
	}
	wait.Wait()
	ids, news := map[string]bool{}, 0
	for _, text := range texts {
		var w written
		if err := json.Unmarshal([]byte(text), &w); err != nil {
			t.Fatal(err)
		}
		ids[w.ID] = true
		if !w.AlreadyThere {
			news++
		}
	}
	if len(ids) != 1 || news != 1 {
		t.Errorf("%d ids, %d told as new: %v", len(ids), news, texts)
	}
}
