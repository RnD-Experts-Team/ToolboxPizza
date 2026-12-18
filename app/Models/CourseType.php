<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * One entry of the course "Type" list (Meeting, Training, …), kept by HQ.
 *
 * Deleting is soft: the type leaves the list and can no longer be picked, but
 * the courses that used it still show its name.
 */
class CourseType extends Model
{
    use SoftDeletes;

    protected $fillable = ['name'];

    /** @return array{id: int, name: string} */
    public function present(): array
    {
        return ['id' => (int) $this->id, 'name' => $this->name];
    }
}
