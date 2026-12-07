<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * An assembled MP4 on the private disk (config toolbox.courses.video_disk).
 * Played only through a signed URL.
 */
class CourseVideo extends Model
{
    protected $fillable = [
        'path',
        'file_name',
        'mime_type',
        'size_bytes',
        'duration_seconds',
        'width',
        'height',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'size_bytes' => 'integer',
            'duration_seconds' => 'integer',
            'width' => 'integer',
            'height' => 'integer',
        ];
    }

    /**
     * The lesson using it, soft-deleted ones included: a removed lesson's video
     * still backs the history of who watched it.
     *
     * @return HasOne<CourseLesson, $this>
     */
    public function lesson(): HasOne
    {
        return $this->hasOne(CourseLesson::class, 'video_id')->withTrashed();
    }
}
