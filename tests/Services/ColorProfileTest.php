<?php

declare(strict_types=1);

use App\Services\Imaging\ColorProfile;
use PHPUnit\Framework\TestCase;

final class ColorProfileTest extends TestCase
{
    public function testGdOutputKeepsTheSourceProfile(): void
    {
        $source = tempnam(sys_get_temp_dir(), 'cimaise_icc_');
        $target = tempnam(sys_get_temp_dir(), 'cimaise_icc_');
        try {
            $image = imagecreatetruecolor(8, 8);
            imagejpeg($image, $source);
            imagejpeg($image, $target);
            $icc = "ICC_PROFILE\0\x01\x01" . ColorProfile::srgb();
            $bytes = (string) file_get_contents($source);
            file_put_contents($source, substr($bytes, 0, 2) . "\xFF\xE2" . pack('n', strlen($icc) + 2) . $icc . substr($bytes, 2));

            ColorProfile::copyJpegProfile($source, $target);

            self::assertStringContainsString($icc, (string) file_get_contents($target));
            self::assertNotFalse(imagecreatefromjpeg($target));
        } finally {
            @unlink($source);
            @unlink($target);
        }
    }

    public function testWideGamutPixelsAreConverted(): void
    {
        $p3 = '/System/Library/ColorSync/Profiles/Display P3.icc';
        if (!class_exists(Imagick::class) || !is_file($p3)) {
            self::markTestSkipped('needs Imagick and a Display P3 profile');
        }
        if (!str_contains(implode(' ', Imagick::getConfigureOptions('DELEGATES')), 'lcms')) {
            self::markTestSkipped('Imagick without lcms');
        }
        $image = new Imagick();
        $image->newImage(8, 8, new ImagickPixel('rgb(200,40,40)'));
        $image->setImageFormat('png');
        $image->profileImage('icc', (string) file_get_contents($p3));

        self::assertNull(ColorProfile::convertToSrgb($image));
        $pixel = $image->getImagePixelColor(2, 2)->getColor();
        self::assertEqualsWithDelta(218, $pixel['r'], 1);
        self::assertEqualsWithDelta(0, $pixel['g'], 1);
        self::assertEqualsWithDelta(26, $pixel['b'], 1);
    }
}
