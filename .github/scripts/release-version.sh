#!/usr/bin/env bash
# What a merge into main releases, from the labels of the pull requests merged into dev since the last release:
# breaking → MAJOR, feature → MINOR, fix → PATCH, chore alone → no release.
# Writes the notes of each kind in the folder given, and prints the version, or nothing when there is no release.
# Usage: release-version.sh <notes folder>   Needs the full history with its tags, gh and jq.
set -euo pipefail
notes=$1; mkdir -p "$notes"
for kind in breaking feature fix chore upgrade; do : > "$notes/$kind.md"; done

# v1.0.0 is the old application, still on master: the rebuilt core starts at 3.0.0.
last=$(git describe --tags --abbrev=0 --match 'v[0-9]*.[0-9]*.[0-9]*' --exclude v1.0.0 2>/dev/null || true)
# Its history is left out too: its pull requests belong to another repository, with the same numbers.
for number in $(git log --format=%s "${last:+$last..}HEAD" --not origin/master | sed -n 's/^Merge pull request #\([0-9]*\) from .*/\1/p' | sort -nu); do
  pr=$(gh pr view "$number" --json number,title,url,labels,body,baseRefName)
  [ "$(jq -r .baseRefName <<<"$pr")" = dev ] || continue # dev → main carries no change of its own
  kind=$(jq -r '[.labels[].name | select(IN("breaking", "feature", "fix", "chore"))][0] // "chore"' <<<"$pr")
  jq -r '"- \(.title) ([#\(.number)](\(.url)))"' <<<"$pr" >> "$notes/$kind.md"
  # The "Upgrade notes" section of its description, with the headings below it; comments and blank lines left out.
  upgrade=$(jq -r '.body // ""' <<<"$pr" | tr -d '\r' |
    awk '/^```/ {code = !code}
      {level = !code && match($0, /^#+[[:space:]]/) ? RLENGTH : 0}
      level && level <= on {on = 0}
      level && /^#+[[:space:]]+Upgrade notes/ {on = level; next}
      on' |
    sed -e 's/<!--.*-->//' -e '/<!--/,/-->/d' | sed '/^[[:space:]]*$/d')
  if [ -n "$upgrade" ]; then
    { jq -r '"### \(.title) ([#\(.number)](\(.url)))"' <<<"$pr"; echo; echo "$upgrade"; echo; } >> "$notes/upgrade.md"
  fi
done

if [ -z "$last" ]; then echo 3.0.0; exit; fi
IFS=. read -r major minor patch <<<"${last#v}"
if [ -s "$notes/breaking.md" ]; then echo "$((major + 1)).0.0"
elif [ -s "$notes/feature.md" ]; then echo "$major.$((minor + 1)).0"
elif [ -s "$notes/fix.md" ]; then echo "$major.$minor.$((patch + 1))"; fi
