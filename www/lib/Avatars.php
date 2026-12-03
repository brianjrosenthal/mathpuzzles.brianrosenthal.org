<?php
declare(strict_types=1);

/**
 * The pictures a user can choose to stand for themselves: ten monsters and
 * ten unicorns in many colours, drawn here as SVG so there are no image files
 * to ship. A unicorn's coat can be white, cream, golden, caramel, chestnut,
 * brown or black, so that everyone can find one they like the look of. The
 * chosen key is stored in users.avatar. Pure functions, no database.
 */
final class Avatars {

    /**
     * key => what to draw. 'kind' picks the drawing; the rest are its colours
     * and features.
     * @var array<string,array<string,mixed>>
     */
    public const OPTIONS = [
        'monster-lime'   => ['kind' => 'monster', 'label' => 'Lime monster',   'bg' => '#E4F7C8', 'body' => '#7BC043', 'dark' => '#4E8A1E', 'eyes' => 1, 'top' => 'horns',    'mouth' => 'teeth'],
        'monster-blue'   => ['kind' => 'monster', 'label' => 'Blue monster',   'bg' => '#D6ECFF', 'body' => '#3D9BE9', 'dark' => '#1F6BB3', 'eyes' => 2, 'top' => 'antennae', 'mouth' => 'smile'],
        'monster-orange' => ['kind' => 'monster', 'label' => 'Orange monster', 'bg' => '#FFE8CC', 'body' => '#FF9A3C', 'dark' => '#C4661A', 'eyes' => 3, 'top' => 'spikes',   'mouth' => 'fang'],
        'monster-purple' => ['kind' => 'monster', 'label' => 'Purple monster', 'bg' => '#EBDDFF', 'body' => '#9B6BDF', 'dark' => '#6A3FB0', 'eyes' => 2, 'top' => 'horns',    'mouth' => 'tongue'],
        'monster-red'    => ['kind' => 'monster', 'label' => 'Red monster',    'bg' => '#FFDCD6', 'body' => '#F0604D', 'dark' => '#B5382A', 'eyes' => 1, 'top' => 'tuft',     'mouth' => 'smile'],
        'monster-brown'  => ['kind' => 'monster', 'label' => 'Brown monster',  'bg' => '#F3E3D3', 'body' => '#A56B3F', 'dark' => '#6E4020', 'eyes' => 2, 'top' => 'horns',    'mouth' => 'smile'],
        'monster-yellow' => ['kind' => 'monster', 'label' => 'Yellow monster', 'bg' => '#FFF6C9', 'body' => '#F5C92E', 'dark' => '#B58A00', 'eyes' => 3, 'top' => 'antennae', 'mouth' => 'teeth'],
        'monster-teal'   => ['kind' => 'monster', 'label' => 'Teal monster',   'bg' => '#D5F5F0', 'body' => '#22B5A6', 'dark' => '#0E7A6F', 'eyes' => 1, 'top' => 'spikes',   'mouth' => 'tongue'],
        'monster-pink'   => ['kind' => 'monster', 'label' => 'Pink monster',   'bg' => '#FFE0EF', 'body' => '#F26BA8', 'dark' => '#B8337A', 'eyes' => 2, 'top' => 'tuft',     'mouth' => 'fang'],
        'monster-night'  => ['kind' => 'monster', 'label' => 'Midnight monster', 'bg' => '#DCE1F2', 'body' => '#3C4466', 'dark' => '#1F2540', 'eyes' => 2, 'top' => 'antennae', 'mouth' => 'teeth', 'ink' => '#F4F1DE'],
        // Unicorns, white coats and coloured ones side by side. For a coat other than white: 'coat' is
        // the face, 'muzzle' the nose, 'ear' the inside of the ears, 'line' the outline, 'cheek' the
        // blush; 'bright_eyes' gives a dark coat eyes that show.
        'unicorn-golden'   => ['kind' => 'unicorn', 'label' => 'Golden unicorn',   'bg' => '#FFF3D0', 'mane' => ['#FFFFFF', '#FFE9A8', '#FFF6DC'], 'horn' => '#FF9FC6',
                               'coat' => '#F2C56B', 'muzzle' => '#FBE3B0', 'ear' => '#FBE3B0', 'line' => '#9A6B1F', 'cheek' => '#F29E6B', 'nose' => '#9A6B1F'],
        'unicorn-pink'    => ['kind' => 'unicorn', 'label' => 'Pink unicorn',    'bg' => '#FFE3F1', 'mane' => ['#FF7EB6', '#FFB3D4', '#C86BFF'], 'horn' => '#FFD166'],
        'unicorn-caramel'  => ['kind' => 'unicorn', 'label' => 'Caramel unicorn',  'bg' => '#FBE9D7', 'mane' => ['#3CCFAE', '#8EE8D2', '#FFD166'], 'horn' => '#FFD166',
                               'coat' => '#D9A066', 'muzzle' => '#F0CDA4', 'ear' => '#F0CDA4', 'line' => '#7A4E22', 'cheek' => '#E07B5A', 'nose' => '#7A4E22'],
        'unicorn-rainbow' => ['kind' => 'unicorn', 'label' => 'Rainbow unicorn', 'bg' => '#E6F4FF', 'mane' => ['#FF6B6B', '#FFD166', '#4DB6FF'], 'horn' => '#FFD166'],
        'unicorn-chestnut' => ['kind' => 'unicorn', 'label' => 'Chestnut unicorn', 'bg' => '#FBDDD2', 'mane' => ['#FFD166', '#FF9A3C', '#FFE9A8'], 'horn' => '#FFE08A',
                               'coat' => '#B4532A', 'muzzle' => '#E3A07C', 'ear' => '#E3A07C', 'line' => '#6B2A10', 'cheek' => '#F28C6B', 'nose' => '#6B2A10'],
        'unicorn-mint'    => ['kind' => 'unicorn', 'label' => 'Mint unicorn',    'bg' => '#DFF8EE', 'mane' => ['#3CCFAE', '#8EE8D2', '#3D9BE9'], 'horn' => '#FFC2E0'],
        'unicorn-brown'    => ['kind' => 'unicorn', 'label' => 'Brown unicorn',    'bg' => '#EEDFD0', 'mane' => ['#FF7EB6', '#C86BFF', '#4DB6FF'], 'horn' => '#FFD166',
                               'coat' => '#8A5A3C', 'muzzle' => '#C99B78', 'ear' => '#C99B78', 'line' => '#4A2C17', 'cheek' => '#D9785F', 'nose' => '#4A2C17', 'bright_eyes' => true],
        'unicorn-violet'  => ['kind' => 'unicorn', 'label' => 'Violet unicorn',  'bg' => '#EEE4FF', 'mane' => ['#8E6BEF', '#C5B0FF', '#FF8AD8'], 'horn' => '#C9F0FF'],
        'unicorn-midnight' => ['kind' => 'unicorn', 'label' => 'Midnight unicorn', 'bg' => '#DDD9EE', 'mane' => ['#8E6BEF', '#4DB6FF', '#FF8AD8'], 'horn' => '#C9F0FF',
                               'coat' => '#3A3340', 'muzzle' => '#6E6377', 'ear' => '#6E6377', 'line' => '#1B161F', 'cheek' => '#B0618A', 'nose' => '#1B161F', 'bright_eyes' => true],
        'unicorn-sunset'  => ['kind' => 'unicorn', 'label' => 'Sunset unicorn',  'bg' => '#FFF0D6', 'mane' => ['#FF8A3D', '#FFC93C', '#FF5E7E'], 'horn' => '#FFE08A'],
    ];

    public static function isValid(string $key): bool {
        return isset(self::OPTIONS[$key]);
    }

    public static function label(string $key): string {
        return (string)(self::OPTIONS[$key]['label'] ?? '');
    }

    /**
     * The picture for $key as inline SVG, $size pixels square. An unknown or
     * empty key (nobody chosen yet) gives a plain disc with $initial on it.
     * $alt is read out by screen readers; '' marks the picture as decoration.
     */
    public static function svg(string $key, int $size = 48, string $initial = '', string $alt = ''): string {
        $o = self::OPTIONS[$key] ?? null;
        $inner = $o === null ? self::blank($initial) : ($o['kind'] === 'monster' ? self::monster($o) : self::unicorn($o));
        $a11y = $alt !== ''
            ? ' role="img" aria-label="' . htmlspecialchars($alt, ENT_QUOTES, 'UTF-8') . '"'
            : ' aria-hidden="true"';
        return '<svg class="avatar-pic" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 100 100" width="' . $size . '" height="' . $size . '"' . $a11y . '>'
             . $inner . '</svg>';
    }

    private static function blank(string $initial): string {
        $letter = htmlspecialchars(mb_strtoupper(mb_substr(trim($initial), 0, 1)), ENT_QUOTES, 'UTF-8');
        return '<circle cx="50" cy="50" r="50" fill="#DDE5DC"/>'
             . '<text x="50" y="66" text-anchor="middle" font-family="Georgia, serif" font-size="46" fill="#4D6659">' . ($letter !== '' ? $letter : '?') . '</text>';
    }

    private static function eye(float $cx, float $cy, float $r): string {
        return '<circle cx="' . $cx . '" cy="' . $cy . '" r="' . $r . '" fill="#fff"/>'
             . '<circle cx="' . ($cx + $r * 0.15) . '" cy="' . ($cy + $r * 0.1) . '" r="' . round($r * 0.5, 1) . '" fill="#22302A"/>'
             . '<circle cx="' . ($cx + $r * 0.35) . '" cy="' . ($cy - $r * 0.15) . '" r="' . round($r * 0.17, 1) . '" fill="#fff"/>';
    }

    private static function monster(array $o): string {
        $body = $o['body'];
        $dark = $o['dark'];
        $ink = $o['ink'] ?? '#3A1F2B';         // mouth lines; a light colour on a dark body
        $s = '<circle cx="50" cy="50" r="50" fill="' . $o['bg'] . '"/>';

        // What grows out of the top of its head, drawn first so the body overlaps it.
        switch ($o['top']) {
            case 'horns':
                $s .= '<path d="M27 40 Q16 22 22 12 Q33 20 39 34 Z" fill="#FFF3D6" stroke="' . $dark . '" stroke-width="2" stroke-linejoin="round"/>'
                    . '<path d="M73 40 Q84 22 78 12 Q67 20 61 34 Z" fill="#FFF3D6" stroke="' . $dark . '" stroke-width="2" stroke-linejoin="round"/>';
                break;
            case 'antennae':
                $s .= '<path d="M38 36 Q32 20 28 15" fill="none" stroke="' . $dark . '" stroke-width="3" stroke-linecap="round"/>'
                    . '<path d="M62 36 Q68 20 72 15" fill="none" stroke="' . $dark . '" stroke-width="3" stroke-linecap="round"/>'
                    . '<circle cx="27" cy="13" r="5.5" fill="#FFD166" stroke="' . $dark . '" stroke-width="2"/>'
                    . '<circle cx="73" cy="13" r="5.5" fill="#FFD166" stroke="' . $dark . '" stroke-width="2"/>';
                break;
            case 'spikes':
                $s .= '<path d="M26 40 L31 18 L40 32 L50 12 L60 32 L69 18 L74 40 Z" fill="' . $dark . '" stroke="' . $dark . '" stroke-width="2" stroke-linejoin="round"/>';
                break;
            case 'tuft':
                $s .= '<path d="M50 34 Q38 22 42 10 Q50 16 50 26 Q52 14 62 12 Q62 24 54 34 Z" fill="' . $dark . '" stroke="' . $dark . '" stroke-width="2" stroke-linejoin="round"/>';
                break;
        }

        // Little arms, then the body: a rounded blob that sits on the bottom edge.
        $s .= '<path d="M21 68 Q8 66 9 78" fill="none" stroke="' . $dark . '" stroke-width="5" stroke-linecap="round"/>'
            . '<path d="M79 68 Q92 66 91 78" fill="none" stroke="' . $dark . '" stroke-width="5" stroke-linecap="round"/>';
        $s .= '<path d="M20 92 Q16 30 50 28 Q84 30 80 92 Q65 97 50 97 Q35 97 20 92 Z" fill="' . $body . '" stroke="' . $dark . '" stroke-width="2.5"/>';
        // Tummy patch and a few spots.
        $s .= '<ellipse cx="50" cy="84" rx="17" ry="11" fill="#fff" opacity=".28"/>'
            . '<circle cx="29" cy="58" r="3" fill="' . $dark . '" opacity=".45"/>'
            . '<circle cx="72" cy="62" r="2.4" fill="' . $dark . '" opacity=".45"/>'
            . '<circle cx="68" cy="52" r="1.8" fill="' . $dark . '" opacity=".45"/>';

        switch ((int)$o['eyes']) {
            case 1:
                $s .= self::eye(50, 50, 13);
                break;
            case 3:
                $s .= self::eye(35, 52, 7.5) . self::eye(50, 45, 8.5) . self::eye(65, 52, 7.5);
                break;
            default:
                $s .= self::eye(39, 50, 9.5) . self::eye(61, 50, 9.5);
        }

        switch ($o['mouth']) {
            case 'teeth':
                $s .= '<path d="M34 70 Q50 84 66 70 Z" fill="#3A1F2B"/>'
                    . '<path d="M39 70.5 L43 76 L47 70.8 Z M53 70.8 L57 76 L61 70.5 Z" fill="#fff"/>';
                break;
            case 'fang':
                $s .= '<path d="M35 70 Q50 80 65 70" fill="none" stroke="' . $ink . '" stroke-width="3" stroke-linecap="round"/>'
                    . '<path d="M41 73 L44 80 L47 75 Z" fill="#fff" stroke="#3A1F2B" stroke-width="1"/>';
                break;
            case 'tongue':
                $s .= '<path d="M36 68 Q50 84 64 68 Z" fill="#3A1F2B"/>'
                    . '<path d="M45 76 Q50 86 55 76 Q50 73 45 76 Z" fill="#FF7E9D"/>';
                break;
            default:
                $s .= '<path d="M36 69 Q50 81 64 69" fill="none" stroke="' . $ink . '" stroke-width="3.2" stroke-linecap="round"/>';
        }
        return $s;
    }

    private static function unicorn(array $o): string {
        [$m1, $m2, $m3] = $o['mane'];
        $coat = $o['coat'] ?? '#FFFFFF';
        $line = $o['line'] ?? '#8C7BA8';
        $ear = $o['ear'] ?? '#FFC9DE';
        $muzzle = $o['muzzle'] ?? '#FFE1EC';
        $cheek = $o['cheek'] ?? '#FFB3CF';
        $nose = $o['nose'] ?? '#C98AA6';
        $s = '<circle cx="50" cy="50" r="50" fill="' . $o['bg'] . '"/>';

        // Mane behind the head: three locks down the sides.
        $s .= '<path d="M34 30 Q8 36 12 66 Q14 80 24 86 Q20 70 30 60 Z" fill="' . $m1 . '"/>'
            . '<path d="M36 26 Q14 26 14 48 Q16 60 26 66 Q24 52 34 44 Z" fill="' . $m2 . '"/>'
            . '<path d="M72 34 Q92 44 86 70 Q84 80 76 84 Q80 70 72 60 Z" fill="' . $m3 . '"/>';

        // Ears.
        $s .= '<path d="M30 36 Q26 18 36 14 Q42 24 42 34 Z" fill="' . $coat . '" stroke="' . $line . '" stroke-width="2" stroke-linejoin="round"/>'
            . '<path d="M33 31 Q32 22 36 19 Q38 25 38 31 Z" fill="' . $ear . '"/>'
            . '<path d="M70 36 Q74 18 64 14 Q58 24 58 34 Z" fill="' . $coat . '" stroke="' . $line . '" stroke-width="2" stroke-linejoin="round"/>'
            . '<path d="M67 31 Q68 22 64 19 Q62 25 62 31 Z" fill="' . $ear . '"/>';

        // Horn with its spiral.
        $s .= '<path d="M43 30 L50 3 L57 30 Z" fill="' . $o['horn'] . '" stroke="' . $line . '" stroke-width="2" stroke-linejoin="round"/>'
            . '<path d="M46 23 L55 19 M47.5 16 L53.5 13 M49 9.5 L52 8" stroke="' . $line . '" stroke-width="1.4" stroke-linecap="round" opacity=".7"/>';

        // Head: wide at the brow, narrowing to a soft muzzle.
        $s .= '<path d="M26 46 Q26 26 50 26 Q74 26 74 46 Q74 62 68 76 Q62 92 50 92 Q38 92 32 76 Q26 62 26 46 Z" fill="' . $coat . '" stroke="' . $line . '" stroke-width="2.5"/>';
        // Forelock over the brow.
        $s .= '<path d="M38 28 Q48 22 60 28 Q58 40 46 42 Q50 34 38 28 Z" fill="' . $m1 . '"/>'
            . '<path d="M50 26 Q60 24 66 32 Q62 40 54 40 Q58 32 50 26 Z" fill="' . $m2 . '"/>';

        // Eyes with lashes. On a dark coat the eyes get a white around them so they show.
        $lash = !empty($o['bright_eyes']) ? '#FFFFFF' : '#22302A';
        foreach ([38, 62] as $x) {
            if (!empty($o['bright_eyes'])) {
                $s .= '<ellipse cx="' . $x . '" cy="54" rx="6.4" ry="7.8" fill="#FFFFFF"/>';
            }
            $s .= '<ellipse cx="' . $x . '" cy="54" rx="5" ry="6.5" fill="#22302A"/><circle cx="' . ($x + 1.8) . '" cy="51.5" r="1.8" fill="#fff"/>';
        }
        $s .= '<path d="M31 50 L28 47 M32.5 47.5 L30.5 44" stroke="' . $lash . '" stroke-width="1.6" stroke-linecap="round"/>'
            . '<path d="M69 50 L72 47 M67.5 47.5 L69.5 44" stroke="' . $lash . '" stroke-width="1.6" stroke-linecap="round"/>';
        // Cheeks and muzzle.
        $s .= '<circle cx="32" cy="66" r="5" fill="' . $cheek . '" opacity=".75"/><circle cx="68" cy="66" r="5" fill="' . $cheek . '" opacity=".75"/>'
            . '<path d="M36 74 Q50 68 64 74 Q62 90 50 90 Q38 90 36 74 Z" fill="' . $muzzle . '"/>'
            . '<ellipse cx="45" cy="78" rx="1.8" ry="2.4" fill="' . $nose . '"/><ellipse cx="55" cy="78" rx="1.8" ry="2.4" fill="' . $nose . '"/>'
            . '<path d="M44 84 Q50 88 56 84" fill="none" stroke="' . $nose . '" stroke-width="1.8" stroke-linecap="round"/>';
        return $s;
    }
}
