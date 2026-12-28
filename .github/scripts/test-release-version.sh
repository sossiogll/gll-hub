#!/usr/bin/env bash
# release-version.sh on a history made here, with a gh that answers from files. Usage: test-release-version.sh
set -euo pipefail
script=$(cd "$(dirname "$0")" && pwd)/release-version.sh
work=$(mktemp -d); trap 'rm -rf "$work"' EXIT
export GIT_CONFIG_GLOBAL=/dev/null GIT_CONFIG_NOSYSTEM=1 PRS="$work/prs" PATH="$work/bin:$PATH"
mkdir "$work/bin" "$PRS"
# shellcheck disable=SC2016 # expanded when it runs, not here
printf '#!/bin/sh\ncat "$PRS/$3"\n' > "$work/bin/gh"; chmod +x "$work/bin/gh"
git init --quiet "$work/all"; cd "$work/all"; git config user.name x; git config user.email x@example.test

# merge <number> <kind> [base] [body]
merge() {
  jq -n --argjson number "$1" --arg kind "$2" --arg base "${3:-dev}" --arg body "${4:-}" \
    '{number: $number, title: "Change \($number)", url: "https://example.test/\($number)", labels: [{name: "other"}, {name: $kind}], body: $body, baseRefName: $base}' > "$PRS/$1"
  git commit --quiet --allow-empty -m "Merge pull request #$1 from x/y"
}
check() { if [ "$2" = "$3" ]; then echo "ok   $1"; else echo "FAIL $1: «$2» is not «$3»"; exit 1; fi; }
version() { "$script" "$work/notes"; }

merge 90 breaking; git tag v1.0.0; git update-ref refs/remotes/origin/master HEAD
merge 1 chore;    check "the old application does not count: the first release is 3.0.0" "$(version)" 3.0.0
git tag v3.0.0;   check "nothing new, no release" "$(version)" ""
merge 2 chore;    check "a chore alone, no release" "$(version)" ""
merge 3 fix;      check "a fix" "$(version)" 3.0.1
merge 4 feature;  check "a feature wins over a fix" "$(version)" 3.1.0
merge 5 breaking dev $'What\n\n## Upgrade notes\n\n<!-- hint -->\n### First\n\nDo this.\n\n```sh\n# a comment\nrun\n```\n\n### Then\n\nAnd this.\n\n## Checked\n\nAll.'
check "a breaking change wins over all" "$(version)" 4.0.0
check "the upgrade notes keep their headings, and stop at the next section" "$(grep -v '^$' "$work/notes/upgrade.md" | tr '\n' '|')" \
  "### Change 5 ([#5](https://example.test/5))|### First|Do this.|\`\`\`sh|# a comment|run|\`\`\`|### Then|And this.|"
git tag v4.0.0;   merge 6 breaking main; check "the merge into main is not a change" "$(version)" ""
