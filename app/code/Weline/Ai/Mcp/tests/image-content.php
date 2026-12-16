<?php

declare(strict_types=1);

require __DIR__ . '/../src/ImageContent.php';

use LearningMcp\ImageContent;

$failures = 0;
$check = static function (bool $ok, string $label) use (&$failures): void {
    if ($ok) {
        echo "ok: {$label}\n";
        return;
    }
    $failures++;
    fwrite(STDERR, "FAIL: {$label}\n");
};

// Large noisy PNG: must be downscaled and re-encoded under the caps.
$w = 2400;
$h = 1600;
$im = imagecreatetruecolor($w, $h);
mt_srand(42);
for ($i = 0; $i < 300; $i++) {
    $color = imagecolorallocate($im, mt_rand(0, 255), mt_rand(0, 255), mt_rand(0, 255));
    imagefilledrectangle($im, mt_rand(0, $w - 1), mt_rand(0, $h - 1), mt_rand(0, $w - 1), mt_rand(0, $h - 1), $color);
}
$tmp = tempnam(sys_get_temp_dir(), 'mcp_img_') . '.png';
imagepng($im, $tmp);
imagedestroy($im);

$maxBytes = ImageContent::DEFAULT_MAX_BYTES;
$res = ImageContent::prepare($tmp, 1024, $maxBytes);
$check($res['byte_size'] <= $maxBytes, 'byte_size <= ' . $maxBytes);
$check(max($res['width'], $res['height']) <= 1024, 'longest edge <= 1024');
$check(in_array($res['mimeType'], ['image/webp', 'image/jpeg'], true), 'mime is webp or jpeg');
$check(strlen((string) base64_decode($res['data'], true)) === $res['byte_size'], 'base64 payload length matches byte_size');
$check($res['source_mime'] === 'image/png', 'source mime detected as png');
@unlink($tmp);

// Small image: stays within caps, no upscale.
$small = imagecreatetruecolor(40, 30);
imagefilledrectangle($small, 0, 0, 40, 30, imagecolorallocate($small, 10, 120, 200));
$tmp2 = tempnam(sys_get_temp_dir(), 'mcp_img_') . '.png';
imagepng($small, $tmp2);
imagedestroy($small);
$res2 = ImageContent::prepare($tmp2, 1024, $maxBytes);
$check($res2['width'] <= 40 && $res2['height'] <= 30, 'small image not upscaled');
$check($res2['byte_size'] <= $maxBytes, 'small image under cap');
@unlink($tmp2);

// Unsupported input.
$tmp3 = tempnam(sys_get_temp_dir(), 'mcp_txt_');
file_put_contents($tmp3, 'not an image');
$threw = false;
try {
    ImageContent::prepare($tmp3, 1024, $maxBytes);
} catch (RuntimeException) {
    $threw = true;
}
$check($threw, 'non-image rejected');
@unlink($tmp3);

exit($failures === 0 ? 0 : 1);
