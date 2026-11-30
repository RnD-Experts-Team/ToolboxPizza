<?php

namespace Tests\Unit\Courses;

use App\Services\Courses\CourseVideoUploadService as Uploads;
use PHPUnit\Framework\TestCase;

/**
 * The chunk size must fit whatever PHP limits the production server has, with
 * no php.ini change. Pure arithmetic - any ini values can be tried here.
 */
class ChunkSizeTest extends TestCase
{
    private const MB = 1024 * 1024;

    public function test_php_ini_shorthand_is_read_as_bytes(): void
    {
        $this->assertSame(2 * self::MB, Uploads::iniBytes('2M'));
        $this->assertSame(512 * 1024, Uploads::iniBytes('512K'));
        $this->assertSame(1024 ** 3, Uploads::iniBytes('1G'));
        $this->assertSame(8388608, Uploads::iniBytes('8388608'));
        $this->assertSame(2 * self::MB, Uploads::iniBytes(' 2m '));
        $this->assertSame(-1, Uploads::iniBytes('-1'));
        $this->assertSame(-1, Uploads::iniBytes(''));
    }

    public function test_php_defaults_lower_the_chunk_to_upload_max_filesize(): void
    {
        // Stock php.ini: upload_max_filesize=2M, post_max_size=8M.
        $this->assertSame(2 * self::MB, Uploads::fitChunkSize(5 * self::MB, '2M', '8M'));
    }

    public function test_generous_limits_keep_the_configured_size(): void
    {
        $this->assertSame(5 * self::MB, Uploads::fitChunkSize(5 * self::MB, '512M', '550M'));
    }

    public function test_post_max_size_leaves_room_for_the_multipart_envelope(): void
    {
        $size = Uploads::fitChunkSize(5 * self::MB, '8M', '1M');

        $this->assertSame(self::MB - 64 * 1024, $size);
        $this->assertLessThan(self::MB, $size);
    }

    public function test_unlimited_php_settings_do_not_cap_anything(): void
    {
        // post_max_size=0 and upload_max_filesize=-1 both mean "no limit".
        $this->assertSame(5 * self::MB, Uploads::fitChunkSize(5 * self::MB, '-1', '0'));
    }

    public function test_never_above_any_limit_whatever_is_configured(): void
    {
        foreach ([['2M', '8M'], ['8M', '2M'], ['1M', '1M'], ['100M', '3M']] as [$upload, $post]) {
            $size = Uploads::fitChunkSize(50 * self::MB, $upload, $post);

            $this->assertLessThanOrEqual(Uploads::iniBytes($upload), $size, "upload_max_filesize={$upload}");
            $this->assertLessThanOrEqual(Uploads::iniBytes($post) - 64 * 1024, $size, "post_max_size={$post}");
        }
    }

    public function test_a_nonsense_limit_still_leaves_a_usable_chunk(): void
    {
        $this->assertSame(64 * 1024, Uploads::fitChunkSize(5 * self::MB, '1K', '1K'));
    }
}
