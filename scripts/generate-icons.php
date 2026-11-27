<?php

/*
 * Regenerates public/images/icons/* from the wordmark. One-off: the output is committed,
 * and this only needs re-running if public/images/finuoso_logo.svg changes.
 *
 *   docker compose exec app php /var/www/html/scripts/generate-icons.php
 *   sudo chown -R "$USER" public/images/icons public/favicon.ico   # the container runs as root
 *
 * Why there is a script here at all: the repo has no square mark. finuoso_logo.svg is an
 * SVG only nominally — it is a base64-embedded 1402x310 RGBA PNG of the lowercase
 * "finuoso" wordmark, white ink on transparency with a soft drop shadow. Shrunk whole into
 * a square it is illegible, so the icons use the leading glyphs as a monogram, composited
 * on the navbar's own surface color. Every output downscales the 310px source, so nothing
 * is ever upscaled.
 */

const SOURCE = __DIR__ . '/../public/images/finuoso_logo.svg';
const OUT_DIR = __DIR__ . '/../public/images/icons';
const ICO = __DIR__ . '/../public/favicon.ico';

// --bs-tertiary-bg under data-bs-theme="dark" — the navbar's color, and what the
// manifest's theme_color and the theme-color meta tag are set to. The navbar is pinned
// dark whatever the page theme is, so this is correct in both color modes.
const BG = [0x2b, 0x30, 0x35];

// Glyph boundaries measured off the source's alpha channel, not eyeballed:
// f 1..141, i 174..234, n 282..486, u 526..717, o 745..965, s 977..1171, o 1181..1401;
// rows with ink 1..308.
const GLYPHS = [
    'fi' => ['x' => 1, 'w' => 234],
    'f' => ['x' => 1, 'w' => 141],
];
const INK_TOP = 1;
const INK_HEIGHT = 308;

/**
 * The source ink is white and its drop shadow is near-black, both riding on one alpha
 * channel. Weighting each pixel's alpha by its luminance rebuilds the glyph as pure white
 * and drops the shadow to nothing — while keeping the edge antialiasing, which a plain
 * alpha threshold would throw away and leave the mark visibly jagged at 512px.
 */
function whiteMask(GdImage $src, int $x0, int $w, int $y0, int $h): GdImage
{
    $out = imagecreatetruecolor($w, $h);
    imagealphablending($out, false);
    imagesavealpha($out, true);

    for ($y = 0; $y < $h; $y++) {
        for ($x = 0; $x < $w; $x++) {
            $c = imagecolorat($src, $x0 + $x, $y0 + $y);
            $alpha = ($c >> 24) & 0x7F;
            $lum = ((($c >> 16) & 0xFF) + (($c >> 8) & 0xFF) + ($c & 0xFF)) / 3;

            $opacity = (1 - $alpha / 127) * ($lum / 255);

            imagesetpixel($out, $x, $y, imagecolorallocatealpha($out, 255, 255, 255, 127 - (int) round($opacity * 127)));
        }
    }

    return $out;
}

function render(GdImage $mark, int $size, float $scale): GdImage
{
    $canvas = imagecreatetruecolor($size, $size);
    imagefill($canvas, 0, 0, imagecolorallocate($canvas, ...BG));
    imagealphablending($canvas, true);
    imagesavealpha($canvas, true);

    $markW = imagesx($mark);
    $markH = imagesy($mark);
    $h = (int) round($size * $scale);
    $w = (int) round($h * $markW / $markH);

    imagecopyresampled(
        $canvas,
        $mark,
        (int) round(($size - $w) / 2),
        (int) round(($size - $h) / 2),
        0,
        0,
        $w,
        $h,
        $markW,
        $markH,
    );

    return $canvas;
}

/** ICO with embedded PNG payloads (the Vista+ form) — GD cannot write .ico itself. */
function writeIco(string $path, array $pngs): void
{
    $offset = 6 + 16 * count($pngs);
    $dir = pack('vvv', 0, 1, count($pngs));
    $body = '';

    foreach ($pngs as $size => $data) {
        $dir .= pack('CCCCvvVV', $size, $size, 0, 0, 1, 32, strlen($data), $offset);
        $body .= $data;
        $offset += strlen($data);
    }

    file_put_contents($path, $dir . $body);
}

// ---------------------------------------------------------------------------

preg_match('/base64,([^"]+)/', file_get_contents(SOURCE), $m) || exit("No embedded image in " . SOURCE . "\n");
$src = imagecreatefromstring(base64_decode($m[1]));

$marks = [];
foreach (GLYPHS as $name => $box) {
    $marks[$name] = whiteMask($src, $box['x'], $box['w'], INK_TOP, INK_HEIGHT);
}

is_dir(OUT_DIR) || mkdir(OUT_DIR, 0755, true);

// 0.52 leaves the mark comfortably inside a launcher's rounded corners; 0.38 keeps it
// within the inner 80%-diameter safe circle Android masks a maskable icon down to.
// The favicons use "f" alone and sit larger in frame — at 32px a two-glyph monogram
// stops being two glyphs and starts being a smudge.
$targets = [
    'icon-192.png' => [192, 0.52, 'fi'],
    'icon-512.png' => [512, 0.52, 'fi'],
    'icon-maskable-512.png' => [512, 0.38, 'fi'],
    'apple-touch-icon.png' => [180, 0.52, 'fi'],
    'favicon-32.png' => [32, 0.60, 'f'],
    'favicon-16.png' => [16, 0.60, 'f'],
];

$icoParts = [];

foreach ($targets as $file => [$size, $scale, $glyph]) {
    $canvas = render($marks[$glyph], $size, $scale);
    imagepng($canvas, OUT_DIR . '/' . $file, 9);
    echo "wrote images/icons/{$file} ({$size}px)\n";

    if (str_starts_with($file, 'favicon-')) {
        ob_start();
        imagepng($canvas, null, 9);
        $icoParts[$size] = ob_get_clean();
    }

    imagedestroy($canvas);
}

// public/favicon.ico shipped as a 0-byte stub, which is worse than absent — a browser
// that falls back to the well-known path got an empty response rather than a 404.
ksort($icoParts);
writeIco(ICO, $icoParts);
echo "wrote favicon.ico (" . implode(', ', array_map(fn ($s) => "{$s}px", array_keys($icoParts))) . ")\n";
