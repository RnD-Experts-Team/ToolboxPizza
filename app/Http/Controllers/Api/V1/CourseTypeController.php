<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\CourseType;
use App\Services\Courses\CourseAnnouncementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The course "Type" list (Meeting, Training, …).
 *
 *   GET    /v1/course-types          the list (the course form's dropdown, the list filter)
 *                                    — `manage courses` or `view course reports`
 *   POST   /v1/course-types          add       ─┐
 *   POST   /v1/course-types/{id}     rename     ├ `manage courses`
 *   DELETE /v1/course-types/{id}     delete    ─┘
 *
 * A rename shows on every course that uses the type. A delete is soft: the type
 * leaves the list and can no longer be picked, but the courses that used it
 * keep showing its name. Adding a name that was deleted brings that type back.
 * Names are unique, ignoring case. Same rules as the calendar's Type list.
 */
class CourseTypeController extends Controller
{
    public function __construct(private readonly CourseAnnouncementService $announcements) {}

    public function index(): JsonResponse
    {
        return response()->json(['data' => CourseType::query()->orderBy('name')->get()->map(fn (CourseType $t) => $t->present())->all()]);
    }

    public function store(Request $request): JsonResponse
    {
        $name = $this->name($request);

        $same = CourseType::withTrashed()->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->first();
        if ($same && ! $same->trashed()) {
            throw ValidationException::withMessages(['name' => 'This type already exists.']);
        }
        if ($same) {
            // A deleted type of that name comes back (its courses are named again by it).
            DB::transaction(function () use ($same, $name) {
                $same->restore();
                $same->update(['name' => $name]);
                // The name may differ in case; its courses' announcements carry it.
                $this->announcements->refreshType($same);
            });

            return response()->json(['data' => $same->present()], 201);
        }

        return response()->json(['data' => CourseType::query()->create(['name' => $name])->present()], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $type = CourseType::query()->findOrFail($id);
        $name = $this->name($request);

        $taken = CourseType::withTrashed()->whereKeyNot($type->id)->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->exists();
        if ($taken) {
            throw ValidationException::withMessages(['name' => 'Another type has this name.']);
        }
        // The announcements of its courses carry the type's name.
        DB::transaction(function () use ($type, $name) {
            $type->update(['name' => $name]);
            $this->announcements->refreshType($type);
        });

        return response()->json(['data' => $type->present()]);
    }

    public function destroy(int $id): JsonResponse
    {
        CourseType::query()->findOrFail($id)->delete();

        return response()->json(null, 204);
    }

    private function name(Request $request): string
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:40']]);
        $name = trim((string) preg_replace('/\s+/u', ' ', $data['name']));
        if ($name === '') {
            throw ValidationException::withMessages(['name' => 'The name is empty.']);
        }

        return $name;
    }
}
