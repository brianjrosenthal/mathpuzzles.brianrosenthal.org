#!/usr/bin/env python3
"""Write one math puzzle with Claude.

Started in the background by PuzzleGenerationManagement (the "Write me a
puzzle" button). It never touches the database: it reads a briefing file
written by PHP and writes a result file that PHP publishes on the child's site.

    python3 generate_puzzle.py --brief job.brief.json --out job.result.json \
        [--model NAME] [--claude /path/to/claude] [--timeout SECONDS]

Claude is reached in one of two ways:

  - the Claude API, when ANTHROPIC_API_KEY is in the environment. This is what
    the server uses: nothing to install, just the key. Plain HTTPS with the
    standard library on purpose, not the `anthropic` package, so the script
    runs on shared hosting where installing packages is the obstacle.
  - the Claude CLI (`claude -p`, all tools off), when there is no key and
    --claude names the command. Handy on a laptop that is already logged in.

Briefing (JSON):
    site_title, author   whose site the puzzle is for
    grade                their grade: 0 = kindergarten, 1-8 (default 4). Decides
                         which grade-*.md is given to Claude with prompt.md
    level                'easy' | 'medium' | 'hard' (prompt.md says what each means)
    topic, topic_tag     the topic to write about and the label to file it under
    focus                a wish in the child's own words ('' = none)
    like                 a puzzle (title and question, as Markdown) to write
                         another of the same kind as; absent = none
    earlier              [{title, topics, difficulty, teaser}], newest first
    recent               the newest few puzzles in full, as Markdown

Result (JSON), always written, even on failure:
    {"ok": true,  "puzzle": {title, teaser, topics, difficulty, answer, question_markdown,
                             hint_markdown, solution_markdown, further_markdown},
                  "checked": bool}
                  solution_markdown is always '': see below.
    {"ok": false, "error": "a sentence fit to show the child"}

Steps: write a draft, check its shape (retrying once with the problems
listed), then have a second, independent call solve the puzzle from scratch
and compare with the draft's solution; if that finds a mistake the draft is
revised once and checked again, and a revision that still fails ends the job:
the puzzle is published without anyone reading it first, so a doubtful one
is not handed over. The solution exists only for that check. It is dropped
from the result: the site shows the puzzle alone (there are no hints), readers
type their answer, and the site checks it against `answer`. Claude is given no tools either way, so nothing here can read or
change files.

Standard library only; runs on Python 3.8+. Anything printed goes to the
job's log file. The API key is never printed.
"""

import argparse
import json
import os
import re
import subprocess
import sys
import tempfile
import time
import urllib.error
import urllib.request

HERE = os.path.dirname(os.path.abspath(__file__))

SYSTEM_PROMPT = (
    "You write and check math puzzles for schoolchildren. "
    "Follow the instructions in the message exactly and reply with only what it asks for."
)

# ---- Claude API settings ----
API_URL = os.environ.get("ANTHROPIC_BASE_URL", "https://api.anthropic.com").rstrip("/") + "/v1/messages"
API_VERSION = "2026-10-21"
DEFAULT_API_MODEL = "claude-opus-5-5"
# Thinking depth for each level. A wrong answer in a published puzzle is the
# failure that matters, and it is the hard puzzles that are easy to get wrong;
# a one-step problem does not need (or deserve the cost of) deep thought.
API_EFFORT = {"easy": "low", "medium": "medium", "hard": "high"}
LEVELS = {"easy": 1, "medium": 2, "hard": 3}
DEFAULT_LEVEL = "medium"
# Room for the thinking as well as the draft; a draft itself is ~1,500 tokens.
API_MAX_TOKENS = 16000
# Models that take the server-side refusal fallback: if a safety classifier
# declines a request by mistake, the API re-runs it on another model.
FALLBACK_BETA = "server-side-fallback-2026-07-01"
FALLBACK_MODELS = {"claude-fable-5-2", "claude-fable-5-1", "claude-opus-5-5", "claude-opus-5", "claude-sonnet-5-5"}
API_ATTEMPTS = 3

TITLE_LIMITS = (5, 80)
TEASER_LIMITS = (40, 200)
ANSWER_LIMIT = 40
# Words in the problem itself, by level; and in the whole reply. Beginning
# readers (grade 2 and below) get far fewer.
PUZZLE_WORDS = {"easy": (12, 120), "medium": (25, 250), "hard": (60, 400)}
PUZZLE_WORDS_YOUNG = {"easy": (5, 60), "medium": (8, 90), "hard": (12, 130)}
YOUNG_UP_TO_GRADE = 2
TOTAL_WORDS = (10, 900)
DEFAULT_GRADE = 4
GRADE_NAMES = {0: "kindergarten", 1: "1st grade", 2: "2nd grade", 3: "3rd grade", 4: "4th grade",
               5: "5th grade", 6: "6th grade", 7: "7th grade", 8: "8th grade"}
# Which grade-*.md goes with prompt.md; the grades not named here share grade-other.md.
GRADE_FILES = {1: "grade-1.md", 4: "grade-4-5.md", 5: "grade-4-5.md"}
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


def run_api(api_key, model, prompt, timeout, effort):
    """One Messages API call: the prompt goes in as the user message, the reply's text comes back."""
    model = model or DEFAULT_API_MODEL
    body = {
        "model": model,
        "max_tokens": API_MAX_TOKENS,
        "system": SYSTEM_PROMPT,
        "output_config": {"effort": effort},
        "messages": [{"role": "user", "content": prompt}],
    }
    headers = {
        "Content-Type": "application/json",
        "x-api-key": api_key,
        "anthropic-version": API_VERSION,
    }
    if model in FALLBACK_MODELS:
        body["fallbacks"] = "default"
        headers["anthropic-beta"] = FALLBACK_BETA
    data = json.dumps(body).encode("utf-8")

    for attempt in range(1, API_ATTEMPTS + 1):
        started = time.time()
        retry_after = 0.0
        try:
            request = urllib.request.Request(API_URL, data=data, headers=headers, method="POST")
            with urllib.request.urlopen(request, timeout=timeout) as response:
                message = json.loads(response.read().decode("utf-8"))
            break
        except urllib.error.HTTPError as e:
            detail = e.read().decode("utf-8", "replace")[:1000]
            log("API returned %d after %.0fs: %s" % (e.code, time.time() - started, detail))
            if e.code in (401, 403):
                raise GenerationError("The puzzle writer's API key was not accepted. Please tell an admin.")
            # Rate limits and server trouble pass; anything else (a bad request) will not.
            if e.code not in (408, 409, 429) and e.code < 500:
                raise GenerationError("The puzzle writer could not be reached. Please tell an admin.")
            try:
                retry_after = float(e.headers.get("retry-after") or 0)
            except ValueError:
                retry_after = 0.0
        except (urllib.error.URLError, OSError, ValueError) as e:  # no connection, timeout, bad JSON
            log("API call failed after %.0fs: %r" % (time.time() - started, e))
        if attempt == API_ATTEMPTS:
            raise GenerationError("The puzzle writer could not be reached. Please try again in a little while.")
        time.sleep(min(60.0, max(retry_after, 3.0 * attempt)))

    usage = message.get("usage") or {}
    log("API %s: stop_reason=%s, %s in / %s out tokens, %.0fs" % (
        message.get("model"), message.get("stop_reason"),
        usage.get("input_tokens"), usage.get("output_tokens"), time.time() - started))
    # Check the stop reason before trusting the content.
    if message.get("stop_reason") == "refusal":
        log("refused: %r" % (message.get("stop_details"),))
        raise GenerationError("The puzzle writer would not write about that. Try asking for something else.")
    if message.get("stop_reason") == "max_tokens":
        raise GenerationError("The puzzle writer ran out of room before finishing. Please try again.")
    text = "".join(b.get("text", "") for b in message.get("content") or [] if b.get("type") == "text")
    if not text.strip():
        raise GenerationError("The puzzle writer sent back nothing. Please try again.")
    return text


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
    if names not in (["solution"], ["solution", "go further"]):
        raise ValueError("Use exactly the headings ## Solution and optionally ## Go further, in that order. There is no ## Hint.")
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
        "answer": unquote(front.get("answer", "")),
        "question_markdown": parts[0],
        "hint_markdown": "",          # puzzles have no hints; the field stays for the site's table
        "solution_markdown": parts[1],
        "further_markdown": parts[2],
    }


def word_count(text):
    return len(WORD_RE.findall(text))


def slug(text):
    return re.sub(r"[^a-z0-9]+", "-", text.lower()).strip("-")


def problems_with(puzzle, taken_titles, level=DEFAULT_LEVEL, topic_tag="", grade=DEFAULT_GRADE):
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
    if puzzle["difficulty"] != LEVELS[level]:
        out.append("difficulty must be %d, because the briefing asks for the %s level." % (LEVELS[level], level))
    if topic_tag and (not topics or topics[0] != topic_tag):
        out.append("topics must start with %s, the tag given in the briefing." % topic_tag)
    answer = puzzle["answer"]
    if not answer:
        out.append("Give the answer on an answer: line in the front matter.")
    elif len(answer) > ANSWER_LIMIT or not re.search(r"[^\W_]", answer, re.U):
        out.append("The answer: line must be the bare answer, %d characters at most: a number, a few numbers, or one word." % ANSWER_LIMIT)
    for field, name in (("question_markdown", "puzzle"), ("solution_markdown", "solution")):
        if not puzzle[field]:
            out.append("The %s is empty." % name)
    whole = "\n".join(puzzle[f] for f in ("question_markdown", "solution_markdown", "further_markdown"))
    if re.search(r"^#[ \t]", whole, re.M):
        out.append("Do not use a # title heading.")
    if re.search(r"<[a-zA-Z!/][^>\n]*>", whole) or re.search(r"\]\([^)]*\)|https?://", whole):
        out.append("Use plain Markdown only: no HTML, SVG, images or links.")
    q, total = word_count(puzzle["question_markdown"]), word_count(whole)
    low, high = (PUZZLE_WORDS_YOUNG if grade <= YOUNG_UP_TO_GRADE else PUZZLE_WORDS)[level]
    if not low <= q <= high:
        out.append("The problem is %d words; at the %s level it must be %d to %d." % (q, level, low, high))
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
        "answer: " + puzzle["answer"],
        "---", "",
        puzzle["question_markdown"], "",
        "## Solution", "", puzzle["solution_markdown"],
    ]
    if puzzle["further_markdown"]:
        lines += ["", "## Go further", "", puzzle["further_markdown"]]
    return "\n".join(lines) + "\n"


# ---- prompts --------------------------------------------------------------

def level_of(brief):
    level = str(brief.get("level", "")).lower()
    return level if level in LEVELS else DEFAULT_LEVEL


def grade_of(brief):
    try:
        grade = int(brief.get("grade", DEFAULT_GRADE))
    except (TypeError, ValueError):
        grade = DEFAULT_GRADE
    return grade if grade in GRADE_NAMES else DEFAULT_GRADE


def writing_prompt(brief):
    grade = grade_of(brief)
    with open(os.path.join(HERE, "prompt.md"), encoding="utf-8") as f:
        text = f.read()
    with open(os.path.join(HERE, GRADE_FILES.get(grade, "grade-other.md")), encoding="utf-8") as f:
        text = text.replace("{{GRADE}}", f.read().strip())
    text = text.rstrip() + "\n\n## Briefing\n\n"
    text += "Site: %s\n" % brief.get("site_title", "")
    if brief.get("author"):
        text += "Written by: %s\n" % brief["author"]
    text += "Grade: %s\n" % GRADE_NAMES[grade]
    text += "Level: %s\n" % level_of(brief)
    if brief.get("topic"):
        text += "Topic: %s\n" % brief["topic"]
        text += "Topic tag (first entry of topics): %s\n" % brief.get("topic_tag", "")
    else:
        text += "Topic: yours to choose for this grade; pick something the earlier puzzles have not done lately.\n"
    focus = " ".join(str(brief.get("focus", "")).split())
    if focus:
        # json.dumps keeps whatever the child typed inside one quoted string.
        text += "The child's wish (their words): %s\n" % json.dumps(focus, ensure_ascii=False)
    like = str(brief.get("like") or "").strip()
    if like:
        text += ("\nThe child asked for another puzzle like this one. Write a very similar puzzle: keep its structure "
                 "exactly (the same kind of question, the same steps to solve it, about the same length and wording) "
                 "and change the numbers, so that it is a fresh problem with a different answer. Change the names and "
                 "the things in the story too, but keep the same sort of setting. Give it a new title. This takes "
                 "the place of the usual rule about not repeating an earlier puzzle: here, staying close is the "
                 "point. Work the new answer out from the new numbers; do not carry anything over.\n\n"
                 "The puzzle to stay close to:\n\n" + like + "\n")
    earlier = brief.get("earlier") or []
    if earlier:
        text += "\nEarlier puzzles on this site, newest first, as [title, topics, difficulty, teaser]:\n"
        for p in earlier:
            text += json.dumps([p.get("title"), p.get("topics"), p.get("difficulty"), p.get("teaser")], ensure_ascii=False) + "\n"
    else:
        text += "\nThis is the first puzzle on the site.\n"
    for md in brief.get("recent") or []:
        text += "\nA recent puzzle from this site, in full:\n\n" + md.rstrip() + "\n"
    text += "\nNow write the new puzzle."
    return text


def revision_prompt(base_prompt, draft_text, issues, reviewer=False):
    why = ("A second reader solved your draft from scratch and found this:" if reviewer
           else "The draft does not fit the format:")
    return (base_prompt + "\n\n---\n\nYou already wrote this draft:\n\n" + draft_text.strip()
            + "\n\n" + why + "\n" + "\n".join("- " + i for i in issues)
            + "\n\nWrite the whole draft again with every problem fixed. If the puzzle itself is "
              "broken, replace it with a different one you are sure of. Reply with the draft only.")


def checking_prompt(puzzle, grade=DEFAULT_GRADE):
    return (
        "This math puzzle for a child in " + GRADE_NAMES.get(grade, GRADE_NAMES[DEFAULT_GRADE])
        + " is about to be published, without its solution: "
        "readers will see only the puzzle, with no hint, type their answer, and have it checked by a program "
        "against the answer: line (it compares the numbers and ignores words around them). "
        "Check the puzzle before it goes out.\n\n"
        "First solve the puzzle yourself from its text alone, carefully, as if you had not seen the solution; "
        "list cases where that is the sure way. Then compare with the solution given.\n\n"
        "Report a problem only if you are confident of one of these: the stated answer is wrong; there is more "
        "than one answer and the puzzle asks for a single one; the puzzle cannot be solved from what it says; "
        "a step or number in the solution's explanation is wrong; a picture made of emoji shows a "
        "different number of things from the one the text or the solution uses; "
        "the answer: line is not the answer the puzzle asks for, or a reader with the right answer could "
        "reasonably type something that does not contain exactly those numbers (or that word). "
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
                issues = problems_with(puzzle, taken, level_of(brief), str(brief.get("topic_tag", "")), grade_of(brief))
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

    def check(candidate):
        """(ok, problems) from an independent solve; ok is None when no verdict came back."""
        try:
            return read_verdict(ask(checking_prompt(candidate, grade_of(brief))))
        except GenerationError:
            return None, []

    ok, found = check(puzzle)
    if ok is False:
        log("check found: " + "; ".join(found))
        puzzle, _ = draft(revision_prompt(base, raw, found, reviewer=True))
        log("revised: " + puzzle["title"])
        ok, found = check(puzzle)
        if ok is False:
            log("check of the revision found: " + "; ".join(found))
            raise GenerationError("The puzzle writer could not make a puzzle it was sure of this time. Please try again.")
    log("check: " + ("ok" if ok else "no verdict"))

    # The solution was only there to be checked against.
    puzzle["solution_markdown"] = ""
    return puzzle, bool(ok)


def write_result(path, result):
    """Atomically, so PHP never reads half a file."""
    tmp = path + ".tmp"
    with open(tmp, "w", encoding="utf-8") as f:
        json.dump(result, f, ensure_ascii=False)
    os.replace(tmp, path)


def main():
    ap = argparse.ArgumentParser(description="Write one math puzzle with Claude.")
    ap.add_argument("--brief", required=True)
    ap.add_argument("--out", required=True)
    ap.add_argument("--claude", default="", help="the claude command, used when ANTHROPIC_API_KEY is not set")
    ap.add_argument("--model", default="")
    ap.add_argument("--timeout", type=int, default=240, help="seconds allowed for each call to Claude")
    args = ap.parse_args()

    # Tell PHP which process this is, so it can see at once if the job dies
    # (PuzzleGenerationManagement::refresh) instead of waiting for it forever.
    pid_path = args.out[:-len(".result.json")] + ".pid" if args.out.endswith(".result.json") else args.out + ".pid"
    try:
        with open(pid_path, "w") as f:
            f.write(str(os.getpid()))
    except OSError:
        pass
    log("started, process %d" % os.getpid())

    api_key = os.environ.get("ANTHROPIC_API_KEY", "").strip()
    effort = {"now": API_EFFORT[DEFAULT_LEVEL]}    # set from the briefing's level once it is read
    if api_key:
        log("using the Claude API (%s)" % (args.model or DEFAULT_API_MODEL))
        ask = lambda prompt: run_api(api_key, args.model, prompt, args.timeout, effort["now"])
    else:
        log("using the Claude CLI (%s)" % (args.claude or "claude"))
        ask = lambda prompt: run_claude(args.claude or "claude", args.model, prompt, args.timeout)

    try:
        with open(args.brief, encoding="utf-8") as f:
            brief = json.load(f)
        effort["now"] = API_EFFORT[level_of(brief)]
        log("%s, level %s, topic %s" % (GRADE_NAMES[grade_of(brief)], level_of(brief), brief.get("topic") or "(writer's choice)"))
        puzzle, checked = generate(brief, ask)
        result = {"ok": True, "puzzle": puzzle, "checked": checked}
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
