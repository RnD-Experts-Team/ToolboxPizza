<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One lower quality of a course video ("480p"), on the same private disk as
 * the original: course-videos/transcoded/{videoId}/{quality}.mp4.
 */
class CourseVideoQuality extends Model
{
    protected $fillable = ['course_video_id', 'quality', 'path', 'size_bytes'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['size_bytes' => 'integer'];
    }

    /** @return BelongsTo<CourseVideo, $this> */
    public function video(): BelongsTo
    {
        return $this->belongsTo(CourseVideo::class, 'course_video_id');
    }

    /** "720p" → 720, for sorting best first. */
    public function height(): int
    {
        return (int) $this->quality;
    }
}
