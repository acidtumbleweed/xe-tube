<?php
// Draws icon.png (512 px): a TV screen with a play mark, in xe-tube's red. php bin/icon.php
$n = 512;
$s = 4; // drawn 4× and scaled down for smooth edges
$W = $n * $s;
$im = imagecreatetruecolor($W, $W);
imagesavealpha($im, true);
imagealphablending($im, false);
imagefill($im, 0, 0, imagecolorallocatealpha($im, 0, 0, 0, 127));
imagealphablending($im, true);
$round = function ($x1, $y1, $x2, $y2, $r, $col) use ($im) {
    imagefilledrectangle($im, $x1 + $r, $y1, $x2 - $r, $y2, $col);
    imagefilledrectangle($im, $x1, $y1 + $r, $x2, $y2 - $r, $col);
    foreach ([[$x1 + $r, $y1 + $r], [$x2 - $r, $y1 + $r], [$x1 + $r, $y2 - $r], [$x2 - $r, $y2 - $r]] as [$cx, $cy])
        imagefilledellipse($im, $cx, $cy, $r * 2, $r * 2, $col);
};
// Background: a vertical gradient from coral to red, rounded.
$mask = imagecreatetruecolor($W, $W);
for ($y = 0; $y < $W; $y++) {
    $t = $y / $W;
    $c = imagecolorallocate($im, (int)(255 - 10 * $t), (int)(122 - 70 * $t), (int)(89 - 20 * $t));
    imageline($mask, 0, $y, $W, $y, $c);
}
$tmp = imagecreatetruecolor($W, $W);
imagesavealpha($tmp, true);
imagealphablending($tmp, false);
imagefill($tmp, 0, 0, imagecolorallocatealpha($tmp, 0, 0, 0, 127));
$white = imagecolorallocate($tmp, 255, 255, 255);
imagealphablending($tmp, true);
$r = 110 * $s;
imagefilledrectangle($tmp, $r, 0, $W - $r, $W, $white);
imagefilledrectangle($tmp, 0, $r, $W, $W - $r, $white);
foreach ([[$r, $r], [$W - $r, $r], [$r, $W - $r], [$W - $r, $W - $r]] as [$cx, $cy])
    imagefilledellipse($tmp, $cx, $cy, $r * 2, $r * 2, $white);
for ($y = 0; $y < $W; $y++)
    for ($x = 0; $x < $W; $x += 1) {
        if ((imagecolorat($tmp, $x, $y) >> 24 & 0x7F) === 127) continue;
        imagesetpixel($im, $x, $y, imagecolorat($mask, $x, $y));
    }
// The screen: dark, rounded, with a play triangle.
$dark = imagecolorallocate($im, 13, 15, 20);
$round(84 * $s, 116 * $s, 428 * $s, 372 * $s, 36 * $s, $dark);
// Legs of the TV.
$leg = imagecolorallocate($im, 13, 15, 20);
imagesetthickness($im, 22 * $s);
imageline($im, 190 * $s, 372 * $s, 160 * $s, 420 * $s, $leg);
imageline($im, 322 * $s, 372 * $s, 352 * $s, 420 * $s, $leg);
imagesetthickness($im, 1);
$tri = imagecolorallocate($im, 255, 255, 255);
imagefilledpolygon($im, [220 * $s, 186 * $s, 220 * $s, 302 * $s, 316 * $s, 244 * $s], $tri);
$out = imagecreatetruecolor($n, $n);
imagesavealpha($out, true);
imagealphablending($out, false);
imagefill($out, 0, 0, imagecolorallocatealpha($out, 0, 0, 0, 127));
imagecopyresampled($out, $im, 0, 0, 0, 0, $n, $n, $W, $W);
$root = dirname(__DIR__);
imagepng($out, "$root/icon.png", 9);
copy("$root/icon.png", "$root/public/icon.png");
echo "icon.png\n";
