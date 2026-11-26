# Math Puzzles
Brian Rosenthal’s static Astro site for fourth and fifth graders.

## Make a puzzle
On a new machine install Node 24 with npm, Git, the GitHub CLI, Python 3 and the Codex CLI. Sign in with `gh auth login` and `codex login`. Configure Git for SSH pushes to GitHub, clone this repository, enter it, and run `npm ci`.

Run `./post.sh` or `./post.sh "magic squares"` on main. Set PUZZLE_MODEL to choose a model. The script pulls, runs a noninteractive writer rooted in .run, checks the Markdown, builds, commits the post, pushes, and watches its Pages run. Use `./post.sh --draft-only` for a trial. To publish a reviewed draft run `node scripts/pipeline.mjs publish --model NAME`. Move an existing draft aside before starting a new one.

## Review
Appendix A lives in scripts/prompt.md. The brief includes all prior titles, topics, teasers, difficulty and requests, plus the newest three posts in full. The writer must run a solver in .run, verify uniqueness and every numerical claim, and check the follow-up. Inspect the solver there. Structural checks alone cannot establish a puzzle’s mathematics.

Run `npm test` for validation tests or `node scripts/pipeline.mjs check` on the draft. The checks cover front matter, title and teaser length, topic count, difficulty, distinct titles, section order, word counts, external links and unsafe markup. The model and requested subject stay in source metadata.

## Develop and deploy
Use `npm run dev:sample` for the two sample puzzles, `npm run dev` for published posts, and `npm run build` for a production build. Puzzle files live in src/content/puzzles. GitHub Actions builds every main push with Node 24 and deploys dist as a Pages artifact. The workflow reads the Pages origin and base path at build time.

In repository Settings → Pages, enter mathpuzzles.brianrosenthal.org as the custom domain after adding the mathpuzzles CNAME pointing to brianjrosenthal.github.io. Rerun Deploy Pages from Actions after saving the domain. Enable Enforce HTTPS once the certificate is ready.

If a push fails after a successful local commit, resolve the Git error and push that commit. Check its Actions run before clearing the retained draft. A deployment failure can be inspected and retried from Actions.
