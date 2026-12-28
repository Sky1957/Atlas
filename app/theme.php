<?php
declare(strict_types=1);
// Thèmes et couleurs. Ce fichier ne lit ni la session ni la base : router.php l'utilise seul pour servir la feuille du thème.

// Un thème = cinq couleurs choisies, tout le reste est calculé : fond, cartes, barre du haut, couleur principale, touche.
const THEME_PARTS = ['bg' => 'Fond', 'surface' => 'Cartes et fenêtres', 'nav' => 'Barre du haut', 'accent' => 'Couleur principale', 'touch' => 'Touche de couleur'];
const THEMES = [
    'papier' => ['name' => 'Papier', 'description' => 'Encre et ambre sur papier clair', 'colors' => 'f6f5f1-ffffff-1d2330-0d7a6f-f2a541'],
    'brume' => ['name' => 'Brume', 'description' => 'Gris bleuté et cobalt', 'colors' => 'e6ecf4-fbfcff-27406b-2456c9-ffb454'],
    'sauge' => ['name' => 'Sauge', 'description' => 'Vert tendre et laiton', 'colors' => 'e3eadd-fcfdf8-2b4636-2f7449-e3b341'],
    'argile' => ['name' => 'Argile', 'description' => 'Terre cuite et sable', 'colors' => 'f2e5d9-fffaf4-5c2a1f-b04a26-f0b35a'],
    'lilas' => ['name' => 'Lilas', 'description' => 'Violet doux et corail', 'colors' => 'ebe5f5-fdfbff-41305f-7440bd-ff9a76'],
    'encre' => ['name' => 'Encre', 'description' => 'Bleu presque noir et menthe', 'colors' => '12161f-1d2330-0b0e15-46c2ae-f2a541'],
    'nuit' => ['name' => 'Nuit polaire', 'description' => 'Bleu profond et glace', 'colors' => '0c1a2e-15294a-071120-6db7ff-ffd166'],
    'braise' => ['name' => 'Braise', 'description' => 'Charbon chaud et orange', 'colors' => '181412-262019-0e0b09-ff9350-ffc857'],
    'foret' => ['name' => 'Sous-bois', 'description' => 'Vert sombre et tilleul', 'colors' => '0f1c16-1a2d24-08120d-8fd489-f0c75e'],
    'prune' => ['name' => 'Prune', 'description' => 'Violet nuit et rose', 'colors' => '1c1225-2c1e39-120a19-f191c4-ffb86b'],
];
// Thèmes d'avant la v1.8.0, encore présents dans les cookies.
const THEME_ALIASES = ['light' => 'papier', 'ocean' => 'brume', 'forest' => 'sauge', 'violet' => 'lilas', 'dark' => 'encre', 'midnight' => 'nuit', 'graphite' => 'encre', 'ember' => 'braise', 'plum' => 'prune'];

function valid_theme_colors(string $colors): bool
{
    return (bool)preg_match('/^[0-9a-f]{6}(-[0-9a-f]{6}){4}$/D', $colors);
}

function color_rgb(string $hex): array
{
    return array_map('hexdec', str_split(ltrim($hex, '#'), 2));
}

// $share : part de la seconde couleur, de 0 à 1.
function color_mix(string $first, string $second, float $share): string
{
    [$a, $b] = [color_rgb($first), color_rgb($second)];
    return vsprintf('#%02x%02x%02x', array_map(static fn(int $x, int $y): int => (int)round($x + ($y - $x) * $share), $a, $b));
}

function color_luminance(string $hex): float
{
    [$r, $g, $b] = array_map(static fn(int $v): float => $v <= 10 ? $v / 255 / 12.92 : (($v / 255 + 0.055) / 1.055) ** 2.4, color_rgb($hex));
    return 0.2126 * $r + 0.7152 * $g + 0.0722 * $b;
}

function color_contrast(string $first, string $second): float
{
    $values = [color_luminance($first), color_luminance($second)];
    return (max($values) + 0.05) / (min($values) + 0.05);
}

// Texte lisible sur une couleur quelconque. Même règle que inkOn() dans app.js.
function ink_on(string $background): string
{
    if (color_contrast('#ffffff', $background) >= 4.5) return '#ffffff';
    return color_contrast('#1d2330', $background) >= 4.5 ? '#1d2330' : '#000000';
}

// Rapproche une couleur du noir ou du blanc jusqu'à ce qu'elle se lise sur tous ces fonds.
function readable_color(string $color, array $backgrounds, float $minimum = 4.5, ?string $end = null): string
{
    $worst = static fn(string $c): float => min(array_map(static fn(string $b): float => color_contrast($c, $b), $backgrounds));
    $end ??= $worst('#ffffff') > $worst('#000000') ? '#ffffff' : '#000000';
    for ($share = 0.0; $share < 1; $share += 0.05) {
        $try = color_mix($color, $end, $share);
        if ($worst($try) >= $minimum) return $try;
    }
    return $end;
}

function theme_variables(string $colors): array
{
    [$bg, $surface, $nav, $accent, $touch] = array_map(static fn(string $hex): string => '#' . $hex, explode('-', $colors));
    $dark = color_contrast('#ffffff', $surface) > color_contrast('#000000', $surface);
    [$ink, $paper] = $dark ? ['#ffffff', '#000000'] : ['#000000', '#ffffff'];
    // Un fond sur lequel le noir (ou le blanc) se lit toujours, et une couleur lisible sur ces fonds.
    $ground = static function (string $color) use ($ink, $paper): string {
        for ($share = 0.0; $share < 1; $share += 0.05) if (color_contrast($ink, $try = color_mix($color, $paper, $share)) >= 4.55) return $try;
        return $paper;
    };
    $read = static fn(string $color, array $grounds, float $minimum = 4.5): string => readable_color($color, $grounds, $minimum, $ink);
    // Le même texte se lit sur le fond et sur les cartes : un fond trop opposé aux cartes s'en rapproche.
    while (color_contrast($ink, $bg) < 4.55 && $bg !== $surface) {
        $next = color_mix($bg, $surface, 0.1);
        $bg = $next === $bg ? $surface : $next;
    }
    $text = $read($dark ? color_mix($surface, '#ffffff', 0.86) : color_mix('#1a1f2b', $accent, 0.06), [$bg, $surface], 7);
    // Les nuances des cartes vont vers le texte, sauf s'il ne resterait plus assez de contraste.
    $tint = color_contrast($text, $surface) >= 8 ? $text : ($dark ? '#000000' : '#ffffff');
    $surface2 = $ground(color_mix($surface, $tint, 0.07));
    $surface3 = $ground(color_mix($surface, $tint, 0.15));
    $list = $ground(color_mix($bg, $surface, $dark ? 0.35 : 0.6));
    $sidebar = $ground(color_mix($bg, $surface, 0.75));
    $grounds = [$bg, $surface, $surface2, $list, $sidebar];
    $soft = $ground(color_mix($surface, $accent, $dark ? 0.2 : 0.12));
    $fill = readable_color($accent, [$surface], 1.5);
    $navText = readable_color(color_mix($nav, ink_on($nav), 0.88), [$nav], 7);
    $states = $dark
        ? ['danger' => '#f87168', 'success' => '#4bce97', 'warning' => '#f5cd47']
        : ['danger' => '#c9372c', 'success' => '#1f845a', 'warning' => '#a54800'];
    $vars = [
        'bg' => $bg, 'surface' => $surface, 'surface-2' => $surface2, 'surface-3' => $surface3, 'hover' => $text . ($dark ? '17' : '0f'),
        'text' => $text, 'text-subtle' => $read(color_mix($surface, $text, 0.76), $grounds), 'text-faint' => $read(color_mix($surface, $text, 0.62), $grounds),
        'border' => $text . '26', 'input-border' => $read(color_mix($surface, $text, 0.45), [$surface, $bg], 3),
        'accent' => $read($accent, [...$grounds, $soft]), 'accent-soft' => $soft,
        'fill' => $fill, 'fill-text' => ink_on($fill), 'fill-hover' => color_mix($fill, ink_on($fill) === '#ffffff' ? '#000000' : '#ffffff', 0.14),
        'list-bg' => $list, 'card-bg' => $surface, 'card-text' => $text, 'sidebar-bg' => $sidebar,
        'nav-bg' => $nav, 'nav-text' => $navText, 'logo-bg' => color_contrast('#f6f5f1', $nav) >= 4.5 ? 'transparent' : '#1d2330', 'touch' => $touch, 'touch-text' => ink_on($touch), 'touch-ic' => readable_color($touch, [$surface], 1.6),
        'shadow-card' => $dark ? '0 1px 2px #0006' : '0 1px 2px #1d23300f',
        'shadow-pop' => $dark ? '0 12px 32px #000a, 0 0 0 1px ' . $text . '1f' : '0 12px 32px #1d233026, 0 0 0 1px #1d23301a',
    ];
    foreach ($states as $name => $color) {
        $stateSoft = $ground(color_mix($surface, $color, $dark ? 0.18 : 0.11));
        $vars[$name] = $read($color, [$surface, $bg, $stateSoft]);
        $vars[$name . '-soft'] = $stateSoft;
        $vars[$name . '-text'] = ink_on($vars[$name]);
    }
    return ['color-scheme' => $dark ? 'dark' : 'light'] + $vars;
}

// Feuille de style d'un thème : son adresse contient ses couleurs, elle peut donc rester en cache.
function send_theme_css(string $colors): never
{
    header('X-Content-Type-Options: nosniff');
    if (!valid_theme_colors($colors)) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        exit('Thème inconnu.');
    }
    header('Content-Type: text/css; charset=utf-8');
    header('Cache-Control: public, max-age=31536000, immutable');
    $css = '';
    foreach (theme_variables($colors) as $name => $value) $css .= ($name === 'color-scheme' ? '' : '--') . $name . ':' . $value . ';';
    exit(':root{' . $css . '}');
}

// Aperçu d'un thème : un petit tableau dessiné avec ses vraies couleurs.
function theme_preview(string $colors): string
{
    $v = theme_variables($colors);
    $rect = static fn(int $x, int $y, int $w, int $h, string $color, float $r = 2): string => '<rect x="' . $x . '" y="' . $y . '" width="' . $w . '" height="' . $h . '" rx="' . $r . '" fill="' . $color . '"/>';
    $svg = $rect(0, 0, 160, 90, $v['bg'], 0) . $rect(0, 0, 160, 14, $v['nav-bg'], 0) . $rect(6, 4, 6, 6, $v['touch'], 3) . $rect(15, 5, 22, 4, $v['nav-text']) . $rect(132, 4, 22, 6, $v['touch'], 3) . $rect(0, 14, 160, 9, $v['fill'], 0) . $rect(6, 17, 30, 3, $v['fill-text']);
    foreach ([[6, 2], [57, 1], [108, 2]] as $i => [$x, $cards]) {
        $svg .= $rect($x, 30, 46, $cards * 20 + 12, $v['list-bg'], 4) . $rect($x + 4, 34, 18, 3, $v['text']);
        for ($c = 0; $c < $cards; $c++) $svg .= $rect($x + 4, 40 + $c * 19, 38, 16, $v['card-bg'], 3) . $rect($x + 7, 43 + $c * 19, 12, 3, $i === 1 ? $v['touch'] : $v['fill']) . $rect($x + 7, 49 + $c * 19, 26, 3, $v['text-subtle']);
    }
    return '<svg class="theme-preview" viewBox="0 0 160 90" aria-hidden="true">' . $svg . '</svg>';
}
