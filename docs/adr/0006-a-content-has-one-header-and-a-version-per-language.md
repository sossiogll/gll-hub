# 6. A content has one header and a version per language

Date: 2026-12-27

Status: accepted (2026-12-27)

It replaces the storage half of [ADR 0002](0002-curation-belongs-to-the-content.md): its rule stays (a curated value
belongs to the content), the copies that keep it go.

## Context

The site speaks English and Italian. Today a content in two languages is two rows of `entries` that share a
`translation_key`, and only a source can write that key. From this follow the problems to solve:

- **What arrives in one language stays in one language.** A Medium article, or a repository with one showcase file, cannot
  be translated: the panel has no way to say that an entry is the translation of another.
- **The language of a synced entry cannot be corrected**, and changing it on the source is not enough: the Medium
  package's fingerprint does not cover the language, so an article already stored counts as unchanged and keeps the old one.
- **Nothing prevents two rows in the same language** for one content. The reader picks one and hides the other in silence.
- **The panel accepts any language tag**, also one the installation does not declare. Nobody can ask for that language, so
  the site shows the text only as a fallback, on the pages of the others.
- **What the languages share is copied in each row**: the README, the releases and the docs of a project are stored once
  per language, and `SharedCuration` exists only to keep the copies of the curated values equal.
- **Links between contents point at a row, so at a language.** They are read through the translation key to hide it. And
  they are read one way only: an article knows its project, a project does not know the articles about it.

### What Sossio decided before this proposal

- 2026-12-26: a settings file and one `showcase.xx.md` per language, in a folder; or a single language on GitHub and
  the translation made in gllHub; or both. The same must work for a source with one language, such as Medium. The common
  parts go in the header of the document, the translatable ones in another table with a foreign key to it.
- 2026-12-27: a document from an outside source is immutable. The only thing a person can change is its language, and
  from it they can create the same document in another language.
- 2026-12-27: the rules listed under "Rules" below, and that curated values stay editable on a synced content.
- 2026-12-27: contents should be linkable to each other, such as an article to the project it talks about. How, and
  whether now or later, was left to this proposal.

### Constraints that are not negotiable

- **The core does not know packages or types.** Header, versions and links are driven by what a type declares.
- **The contract only grows within a major.** A package built on 1.0, 1.1 or 1.2 keeps running unchanged.
- **The API does not break.** What the site reads today keeps its shape and its values, except `translation_key`,
  which the contract calls opaque.
- **Addresses do not move**: every slug stays as it is.
- **A person's work is never lost in silence**: curated values, uploaded files, translations.
- **Writers race.** One version per language is a unique index, not a check.

## Options considered

### Where languages live

1. **A header and a table of versions (recommended, Sossio's design).** What belongs to the content is stored once; each
   language is a row with a foreign key to it.
2. **Keep one row per language, and let the panel write `translation_key`.** The smallest change, but the copies stay,
   and so do the links that point at a language. A content in one language still has nowhere to keep what is common.
   ADR 0002 rejected the table for a system where only sources made translations; that is what changed.
3. **One row, with every translatable value as a JSON object by language.** No join, but no unique slug per language, no
   draft per language, no source identity per language.

### How contents are linked

1. **Links between headers, in the Reference fields a type already declares (recommended).** The id of the header is
   already the identifier that holds for every document, whatever its source or language. A person sets the link
   on a synced content too, because such a field is curated, so the document stays immutable.
2. **Tags.** Rejected as links: a tag says what a content is about, in free text that each source spells its own way. Two
   contents with the tag `kubernetes` are not the same project. A wrong link is worse than a missing one.
3. **A project code written in every document.** Rejected: a Medium article has no place for one, and a second identifier
   would live beside the one the store already has.
4. **Links found in the text**, such as the address of a repository inside an article. Not now: it can only be a
   suggestion that a person confirms. It can be added later without changing the data.

**Now or later?** The links themselves now, because this change moves them from rows to headers anyway and doing it twice
means two migrations. Suggestions later.

## The shape

### Data

**`entries` becomes the header**, one row per content:

- `type`, `translation_key` (what a source uses to say that two entries are one content; null when it does not), unique
  together; `published_at`, the date of the content, null when it is not published; `author_id`; soft delete.
- `fields` and `curated`: only the values of fields that are **not** translatable.
- The thumbnail and the files of Media fields that are not translatable.

**`entry_versions` is new**, one row per language:

- `entry_id`, `type`, `language`, `slug`, `title`, `summary`, `body`, `body_format`.
- `fields` and `curated`: only the values of **translatable** fields. Files of translatable Media fields.
- `original`: true on one version, the one the others are translated from.
- `published`: false on a draft. A version is visible when it and its header are published.
- The source's identity, null when it was written in gllHub: `source_instance_id`, `external_id`, `fingerprint`,
  `canonical_url`, `source_updated_at`, `synced_at`.
- `language_corrected`: true when a person set the language, so a sync leaves it.
- `translated_from`: on a translation written in gllHub, a hash of the original's text when the person last confirmed it.
- Soft delete.

Unique indexes, which are the judges of concurrent writers:

- (`entry_id`, live language): one version per language. A version in the bin does not hold its language: the index is on
  a generated column that is null for a deleted row.
- (`type`, `language`, `slug`), as today. `type` is repeated here for this index only, and a foreign key on
  (`entry_id`, `type`) keeps it equal to the header's.
- (`source_instance_id`, `external_id`), as today. The identity is on the version and not on the header, because a source
  may give one language only, and a CV has one instance per language.

**`entry_references`** points from header to header. A Reference field cannot be translatable, and the conformance check
says so.

### Rules

1. **A version from a source is read-only**, except its language. A mistake is corrected at the source.
2. **The source declares the language; a person can correct it** on the single version, and a sync keeps the correction.
   A language that changed at the source is a change, even when the fingerprint is the same. Correcting it to a language
   the content already has is refused.
3. **A translation is created from a content, in a language it does not have.** It starts as a draft, belongs to gllHub and
   is freely editable: title, slug, summary, body and translatable fields. The rest is in the header and has one value.
4. **When the original's text changes**, a translation written in gllHub stays online and is marked "to review". The core
   compares a hash of its own over the text (title, summary, body, translatable fields): the source's fingerprint also
   changes for a new star on GitHub. A person confirms the translation, edited or not, and the mark goes.
5. **One language, one version.** If a source sends a language that a person has already translated, the person's version
   stays and the source's is refused with the code `language_taken`. The instance is `partial` (ADR 0004) until the person
   chooses: keeping theirs means removing the file at the source, taking the source's puts theirs in the bin.
6. **The content goes to the bin when its source no longer gives any of its versions**, translations written in gllHub
   included, and it comes back if the source lists it again. While the source still gives one, only the missing one goes.
7. **A field a translation leaves empty shows the original's value.** Title is always required, and so is the body when the
   original has one.
8. **Only declared languages.** The panel offers those of `GLLHUB_LANGUAGES`; a source that sends another is refused
   with the code `language_not_declared`.
9. **Curated values stay editable on every content**, synced ones included: `featured`, `position` and the links in the
   header, the short claim for cards in each version. They say how the site presents a document, not what it says.
10. **Header values follow the original.** For a synced content, the fields that are not translatable come from the
    original version; the same fields sent with another language are not stored.

A sync never moves a version to another header. An entry that comes back with a different translation key is refused, with
the code `content_changed`.

Not included: joining two contents already stored, such as two Medium articles that say the same thing in two languages.
Nobody needs it today.

### Which version is the original

A source says it: `ExternalEntry` gets `public bool $original = false`, contract 1.3.0. For a source that does not say it,
the only version is the original; among several, the one in the installation's main language, or else the oldest. For a
content written by hand it is the first one written.

### Links

- `article.project` (the project an article is about), `idea.became` and `project.related` stay as they are.
- **`article.mentions` is new**: the projects an article names without being about them. Curated, several values. It is
  one line in `gllhub/portfolio`.
- **A link is stored once and read from both ends.** The list route gets one parameter: `refers_to=project/musizeer` on
  `/entries/article` gives the published articles linked to that project by any field, with the paging, the
  order and the `fields` every list has. Rejected: a `referenced_by` list inside the detail, which needs a cap and
  a shape of its own.
- In the panel, a content shows the contents that link to it, read-only, with a way to open them.

### The showcase of a repository

```
.github/showcase/
  settings.yml        language, color, since, cover, demo…, milestone, related
  showcase.en.md      title, summary, claim, features, decisions, and the text
  showcase.it.md
  cover.png
```

- `settings.yml` holds what is not translatable. `language` names the original and is required.
- Each `showcase.<language>.md` holds translatable values only; what it leaves out comes from the original. One file is
  enough: the other languages can be made in gllHub. Which languages exist is read from the folder, not from a list in
  the package.
- Any other key in either file is refused with its reason, as today. Paths of images still start at the repository's root.
- Not under `docs/`: every Markdown file there becomes a page of the project's documentation.
- `.github/showcase.md` is no longer read. The repositories move first (see the plan), so there is no shim.

### What changes for packages

- `gllhub/portfolio`: `images` of a project and `pdf` of a CV become translatable, because each language has its own. It
  comes before the migration, which would otherwise keep only the original's. Then `article.mentions`.
- `gllhub/github`: the folder above, `original`.
- `gllhub/medium`, `gllhub/json-resume`: nothing is required. The language stays a setting of the instance.

### The panel

- One line per content in the list, with its languages, and filters for "missing in" and "to review".
- One page per content: the header, then a tab per language. "Translate" opens an empty version with the original beside
  it, not a copy of it: a copy published by mistake would show English under an Italian address.
- The language is a choice among the declared ones.
- gllHub does not translate by itself. The filters are the list of what is missing, for a person or for a future write API.

## Migration

It runs on real data, so it checks first and changes after, in one deploy, with a backup taken before.

1. **Check, without writing.** It stops and lists every case, with the entries involved, if: two rows of a content have the
   same language; a language is not declared; rows of a content disagree on a curated value that is not translatable;
   a file uploaded by a person sits on a row that is not the original, in a field that is not translatable.
2. **Move.** The header keeps the id of the original's row, so its files and links stay valid; each version keeps its slug
   and its source identity. Links between rows become links between headers, without repetitions.
3. **Source-owned values that are not translatable** are taken from the original. The copies of the other languages go,
   files included: a sync can download those again, and step 1 has already excluded a person's own.
4. **Verify**: contents, versions, slugs and links are counted before and after, and a difference undoes the move.

There is no way back but the backup. No production installation of the new core holds content yet, which makes this the
cheapest moment.

## Trade-offs

- A join in every read, on a few hundred rows. In exchange the window function goes from every read of every row to a
  choice among the versions of a content, and the heavy fields of a project are stored once.
- `EntryEditor`, `EntryWriter`, `EntryUpserter`, the reader and the panel all change. `SharedCuration` disappears.
- A translation cannot have its own cover: it is the content's. A package can declare the field translatable if needed.
- A list such as `features` is translated whole: a translation that has the list has all of its items.
- Where a value lives follows `translatable`, so a package that changes it on a field with values moves data: it needs a
  migration, not only a release.
- An instance with a conflict of languages stays `partial` until a person chooses, and while partial every sync of it is
  a full one (ADR 0004). It is visible on purpose.

## Recommendation

Header and versions, links between headers, and the rules above.

## Decision

Accepted by Sossio on 2026-12-27 ("I accept"), with the recommended answers to the three open questions: `article.mentions`
beside `article.project`, a translation that starts empty with the original beside it, and a language that is not declared
refused.

## Consequences

- `gllhub/contracts` 1.3.0: `ExternalEntry::$original`, and the conformance rule on translatable references.
- API v2: the parameter `refers_to` and `article.mentions`, first in the site's `docs/api-v2.openapi.yaml`.
  `translation_key` becomes the content's own key and is never null. Everything else stays the same.
- The site: a project page can list its articles, and the notice for a missing translation must name the language it
  shows. Today it always says "English version", even when it is not.
- ADR 0002 and ADR 0003 get a dated note that points here.

## Phased plan

Each phase is one pull request into `dev` of its repository.

1. **`gllhub/portfolio`**: `images` and `pdf` translatable. It needs nothing from the new contract.
2. **Core: data, sync, reading, contract 1.3.0.** Migration with its check, unique indexes, rules 1, 2, 5, 6, 8 and 10,
   `refers_to`. The panel keeps doing what it does today on the new tables. Tests: the API answers the same before
   and after the migration on the same data; two writers of the same language at once, on MariaDB; each case that stops
   the migration; a corrected language survives a sync.
3. **Panel: translations.** Rules 3, 4, 7 and 9, the list, the filters, the choice in a conflict.
4. **Packages.** `article.mentions` and the showcase folder. First the two repositories with a showcase
   get the new folder beside the old file and a release. Then the new packages are installed. Then the old files go.
5. **Site.** The articles of a project, the mentions of an article, the notice of a missing translation.

The write API and the connector that uses it come after, with an ADR of their own.

## Questions, answered as recommended (2026-12-27)

1. **`article.mentions` beside `article.project`?** Recommended: yes, because "about" and "names" are different things. The
   alternative is one list of projects, and the site no longer knows which one the article is about.
2. **A translation starts empty, with the original beside it?** Recommended: yes, for the reason above.
3. **A language that is not declared is refused?** Recommended: yes. The alternative is today's behaviour: a text
   that shows up on the pages of another language.

## Note, 2026-12-27: whose copies the header's text points at

Found while doing phase 1. A project's `readme` and `docs` are in the header, because they are not translatable, but the
images found in them travel in the same Media field as those of the showcase text, `images`, which now belongs to a version.
So the reader looks for the copy of an image in the header, in the version it shows and in the original. A translation
written in gllHub has no files of its own, and without the original's it would point at the source.

## Note, 2026-12-27: what phase 2 had to choose

Chosen while writing the code, where the text above leaves room. Confirmed by Sossio on 2026-12-27.

- **A version remembers what its source said** (`original_at_source`), beside the original in force. Without it, an original
  the core had to choose could not be told from one the source declared.
- **A version keeps the hash of its own text** (`text_hash`), so "to review" is a comparison between two columns and the
  list can filter on it.
- **When another version becomes the original, its fingerprint is forgotten**, so the next sync writes it again and the
  header takes its values.
- **A content without a key can gain a free one.** A source that stops giving a key changes nothing. A different key, or
  a different type, is `content_changed`.
- **A corrected language is the one that must be declared.** An entry whose source gives an undeclared language is let in
  once a person has corrected it.
- **In the bin goes the header.** When a source gives none of a content's versions, those and the header go; translations
  written here are not touched, and come back with it.
- **The migration also stops** on a type that is not installed, because nobody can say what is translatable, and on a
  language dated in the future while another is already published, because only the content has a date. A draft original
  with a published translation keeps the translation visible: the header takes the earliest date.
- **`refers_to` a content that is not there, or not published, is `not_found`**, not an empty list.
- **A lost race waits a little, at random, before trying again.** Ten writers giving four hundred contents the same title
  on MariaDB lost 34 of them before this change and lose 12 to 22 now, always with an error.

## Note, 2026-12-27: what phase 3 had to choose

Confirmed by Sossio on 2026-12-27, like the note above.

- **A translation can be saved as a draft without the body** the original has, and cannot be published without it. The
  title is always required.
- **Saving a translation does not confirm it.** Confirming is an action of its own, and it is done against the original the
  page was showing: if that changed again meanwhile, the translation is still to review.
- **Opening a language again brings back the translation that is in the bin**, so putting one there is never the end of it.
- **The original's value is not shown through a translation while the original is a draft.**
- **Files can be added to a translation once it is saved**, because a file needs a version to belong to.
- **Only what a person translated here is ever to review.** Of two languages that come from a source, the source answers.
- **Who saves a translation that went to the bin, or came back from it, while they had it open is refused** and told to open
  it again, rather than writing over what another person or a sync did.
