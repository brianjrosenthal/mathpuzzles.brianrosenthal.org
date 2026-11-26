---
name: post-mathpuzzles
description: Invent a math puzzle for fourth and fifth graders and write it as a checked draft post for mathpuzzles.brianrosenthal.org. Use only when asked for by name.
---

Write a puzzle for mathpuzzles.brianrosenthal.org, now, and leave it as a draft that passes the checks. The script that started you publishes it.

## The subject

If the request names a subject, make the puzzle fit it, and copy the subject word for word into `requested_focus`. If it overlaps an earlier puzzle, make this one differ in its idea, not just its story, and say what you did.

If the request names no subject, choose the kind of puzzle as the brief describes.

All commands run from the repository root.

## 1. Get the briefing

```
node scripts/pipeline.mjs brief
```

It prints your brief: who the site is for, what counts as a puzzle, how to write a post, how to check it, today's date, the earlier puzzles (so this one differs from them), and the file format. Read all of it and follow it.

## 2. Invent, verify and write

Invent the puzzle. Before writing it up, solve it with code as the brief requires: put the program in `.run/`, run it, and confirm the answer and how many answers there are. Change the puzzle if it does not have exactly the answers you intend.

Print a short note on the kind of puzzle you chose and what the program found.

Save the post to the file the brief names (`.run/post.md`).

## 3. Check

```
node scripts/pipeline.mjs check
```

If it prints "Problems:", fix exactly those points in the file and run it again. Give up after three failed attempts, delete the draft file, and say what was still wrong.

## 4. Report

Say, briefly: the title, the kind of puzzle and its difficulty, the answer and how you verified it, and anything the owner should know (for example, how you made it differ from an earlier puzzle).

## Limits

Change only files in `.run/`. Do not edit published puzzles, the prompt or the code, and do not run git or the publish command.
