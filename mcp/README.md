# gllHub's MCP server

A small program that lets an agent read what gllHub publishes and write drafts in it. It speaks MCP over standard input
and output, and does nothing the [API](../README.md#drafts-written-by-a-program) does not allow: **it cannot publish**.

| Tool | What it does |
| --- | --- |
| `list_contents` | the published contents of a type |
| `get_content` | one content, with the fields asked for |
| `write_content` | writes, or corrects, the draft of a new content |
| `write_translation` | writes, or corrects, the draft of a translation |
| `get_draft` | tells where a draft is: draft, taken over, published, discarded |

## Settings

| Variable | |
| --- | --- |
| `GLLHUB_API_URL` | the address of the API, such as `https://gllhub.example.com/api/v2` |
| `GLLHUB_TOKEN` | a token made in System > Programs. Only the drafts use it: with an expired one, reading goes on |

The server does not start if one is missing. When something in front of it adds the real token to the requests, any
placeholder will do.

## The same draft, every time

The server makes the id of a draft from what the draft is: for a translation the type, the content and the language, for
a new content the type, the language and a `key` the caller chooses. So a call that was interrupted can be made again, and
correcting a text replaces the draft instead of adding one. Two consequences:

- two agents that write the same translation write the same draft, and the answer says it was `already_there`;
- all those that use this server on one gllHub need tokens with the same name, because a draft belongs to a program.

## The manifest

[`manifest.json`](manifest.json) declares the tools, and the server reads them from there: what is approved is what it
offers. It is also a model for whoever installs the server as an extension of
[Kompany](https://github.com/sossiogll/agent-kompany): set `version`, `image` with its digest (both are in the notes of each
release) and the address of your gllHub, which appears in `env` and in `egress`.

## Tests

```bash
docker build --target test mcp
```

runs those that need nothing else. The others talk to the real core, with invented data and a database of their own:

```bash
mcp/live/serve.sh 127.0.0.1:8000
cd mcp && GLLHUB_LIVE=http://127.0.0.1:8000 go test -tags live ./...
```

`live/serve.sh` hands out tokens to anyone who asks. It is for tests only.
