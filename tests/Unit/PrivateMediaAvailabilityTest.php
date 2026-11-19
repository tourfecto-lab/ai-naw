<?php
use PHPUnit\Framework\TestCase;

// PrivateMedia/GeneratedMediaFiles بيستخدموا ROOT_PATH؛ لو الملف ده اتشغّل لوحده (--testsuite Unit) ممكن ما يكونش متعرّف
if (!defined('ROOT_PATH')) {
    define('ROOT_PATH', dirname(__DIR__, 2));
}

/** ملف النتيجة لازم يكون موجود على قرص السيرفر قبل "مكتملة"، والواجهة تعرف لو الملف ناقص. */
class PrivateMediaAvailabilityTest extends TestCase
{
    private array $created = [];

    protected function tearDown(): void
    {
        foreach ($this->created as $f) { @unlink($f); }
    }

    public function testMissingFileIsNotAvailable(): void
    {
        $this->assertFalse(PrivateMedia::available('/uploads/media/media_999999_deadbeef.jpg'));
        $this->assertFalse(PrivateMedia::available(''));
        $this->assertFalse(PrivateMedia::available(null));
        $this->assertFalse(PrivateMedia::available('/etc/passwd'));
    }

    public function testWrittenFileIsAvailable(): void
    {
        $path = GeneratedMediaFiles::write(999991, 'x', 'jpg');
        $this->created[] = PrivateMedia::directory() . '/' . basename($path);
        $this->assertTrue(PrivateMedia::available($path));
    }

    public function testPublicItemFlagsCompletedRowsWithoutFile(): void
    {
        $row = ['id' => 5, 'status' => 'completed', 'file_path' => '/uploads/media/media_5_aaaaaaaa.jpg', 'thumbnail_path' => '/uploads/media/media_5_aaaaaaaa.jpg'];
        $this->assertTrue(GenerationOptions::publicItem($row)['file_missing']);
        $this->assertFalse(GenerationOptions::publicItem(['status' => 'generating'] + $row)['file_missing']);
        $this->assertFalse(GenerationOptions::publicItem(['deleted_at' => '2026-01-01'] + $row)['file_missing']);
    }

    public function testPublicItemNotFlaggedWhenFileExists(): void
    {
        $path = GeneratedMediaFiles::write(999992, 'x', 'jpg');
        $this->created[] = PrivateMedia::directory() . '/' . basename($path);
        $this->assertFalse(GenerationOptions::publicItem(['id' => 6, 'status' => 'completed', 'file_path' => $path])['file_missing']);
    }
}
