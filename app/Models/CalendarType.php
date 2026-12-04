<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * One entry of the calendar's "Type" list (Inspection, Delivery, …), kept by
 * the super admin.
 *
 * Deleting is soft: the type leaves the list, but the events that used it
 * still show its name.
 */
class CalendarType extends Model
{
    use SoftDeletes;

    protected $fillable = ['name'];
}
