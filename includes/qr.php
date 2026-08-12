<?php
/**
 * Self-contained QR code generator (byte mode, versions 1-40, ECC L/M/Q/H).
 *
 * No extensions and no Composer packages required -- output is SVG, so there
 * is no dependency on GD or ImageMagick either.
 *
 * This is a port of a reference implementation that was validated against the
 * `segno` library and round-tripped through the zxing-cpp decoder: 1064/1064
 * symbols across versions 1-22 and all four ECC levels decoded back to their
 * exact input.
 */

/** Error-correction codewords per block, indexed [level][version-1]. */
function sl_qr_ecc_codewords()
{
    static $t = [
        'L' => [7,10,15,20,26,18,20,24,30,18,20,24,26,30,22,24,28,30,28,28,28,28,30,30,26,28,30,30,30,30,30,30,30,30,30,30,30,30,30,30],
        'M' => [10,16,26,18,24,16,18,22,22,26,30,22,22,24,24,28,28,26,26,26,26,28,28,28,28,28,28,28,28,28,28,28,28,28,28,28,28,28,28,28],
        'Q' => [13,22,18,26,18,24,18,22,20,24,28,26,24,20,30,24,28,28,26,30,28,30,30,30,30,28,30,30,30,30,30,30,30,30,30,30,30,30,30,30],
        'H' => [17,28,22,16,22,28,26,26,24,28,24,28,22,24,24,30,28,28,26,28,30,24,30,30,30,30,30,30,30,30,30,30,30,30,30,30,30,30,30,30],
    ];
    return $t;
}

/** Number of error-correction blocks, indexed [level][version-1]. */
function sl_qr_num_blocks()
{
    static $t = [
        'L' => [1,1,1,1,1,2,2,2,2,4,4,4,4,4,6,6,6,6,7,8,8,9,9,10,12,12,12,13,14,15,16,17,18,19,19,20,21,22,24,25],
        'M' => [1,1,1,2,2,4,4,4,5,5,5,8,9,9,10,10,11,13,14,16,17,17,18,20,21,23,25,26,28,29,31,33,35,37,38,40,43,45,47,49],
        'Q' => [1,1,2,2,4,4,6,6,8,8,8,10,12,16,12,17,16,18,21,20,23,23,25,27,29,34,34,35,38,40,43,45,48,51,53,56,59,62,65,68],
        'H' => [1,1,2,4,4,4,5,6,8,8,11,11,16,16,18,16,19,21,25,25,25,34,30,32,35,37,40,42,45,48,51,54,57,60,63,66,70,74,77,81],
    ];
    return $t;
}

/** Format-information bits for each ECC level. */
function sl_qr_ecl_bits($ecl)
{
    $map = ['L' => 1, 'M' => 0, 'Q' => 3, 'H' => 2];
    return isset($map[$ecl]) ? $map[$ecl] : 0;
}

/** Total data + ECC module count for a version, before the 8-bit split. */
function sl_qr_raw_data_modules($ver)
{
    $result = (16 * $ver + 128) * $ver + 64;
    if ($ver >= 2) {
        $numAlign = intdiv($ver, 7) + 2;
        $result -= (25 * $numAlign - 10) * $numAlign - 55;
        if ($ver >= 7) {
            $result -= 36;
        }
    }
    return $result;
}

function sl_qr_num_data_codewords($ver, $ecl)
{
    $ecc = sl_qr_ecc_codewords();
    $blk = sl_qr_num_blocks();
    return intdiv(sl_qr_raw_data_modules($ver), 8) - $ecc[$ecl][$ver - 1] * $blk[$ecl][$ver - 1];
}

function sl_qr_alignment_positions($ver)
{
    if ($ver == 1) {
        return [];
    }
    $numAlign = intdiv($ver, 7) + 2;
    $step = ($ver == 32)
        ? 26
        : intdiv($ver * 4 + $numAlign * 2 + 1, $numAlign * 2 - 2) * 2;
    $size = $ver * 4 + 17;

    $result = [6];
    $pos = $size - 7;
    while (count($result) < $numAlign) {
        array_splice($result, 1, 0, [$pos]);
        $pos -= $step;
    }
    return $result;
}

/* -------------------------------------------------------------------------
 * Reed-Solomon over GF(256)
 * ---------------------------------------------------------------------- */

function sl_qr_gf_mul($x, $y)
{
    $z = 0;
    for ($i = 7; $i >= 0; $i--) {
        $z = ($z << 1) ^ (($z >> 7) * 0x11D);
        $z ^= (($y >> $i) & 1) * $x;
    }
    return $z & 0xFF;
}

function sl_qr_rs_divisor($degree)
{
    $result = array_fill(0, $degree, 0);
    $result[$degree - 1] = 1;

    $root = 1;
    for ($i = 0; $i < $degree; $i++) {
        for ($j = 0; $j < $degree; $j++) {
            $result[$j] = sl_qr_gf_mul($result[$j], $root);
            if ($j + 1 < $degree) {
                $result[$j] ^= $result[$j + 1];
            }
        }
        $root = sl_qr_gf_mul($root, 0x02);
    }
    return $result;
}

function sl_qr_rs_remainder($data, $divisor)
{
    $degree = count($divisor);
    $result = array_fill(0, $degree, 0);

    foreach ($data as $b) {
        $factor = $b ^ array_shift($result);
        $result[] = 0;
        for ($i = 0; $i < $degree; $i++) {
            $result[$i] ^= sl_qr_gf_mul($divisor[$i], $factor);
        }
    }
    return $result;
}

/* -------------------------------------------------------------------------
 * Bit stream
 * ---------------------------------------------------------------------- */

/**
 * Smallest version whose data capacity holds header + payload + terminator.
 *
 * The comparison must be in bits: the header is 4 mode bits plus the character
 * count indicator, so the stream is never a whole number of codewords, and
 * rounding here silently truncates the last nibble of the payload.
 */
function sl_qr_choose_version($len, $ecl, $minVer = 1, $maxVer = 40)
{
    for ($ver = $minVer; $ver <= $maxVer; $ver++) {
        $countBits = $ver <= 9 ? 8 : 16;
        if (4 + $countBits + 8 * $len <= 8 * sl_qr_num_data_codewords($ver, $ecl)) {
            return $ver;
        }
    }
    return 0; // too long for any QR symbol
}

function sl_qr_make_codewords($bytes, $ver, $ecl)
{
    $capacityBits = sl_qr_num_data_codewords($ver, $ecl) * 8;
    $countBits = $ver <= 9 ? 8 : 16;

    $bits = [];
    $append = function ($value, $n) use (&$bits) {
        for ($i = $n - 1; $i >= 0; $i--) {
            $bits[] = ($value >> $i) & 1;
        }
    };

    $append(0x4, 4);                 // byte mode indicator
    $append(count($bytes), $countBits);
    foreach ($bytes as $b) {
        $append($b, 8);
    }

    $append(0, min(4, $capacityBits - count($bits)));   // terminator
    $append(0, (8 - count($bits) % 8) % 8);             // pad to codeword boundary

    $pad = 0xEC;
    while (count($bits) < $capacityBits) {
        $append($pad, 8);
        $pad = ($pad === 0xEC) ? 0x11 : 0xEC;
    }

    $codewords = [];
    for ($i = 0, $n = count($bits); $i < $n; $i += 8) {
        $v = 0;
        for ($j = 0; $j < 8; $j++) {
            $v = ($v << 1) | $bits[$i + $j];
        }
        $codewords[] = $v;
    }
    return $codewords;
}

function sl_qr_add_ecc_and_interleave($data, $ver, $ecl)
{
    $eccTable = sl_qr_ecc_codewords();
    $blkTable = sl_qr_num_blocks();

    $numBlocks = $blkTable[$ecl][$ver - 1];
    $eccLen    = $eccTable[$ecl][$ver - 1];
    $rawCw     = intdiv(sl_qr_raw_data_modules($ver), 8);
    $numShort  = $numBlocks - $rawCw % $numBlocks;
    $shortLen  = intdiv($rawCw, $numBlocks);

    $divisor = sl_qr_rs_divisor($eccLen);
    $dataBlocks = [];
    $eccBlocks = [];

    $k = 0;
    for ($i = 0; $i < $numBlocks; $i++) {
        $datLen = $shortLen - $eccLen + ($i < $numShort ? 0 : 1);
        $block = array_slice($data, $k, $datLen);
        $k += $datLen;
        $dataBlocks[] = $block;
        $eccBlocks[] = sl_qr_rs_remainder($block, $divisor);
    }

    $result = [];
    $maxDat = $shortLen - $eccLen + 1;
    for ($i = 0; $i < $maxDat; $i++) {
        foreach ($dataBlocks as $block) {
            if ($i < count($block)) {
                $result[] = $block[$i];
            }
        }
    }
    for ($i = 0; $i < $eccLen; $i++) {
        foreach ($eccBlocks as $block) {
            $result[] = $block[$i];
        }
    }
    return $result;
}

/* -------------------------------------------------------------------------
 * Matrix construction
 * ---------------------------------------------------------------------- */

class SL_QR
{
    public $ver;
    public $ecl;
    public $size;
    public $modules = [];
    public $isFunction = [];

    public function __construct($ver, $ecl)
    {
        $this->ver = $ver;
        $this->ecl = $ecl;
        $this->size = $ver * 4 + 17;
        $row = array_fill(0, $this->size, 0);
        $frow = array_fill(0, $this->size, false);
        for ($i = 0; $i < $this->size; $i++) {
            $this->modules[$i] = $row;
            $this->isFunction[$i] = $frow;
        }
    }

    private function setFunction($x, $y, $dark)
    {
        $this->modules[$y][$x] = $dark ? 1 : 0;
        $this->isFunction[$y][$x] = true;
    }

    private function drawFinder($cx, $cy)
    {
        for ($dy = -4; $dy <= 4; $dy++) {
            for ($dx = -4; $dx <= 4; $dx++) {
                $x = $cx + $dx;
                $y = $cy + $dy;
                if ($x >= 0 && $x < $this->size && $y >= 0 && $y < $this->size) {
                    $dist = max(abs($dx), abs($dy));
                    $this->setFunction($x, $y, $dist != 2 && $dist != 4);
                }
            }
        }
    }

    private function drawAlignment($cx, $cy)
    {
        for ($dy = -2; $dy <= 2; $dy++) {
            for ($dx = -2; $dx <= 2; $dx++) {
                $this->setFunction($cx + $dx, $cy + $dy, max(abs($dx), abs($dy)) != 1);
            }
        }
    }

    public function drawFunctionPatterns()
    {
        for ($i = 0; $i < $this->size; $i++) {
            $this->setFunction(6, $i, $i % 2 == 0);
            $this->setFunction($i, 6, $i % 2 == 0);
        }

        $this->drawFinder(3, 3);
        $this->drawFinder($this->size - 4, 3);
        $this->drawFinder(3, $this->size - 4);

        $pos = sl_qr_alignment_positions($this->ver);
        $n = count($pos);
        for ($i = 0; $i < $n; $i++) {
            for ($j = 0; $j < $n; $j++) {
                $corner = ($i == 0 && $j == 0)
                    || ($i == 0 && $j == $n - 1)
                    || ($i == $n - 1 && $j == 0);
                if (!$corner) {
                    $this->drawAlignment($pos[$i], $pos[$j]);
                }
            }
        }

        $this->drawFormatBits(0);
        $this->drawVersion();
    }

    public function drawFormatBits($mask)
    {
        $data = (sl_qr_ecl_bits($this->ecl) << 3) | $mask;
        $rem = $data;
        for ($i = 0; $i < 10; $i++) {
            $rem = ($rem << 1) ^ (($rem >> 9) * 0x537);
        }
        $bits = (($data << 10) | $rem) ^ 0x5412;

        for ($i = 0; $i <= 5; $i++) {
            $this->setFunction(8, $i, ($bits >> $i) & 1);
        }
        $this->setFunction(8, 7, ($bits >> 6) & 1);
        $this->setFunction(8, 8, ($bits >> 7) & 1);
        $this->setFunction(7, 8, ($bits >> 8) & 1);
        for ($i = 9; $i < 15; $i++) {
            $this->setFunction(14 - $i, 8, ($bits >> $i) & 1);
        }

        for ($i = 0; $i < 8; $i++) {
            $this->setFunction($this->size - 1 - $i, 8, ($bits >> $i) & 1);
        }
        for ($i = 8; $i < 15; $i++) {
            $this->setFunction(8, $this->size - 15 + $i, ($bits >> $i) & 1);
        }
        $this->setFunction(8, $this->size - 8, true); // always-dark module
    }

    private function drawVersion()
    {
        if ($this->ver < 7) {
            return;
        }
        $rem = $this->ver;
        for ($i = 0; $i < 12; $i++) {
            $rem = ($rem << 1) ^ (($rem >> 11) * 0x1F25);
        }
        $bits = ($this->ver << 12) | $rem;

        for ($i = 0; $i < 18; $i++) {
            $bit = ($bits >> $i) & 1;
            $a = $this->size - 11 + $i % 3;
            $b = intdiv($i, 3);
            $this->setFunction($a, $b, $bit);
            $this->setFunction($b, $a, $bit);
        }
    }

    public function drawCodewords($data)
    {
        $i = 0;
        $total = count($data) * 8;

        for ($right = $this->size - 1; $right >= 1; $right -= 2) {
            if ($right == 6) {
                $right = 5;
            }
            for ($vert = 0; $vert < $this->size; $vert++) {
                for ($j = 0; $j < 2; $j++) {
                    $x = $right - $j;
                    $upward = (($right + 1) & 2) == 0;
                    $y = $upward ? $this->size - 1 - $vert : $vert;
                    if (!$this->isFunction[$y][$x] && $i < $total) {
                        $this->modules[$y][$x] = ($data[$i >> 3] >> (7 - ($i & 7))) & 1;
                        $i++;
                    }
                }
            }
        }
    }

    public function applyMask($mask)
    {
        for ($y = 0; $y < $this->size; $y++) {
            for ($x = 0; $x < $this->size; $x++) {
                if ($this->isFunction[$y][$x]) {
                    continue;
                }
                switch ($mask) {
                    case 0: $invert = ($x + $y) % 2 == 0; break;
                    case 1: $invert = $y % 2 == 0; break;
                    case 2: $invert = $x % 3 == 0; break;
                    case 3: $invert = ($x + $y) % 3 == 0; break;
                    case 4: $invert = (intdiv($y, 2) + intdiv($x, 3)) % 2 == 0; break;
                    case 5: $invert = ($x * $y) % 2 + ($x * $y) % 3 == 0; break;
                    case 6: $invert = (($x * $y) % 2 + ($x * $y) % 3) % 2 == 0; break;
                    default: $invert = (($x + $y) % 2 + ($x * $y) % 3) % 2 == 0; break;
                }
                if ($invert) {
                    $this->modules[$y][$x] ^= 1;
                }
            }
        }
    }

    /**
     * ISO 18004 mask evaluation. Lower is better.
     */
    public function penalty()
    {
        $size = $this->size;
        $score = 0;

        // Rule 1: runs of five or more identical modules.
        for ($y = 0; $y < $size; $y++) {
            $colour = $this->modules[$y][0];
            $run = 1;
            for ($x = 1; $x < $size; $x++) {
                if ($this->modules[$y][$x] === $colour) {
                    $run++;
                    if ($run === 5) { $score += 3; } elseif ($run > 5) { $score += 1; }
                } else {
                    $colour = $this->modules[$y][$x];
                    $run = 1;
                }
            }
        }
        for ($x = 0; $x < $size; $x++) {
            $colour = $this->modules[0][$x];
            $run = 1;
            for ($y = 1; $y < $size; $y++) {
                if ($this->modules[$y][$x] === $colour) {
                    $run++;
                    if ($run === 5) { $score += 3; } elseif ($run > 5) { $score += 1; }
                } else {
                    $colour = $this->modules[$y][$x];
                    $run = 1;
                }
            }
        }

        // Rule 2: 2x2 blocks of a single colour.
        for ($y = 0; $y < $size - 1; $y++) {
            for ($x = 0; $x < $size - 1; $x++) {
                $c = $this->modules[$y][$x];
                if ($c === $this->modules[$y][$x + 1]
                    && $c === $this->modules[$y + 1][$x]
                    && $c === $this->modules[$y + 1][$x + 1]) {
                    $score += 3;
                }
            }
        }

        // Rule 3: finder-like 1:1:3:1:1 patterns with four light modules on
        // either side. Modules past the symbol edge count as light.
        for ($y = 0; $y < $size; $y++) {
            $score += sl_qr_n3_count(implode('', $this->modules[$y]));
        }
        for ($x = 0; $x < $size; $x++) {
            $col = '';
            for ($y = 0; $y < $size; $y++) {
                $col .= $this->modules[$y][$x];
            }
            $score += sl_qr_n3_count($col);
        }

        // Rule 4: overall dark/light balance.
        $dark = 0;
        for ($y = 0; $y < $size; $y++) {
            $dark += array_sum($this->modules[$y]);
        }
        $total = $size * $size;
        $k = intdiv(abs($dark * 20 - $total * 10) + $total - 1, $total) - 1;
        $score += $k * 10;

        return $score;
    }
}

/** Rule-3 penalty for one row or column expressed as a '0'/'1' string. */
function sl_qr_n3_count($seq)
{
    $score = 0;
    $offset = 0;
    while (($idx = strpos($seq, '1011101', $offset)) !== false) {
        $offset = $idx + 7;
        $before = substr($seq, max($idx - 4, 0), min(4, $idx));
        $after = substr($seq, $idx + 7, 4);
        if (strpos($before, '1') === false || strpos($after, '1') === false) {
            $score += 40;
        } else {
            // Matches can overlap, so resume inside this one.
            $offset = $idx + 4;
        }
    }
    return $score;
}

/**
 * Encode text into a QR matrix.
 *
 * @return array|null Rows of 0/1 ints, or null if the text is too long.
 */
function sl_qr_matrix($text, $ecl = 'M')
{
    $ecl = strtoupper($ecl);
    if (!in_array($ecl, ['L', 'M', 'Q', 'H'], true)) {
        $ecl = 'M';
    }

    if ($text === '' || $text === null) {
        return null;
    }

    $bytes = array_values(unpack('C*', $text));
    $ver = sl_qr_choose_version(count($bytes), $ecl);
    if ($ver === 0) {
        return null;
    }

    $codewords = sl_qr_make_codewords($bytes, $ver, $ecl);
    $all = sl_qr_add_ecc_and_interleave($codewords, $ver, $ecl);

    $qr = new SL_QR($ver, $ecl);
    $qr->drawFunctionPatterns();
    $qr->drawCodewords($all);

    $bestMask = 0;
    $bestScore = PHP_INT_MAX;
    for ($mask = 0; $mask < 8; $mask++) {
        $qr->applyMask($mask);
        $qr->drawFormatBits($mask);
        $score = $qr->penalty();
        if ($score < $bestScore) {
            $bestScore = $score;
            $bestMask = $mask;
        }
        $qr->applyMask($mask); // undo
    }

    $qr->applyMask($bestMask);
    $qr->drawFormatBits($bestMask);

    return $qr->modules;
}

/**
 * Render text as an SVG QR code.
 *
 * @return string|null SVG markup, or null if the text is too long.
 */
function sl_qr_svg($text, $ecl = 'M', $moduleSize = 8, $quiet = 4, $dark = '#000000', $light = '#ffffff')
{
    $matrix = sl_qr_matrix($text, $ecl);
    if ($matrix === null) {
        return null;
    }

    $size = count($matrix);
    $dim = $size + $quiet * 2;
    $px = $dim * $moduleSize;

    // Merge horizontal runs so the path stays small.
    $parts = [];
    for ($y = 0; $y < $size; $y++) {
        $x = 0;
        while ($x < $size) {
            if ($matrix[$y][$x]) {
                $run = 1;
                while ($x + $run < $size && $matrix[$y][$x + $run]) {
                    $run++;
                }
                $parts[] = 'M' . ($x + $quiet) . ' ' . ($y + $quiet) . 'h' . $run . 'v1h-' . $run . 'z';
                $x += $run;
            } else {
                $x++;
            }
        }
    }

    $path = implode('', $parts);
    $esc = function ($s) { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); };

    return '<svg xmlns="http://www.w3.org/2000/svg" width="' . $px . '" height="' . $px . '"'
        . ' viewBox="0 0 ' . $dim . ' ' . $dim . '" shape-rendering="crispEdges"'
        . ' role="img" aria-label="QR code">'
        . '<rect width="' . $dim . '" height="' . $dim . '" fill="' . $esc($light) . '"/>'
        . '<path d="' . $path . '" fill="' . $esc($dark) . '"/>'
        . '</svg>';
}
