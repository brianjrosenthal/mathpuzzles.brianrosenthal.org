#!/usr/bin/env python3
"""Draft one math puzzle with the Claude CLI (`claude -p`).

Started in the background by PuzzleGenerationManagement (the "Write me a
puzzle" button). It never touches the database: it reads a briefing file
written by PHP and writes a result file that PHP imports as a draft puzzle.

    python3 generate_puzzle.py --brief job.brief.json --out job.result.json \
        [--claude /path/to/claude] [--model NAME] [--timeout SECONDS]

Briefing (JSON):
    site_title, author   whose site the draft is for
    focus                what the puzzle should be about ('' = writer's choice)
    earlier              [{title, topics, difficulty, teaser}], newest first
    recent               the newest few puzzles in full, as Markdown

Result (JSON), always written, even on failure:
    {"ok": true,  "puzzle": {title, teaser, topics, difficulty, question_markdown,
                             hint_markdown, solution_markdown, further_markdown},
                  "checked": bool, "check_notes": str}
    {"ok": false, "error": "a sentence fit to show the child"}

Steps: write a draft, check its shape (retrying once with the problems
listed), then have a second, independent `claude -p` call solve the puzzle
from scratch and compare; if that finds a mistake the draft is revised once.
Claude runs with no tools, so nothing here can read or change files.

Standard library only; runs on Python 3.8+. Anything printed goes to the
job's log file.
"""

import argparse
import json
import os
import re
import subprocess
import sys
import tempfile
import time

HERE = os.path.dirname(os.path.abspath(__file__))

SYSTEM_PROMPT = (
    "You write and check math puzzles for children aged nine to eleven. "
    "Follow the instructions in the message exactly and reply with only what it asks for."
)

TITLE_LIMITS = (5, 80)
TEASER_LIMITS = (40, 200)
PUZZLE_WORDS = (60, 400)
TOTAL_WORDS = (150, 900)
TOPIC_RE = re.compile(r"^[a-z]+(?:[ -][a-z]+)*$")
SECTION_RE = re.compile(r"^##[ \t]+(.+?)[ \t]*#*[ \t]*$", re.M)
WORD_RE = re.compile(r"[^\W_]+(?:['’/-][^\W_]+)*", re.U)


class GenerationError(Exception):
    """A failure with a message fit to show the person who pressed the button."""


def log(message):
    print(time.strftime("%H:%M:%S"), message, flush=True)


def run_claude(claude_bin, model, prompt, timeout):
    """One `claude -p` call: the prompt goes in on stdin, the reply comes back as text."""
    cmd = [
        claude_bin, "-p",
        "--output-format", "text",
        "--tools", "",                 # no tools: Claude can only write text
        "--strict-mcp-config",         # and no MCP servers from the user's settings
        "--no-session-persistence",
        "--system-prompt", SYSTEM_PROMPT,
    ]
    if model:
        cmd += ["--model", model]
    started = time.time()
    try:
        done = subprocess.run(
            cmd, input=prompt, stdout=subprocess.PIPE, stderr=subprocess.PIPE,
            universal_newlines=True, encoding="utf-8", errors="replace",
            timeout=timeout, cwd=tempfile.gettempdir(),
        )
    except FileNotFoundError:
        raise GenerationError("The puzzle writer is not installed on this server (the claude command was not found).")
    except subprocess.TimeoutExpired:
        raise GenerationError("The puzzle writer took too long. Please try again.")
    log("claude exited %d after %.0fs" % (done.returncode, time.time() - started))
    if done.stderr.strip():
        log("claude stderr: " + done.stderr.strip()[:2000])
    if done.returncode != 0 or not done.stdout.strip():
        log("claude stdout: " + done.stdout.strip()[:2000])
        raise GenerationError("The puzzle writer could not be reached. Please try again in a little while.")
    return done.stdout


# ---- reading a draft ------------------------------------------------------

def strip_code_fence(text):
    """Drop a ``` fence wrapped around the whole reply, if there is one."""
    t = text.strip()
    m = re.match(r"^```[\w-]*[ \t]*\n(.*)\n```$", t, re.S)
    return m.group(1).strip() if m else t


def parse_front_matter(block):
    """The few `key: value` lines the format allows. Not a YAML parser."""
    data = {}
    for line in block.splitlines():
        if not line.strip():
            continue
        key, sep, value = line.partition(":")
        if not sep:
            raise ValueError("Front matter line without a colon: " + line.strip())
        data[key.strip().lower()] = value.strip()
    return data


def unquote(value):
    v = value.strip()
    if len(v) >= 2 and v[0] == v[-1] and v[0] in "\"'":
        v = v[1:-1].replace('\\"', '"').replace("''", "'") if v[0] == "'" else v[1:-1].replace('\\"', '"')
    return v.strip()


def parse_draft(text):
    """Split a reply into the puzzle's fields. Raises ValueError when the shape is wrong."""
    t = strip_code_fence(text).replace("\r\n", "\n")
    start = t.find("---")
    if start < 0:
        raise ValueError("Start with front matter between --- lines.")
    m = re.match(r"^---[ \t]*\n(.*?)\n---[ \t]*\n(.*)$", t[start:], re.S)
    if not m:
        raise ValueError("Enclose the front matter between two --- lines, then write the puzzle.")
    front, body = parse_front_matter(m.group(1)), m.group(2)

    topics = front.get("topics", "").strip()
    if topics.startswith("[") and topics.endswith("]"):
        topics = topics[1:-1]
    topics = [unquote(x).lower() for x in topics.split(",") if unquote(x)]

    try:
        difficulty = int(unquote(front.get("difficulty", "")))
    except ValueError:
        difficulty = 0

    headings = [(h.group(1).strip(), h.start(), h.end()) for h in SECTION_RE.finditer(body)]
    names = [h[0].lower() for h in headings]
    if names not in (["hint", "solution"], ["hint", "solution", "go further"]):
        raise ValueError("Use exactly the headings ## Hint, ## Solution and optionally ## Go further, in that order.")
    parts = [body[:headings[0][1]]]
    for i, (_, _, end) in enumerate(headings):
        nxt = headings[i + 1][1] if i + 1 < len(headings) else len(body)
        parts.append(body[end:nxt])
    parts = [p.strip() for p in parts] + [""]

    return {
        "title": unquote(front.get("title", "")),
        "teaser": unquote(front.get("teaser", "")),
        "topics": topics,
        "difficulty": difficulty,
        "question_markdown": parts[0],
        "hint_markdown": parts[1],
        "solution_markdown": parts[2],
        "further_markdown": parts[3],
    }


def word_count(text):
    return len(WORD_RE.findall(text))


def slug(text):
    return re.sub(r"[^a-z0-9]+", "-", text.lower()).strip("-")


def problems_with(puzzle, taken_titles):
    """Everything wrong with a parsed draft, as sentences Claude can act on."""
    out = []
    title, teaser = puzzle["title"], puzzle["teaser"]
    if not TITLE_LIMITS[0] <= len(title) <= TITLE_LIMITS[1]:
        out.append("The title must be %d to %d characters." % TITLE_LIMITS)
    elif not slug(title) or slug(title) in {slug(t) for t in taken_titles}:
        out.append("The title is already used by an earlier puzzle. Choose a different one.")
    if not TEASER_LIMITS[0] <= len(teaser) <= TEASER_LIMITS[1]:
        out.append("The teaser must be %d to %d characters." % TEASER_LIMITS)
    topics = puzzle["topics"]
    if not 1 <= len(topics) <= 3 or any(not TOPIC_RE.match(t) or len(t) > 30 for t in topics):
        out.append("Use one to three short lower-case topics (letters, spaces and hyphens only).")
    if puzzle["difficulty"] not in (1, 2, 3):
        out.append("difficulty must be 1, 2 or 3.")
    for field, name in (("question_markdown", "puzzle"), ("hint_markdown", "hint"), ("solution_markdown", "solution")):
        if not puzzle[field]:
            out.append("The %s is empty." % name)
    whole = "\n".join(puzzle[f] for f in ("question_markdown", "hint_markdown", "solution_markdown", "further_markdown"))
    if re.search(r"^#[ \t]", whole, re.M):
        out.append("Do not use a # title heading.")
    if re.search(r"<[a-zA-Z!/][^>\n]*>", whole) or re.search(r"\]\([^)]*\)|https?://", whole):
        out.append("Use plain Markdown only: no HTML, SVG, images or links.")
    q, total = word_count(puzzle["question_markdown"]), word_count(whole)
    if not PUZZLE_WORDS[0] <= q <= PUZZLE_WORDS[1]:
        out.append("The puzzle is %d words; it must be %d to %d." % ((q,) + PUZZLE_WORDS))
    if not TOTAL_WORDS[0] <= total <= TOTAL_WORDS[1]:
        out.append("The whole draft is %d words; it must be %d to %d." % ((total,) + TOTAL_WORDS))
    return out


def to_markdown(puzzle):
    """A puzzle back in the draft format, to show Claude."""
    lines = [
        "---",
        "title: " + puzzle["title"],
        "teaser: " + puzzle["teaser"],
        "topics: [" + ", ".join(puzzle["topics"]) + "]",
        "difficulty: " + str(puzzle["difficulty"]),
        "---", "",
        puzzle["question_markdown"], "",
        "## Hint", "", puzzle["hint_markdown"], "",
        "## Solution", "", puzzle["solution_markdown"],
    ]
    if puzzle["further_markdown"]:
        lines += ["", "## Go further", "", puzzle["further_markdown"]]
    return "\n".join(lines) + "\n"


# ---- prompts --------------------------------------------------------------

def writing_prompt(brief):
    with open(os.path.join(HERE, "prompt.md"), encoding="utf-8") as f:
        text = f.read().rstrip() + "\n\n## Briefing\n\n"
    text += "Site: %s\n" % brief.get("site_title", "")
    if brief.get("author"):
        text += "Written by: %s\n" % brief["author"]
    focus = " ".join(str(brief.get("focus", "")).split())
    if focus:
        # json.dumps keeps whatever the child typed inside one quoted string.
        text += "Subject asked for (the child's words): %s\n" % json.dumps(focus, ensure_ascii=False)
    else:
        text += "No subject was asked for: choose one yourself.\n"
    earlier = brief.get("earlier") or []
    if earlier:
        text += "\nEarlier puzzles on this site, newest first, as [title, topics, difficulty, teaser]:\n"
        for p in earlier:
            text += json.dumps([p.get("title"), p.get("topics"), p.get("difficulty"), p.get("teaser")], ensure_ascii=False) + "\n"
    else:
        text += "\nThis is the first puzzle on the site.\n"
    for md in brief.get("recent") or []:
        text += "\nA recent puzzle from this site, in full:\n\n" + md.rstrip() + "\n"
    text += "\nNow write the new draft."
    return text


def revision_prompt(base_prompt, draft_text, issues, reviewer=False):
    why = ("A second reader solved your draft from scratch and found this:" if reviewer
           else "The draft does not fit the format:")
    return (base_prompt + "\n\n---\n\nYou already wrote this draft:\n\n" + draft_text.strip()
            + "\n\n" + why + "\n" + "\n".join("- " + i for i in issues)
            + "\n\nWrite the whole draft again with every problem fixed. If the puzzle itself is "
              "broken, replace it with a different one you are sure of. Reply with the draft only.")


def checking_prompt(puzzle):
    return (
        "A child is about to publish this math puzzle for nine- to eleven-year-olds. Check it before it goes out.\n\n"
        "First solve the puzzle yourself from its text alone, carefully, as if you had not seen the solution; "
        "list cases where that is the sure way. Then compare with the solution given.\n\n"
        "Report a problem only if you are confident of one of these: the stated answer is wrong; there is more "
        "than one answer and the puzzle asks for a single one; the puzzle cannot be solved from what it says; "
        "a step or number in the solution's explanation is wrong; the hint gives the answer away. "
        "Matters of style are not problems.\n\n"
        "Work it out first, then end your reply with one line of JSON and nothing after it:\n"
        '{"verdict": "ok"} or {"verdict": "problem", "problems": ["...", "..."]}\n\n'
        "The puzzle:\n\n" + to_markdown(puzzle)
    )


def read_verdict(reply):
    """(ok, problems) from the checker's reply; (None, []) when it cannot be read."""
    for m in reversed(list(re.finditer(r"\{[^{}]*\"verdict\"[^{}]*\}", reply, re.S))):
        try:
            data = json.loads(m.group(0))
        except ValueError:
            continue
        if data.get("verdict") == "ok":
            return True, []
        if data.get("verdict") == "problem":
            found = [str(p) for p in (data.get("problems") or []) if str(p).strip()]
            return False, found or ["The checker found a mistake but did not say what."]
    return None, []


# ---- the job --------------------------------------------------------------

def generate(brief, ask):
    """Write, shape-check, solve-check. `ask(prompt)` makes one Claude call."""
    taken = [p.get("title", "") for p in brief.get("earlier") or []]
    base = writing_prompt(brief)

    def draft(prompt):
        """A draft that fits the format, allowing one retry. Returns (puzzle, raw text)."""
        raw = ask(prompt)
        for attempt in (1, 2):
            try:
                puzzle = parse_draft(raw)
                issues = problems_with(puzzle, taken)
            except ValueError as e:
                puzzle, issues = None, [str(e)]
            if not issues:
                return puzzle, raw
            log("draft problems: " + "; ".join(issues))
            if attempt == 1:
                raw = ask(revision_prompt(base, raw, issues))
        raise GenerationError("The puzzle writer's draft did not come out right. Please try again.")

    puzzle, raw = draft(base)
    log("draft: " + puzzle["title"])

    try:
        ok, found = read_verdict(ask(checking_prompt(puzzle)))
    except GenerationError:
        ok, found = None, []
    if ok is None:
        log("check: no verdict")
        return puzzle, False, ""
    if ok:
        log("check: ok")
        return puzzle, True, ""

    log("check found: " + "; ".join(found))
    puzzle, _ = draft(revision_prompt(base, raw, found, reviewer=True))
    log("revised: " + puzzle["title"])
    # The revision has not been solved a second time: say so to the child.
    return puzzle, False, "A first version had a mistake and was rewritten. Solve this one yourself to make sure it works."


def write_result(path, result):
    """Atomically, so PHP never reads half a file."""
    tmp = path + ".tmp"
    with open(tmp, "w", encoding="utf-8") as f:
        json.dump(result, f, ensure_ascii=False)
    os.replace(tmp, path)


def main():
    ap = argparse.ArgumentParser(description="Draft one math puzzle with the Claude CLI.")
    ap.add_argument("--brief", required=True)
    ap.add_argument("--out", required=True)
    ap.add_argument("--claude", default="claude")
    ap.add_argument("--model", default="")
    ap.add_argument("--timeout", type=int, default=240, help="seconds allowed for each claude call")
    args = ap.parse_args()

    try:
        with open(args.brief, encoding="utf-8") as f:
            brief = json.load(f)
        puzzle, checked, notes = generate(
            brief, lambda prompt: run_claude(args.claude, args.model, prompt, args.timeout))
        result = {"ok": True, "puzzle": puzzle, "checked": checked, "check_notes": notes}
    except GenerationError as e:
        log("failed: %s" % e)
        result = {"ok": False, "error": str(e)}
    except Exception as e:  # a bug or a bad briefing: still tell PHP the job is over
        log("crashed: %r" % (e,))
        result = {"ok": False, "error": "Something went wrong while writing the puzzle. Please try again."}
    write_result(args.out, result)
    return 0 if result["ok"] else 1


if __name__ == "__main__":
    sys.exit(main())
