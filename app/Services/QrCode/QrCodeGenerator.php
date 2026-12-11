<?php

namespace App\Services\QrCode;

use InvalidArgumentException;

/** Pembuat kode QR mode byte koreksi M, encoder PHP murni (ZIP tanpa vendor, CSP
 * melarang CDN). Teks maks. 106 byte; lebih panjang melempar
 * InvalidArgumentException, pemanggil wajib menanganinya. */
class QrCodeGenerator
{
    /** Tabel versi 1–6, tingkat koreksi M: [total codeword, ECC per blok, jumlah
     * blok, codeword data, titik tengah pola alignment]. */
    private const VERSIONS = [
        1 => [26, 10, 1, 16, []],
        2 => [44, 16, 1, 28, [6, 18]],
        3 => [70, 26, 1, 44, [6, 22]],
        4 => [100, 18, 2, 64, [6, 26]],
        5 => [134, 24, 2, 86, [6, 30]],
        6 => [172, 16, 4, 108, [6, 34]],
    ];

    /** Kapasitas maks. mode byte, koreksi M, versi 6. */
    private const MAX_BYTES = 106;

    /** @var array{0: array<int, int>, 1: array<int, int>}|null */
    private static ?array $gfTables = null;

    public static function maxBytes(): int
    {
        return self::MAX_BYTES;
    }

    /** Matriks modul (true = gelap), TANPA quiet zone. Ukuran sisi = 17 + 4 * versi
     * (21 untuk versi 1 … 41 untuk versi 6). */
    public function matrix(string $text): array
    {
        $bytes = $this->textBytes($text);
        $version = $this->pickVersion(count($bytes));
        [$total, $eccPerBlock, $blocks, $dataCw] = self::VERSIONS[$version];

        $dataCodewords = $this->buildDataCodewords($bytes, $dataCw);
        $allCodewords = $this->interleave($dataCodewords, $blocks, $eccPerBlock);

        $size = 17 + 4 * $version;
        $modules = array_fill(0, $size, array_fill(0, $size, false));
        $isFunction = array_fill(0, $size, array_fill(0, $size, false));

        $this->drawFunctionPatterns($modules, $isFunction, $version, $size);
        $this->placeData($modules, $isFunction, $allCodewords, $size);

        $mask = $this->bestMask($modules, $isFunction, $size);
        $this->applyMask($modules, $isFunction, $mask, $size);
        $this->drawFormatBits($modules, $mask, $size);

        return $modules;
    }

    /** PNG kode QR (bytes), quiet zone 4 modul di setiap sisi. */
    public function png(string $text, int $scale = 6, int $margin = 4): string
    {
        $matrix = $this->matrix($text);
        $size = count($matrix);
        $imgSize = ($size + $margin * 2) * $scale;

        $img = imagecreatetruecolor($imgSize, $imgSize);
        $white = imagecolorallocate($img, 255, 255, 255);
        $black = imagecolorallocate($img, 0, 0, 0);
        imagefilledrectangle($img, 0, 0, $imgSize - 1, $imgSize - 1, $white);

        for ($y = 0; $y < $size; $y++) {
            for ($x = 0; $x < $size; $x++) {
                if ($matrix[$y][$x]) {
                    imagefilledrectangle(
                        $img,
                        ($x + $margin) * $scale,
                        ($y + $margin) * $scale,
                        ($x + $margin + 1) * $scale - 1,
                        ($y + $margin + 1) * $scale - 1,
                        $black
                    );
                }
            }
        }

        ob_start();
        imagepng($img);
        $bytes = (string) ob_get_clean();
        imagedestroy($img);

        return $bytes;
    }

    /** Data URI PNG — boleh dipakai di <img> (CSP img-src mengizinkan data:). */
    public function dataUri(string $text): string
    {
        return 'data:image/png;base64,'.base64_encode($this->png($text));
    }

    /** @return array<int, int> byte mentah teks (mode byte = 8 bit per byte). */
    private function textBytes(string $text): array
    {
        if ($text === '') {
            throw new InvalidArgumentException('Kode QR tidak bisa dibuat dari teks kosong.');
        }

        $bytes = array_values(unpack('C*', $text));

        if (count($bytes) > self::MAX_BYTES) {
            throw new InvalidArgumentException(
                'Teks terlalu panjang untuk kode QR (maks. '.self::MAX_BYTES.' byte, diberi '.count($bytes).').'
            );
        }

        return $bytes;
    }

    private function pickVersion(int $byteCount): int
    {
        // Overhead 12 bit (mode 4 bit + hitungan 8 bit) = 1,5 codeword.
        foreach (self::VERSIONS as $version => $spec) {
            if ($byteCount <= $spec[3] - 2) {
                return $version;
            }
        }

        throw new InvalidArgumentException(
            'Teks terlalu panjang untuk kode QR (maks. '.self::MAX_BYTES.' byte).'
        );
    }

    /** @param array<int, int> $bytes @return array<int, int> codeword data */
    private function buildDataCodewords(array $bytes, int $dataCw): array
    {
        $bits = [];
        $this->appendBits($bits, 0b0100, 4); // mode byte
        $this->appendBits($bits, count($bytes), 8); // hitungan karakter (versi 1–9)
        foreach ($bytes as $b) {
            $this->appendBits($bits, $b, 8);
        }

        $capacity = $dataCw * 8;
        $this->appendBits($bits, 0, min(4, $capacity - count($bits))); // terminator
        while (count($bits) % 8 !== 0) {
            $bits[] = 0; // pad ke batas byte
        }
        $pad = 0xEC;
        while (count($bits) < $capacity) {
            $this->appendBits($bits, $pad, 8);
            $pad = $pad === 0xEC ? 0x11 : 0xEC;
        }

        $codewords = [];
        for ($i = 0; $i < count($bits); $i += 8) {
            $cw = 0;
            for ($j = 0; $j < 8; $j++) {
                $cw = ($cw << 1) | $bits[$i + $j];
            }
            $codewords[] = $cw;
        }

        return $codewords;
    }

    /** @param array<int, int> $bits */
    private function appendBits(array &$bits, int $value, int $length): void
    {
        for ($i = $length - 1; $i >= 0; $i--) {
            $bits[] = ($value >> $i) & 1;
        }
    }

    /** Bagi codeword data ke blok-blok, hitung ECC tiap blok, lalu jalin
     * (interleave) data dan ECC kolom demi kolom. */
    private function interleave(array $dataCodewords, int $blocks, int $eccPerBlock): array
    {
        $blockSize = (int) (count($dataCodewords) / $blocks);
        $divisor = $this->rsDivisor($eccPerBlock);

        $dataBlocks = [];
        $eccBlocks = [];
        for ($b = 0; $b < $blocks; $b++) {
            $block = array_slice($dataCodewords, $b * $blockSize, $blockSize);
            $dataBlocks[] = $block;
            $eccBlocks[] = $this->rsRemainder($block, $divisor);
        }

        $result = [];
        for ($i = 0; $i < $blockSize; $i++) {
            for ($b = 0; $b < $blocks; $b++) {
                $result[] = $dataBlocks[$b][$i];
            }
        }
        for ($i = 0; $i < $eccPerBlock; $i++) {
            for ($b = 0; $b < $blocks; $b++) {
                $result[] = $eccBlocks[$b][$i];
            }
        }

        return $result;
    }

    /** @return array<int, int> polinomial pembagi Reed-Solomon */
    private function rsDivisor(int $degree): array
    {
        $result = array_fill(0, $degree, 0);
        $result[$degree - 1] = 1;
        $root = 1;
        for ($i = 0; $i < $degree; $i++) {
            for ($j = 0; $j < count($result); $j++) {
                $result[$j] = self::gfMul($result[$j], $root);
                if ($j + 1 < count($result)) {
                    $result[$j] ^= $result[$j + 1];
                }
            }
            $root = self::gfMul($root, 0x02);
        }

        return $result;
    }

    /** @param array<int, int> $data @param array<int, int> $divisor @return
     * array<int, int> */
    private function rsRemainder(array $data, array $divisor): array
    {
        $result = array_fill(0, count($divisor), 0);
        foreach ($data as $b) {
            $factor = $b ^ array_shift($result);
            $result[] = 0;
            foreach ($divisor as $i => $coef) {
                $result[$i] ^= self::gfMul($coef, $factor);
            }
        }

        return $result;
    }

    /** @return array{0: array<int, int>, 1: array<int, int>} tabel exp/log GF(256) */
    private static function gfTables(): array
    {
        if (self::$gfTables === null) {
            $exp = array_fill(0, 512, 0);
            $log = array_fill(0, 256, 0);
            $x = 1;
            for ($i = 0; $i < 255; $i++) {
                $exp[$i] = $x;
                $log[$x] = $i;
                $x <<= 1;
                if ($x & 0x100) {
                    $x ^= 0x11D;
                }
            }
            for ($i = 255; $i < 512; $i++) {
                $exp[$i] = $exp[$i - 255];
            }
            self::$gfTables = [$exp, $log];
        }

        return self::$gfTables;
    }

    private static function gfMul(int $a, int $b): int
    {
        if ($a === 0 || $b === 0) {
            return 0;
        }
        [$exp, $log] = self::gfTables();

        return $exp[$log[$a] + $log[$b]];
    }

    /** @param array<int, array<int, bool>> $modules @param array<int, array<int,
     * bool>> $isFunction */
    private function drawFunctionPatterns(array &$modules, array &$isFunction, int $version, int $size): void
    {
        // Timing (baris 6 + kolom 6).
        for ($i = 0; $i < $size; $i++) {
            $this->setFunction($modules, $isFunction, 6, $i, $i % 2 === 0);
            $this->setFunction($modules, $isFunction, $i, 6, $i % 2 === 0);
        }

        // Finder (3 sudut) + separator — pusat (3,3), (size-4,3), (3,size-4).
        foreach ([[3, 3], [$size - 4, 3], [3, $size - 4]] as [$cx, $cy]) {
            for ($dy = -4; $dy <= 4; $dy++) {
                for ($dx = -4; $dx <= 4; $dx++) {
                    $dist = max(abs($dx), abs($dy));
                    $x = $cx + $dx;
                    $y = $cy + $dy;
                    if ($x >= 0 && $x < $size && $y >= 0 && $y < $size) {
                        $this->setFunction($modules, $isFunction, $x, $y, $dist !== 2 && $dist !== 4);
                    }
                }
            }
        }

        // Alignment — lewati tiga kombinasi sudut (menabrak finder);
        // pola di baris/kolom timing TETAP digambar menimpa timing.
        $centers = self::VERSIONS[$version][4];
        $last = count($centers) - 1;
        foreach ($centers as $i => $ax) {
            foreach ($centers as $j => $ay) {
                if (($i === 0 && $j === 0) || ($i === 0 && $j === $last) || ($i === $last && $j === 0)) {
                    continue;
                }
                for ($dy = -2; $dy <= 2; $dy++) {
                    for ($dx = -2; $dx <= 2; $dx++) {
                        $this->setFunction($modules, $isFunction, $ax + $dx, $ay + $dy, max(abs($dx), abs($dy)) !== 1);
                    }
                }
            }
        }

        // Cadangan area format info (bit-nya digambar sesudah masking).
        for ($i = 0; $i <= 8; $i++) {
            $isFunction[8][$i] = true;
            $isFunction[$i][8] = true;
        }
        for ($i = $size - 8; $i < $size; $i++) {
            $isFunction[8][$i] = true;
            $isFunction[$i][8] = true;
        }

        // Modul gelap (selalu gelap, di bawah finder kiri-bawah).
        $this->setFunction($modules, $isFunction, 8, 4 * $version + 9, true);
    }

    /** @param array<int, array<int, bool>> $modules @param array<int, array<int,
     * bool>> $isFunction */
    private function setFunction(array &$modules, array &$isFunction, int $x, int $y, bool $dark): void
    {
        $modules[$y][$x] = $dark;
        $isFunction[$y][$x] = true;
    }

    /** Letakkan codeword zig-zag dari kanan-bawah, dua kolom sekali, lewati kolom 6
     * dan semua modul fungsi. */
    private function placeData(array &$modules, array $isFunction, array $codewords, int $size): void
    {
        $bits = [];
        foreach ($codewords as $cw) {
            $this->appendBits($bits, $cw, 8);
        }

        $i = 0;
        for ($right = $size - 1; $right >= 1; $right -= 2) {
            if ($right === 6) {
                $right = 5;
            }
            for ($vert = 0; $vert < $size; $vert++) {
                for ($j = 0; $j < 2; $j++) {
                    $x = $right - $j;
                    $upward = (($right + 1) & 2) === 0;
                    $y = $upward ? $size - 1 - $vert : $vert;
                    if (! $isFunction[$y][$x] && $i < count($bits)) {
                        $modules[$y][$x] = $bits[$i] === 1;
                        $i++;
                    }
                }
            }
        }
    }

    /** @param array<int, array<int, bool>> $modules @param array<int, array<int,
     * bool>> $isFunction */
    private function bestMask(array $modules, array $isFunction, int $size): int
    {
        $best = 0;
        $bestScore = PHP_INT_MAX;
        for ($mask = 0; $mask < 8; $mask++) {
            $trial = $modules;
            $this->applyMask($trial, $isFunction, $mask, $size);
            $score = $this->penalty($trial, $size);
            if ($score < $bestScore) {
                $bestScore = $score;
                $best = $mask;
            }
        }

        return $best;
    }

    /** @param array<int, array<int, bool>> $modules @param array<int, array<int,
     * bool>> $isFunction */
    private function applyMask(array &$modules, array $isFunction, int $mask, int $size): void
    {
        for ($y = 0; $y < $size; $y++) {
            for ($x = 0; $x < $size; $x++) {
                if (! $isFunction[$y][$x] && $this->maskBit($mask, $x, $y)) {
                    $modules[$y][$x] = ! $modules[$y][$x];
                }
            }
        }
    }

    /** Kondisi mask — $x kolom, $y baris. */
    private function maskBit(int $mask, int $x, int $y): bool
    {
        return match ($mask) {
            0 => ($x + $y) % 2 === 0,
            1 => $y % 2 === 0,
            2 => $x % 3 === 0,
            3 => ($x + $y) % 3 === 0,
            4 => ((int) floor($y / 2) + (int) floor($x / 3)) % 2 === 0,
            5 => ($x * $y) % 2 + ($x * $y) % 3 === 0,
            6 => ((($x * $y) % 2 + ($x * $y) % 3) % 2) === 0,
            7 => ((($x + $y) % 2 + ($x * $y) % 3) % 2) === 0,
        };
    }

    /**
     * @param  array<int, array<int, bool>>  $modules
     */
    private function drawFormatBits(array &$modules, int $mask, int $size): void
    {
        // Tingkat koreksi M = 0b00. BCH generator 0x537, mask 0x5412.
        $data = $mask;
        $rem = $data;
        for ($i = 0; $i < 10; $i++) {
            $rem = ($rem << 1) ^ (($rem >> 9) * 0x537);
        }
        $bits = (($data << 10) | $rem) ^ 0x5412;
        $bit = static fn (int $i): bool => (($bits >> $i) & 1) === 1;

        for ($i = 0; $i <= 5; $i++) {
            $modules[$i][8] = $bit($i);
        }
        $modules[7][8] = $bit(6);
        $modules[8][8] = $bit(7);
        $modules[8][7] = $bit(8);
        for ($i = 9; $i < 15; $i++) {
            $modules[8][14 - $i] = $bit($i);
        }
        for ($i = 0; $i < 8; $i++) {
            $modules[8][$size - 1 - $i] = $bit($i);
        }
        for ($i = 8; $i < 15; $i++) {
            $modules[$size - 15 + $i][8] = $bit($i);
        }
    }

    /** @param array<int, array<int, bool>> $modules */
    private function penalty(array $modules, int $size): int
    {
        $score = 0;

        // Aturan 1: run ≥5 modul sewarna di baris/kolom.
        for ($y = 0; $y < $size; $y++) {
            $score += $this->runPenalty($this->line($modules, $y, $size, true));
            $score += $this->runPenalty($this->line($modules, $y, $size, false));
        }

        // Aturan 2: blok 2x2 sewarna.
        for ($y = 0; $y < $size - 1; $y++) {
            for ($x = 0; $x < $size - 1; $x++) {
                $c = $modules[$y][$x];
                if ($c === $modules[$y][$x + 1] && $c === $modules[$y + 1][$x] && $c === $modules[$y + 1][$x + 1]) {
                    $score += 3;
                }
            }
        }

        // Aturan 3: pola mirip finder (10111010000 / 00001011101).
        for ($y = 0; $y < $size; $y++) {
            $score += $this->finderLikePenalty($this->line($modules, $y, $size, true));
            $score += $this->finderLikePenalty($this->line($modules, $y, $size, false));
        }

        // Aturan 4: proporsi gelap menjauhi 50%.
        $dark = 0;
        foreach ($modules as $row) {
            foreach ($row as $m) {
                if ($m) {
                    $dark++;
                }
            }
        }
        $total = $size * $size;
        $percent = $dark * 100 / $total;
        $prev = floor($percent / 5) * 5;
        $next = ceil($percent / 5) * 5;
        $score += (int) (min(abs($prev - 50), abs($next - 50)) / 5 * 10);

        return $score;
    }

    /** @param array<int, array<int, bool>> $modules @return array<int, bool> */
    private function line(array $modules, int $index, int $size, bool $row): array
    {
        $out = [];
        for ($i = 0; $i < $size; $i++) {
            $out[] = $row ? $modules[$index][$i] : $modules[$i][$index];
        }

        return $out;
    }

    /** @param array<int, bool> $line */
    private function runPenalty(array $line): int
    {
        $score = 0;
        $runColor = $line[0];
        $runLength = 1;
        for ($i = 1; $i < count($line); $i++) {
            if ($line[$i] === $runColor) {
                $runLength++;
            } else {
                if ($runLength >= 5) {
                    $score += 3 + ($runLength - 5);
                }
                $runColor = $line[$i];
                $runLength = 1;
            }
        }
        if ($runLength >= 5) {
            $score += 3 + ($runLength - 5);
        }

        return $score;
    }

    /** @param array<int, bool> $line */
    private function finderLikePenalty(array $line): int
    {
        $score = 0;
        $n = count($line);
        for ($i = 0; $i + 11 <= $n; $i++) {
            $window = array_slice($line, $i, 11);
            if ($window === [true, false, true, true, true, false, true, false, false, false, false]
                || $window === [false, false, false, false, true, false, true, true, true, false, true]) {
                $score += 40;
            }
        }

        return $score;
    }
}
