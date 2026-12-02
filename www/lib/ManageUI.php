<?php
declare(strict_types=1);

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../partials.php';
require_once __DIR__ . '/UserManagement.php';
require_once __DIR__ . '/SiteManagement.php';
require_once __DIR__ . '/SiteResolver.php';
require_once __DIR__ . '/PuzzleManagement.php';
require_once __DIR__ . '/PuzzleGenerationManagement.php';
require_once __DIR__ . '/Avatars.php';

/**
 * Helpers shared by the /manage/ authoring pages: whose content is being
 * edited, form round-tripping, and the reusable fragments (Markdown editor,
 * the puzzle form fields, the dashboard's puzzle list).
 */
final class ManageUI {

    /**
     * The user whose content this page manages. Admins may pass ?user_id= to
     * work on someone else's site; everyone else always gets themselves.
     * Exits with 403/404 when the request is not allowed.
     */
    public static function targetUser(?string $requestedUserId): array {
        $me = current_user();
        $requested = (int)($requestedUserId ?? 0);
        if ($requested <= 0 || $requested === (int)$me['id']) {
            return $me;
        }
        if (empty($me['is_admin'])) {
            http_response_code(403);
            die('You can only manage your own puzzles.');
        }
        $user = UserManagement::findById($requested);
        if (!$user) {
            http_response_code(404);
            die('User not found.');
        }
        return $user;
    }

    /** "?user_id=N" when managing someone other than the current user, else ''. */
    public static function userParam(int $userId): string {
        $me = current_user();
        return ((int)$me['id'] === $userId) ? '' : '?user_id=' . $userId;
    }

    public static function dashboardUrl(int $userId): string {
        $p = self::userParam($userId);
        return '/manage/' . $p;
    }

    /** Admin-only dropdown to jump between users' sites. */
    public static function siteSwitcherHtml(int $currentUserId): string {
        $me = current_user();
        if (empty($me['is_admin'])) {
            return '';
        }
        $users = UserManagement::listUsers();
        $html = '<form method="get" action="/manage/" class="site-switcher" data-auto-submit>'
              . '<label class="inline"><span class="small">Managing:</span> <select name="user_id">';
        foreach ($users as $u) {
            $name = trim((string)$u['first_name'] . ' ' . (string)$u['last_name']);
            $html .= '<option value="' . (int)$u['id'] . '"' . ((int)$u['id'] === $currentUserId ? ' selected' : '') . '>'
                   . h($name) . '</option>';
        }
        $html .= '</select></label></form>';
        return $html;
    }

    // ---- form round-tripping ---------------------------------------------

    /**
     * Keep a failed form's data (which may include long Markdown) in the
     * session for the redirect back, instead of the query string.
     */
    public static function stashForm(string $key, array $data, string $error): void {
        $_SESSION['form_' . $key] = ['data' => $data, 'err' => $error];
    }

    /** @return array{data:array,err:?string} */
    public static function takeForm(string $key): array {
        $stash = $_SESSION['form_' . $key] ?? null;
        unset($_SESSION['form_' . $key]);
        if (!is_array($stash)) {
            return ['data' => [], 'err' => null];
        }
        return ['data' => (array)($stash['data'] ?? []), 'err' => (string)($stash['err'] ?? '') ?: null];
    }

    /** The validated in-context return URL from ?next= / POST next, or $default. */
    public static function nextOr(string $default): string {
        $next = validate_relative_next_path($_POST['next'] ?? $_GET['next'] ?? '');
        return $next !== '' ? $next : $default;
    }

    public static function nextInputHtml(): string {
        $next = validate_relative_next_path($_GET['next'] ?? '');
        return $next !== '' ? '<input type="hidden" name="next" value="' . h($next) . '">' : '';
    }

    /** "&next=..." to forward the current next= to another page's link. */
    public static function nextParam(): string {
        $next = validate_relative_next_path($_GET['next'] ?? '');
        return $next !== '' ? '&next=' . urlencode($next) : '';
    }

    /** $url with query parameters appended (after any it already has) and an optional #fragment. */
    public static function urlWith(string $url, array $params, string $fragment = ''): string {
        $query = http_build_query($params);
        if ($query !== '') {
            $url .= (strpos($url, '?') === false ? '?' : '&') . $query;
        }
        return $fragment !== '' ? $url . '#' . $fragment : $url;
    }

    // ---- fragments --------------------------------------------------------

    public static function markdownFieldHtml(string $name, string $label, string $value, string $hint = '', ?string $id = null, int $rows = 10): string {
        // $id must be unique per page; pass one when several fields share $name.
        $id = 'md_' . preg_replace('/[^a-z0-9_]/i', '_', $id ?? $name);
        return '<div class="md-field"><label for="' . h($id) . '">' . h($label)
             . ($hint !== '' ? ' <span class="hint">' . h($hint) . '</span>' : '') . '</label>'
             . '<textarea class="markdown" id="' . h($id) . '" name="' . h($name) . '" rows="' . $rows . '" data-markdown-field>' . h($value) . '</textarea>'
             . '<div class="md-toolbar"><button type="button" class="button small" data-md-preview-for="' . h($id) . '">Preview</button>'
             . '<span class="small">Markdown: **bold**, *italics*, # headings, - lists, [links](https://…)</span></div>'
             . '<div class="md-preview prose" id="' . h($id) . '_preview" aria-live="polite"></div></div>';
    }

    /**
     * The fields of a puzzle, shared by the "new puzzle" form and the editor.
     * $form holds the puzzle's columns (or what the writer typed, after a
     * failed save).
     */
    public static function puzzleFieldsHtml(array $form): string {
        $difficulty = (int)($form['difficulty'] ?? PuzzleManagement::DEFAULT_DIFFICULTY);
        $html = '<label>Title'
              . '<input type="text" name="title" value="' . h((string)($form['title'] ?? '')) . '" required maxlength="150" placeholder="e.g. The Ribbon Loop">'
              . '</label>';
        $html .= self::markdownFieldHtml('question_markdown', 'The puzzle', (string)($form['question_markdown'] ?? ''),
            'tell the story, then end with the question to figure out');
        $html .= '<label>The answer <span class="hint">so readers can type theirs and have it checked. Just the answer: 8, or 3/4, or 9, 7, 3. Any way of writing the same number counts (8 penguins, eight, 6/8 for 3/4). Left blank, the puzzle has no answer box.</span>'
               . '<input type="text" name="answer" value="' . h((string)($form['answer'] ?? '')) . '" maxlength="255" autocomplete="off" placeholder="e.g. 8">'
               . '</label>';
        $html .= self::markdownFieldHtml('hint_markdown', 'Hint', (string)($form['hint_markdown'] ?? ''),
            'a nudge for someone who is stuck; hidden until they open it', null, 4);
        $html .= self::markdownFieldHtml('solution_markdown', 'Solution', (string)($form['solution_markdown'] ?? ''),
            'the answer and why it is right; hidden until they open it', null, 8);
        $html .= self::markdownFieldHtml('further_markdown', 'Go further', (string)($form['further_markdown'] ?? ''),
            'optional: a harder follow-up question for someone who wants more', null, 4);

        $html .= '<div class="grid form-grid">';
        $html .= '<label>Topics <span class="hint">up to ' . PuzzleManagement::MAX_TOPICS . ', separated by commas</span>'
               . '<input type="text" name="topics" value="' . h(str_replace(',', ', ', (string)($form['topics'] ?? ''))) . '" maxlength="255" placeholder="e.g. patterns, strategy">'
               . '</label>';
        $html .= '<label>How hard is it?<select name="difficulty">';
        foreach (PuzzleManagement::DIFFICULTY_LABELS as $stars => $label) {
            $html .= '<option value="' . $stars . '"' . ($stars === $difficulty ? ' selected' : '') . '>'
                   . str_repeat('★', $stars) . ' ' . h($label) . '</option>';
        }
        $html .= '</select></label>';
        $html .= '</div>';
        $html .= '<label>Teaser <span class="hint">optional: one or two sentences shown in lists; left blank, the start of the puzzle is used</span>'
               . '<input type="text" name="teaser" value="' . h((string)($form['teaser'] ?? '')) . '" maxlength="255">'
               . '</label>';
        return $html;
    }

    /**
     * The "Write me a puzzle" card: asks Claude for a puzzle and publishes it
     * (see PuzzleGenerationManagement). '' when the server is not set up for it.
     */
    public static function generateFormHtml(int $userId): string {
        if (!PuzzleGenerationManagement::isEnabled()) {
            return '';
        }
        $html = '<div class="card generate-card" id="write-me-a-puzzle"><h3>Write me a puzzle</h3>'
              . '<p class="small">A new puzzle is written, checked and published on your site, with a hint and an answer box. You can edit it or take it down afterwards.</p>'
              . '<form method="post" action="/manage/puzzle_generate_eval.php" class="generate-form stack">'
              . '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '">'
              . '<input type="hidden" name="user_id" value="' . $userId . '">';

        $hints = ['easy' => 'one step', 'medium' => 'two or more steps', 'hard' => 'a real puzzle'];
        $html .= '<fieldset class="level-picker"><legend>How hard?</legend>';
        foreach (PuzzleGenerationManagement::LEVELS as $level => $stars) {
            $html .= '<label class="level-option"><input type="radio" name="level" value="' . h($level) . '"'
                   . ($level === PuzzleGenerationManagement::DEFAULT_LEVEL ? ' checked' : '') . '>'
                   . '<span><b>' . h(ucfirst($level)) . '</b> ' . str_repeat('★', $stars) . '<br><small>' . h($hints[$level]) . '</small></span></label>';
        }
        $html .= '</fieldset>';

        $html .= '<div class="grid form-grid"><label>About what?<select name="topic"><option value="">Surprise me</option>';
        foreach (PuzzleGenerationManagement::TOPICS as $key => $topic) {
            $from = $topic['from'] ?? 'easy';
            $html .= '<option value="' . h($key) . '">' . h($topic['label']) . ($from !== 'easy' ? ' (' . h($from) . ' or harder)' : '') . '</option>';
        }
        $html .= '</select></label>'
               . '<label>Anything else? <span class="hint">optional</span>'
               . '<input type="text" name="focus" maxlength="' . PuzzleGenerationManagement::MAX_FOCUS_CHARS . '" placeholder="e.g. about pizza, with dragons"></label></div>';

        return $html . '<div class="actions"><button type="submit" class="button primary">&#10022; Write me a puzzle</button></div></form></div>';
    }

    /**
     * Radio buttons for the site's colour scheme (SiteManagement::ACCENTS),
     * each a small sample of the page: its paper, its ink and its accent.
     */
    public static function schemePickerHtml(string $selected): string {
        $html = '<div class="scheme-picker">';
        foreach (SiteManagement::ACCENTS as $key => $scheme) {
            $html .= '<label class="scheme-option" style="--swatch:' . h($scheme['color'][0]) . ';--swatch-paper:' . h($scheme['paper'][0]) . ';--swatch-ink:' . h($scheme['ink'][0]) . '">'
                   . '<input type="radio" name="accent_color" value="' . h($key) . '"' . ($selected === $key ? ' checked' : '') . '>'
                   . '<span class="scheme-swatch" aria-hidden="true"><b>&#10022;</b> Aa</span>'
                   . '<span class="scheme-label">' . h($scheme['label']) . '</span></label>';
        }
        return $html . '</div>';
    }

    /** Radio buttons for the user's picture (Avatars::OPTIONS). */
    public static function avatarPickerHtml(string $selected): string {
        $html = '<div class="avatar-picker">';
        foreach (array_keys(Avatars::OPTIONS) as $key) {
            $html .= '<label class="avatar-option" title="' . h(Avatars::label($key)) . '">'
                   . '<input type="radio" name="avatar" value="' . h($key) . '"' . ($selected === $key ? ' checked' : '') . ' required>'
                   . Avatars::svg($key, 84, '', Avatars::label($key)) . '</label>';
        }
        return $html . '</div>';
    }

    /** The puzzle fields of a submitted form, as PuzzleManagement expects them. */
    public static function puzzleDataFromPost(): array {
        $data = [];
        foreach (['title', 'teaser', 'topics', 'question_markdown', 'hint_markdown', 'solution_markdown', 'further_markdown', 'answer'] as $field) {
            $data[$field] = (string)($_POST[$field] ?? '');
        }
        $data['difficulty'] = (int)($_POST['difficulty'] ?? PuzzleManagement::DEFAULT_DIFFICULTY);
        return $data;
    }

    /** The dashboard's list of a user's puzzles (drafts first), with links to view and edit each. */
    public static function puzzleListHtml(array $puzzles, array $site, int $userId): string {
        $addUrl = '/manage/puzzle_add.php?user_id=' . $userId;
        if ($puzzles === []) {
            return '<p class="muted">No puzzles yet. Think of something tricky you figured out, and turn it into a puzzle for someone else.</p>'
                 . '<p><a class="button primary" href="' . h($addUrl) . '">Write your first puzzle</a></p>';
        }
        $base = SiteResolver::basePathFor($site);
        $html = '<ul class="tree">';
        foreach ($puzzles as $p) {
            $published = !empty($p['is_published']);
            $topics = implode(' · ', PuzzleManagement::topicsOf($p));
            $html .= '<li><div class="tree-node">'
                   . '<a class="title" href="/manage/puzzle_edit.php?id=' . (int)$p['id'] . '">' . h($p['title']) . '</a>'
                   . ($published ? '<span class="badge published">Published</span>' : '<span class="badge draft">Draft</span>')
                   . '<span class="small">' . str_repeat('★', (int)$p['difficulty'])
                   . ($topics !== '' ? ' · ' . h($topics) : '')
                   . ($published && $p['published_at'] !== null ? ' · ' . h(date('M j, Y', strtotime((string)$p['published_at']))) : '')
                   . '</span>'
                   . '<span class="tools">'
                   . '<a href="/manage/puzzle_edit.php?id=' . (int)$p['id'] . '">Edit</a>'
                   . '<a href="' . h(SiteResolver::puzzleUrl($base, (string)$p['slug'])) . '">' . ($published ? 'View' : 'Preview') . '</a>'
                   . '</span></div></li>';
        }
        return $html . '</ul>';
    }
}
