<?php

declare(strict_types=1);

$dir = dirname(__DIR__).'/public/icons';
if (! is_dir($dir)) {
    mkdir($dir, 0755, true);
}

foreach ([192, 512] as $size) {
    $image = imagecreatetruecolor($size, $size);
    imagesavealpha($image, true);
    $background = imagecolorallocatealpha($image, 13, 110, 253, 0);
    imagefill($image, 0, 0, $background);

    $white = imagecolorallocate($image, 255, 255, 255);
    $font = 5;
    $text = 'B';
    $textWidth = imagefontwidth($font) * strlen($text);
    $textHeight = imagefontheight($font);
    imagestring($image, $font, intdiv($size - $textWidth, 2), intdiv($size - $textHeight, 2), $text, $white);

    imagepng($image, $dir.'/icon-'.$size.'.png');
    imagedestroy($image);
}

echo "icons ok\n";
