<?php

namespace App\Models;

use App\Enums\CourseVideoTranscodeStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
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
        'transcode_status',
        'transcode_token',
        'transcode_secret_hash',
        'transcode_requested_at',
        'transcode_finished_at',
        'transcode_error',
    ];

    /** Never in any JSON: the hash of the callback secret. */
    protected $hidden = ['transcode_secret_hash'];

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
            'transcode_status' => CourseVideoTranscodeStatus::class,
            'transcode_requested_at' => 'datetime',
            'transcode_finished_at' => 'datetime',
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

    /**
     * Its lower qualities, best first.
     *
     * @return HasMany<CourseVideoQuality, $this>
     */
    public function qualities(): HasMany
    {
        return $this->hasMany(CourseVideoQuality::class)->orderByRaw('CAST(quality AS UNSIGNED) DESC');
    }
}
