# 7. A program writes drafts, a person publishes

Date: 2026-12-27

Status: accepted (2026-12-27)

## Context

Contents enter gllHub in two ways: a source brings them, or a person writes them in the panel. A program that prepares
a text elsewhere, such as the Italian version of an article, has no way in: somebody has to copy it by hand.

What is there today:

- **The API only reads.** Its three routes are public, and none of them needs an account.
- **`EntryEditor` is the one way a person writes**: a new content, a translation, a change. It validates against what the
  type declares and takes the lock of the content.
- **A draft already exists.** A content without a date is not visible, and neither is a translation with `published` off.
- **Sanctum is installed and unused**: the table for the tokens is there, no route asks for one.
- **Every account is an administrator** (`User::canAccessPanel`). There are no roles.

### What Sossio decided before this proposal

- 2026-12-26: the programs that prepare texts should be able to bring them into gllHub through a connector.
- 2026-12-26: the order is languages first, then writing through the API, then the connector. A person approves, and what
  follows the approval is a fixed series of steps.

### Constraints that are not negotiable

- **Nothing becomes public without a person.** Not by mistake, and not with a stolen token.
- **A document from a source stays as the source wrote it** (ADR 0006, rule 1).
- **A person's work is never overwritten**, nor brought back from the bin.
- **One way to write.** The API goes through the rules the panel goes through, not beside them.
- **The core does not know packages, nor who calls.** No program is named, and any declared type can be written.
- **Reading never writes, writers race, the API only grows.**

## Options considered

### How a text gets in

1. **A route for drafts in the API (recommended).** The caller sends a text, gllHub validates and stores it as a draft.
2. **A connector inside gllHub**, with the protocol of the tools that will use it. The core would follow a protocol made for
   one kind of caller. Over a plain route the connector is a thin piece that lives with whoever needs it.
3. **A repository of texts, read by a source.** No new code here. But a source cannot add a language to a content of
   another source, which is the main need, and its texts could not be corrected in the panel.
4. **Writing in the database.** It skips every rule. Rejected.

### What the token can do

1. **Drafts only (recommended).** A stolen token fills a list that a person reads. It publishes nothing.
2. **Drafts, and a separate permission to publish.** One step less for the person, but the first constraint would then rest
   on the caller. It can be added later without breaking anything.

### Who may change a draft

1. **The program until a person saves it, then only the person (recommended).** One fact to store, and no conflict to solve.
2. **Both, with a version number to send back.** It avoids blind overwrites, but a program that reads again and
   retries would still replace the person's sentences.

## The shape

### Routes

`PUT /api/v2/drafts/{id}` creates or replaces a draft. The caller chooses the id, a UUID: sending the same request again
after a lost answer gives the same draft and not a second one.

- **A new content**: `type`, `language`, `title`, and if wanted `slug`, `summary`, `body`, `fields`, `curated`.
- **A translation**: `translates` (`type`, `slug` and `revision` of the original) in place of `type`, then the same keys.
  Only translatable fields are accepted, because the others belong to the whole content.

The body is Markdown. A reference is given as it is read, with `type` and `slug`. Files are not accepted: a person adds them.

`GET /api/v2/drafts/{id}` says where a draft is: `draft`, `taken_over`, `published` or `discarded`.

The detail of a content gets one more value, `original_revision`: the hash of the original's text (`text_hash`, ADR 0006).
The caller sends it back in `translates`. If the original changed meanwhile, the translation is born "to review".

### Rules

1. **A draft from the API is never visible.** A new content is stored without a date, a translation with `published` off. A
   request that asks for anything else is refused, not corrected.
2. **From the first save in the panel the draft is the person's.** Later requests are refused with `draft_taken_over`.
3. **The bin is an answer.** A draft a person discarded, or a language they put in the bin, is refused with `discarded`. Only
   the person reopens it, in the panel.
4. **A language that is there is not replaced**, whoever wrote it: `language_taken`.
5. **Only what readers can see can be translated.** The rest is `not_found`, so a token is not a way to look for drafts.
6. **A caller sees its own drafts.** Those of another token are `not_found`.
7. **An id stays with its content.** Using it again for another type, language or original is `draft_is_another`.
8. **A translation leaves the shared values alone**: date, `featured`, links between contents.

Every refusal has a stable code, and `invalid_draft` lists all the violations together, in the words the panel uses.

### Tokens

- Created in the panel by a person, with a name and an expiry of at most 90 days. Shown once, stored as a hash, revocable.
- They open the two routes above and nothing else. The panel does not accept them, and those routes do not accept the
  panel's session.
- Without a token the answer is `unauthenticated`. Reading stays public, as it is.
- **The date of last use is not recorded**, because Sanctum writes it on a GET too. The drafts say what a token did.

### Limits

Declared in the configuration, and going over one is an error, never a cut: 1 MB per request, 60 requests a minute per
token, 50 open drafts per token (`too_many_drafts`).

### Data

A table `drafts`: `id` (the caller's UUID, unique), the token, the version it wrote, `taken_over_at`, the dates. A person who
saves sets `taken_over_at` in the transaction that writes the text, under the lock of the content. Two identical first
requests meet on the unique id: one inserts, the other finds the row and replaces it.

### In the code

- `EntryEditor` stays the only way to write by hand. Today it saves the shared values together with a translation, so it
  gets a way to write the version alone. The panel can use it as well.
- The panel shows which drafts come from a program, and the list has a filter for them.

## Trade-offs

- **Two yeses for one text**: one where the program works, one in gllHub to publish. The second is the point where the
  text is read as the site will show it.
- **A published text cannot be corrected through the API.** When an original changes, its translations are to review, and
  a program can prepare the new text but not deliver it here.
- **A draft goes in without images.** Those of an original are found again by themselves in its translation.
- **A token to renew** at least every 90 days, by hand.

## Recommendation

A route for drafts, tokens that can do only that, and a draft that becomes the person's at their first save.

## Decision

Accepted by Sossio on 2026-12-27 ("I accept"), with the recommended answers to the three open questions: a person always
publishes, in the panel; no new text for a translation already published, for now; tokens last 90 days at most.

## Consequences

- The API's contract grows first in the site's `docs/api-v2.openapi.yaml`: the two routes, `original_revision`, the codes.
- `gllhub/contracts` does not change, and packages have nothing to do.
- The connector gets a decision of its own, in the project that needs it.

## Phased plan

1. **Contract**: the two routes, the codes and `original_revision` in the site's repository.
2. **Core**: table, tokens, routes, rules and limits. Tests: every refusal; the same request twice at once, on MariaDB; a
   person saving while a program writes; no route of the API that publishes.
3. **Panel**: the page of the tokens, the origin of a draft, the filter.

## Questions, answered as recommended (2026-12-27)

1. **Who publishes?** Recommended: always a person, in gllHub's panel. The alternative is the permission to publish.
2. **Can a program propose a new text for a translation already published?** Recommended: not now. It needs a place to keep
   the proposed text beside the one online, and it is worth it only if translations to review become many.
3. **Do the tokens expire after 90 days at most?** Recommended: yes. The alternative is a longer life, with fewer
   renewals and a stolen token that works for longer.

## Note, 2026-12-27: what the work had to choose

Chosen while writing the code, where the text above leaves room. Confirmed by Sossio on 2026-12-27.

- **A program is the name of its token.** Tokens are renewed, and a new one with the same name goes on with the same
  drafts. If drafts belonged to the single token, a renewal would leave them without anyone who can replace them.
- **Values are sent as they are read**, all under `fields`: the caller does not have to know which ones are curated.
- **Confirming a translation takes it over, like saving it.** A person has answered for that text.
- **A field the type does not declare is a violation**, not a value left out.
- **The writes of one program wait for each other** (a lock of 30 seconds in the cache). Without it, six processes at
  once went over the limit of 50 open drafts, and the same first request sent twice could fail and not find its draft.
- **`original_revision` is null when the original is not published**, and such a content cannot be translated from outside.
- **A content taken out of the bin still belongs to its program** if no person had saved it: its text has not changed.
- **A person's save wins** even if the program replaced the text while the page was open: what is stored is what they saw.
