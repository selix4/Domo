<?php
declare(strict_types=1);

/**
 * Domo - Generatore Zero-Dipendenze delle Icone PWA Reali e Favicon (PNG + ICO + SVG).
 *
 * Non richiede estensioni GD o Imagick: utilizza solo PHP nativo (zlib/gzcompress)
 * con rendering vettoriale SDF anti-aliased 2x2 del logo Domo (casa stilizzata su
 * gradiente teal/petrolio moderno #0b5d66 -> #0f766e -> #14b8a6).
 *
 * Utilizzo da terminale (Windows CMD / Linux / GitHub Actions):
 *   php scripts/generate_icons.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo 'Questo script puo essere eseguito solo da riga di comando (CLI).';
    exit(1);
}

$outDir = dirname(__DIR__) . '/assets/icons';
if (!is_dir($outDir) && !@mkdir($outDir, 0755, true) && !is_dir($outDir)) {
    fwrite(STDERR, "Impossibile creare la cartella {$outDir}\n");
    exit(1);
}

/**
 * Distanza euclidea da un punto (px, py) a un segmento (ax, ay)-(bx, by).
 */
function domo_sdf_segment(float $px, float $py, float $ax, float $ay, float $bx, float $by): float
{
    $pax = $px - $ax;
    $pay = $py - $ay;
    $bax = $bx - $ax;
    $bay = $by - $ay;
    $denom = ($bax * $bax) + ($bay * $bay);
    $h = $denom > 0.0 ? max(0.0, min(1.0, (($pax * $bax) + ($pay * $bay)) / $denom)) : 0.0;
    $dx = $pax - $bax * $h;
    $dy = $pay - $bay * $h;
    return sqrt($dx * $dx + $dy * $dy);
}

/**
 * Distanza firmata da un rettangolo arrotondato centrato in (cx, cy).
 */
function domo_sdf_round_box(float $px, float $py, float $cx, float $cy, float $hx, float $hy, float $r): float
{
    $qx = abs($px - $cx) - $hx + $r;
    $qy = abs($py - $cy) - $hy + $r;
    $ox = max($qx, 0.0);
    $oy = max($qy, 0.0);
    return sqrt($ox * $ox + $oy * $oy) + min(max($qx, $qy), 0.0) - $r;
}

/**
 * Calcola il colore RGBA (0..255) di un singolo campione in coordinate normalizzate [0..128].
 *
 * @return array{0: float, 1: float, 2: float, 3: float}
 */
function domo_sample_icon(float $x, float $y, bool $fullBleed, float $scale): array
{
    // Trasforma coordinate intorno al centro (64, 64) per safe-zone maskable
    $gx = ($x - 64.0) / $scale + 64.0;
    $gy = ($y - 64.0) / $scale + 64.0;

    // Gradiente diagonale teal/petrolio (#0b5d66 -> #0f766e -> #14b8a6)
    $t = max(0.0, min(1.0, ($x + $y) / 256.0));
    if ($t < 0.55) {
        $k = $t / 0.55;
        $bgR = 11.0 + (15.0 - 11.0) * $k;
        $bgG = 93.0 + (118.0 - 93.0) * $k;
        $bgB = 102.0 + (110.0 - 102.0) * $k;
    } else {
        $k = ($t - 0.55) / 0.45;
        $bgR = 15.0 + (20.0 - 15.0) * $k;
        $bgG = 118.0 + (184.0 - 118.0) * $k;
        $bgB = 110.0 + (166.0 - 110.0) * $k;
    }

    // Leggero bagliore radiale caldo/luminoso in alto a destra
    $glowDist = sqrt(($x - 100.0) ** 2 + ($y - 24.0) ** 2);
    $glow = max(0.0, 1.0 - $glowDist / 84.0) * 0.14;
    $bgR = min(255.0, $bgR + 255.0 * $glow);
    $bgG = min(255.0, $bgG + 255.0 * $glow);
    $bgB = min(255.0, $bgB + 255.0 * $glow);

    // Maschera bordo arrotondato (se non full-bleed)
    $bgAlpha = 1.0;
    if (!$fullBleed) {
        $dBg = domo_sdf_round_box($x, $y, 64.0, 64.0, 62.0, 62.0, 27.0);
        $bgAlpha = max(0.0, min(1.0, 0.5 - $dBg * 1.1));
        if ($bgAlpha <= 0.0) {
            return [0.0, 0.0, 0.0, 0.0];
        }
    }

    $r = $bgR;
    $g = $bgG;
    $b = $bgB;

    // 1. Tetto della casa (stroke bianco arrotondato, spessore 10)
    $dRoofL = domo_sdf_segment($gx, $gy, 26.0, 62.0, 64.0, 30.0);
    $dRoofR = domo_sdf_segment($gx, $gy, 64.0, 30.0, 102.0, 62.0);
    $dRoof = min($dRoofL, $dRoofR) - 5.0;

    // 2. Pareti e base della casa (stroke bianco, spessore 9)
    $dWallL = domo_sdf_segment($gx, $gy, 37.0, 56.0, 37.0, 96.0);
    $dWallR = domo_sdf_segment($gx, $gy, 91.0, 56.0, 91.0, 96.0);
    $dBase  = domo_sdf_segment($gx, $gy, 42.0, 101.0, 86.0, 101.0);
    $dCornerL = domo_sdf_segment($gx, $gy, 37.0, 96.0, 42.0, 101.0);
    $dCornerR = domo_sdf_segment($gx, $gy, 91.0, 96.0, 86.0, 101.0);
    $dHouse = min($dRoof, min($dWallL, $dWallR, $dBase, $dCornerL, $dCornerR) - 4.5);

    // 3. Porta ad arco centrale (#ccfbf1, spessore 8)
    $dDoorL = domo_sdf_segment($gx, $gy, 54.0, 100.0, 54.0, 74.0);
    $dDoorR = domo_sdf_segment($gx, $gy, 74.0, 100.0, 74.0, 74.0);
    $dDoorArch = $gy <= 74.0
        ? abs(sqrt(($gx - 64.0) ** 2 + ($gy - 74.0) ** 2) - 10.0)
        : 999.0;
    $dDoor = min($dDoorL, $dDoorR, $dDoorArch) - 4.0;

    // Compositing porta (menta chiaro #ccfbf1)
    $doorCov = max(0.0, min(1.0, 0.5 - $dDoor * 1.15));
    if ($doorCov > 0.0) {
        $r = $r * (1.0 - $doorCov) + 204.0 * $doorCov;
        $g = $g * (1.0 - $doorCov) + 251.0 * $doorCov;
        $b = $b * (1.0 - $doorCov) + 241.0 * $doorCov;
    }

    // Compositing casa (bianco puro #ffffff)
    $houseCov = max(0.0, min(1.0, 0.5 - $dHouse * 1.15));
    if ($houseCov > 0.0) {
        $r = $r * (1.0 - $houseCov) + 255.0 * $houseCov;
        $g = $g * (1.0 - $houseCov) + 255.0 * $houseCov;
        $b = $b * (1.0 - $houseCov) + 255.0 * $houseCov;
    }

    return [$r, $g, $b, $bgAlpha * 255.0];
}

/**
 * Costruisce un chunk PNG con checksum CRC32.
 */
function domo_png_chunk(string $type, string $data): string
{
    return pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
}

/**
 * Renderizza l'icona Domo in formato PNG RGBA binario puro.
 */
function domo_render_png(int $size, bool $fullBleed = false, float $scale = 1.0): string
{
    $rawRows = '';
    $step = 128.0 / (float) $size;
    // Supersampling 2x2 per bordi perfettamente nitidi
    $offsets = [
        [0.25, 0.25],
        [0.75, 0.25],
        [0.25, 0.75],
        [0.75, 0.75],
    ];

    for ($py = 0; $py < $size; $py++) {
        $row = "\x00"; // Filter type 0 (None)
        for ($px = 0; $px < $size; $px++) {
            $sr = 0.0;
            $sg = 0.0;
            $sb = 0.0;
            $sa = 0.0;
            foreach ($offsets as [$ox, $oy]) {
                [$r, $g, $b, $a] = domo_sample_icon(($px + $ox) * $step, ($py + $oy) * $step, $fullBleed, $scale);
                $sr += $r * $a;
                $sg += $g * $a;
                $sb += $b * $a;
                $sa += $a;
            }
            $alpha = $sa / 4.0;
            if ($sa > 0.001) {
                $fr = (int) round(max(0.0, min(255.0, $sr / $sa)));
                $fg = (int) round(max(0.0, min(255.0, $sg / $sa)));
                $fb = (int) round(max(0.0, min(255.0, $sb / $sa)));
                $fa = (int) round(max(0.0, min(255.0, $alpha)));
            } else {
                $fr = $fg = $fb = $fa = 0;
            }
            $row .= chr($fr) . chr($fg) . chr($fb) . chr($fa);
        }
        $rawRows .= $row;
    }

    $ihdr = pack('NNCCCCC', $size, $size, 8, 6, 0, 0, 0); // 8-bit RGBA
    $compressed = gzcompress($rawRows, 9);
    if ($compressed === false) {
        throw new RuntimeException('Errore compressione zlib PNG.');
    }

    return "\x89PNG\r\n\x1a\n"
        . domo_png_chunk('IHDR', $ihdr)
        . domo_png_chunk('IDAT', $compressed)
        . domo_png_chunk('IEND', '');
}

/**
 * Impacchetta una o piu immagini PNG in un file favicon.ico standard multi-risoluzione.
 *
 * @param array<int, string> $pngBySize Mappa dimensione (16, 32) => bytes PNG
 */
function domo_build_ico(array $pngBySize): string
{
    $count = count($pngBySize);
    $header = pack('vvv', 0, 1, $count); // Reserved=0, Type=1 (ICO), Count
    $offset = 6 + ($count * 16);
    $entries = '';
    $blobs = '';

    foreach ($pngBySize as $size => $pngData) {
        $dimByte = $size >= 256 ? 0 : $size;
        $len = strlen($pngData);
        $entries .= pack('CCCCvvVV', $dimByte, $dimByte, 0, 0, 1, 32, $len, $offset);
        $blobs .= $pngData;
        $offset += $len;
    }

    return $header . $entries . $blobs;
}

$targets = [
    'icon-192.png' => [192, false, 0.96],
    'icon-512.png' => [512, true, 0.84],          // Full-bleed + safe-zone per Android maskable & any
    'apple-touch-icon.png' => [180, true, 0.90],  // Full-bleed opaco richiesto da iOS Safari
];

foreach ($targets as $filename => [$dim, $bleed, $scale]) {
    $png = domo_render_png($dim, $bleed, $scale);
    $path = $outDir . '/' . $filename;
    file_put_contents($path, $png, LOCK_EX);
    echo "[OK] Generato {$path} ({$dim}x{$dim} px, " . strlen($png) . " byte)\n";
}

// Favicon .ico multi-risoluzione (16x16 + 32x32)
$ico = domo_build_ico([
    16 => domo_render_png(16, false, 1.0),
    32 => domo_render_png(32, false, 1.0),
]);
$icoPath = $outDir . '/favicon.ico';
file_put_contents($icoPath, $ico, LOCK_EX);
echo "[OK] Generato {$icoPath} (16x16 + 32x32, " . strlen($ico) . " byte)\n";

echo "Tutte le icone PWA di Domo sono pronte in assets/icons/!\n";
