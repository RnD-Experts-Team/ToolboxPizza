<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\CalendarType;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * The calendar's "Type" list (Inspection, Delivery, …).
 *
 *   GET    /v1/calendar/types          the list, for the create form's dropdown — everyone
 *   POST   /v1/calendar/types          add       ─┐
 *   POST   /v1/calendar/types/{id}     rename     ├ the super admin: pizzasys's rule
 *   DELETE /v1/calendar/types/{id}     delete    ─┘  (`administer calendar types`, held by no role)
 *
 * A rename shows on every event that uses the type. A delete is soft: the type
 * leaves the list and can no longer be picked, but the events that used it keep
 * showing its name. Adding a name that was deleted brings that type back.
 * Names are unique, ignoring case.
 */
class CalendarTypeController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(['data' => CalendarType::query()->orderBy('name')->get()->map(fn (CalendarType $t) => $this->present($t))->all()]);
    }

    public function store(Request $request): JsonResponse
    {
        $name = $this->name($request);

        $same = CalendarType::withTrashed()->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->first();
        if ($same && ! $same->trashed()) {
            throw ValidationException::withMessages(['name' => 'This type already exists.']);
        }
        if ($same) {
            // A deleted type of that name comes back (its events are named again by it).
            $same->restore();
            $same->update(['name' => $name]);

            return response()->json(['data' => $this->present($same)], 201);
        }

        return response()->json(['data' => $this->present(CalendarType::query()->create(['name' => $name]))], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $type = CalendarType::query()->findOrFail($id);
        $name = $this->name($request);

        $taken = CalendarType::withTrashed()->whereKeyNot($type->id)->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->exists();
        if ($taken) {
            throw ValidationException::withMessages(['name' => 'Another type has this name.']);
        }
        $type->update(['name' => $name]);

        return response()->json(['data' => $this->present($type)]);
    }

    public function destroy(int $id): JsonResponse
    {
        CalendarType::query()->findOrFail($id)->delete();

        return response()->json(null, 204);
    }

    private function name(Request $request): string
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:40']]);
        $name = trim(preg_replace('/\s+/u', ' ', $data['name']));
        if ($name === '') {
            throw ValidationException::withMessages(['name' => 'The name is empty.']);
        }

        return $name;
    }

    /** @return array{id: int, name: string} */
    private function present(CalendarType $type): array
    {
        return ['id' => (int) $type->id, 'name' => $type->name];
    }
}
