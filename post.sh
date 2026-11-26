#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")"
root=$(pwd -P)
if (( $# > 1 )) || [[ ${1-} == --draft-only ]]; then
  echo 'Usage: ./post.sh ["subject"]. Every successful run publishes a puzzle.' >&2
  exit 1
fi
mkdir .post-lock || { echo 'Another post is running. Check .post-lock before retrying.' >&2; exit 1; }
trap 'rmdir .post-lock' EXIT
git pull --rebase
mkdir -p .run
if [[ -e .run/post.md ]]; then echo 'A draft already exists in .run/post.md. Review or move it before starting another.' >&2; exit 1; fi
request="Use the post-mathpuzzles skill at $root/.agents/skills/post-mathpuzzles/SKILL.md. The repository root for brief and check is $root. Your writable working directory is its .run folder. Read the skill now and follow it."
if (( $# )); then request="$request The requested subject, copied exactly, follows on the next line:
$1"; fi
args=(--sandbox workspace-write --cd "$root/.run" --ephemeral --ignore-user-config)
if [[ -n ${PUZZLE_MODEL:-} ]]; then args+=(--model "$PUZZLE_MODEL"); fi
codex -a never exec "${args[@]}" "$request" 2> .run/writer.log || { tail -20 .run/writer.log >&2; exit 1; }
[[ -s .run/post.md ]] || { echo 'Writer finished without .run/post.md.' >&2; exit 1; }
node scripts/pipeline.mjs check || { echo 'Draft failed the checks. See problems above.' >&2; exit 2; }
model=${PUZZLE_MODEL:-$(sed -n 's/^model: //p' .run/writer.log | head -1)}
node scripts/pipeline.mjs publish --model "${model:-codex}"
