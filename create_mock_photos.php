<?php
declare(strict_types=1);

/**
 * Quick script to generate mock photos for local development.
 * Run: php create_mock_photos.php
 */

$mockDir = __DIR__ . '/mock_photos';

// Create directory structure
$dirs = ['', '/Vacation', '/Family', '/Vacation/2024'];
foreach ($dirs as $d) {
    mkdir($mockDir . $d, 0755, true);
}

// Helper to create a colored PNG with text
function createImage(string $path, int $r, int $g, int $b, string $text, int $w = 800, int $h = 600): void {
    $img = imagecreatetruecolor($w, $h);
    $bg = imagecolorallocate($img, $r, $g, $b);
    imagefill($img, 0, 0, $bg);

    // Add a subtle gradient overlay
    for ($y = 0; $y < $h; $y++) {
        $alpha = (int) ($y / $h * 30);
        $color = imagecolorallocate($img, $r - $alpha, $g - $alpha, $b - $alpha);
        imageline($img, 0, $y, $w, $y, $color);
    }

    // Add text
    $textColor = imagecolorallocate($img, 255, 255, 255);
    $shadowColor = imagecolorallocate($img, 0, 0, 0);

    if (function_exists('imagettftext')) {
        $fontSize = 36;
        $bbox = imagettfbbox($fontSize, 0, '', $text);
        $textW = $bbox[2] - $bbox[0];
        $textH = $bbox[1] - $bbox[5];
        $x = ($w - $textW) / 2;
        $y = ($h - $textH) / 2;
        imagettftext($img, $fontSize, 0, $x + 2, $y + 2, $shadowColor, '', $text);
        imagettftext($img, $fontSize, 0, $x, $y, $textColor, '', $text);
    } else {
        $font = 5;
        $textW = imagefontwidth($font) * strlen($text);
        $textH = imagefontheight($font);
        $x = ($w - $textW) / 2;
        $y = ($h - $textH) / 2;
        imagestring($img, $font, $x + 1, $y + 1, $text, $shadowColor);
        imagestring($img, $font, $x, $y, $text, $textColor);
    }

    imagepng($img, $path);
    imagedestroy($img);
}

// Root folder images
createImage($mockDir . '/Welcome.png', 220, 80, 80, 'Welcome');
createImage($mockDir . '/Portrait.png', 80, 120, 220, 'Portrait');
createImage($mockDir . '/Selfie.png', 180, 80, 220, 'Selfie');
createImage($mockDir . '/Notes.png', 100, 200, 120, 'Notes');

// Vacation folder
createImage($mockDir . '/Vacation/Sunset.png', 255, 160, 40, 'Sunset');
createImage($mockDir . '/Vacation/Beach.png', 40, 160, 255, 'Beach Day');
createImage($mockDir . '/Vacation/Mountain.png', 60, 180, 100, 'Mountain View');

// Vacation/2024 subfolder
createImage($mockDir . '/Vacation/2024/Summer1.png', 255, 200, 60, 'Summer 2024');
createImage($mockDir . '/Vacation/2024/Summer2.png', 60, 200, 255, 'Pool Day');

// Family folder
createImage($mockDir . '/Family/Birthday.png', 255, 130, 180, 'Birthday');
createImage($mockDir . '/Family/Group.png', 255, 190, 80, 'Group Photo');
createImage($mockDir . '/Family/Holiday.png', 80, 200, 80, 'Holiday');

echo "Created mock photos in: " . realpath($mockDir) . "\n";
echo "Structure:\n";
$iterator = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($mockDir, RecursiveDirectoryIterator::SKIP_DOTS),
    RecursiveIteratorIterator::SELF_FIRST
);
foreach ($iterator as $file) {
    $depth = str_repeat('  ', $iterator->getDepth());
    echo $depth . ($file->isDir() ? '[DIR] ' : '  ') . $file->getFilename() . "\n";
}
