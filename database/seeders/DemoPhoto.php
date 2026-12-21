<?php

namespace Database\Seeders;

use App\Enums\Gender;

/**
 * Pas foto dummy untuk data demo: ilustrasi datar (bukan foto orang), latar biru, rasio 3:4.
 *
 * Warna kulit, rambut, dan jas dipilih dari benih (mis. id mahasiswa) agar setiap mahasiswa tampak berbeda
 * tetapi tetap sama setiap kali dibuat ulang. Digambar 3× lebih besar lalu diperkecil supaya tepinya halus.
 */
final class DemoPhoto
{
    private const W = 600;

    private const H = 800;

    private const S = 3;

    private const SKIN = ['#F2D3B3', '#E8B98F', '#D19A6A', '#A86F45', '#7A4A2A'];

    private const HAIR = ['#1F1A17', '#3B2A20', '#6B4423', '#B88A4A', '#8C3B22'];

    private const SUIT = ['#1F2A44', '#2B2F36', '#3A4A5C', '#4B3F5C'];

    /** Isi berkas PNG 600×800. */
    public static function png(string $seed, ?Gender $gender = null): string
    {
        $h = crc32($seed);
        $skin = self::SKIN[$h % count(self::SKIN)];
        $hair = self::HAIR[intdiv($h, 7) % count(self::HAIR)];
        $suit = self::SUIT[intdiv($h, 53) % count(self::SUIT)];
        $long = $gender === Gender::Female || ($gender === null && $h % 2 === 0);

        $img = imagecreatetruecolor(self::W * self::S, self::H * self::S);

        // latar biru bergradasi
        for ($y = 0; $y < self::H * self::S; $y++) {
            $t = $y / (self::H * self::S);
            imageline($img, 0, $y, self::W * self::S, $y, imagecolorallocate($img,
                (int) (66 - 20 * $t), (int) (118 - 30 * $t), (int) (222 - 30 * $t)));
        }

        $c = fn (string $hex, float $shade = 1.0) => self::color($img, $hex, $shade);
        $ellipse = fn (float $cx, float $cy, float $w, float $h, int $col) => imagefilledellipse($img,
            (int) ($cx * self::S), (int) ($cy * self::S), (int) ($w * self::S), (int) ($h * self::S), $col);
        $poly = fn (array $pts, int $col) => imagefilledpolygon($img, array_map(fn ($v) => (int) ($v * self::S), $pts), $col);
        $rect = fn (float $x1, float $y1, float $x2, float $y2, int $col) => imagefilledrectangle($img,
            (int) ($x1 * self::S), (int) ($y1 * self::S), (int) ($x2 * self::S), (int) ($y2 * self::S), $col);

        // rambut panjang di belakang kepala
        if ($long) {
            $ellipse(300, 320, 372, 410, $c($hair));
            $rect(114, 320, 486, 600, $c($hair));
            $ellipse(300, 600, 344, 84, $c($hair));
        }

        // badan: jas, kemeja, dasi
        $ellipse(300, 880, 720, 620, $c($suit));
        $poly([218, 575, 382, 575, 300, 722], $c('#FFFFFF'));
        if (! $long) {
            $poly([289, 606, 311, 606, 321, 692, 300, 718, 279, 692], $c($suit, 0.7));
        }

        // leher dan telinga
        $rect(255, 440, 345, 570, $c($skin, 0.88));
        $poly([255, 560, 345, 560, 300, 650], $c($skin, 0.88));
        $ellipse(176, 346, 50, 88, $c($skin, 0.95));
        $ellipse(424, 346, 50, 88, $c($skin, 0.95));

        // kepala dan rambut atas
        $ellipse(300, 244, 280, 216, $c($hair));
        $ellipse(300, 330, 250, 310, $c($skin));
        $ellipse(300, 212, 258, 108, $c($hair));
        if ($long) {
            $poly([170, 236, 212, 214, 192, 410, 172, 410], $c($hair));
            $poly([430, 236, 388, 214, 408, 410, 428, 410], $c($hair));
        }

        // wajah: alis, mata, senyum
        imagesetthickness($img, 7 * self::S);
        imageline($img, 236 * self::S, 312 * self::S, 276 * self::S, 307 * self::S, $c($hair, 0.9));
        imageline($img, 324 * self::S, 307 * self::S, 364 * self::S, 312 * self::S, $c($hair, 0.9));
        imagesetthickness($img, 1);
        $ellipse(256, 348, 20, 25, $c('#2A2321'));
        $ellipse(344, 348, 20, 25, $c('#2A2321'));
        $ellipse(300, 414, 68, 32, $c('#8E3B3B'));
        $ellipse(300, 404, 76, 28, $c($skin));

        $out = imagecreatetruecolor(self::W, self::H);
        imagecopyresampled($out, $img, 0, 0, 0, 0, self::W, self::H, self::W * self::S, self::H * self::S);

        ob_start();
        imagepng($out, null, 9);

        return (string) ob_get_clean();
    }

    private static function color(\GdImage $img, string $hex, float $shade): int
    {
        [$r, $g, $b] = sscanf($hex, '#%02x%02x%02x');

        return imagecolorallocate($img, (int) min(255, $r * $shade), (int) min(255, $g * $shade), (int) min(255, $b * $shade));
    }
}
