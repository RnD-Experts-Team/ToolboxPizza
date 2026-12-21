<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\CalendarEvent;
use App\Models\CalendarEventPerson;
use App\Models\CalendarEventStore;
use App\Models\CalendarTask;
use App\Models\CalendarTaskAssignment;
use App\Models\Store;
use App\Models\User;
use App\Models\UserStoreRole;
use App\Services\ToolboxEvents\ToolboxOutboxService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The calendar's own events, tasks and reminders.
 *
 *   GET  /v1/calendar/people?q=                      who can be chosen for scope = people (store managers)
 *   POST /v1/calendar/events                         create a plain event or a reminder
 *   POST /v1/calendar/tasks                          create a task (its own route: pizzasys guards it)
 *                                                    both take `calendar_type_id`, the "Type", from GET /v1/calendar/types
 *   GET  /v1/calendar/events/{id}                    details
 *   POST /v1/calendar/events/{id}/cancel             creator only (?stores= or ?users= for some only)
 *   POST /v1/calendar/tasks/{id}/{action}?stores=X   start | submit | approve | return, in store X
 *   POST /v1/calendar/tasks/{id}/{start|submit}      a people task: the caller's own part
 *   POST /v1/calendar/tasks/{id}/{approve|return}?user=N   a people task: that person's part
 *   POST /v1/calendar/tasks/{id}/{done|reopen}       a private task (no stores)
 *
 * `scope` says who it is for: `custom` the stores sent, `public` every store,
 * `private` only its creator — no stores at all, `people` the store managers
 * sent in `people` (user ids) — no stores either; each of them gets a bell
 * notification (not in production: the calendar is not launched there yet).
 *
 * Who may call what — including who may make a public or private one — is
 * pizzasys's decision, as everywhere in this service. The stores travel as
 * `stores` (body on create, query on task actions) so the rule can check every
 * one of them. What only this service can know is checked here: a reminder or a
 * private event or task is its creator's alone, and only the creator reviews a
 * task.
 *
 * Dates and times are UTC.
 */
class CalendarEventController extends Controller
{
    private const MAX_STORES = 50;

    private const MAX_PEOPLE = 50;

    /** The role whose holders can be chosen for scope = people (compared lower-case, `_` = space). */
    private const PEOPLE_ROLE = 'store manager';

    /**
     * GET /v1/calendar/people?q=ahm — the store managers, to choose from for
     * scope = people. Each with the stores they manage ("all" = every store).
     */
    public function people(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));

        $users = User::query()
            ->select('id', 'name')
            ->whereIn('id', $this->managerRoles()->select('user_id'))
            ->when($q !== '', fn ($w) => $w->where('name', 'like', '%' . addcslashes($q, '%_\\') . '%'))
            ->orderBy('name')
            ->limit(100)
            ->get();

        // user_store_roles holds stores.id (NULL = every store); this answer
        // has always named stores by code, with 'all' for every store.
        $stores = $this->managerRoles()
            ->whereIn('user_store_roles.user_id', $users->modelKeys())
            ->leftJoin('stores', 'stores.id', '=', 'user_store_roles.store_id')
            ->get(['user_store_roles.user_id', 'stores.store_number'])
            ->groupBy('user_id');

        return response()->json(['data' => $users->map(fn (User $u) => [
            'id'     => (int) $u->id,
            'name'   => $u->name,
            'stores' => $stores->get($u->id, collect())->map(fn ($r) => $r->store_number ?? 'all')->unique()->sort()->values()->all(),
        ])->values()->all()]);
    }

    /** POST /v1/calendar/events — a plain event or a reminder. A task goes to POST /v1/calendar/tasks. */
    public function store(Request $request): JsonResponse
    {
        if ($request->input('type') === 'task') {
            // Refused, not quietly accepted: pizzasys guards tasks on their own route only.
            throw ValidationException::withMessages(['type' => 'Create a task with POST /v1/calendar/tasks.']);
        }

        return $this->create($request);
    }

    /**
     * POST /v1/calendar/tasks — a task: the same body as an event (`type` may be
     * left out), the same answer. pizzasys decides who may (create calendar tasks).
     */
    public function storeTask(Request $request): JsonResponse
    {
        $request->merge(['type' => 'task']);

        return $this->create($request);
    }

    private function create(Request $request): JsonResponse
    {
        $data = $request->validate([
            'type'        => ['required', Rule::in(CalendarEvent::TYPES)],
            'title'       => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:2000'],
            // The "Type": one of the list (GET /v1/calendar/types), optional. Free text is no longer taken.
            'calendar_type_id' => ['exclude_if:type,reminder', 'nullable', 'integer', Rule::exists('calendar_types', 'id')->whereNull('deleted_at')],
            'category'    => ['prohibited'],
            'priority'    => ['nullable', Rule::in(['low', 'medium', 'high', 'urgent'])],
            'link'        => ['nullable', 'string', 'max:255'],

            // events and tasks: stores (a list or "a,b") only for a custom scope
            'scope'       => ['exclude_if:type,reminder', 'nullable', Rule::in(CalendarEvent::SCOPES)],
            'stores'      => ['exclude_if:type,reminder', 'required_if:scope,custom', 'required_without:scope', 'prohibited_if:scope,public', 'prohibited_if:scope,private', 'prohibited_if:scope,people'],
            // scope = people only: user ids of store managers
            'people'      => ['exclude_if:type,reminder', 'required_if:scope,people', 'prohibited_unless:scope,people', 'array', 'min:1', 'max:' . self::MAX_PEOPLE],
            'people.*'    => ['integer', 'distinct'],
            'date'        => ['exclude_if:type,reminder', 'required', 'date_format:Y-m-d'],
            'start_time'  => ['exclude_if:type,reminder', 'nullable', 'date_format:H:i'],
            'end_time'    => ['exclude_if:type,reminder', 'nullable', 'date_format:H:i', 'after:start_time'],

            // tasks only; left out = no proof, reviewed by the creator
            'task'                 => ['prohibited_unless:type,task', 'nullable', 'array'],
            'task.proof'           => ['nullable', Rule::in(CalendarTask::PROOFS)],
            'task.requires_review' => ['nullable', 'boolean'],

            // reminders only: exactly one of in_minutes / remind_at
            'reminder'              => ['required_if:type,reminder', 'prohibited_unless:type,reminder', 'array'],
            'reminder.in_minutes'   => ['exclude_unless:type,reminder', 'required_without:reminder.remind_at', 'prohibits:reminder.remind_at', 'integer', 'min:1', 'max:525600'],
            'reminder.remind_at'    => ['exclude_unless:type,reminder', 'required_without:reminder.in_minutes', 'date', 'after:now', 'before:+1 year'],
            'reminder.target_ref'   => ['nullable', 'string', 'max:120'],
            'reminder.target_title' => ['nullable', 'string', 'max:120'],
            'reminder.target_link'  => ['nullable', 'string', 'max:255'],
        ]);

        $userId = (int) $request->user()->id;

        if ($data['type'] === 'reminder') {
            return response()->json(['data' => $this->createReminder($data, $userId)], 201);
        }

        $scope = $data['scope'] ?? 'custom';
        $private = $scope === 'private';

        $storeIds = match ($scope) {
            'public'            => $this->allStores(),
            'private', 'people' => [],
            default             => $this->resolveStores($data['stores']),
        };
        $people = $scope === 'people' ? $this->resolvePeople($data['people']) : [];

        if ($data['type'] === 'task') {
            $deadline = $this->deadline($data['date'], $data['start_time'] ?? null);
            if ($deadline->isPast()) {
                throw ValidationException::withMessages(['date' => 'The deadline is already in the past.']);
            }
        }

        $event = DB::transaction(function () use ($data, $userId, $storeIds, $scope, $private, $people) {
            $event = CalendarEvent::query()->create([
                'type'        => $data['type'],
                'title'       => $data['title'],
                'description' => $data['description'] ?? null,
                'calendar_type_id' => $data['calendar_type_id'] ?? null,
                'priority'    => $data['priority'] ?? 'medium',
                'scope'       => $scope,
                'date'        => $data['date'],
                'start_time'  => $data['start_time'] ?? null,
                'end_time'    => $data['end_time'] ?? null,
                'link'        => $data['link'] ?? null,
                'created_by'  => $userId,
            ]);

            if ($event->type === 'task') {
                // A private task is only done or not done: no proof, nobody to review it.
                $event->task()->create([
                    'proof'           => $private ? 'none' : ($data['task']['proof'] ?? 'none'),
                    'requires_review' => $private ? false : ($data['task']['requires_review'] ?? true),
                ]);
            }

            foreach ($storeIds as $storeId) {
                $row = $event->stores()->create(['store_id' => $storeId]);
                if ($event->type === 'task') {
                    $row->assignment()->create(['status' => 'open']);
                }
            }

            foreach ($people as $personId) {
                $event->people()->create(['user_id' => $personId, 'status' => $event->type === 'task' ? 'open' : null]);
            }
            if ($people !== []) {
                $this->tellPeople($event, $people, $userId);
            }

            return $event;
        });

        return response()->json(['data' => $this->present($event->fresh())], 201);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        return response()->json(['data' => $this->present($this->find($request, $id))]);
    }

    /**
     * POST /v1/calendar/events/{id}/cancel[?stores=03795-00001,…]
     *
     * With `stores`: cancelled in those stores only, it stays in the others —
     * a task's assignment there becomes `cancelled` (an approved one stays done),
     * a plain event simply leaves those stores. Once nothing is left anywhere,
     * the whole event is cancelled. Without `stores` (and always for a private
     * event or a reminder): cancelled everywhere, as before.
     */
    public function cancel(Request $request, int $id): JsonResponse
    {
        $event = $this->find($request, $id);
        abort_unless((int) $event->created_by === (int) $request->user()->id, 403, 'Only the creator can cancel this.');
        abort_if($event->isCancelled(), 422, 'Already cancelled.');

        $numbers = trim((string) $request->query('stores', ''));
        if ($numbers !== '' && $event->stores()->exists()) {
            return $this->cancelInStores($event, $this->resolveStores($numbers));
        }
        $users = trim((string) $request->query('users', ''));
        if ($users !== '' && $event->isForPeople()) {
            return $this->cancelForPeople($event, $users);
        }

        DB::transaction(function () use ($event) {
            $event->update(['cancelled_at' => now()]);

            // Tasks: every store and person not already finished. Reminders: never fire.
            CalendarTaskAssignment::query()
                ->whereIn('calendar_event_store_id', $event->stores()->pluck('id'))
                ->whereIn('status', [...CalendarTaskAssignment::OPEN, 'submitted'])
                ->update(['status' => 'cancelled']);
            $event->people()
                ->whereIn('status', [...CalendarTaskAssignment::OPEN, 'submitted'])
                ->update(['status' => 'cancelled']);

            $event->reminder()->whereIn('status', ['scheduled', 'sent'])->update(['status' => 'cancelled']);
        });

        return response()->json(['data' => $this->present($event->fresh())]);
    }

    /** cancel() for some stores only. */
    private function cancelInStores(CalendarEvent $event, array $storeIds): JsonResponse
    {
        $rows = $event->stores()->with('assignment')->whereIn('store_id', $storeIds)->get();
        if ($rows->count() !== count($storeIds)) {
            throw ValidationException::withMessages(['stores' => "This {$event->type} is not in every store sent."]);
        }

        DB::transaction(function () use ($event, $rows) {
            if ($event->type === 'task') {
                // Each of those stores not already finished; an approved one stays done.
                $changed = CalendarTaskAssignment::query()
                    ->whereIn('calendar_event_store_id', $rows->modelKeys())
                    ->whereIn('status', [...CalendarTaskAssignment::OPEN, 'submitted'])
                    ->update(['status' => 'cancelled']);
                if ($changed === 0) {
                    throw ValidationException::withMessages(['stores' => 'Nothing to cancel there: already done or cancelled.']);
                }

                // Every store cancelled: the task is cancelled.
                $left = CalendarTaskAssignment::query()
                    ->whereIn('calendar_event_store_id', $event->stores()->pluck('id'))
                    ->where('status', '!=', 'cancelled')
                    ->exists();
            } else {
                // A plain event just leaves those stores.
                CalendarEventStore::query()->whereIn('id', $rows->modelKeys())->delete();
                $left = $event->stores()->exists();
            }

            if (! $left) {
                $event->update(['cancelled_at' => now()]);
            }
        });

        return response()->json(['data' => $this->present($event->fresh())]);
    }

    /** cancel() for some of a people event's people only (?users=12,13) — as cancelInStores. */
    private function cancelForPeople(CalendarEvent $event, string $users): JsonResponse
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', explode(',', $users)))));
        $rows = $event->people()->whereIn('user_id', $ids)->get();
        if ($ids === [] || $rows->count() !== count($ids)) {
            throw ValidationException::withMessages(['users' => "This {$event->type} is not for every person sent."]);
        }

        DB::transaction(function () use ($event, $rows) {
            if ($event->type === 'task') {
                // Each of them not already finished; an approved one stays done.
                $changed = CalendarEventPerson::query()
                    ->whereIn('id', $rows->modelKeys())
                    ->whereIn('status', [...CalendarTaskAssignment::OPEN, 'submitted'])
                    ->update(['status' => 'cancelled']);
                if ($changed === 0) {
                    throw ValidationException::withMessages(['users' => 'Nothing to cancel there: already done or cancelled.']);
                }
                $left = $event->people()->where('status', '!=', 'cancelled')->exists();
            } else {
                // A plain event just stops being theirs.
                CalendarEventPerson::query()->whereIn('id', $rows->modelKeys())->delete();
                $left = $event->people()->exists();
            }

            if (! $left) {
                $event->update(['cancelled_at' => now()]);
            }
        });

        return response()->json(['data' => $this->present($event->fresh())]);
    }

    /** POST /v1/calendar/tasks/{id}/{action}?stores=03795-00001 — or {done|reopen} for a private task */
    public function taskAction(Request $request, int $id, string $action): JsonResponse
    {
        abort_unless(in_array($action, ['start', 'submit', 'approve', 'return', 'done', 'reopen'], true), 404);

        $event = CalendarEvent::query()->with('task')->where('type', 'task')->findOrFail($id);
        $userId = (int) $request->user()->id;
        abort_if($event->isPrivate() && (int) $event->created_by !== $userId, 404);
        abort_if($event->isForPeople() && ! $event->involves($userId), 404);
        abort_if($event->isCancelled(), 422, 'This task was cancelled.');

        // A private task has no stores: it is done, or it is not.
        if ($event->isPrivate() !== in_array($action, ['done', 'reopen'], true)) {
            throw ValidationException::withMessages(['action' => $event->isPrivate()
                ? 'A private task is only marked done or reopened.'
                : "'{$action}' is only for a private task."]);
        }
        if ($event->isPrivate()) {
            $isDone = $event->task->done_at !== null;
            if ($isDone === ($action === 'done')) {
                throw ValidationException::withMessages(['status' => $isDone ? 'Already done.' : 'It is not done.']);
            }
            $event->task->update(['done_at' => $action === 'done' ? now() : null]);

            return response()->json(['data' => $this->present($event->fresh())]);
        }

        $isCreator = (int) $event->created_by === $userId;

        if ($event->isForPeople()) {
            // start / submit: the caller's own part. approve / return: the creator, for ?user=N.
            if (in_array($action, ['start', 'submit'], true)) {
                $assignment = $event->people()->where('user_id', $userId)->first();
                abort_unless($assignment, 403, 'This task is not assigned to you.');
            } else {
                abort_unless($isCreator, 403, 'Only the creator reviews this task.');
                $assignment = $event->people()->where('user_id', (int) $request->query('user', 0))->first()
                    ?? throw ValidationException::withMessages(['user' => 'Send one of the people on this task in `user`.']);
            }
        } else {
            $storeIds = $this->resolveStores($request->query('stores', ''));
            abort_unless(count($storeIds) === 1, 422, 'Send exactly one store in `stores`.');

            $assignment = CalendarTaskAssignment::query()
                ->whereHas('eventStore', fn ($q) => $q->where('calendar_event_id', $event->id)->where('store_id', $storeIds[0]))
                ->firstOrFail();
        }

        switch ($action) {
            case 'start':
                $this->transition($assignment, ['open', 'returned'], ['status' => 'in_progress', 'started_at' => now()]);
                break;

            case 'submit':
                $data = $request->validate(['note' => [$event->task->proof === 'note' ? 'required' : 'nullable', 'string', 'max:2000']]);
                $this->transition($assignment, CalendarTaskAssignment::OPEN, [
                    // No review wanted: done the moment it is submitted.
                    'status'          => $event->task->requires_review ? 'submitted' : 'approved',
                    'submitted_at'    => now(),
                    'submitted_late'  => $this->deadline($event->date->toDateString(), $event->start_time)->isPast(),
                    'completion_note' => $data['note'] ?? null,
                    'return_reason'   => null,
                ] + ($event->isForPeople() ? [] : ['submitted_by' => $userId])); // a person's row is that person's own
                break;

            case 'approve':
                abort_unless($isCreator, 403, 'Only the creator reviews this task.');
                $this->transition($assignment, ['submitted'], ['status' => 'approved', 'reviewed_at' => now(), 'reviewed_by' => $userId]);
                break;

            case 'return':
                abort_unless($isCreator, 403, 'Only the creator reviews this task.');
                $data = $request->validate(['reason' => ['required', 'string', 'max:255']]);
                $this->transition($assignment, ['submitted'], [
                    'status' => 'returned', 'reviewed_at' => now(), 'reviewed_by' => $userId, 'return_reason' => $data['reason'],
                ]);
                break;
        }

        return response()->json(['data' => $this->present($event->fresh())]);
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    private function createReminder(array $data, int $userId): array
    {
        $at = isset($data['reminder']['in_minutes'])
            ? now()->addMinutes((int) $data['reminder']['in_minutes'])
            : Carbon::parse($data['reminder']['remind_at'])->utc();

        $event = DB::transaction(function () use ($data, $userId, $at) {
            $event = CalendarEvent::query()->create([
                'type'        => 'reminder',
                'title'       => $data['title'],
                'description' => $data['description'] ?? null,
                'priority'    => $data['priority'] ?? 'medium',
                'scope'       => 'private', // a reminder is its owner's alone
                'date'        => $at->toDateString(),
                'start_time'  => $at->format('H:i:s'),
                'link'        => $data['link'] ?? null,
                'created_by'  => $userId,
            ]);

            $event->reminder()->create([
                'user_id'      => $userId,
                'remind_at'    => $at,
                'target_ref'   => $data['reminder']['target_ref'] ?? null,
                'target_title' => $data['reminder']['target_title'] ?? null,
                'target_link'  => $data['reminder']['target_link'] ?? null,
                'status'       => 'scheduled',
            ]);

            return $event;
        });

        return $this->present($event->fresh());
    }

    /**
     * A reminder, or a private event or task, is its owner's alone; a people
     * one is its creator's and its people's. Anyone else gets 404, as if it did
     * not exist.
     */
    private function find(Request $request, int $id): CalendarEvent
    {
        $event = CalendarEvent::query()->with('reminder')->findOrFail($id);
        $me = (int) $request->user()->id;

        abort_if(
            ($event->type === 'reminder' && (int) $event->reminder?->user_id !== $me)
                || ($event->isPrivate() && (int) $event->created_by !== $me)
                || ($event->isForPeople() && ! $event->involves($me)),
            404
        );

        return $event;
    }

    /**
     * A public event's stores: every store this service knows, at this moment —
     * a store opened later does not get it.
     *
     * @return array<int, int>
     */
    private function allStores(): array
    {
        return Store::query()->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * Store numbers → store ids. Unknown numbers are refused: pizzasys drops what
     * it cannot resolve instead of refusing it, so they would otherwise pass.
     *
     * @return array<int, int>
     */
    private function resolveStores(mixed $value): array
    {
        $numbers = is_array($value) ? $value : explode(',', (string) $value);
        $numbers = array_values(array_unique(array_filter(array_map(fn ($v) => trim((string) $v), $numbers))));

        if ($numbers === [] || count($numbers) > self::MAX_STORES) {
            throw ValidationException::withMessages(['stores' => 'Send 1 to ' . self::MAX_STORES . ' store numbers.']);
        }

        $ids = Store::query()->whereIn('store_number', $numbers)->pluck('id', 'store_number');
        $unknown = array_values(array_diff($numbers, $ids->keys()->all()));
        if ($unknown !== []) {
            throw ValidationException::withMessages(['stores' => 'Unknown store: ' . implode(', ', $unknown) . '.']);
        }

        return $ids->values()->map(fn ($id) => (int) $id)->all();
    }

    /** A task's deadline: its date and time, or the end of that day. UTC. */
    private function deadline(string $date, ?string $time): Carbon
    {
        return $time
            ? Carbon::parse("{$date} {$time}", 'UTC')
            : Carbon::parse($date, 'UTC')->endOfDay();
    }

    /** Store managers' role grants (role_name compared lower-case, `_` read as a space). */
    private function managerRoles(): Builder
    {
        return UserStoreRole::query()
            ->where('user_store_roles.active', true)
            ->whereRaw("LOWER(REPLACE(user_store_roles.role_name, '_', ' ')) = ?", [self::PEOPLE_ROLE]);
    }

    /**
     * The user ids sent in `people`, each one a store manager we know. Anyone
     * else is refused: they would never see it.
     *
     * @return array<int, int>
     */
    private function resolvePeople(array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        $known = User::query()->whereIn('id', $ids)->whereIn('id', $this->managerRoles()->select('user_id'))->pluck('id')->map(fn ($id) => (int) $id)->all();
        $unknown = array_values(array_diff($ids, $known));
        if ($unknown !== []) {
            throw ValidationException::withMessages(['people' => 'Not a store manager: ' . implode(', ', $unknown) . '.']);
        }

        return $ids;
    }

    /**
     * The bell for each person given an event or task (not the creator, who
     * knows). Written to the outbox in the same transaction, so a create that
     * rolls back tells nobody. Off in production, like the reminders: the
     * calendar is not launched there yet.
     */
    private function tellPeople(CalendarEvent $event, array $people, int $creatorId): void
    {
        $to = array_values(array_diff($people, [$creatorId]));
        if ($to === [] || app()->isProduction()) {
            return;
        }

        $isTask = $event->type === 'task';
        $when = $event->date->toDateString() . ($event->start_time ? ' ' . substr($event->start_time, 0, 5) . ' UTC' : '');
        $from = User::query()->whereKey($creatorId)->value('name') ?? 'Someone';

        app(ToolboxOutboxService::class)->notify($to, [
            'type'       => 'calendar_assigned',
            'title'      => ($isTask ? 'New task: ' : 'New event: ') . Str::limit($event->title, 80),
            'body'       => Str::limit($from, 60) . ($isTask ? ' gave you a task, due ' : ' added you to an event on ') . $when . '.',
            'action_url' => '/toolbox/calendar/' . $event->id,
        ]);
    }

    /** Move an assignment only from the states it may leave, or refuse. */
    private function transition(Model $assignment, array $from, array $changes): void
    {
        if (! in_array($assignment->status, $from, true)) {
            throw ValidationException::withMessages([
                'status' => "Cannot do that while the task is '{$assignment->status}'.",
            ]);
        }

        $assignment->update($changes);
    }

    /** @return array<string, mixed> */
    private function present(CalendarEvent $event): array
    {
        $event->loadMissing(['task', 'reminder', 'calendarType', 'stores.store:id,store_number', 'stores.assignment', 'people.user:id,name']);
        // The creator sees everyone's part; each person only their own.
        $me = (int) auth()->id();
        $seeAll = (int) $event->created_by === $me;

        return [
            'id'           => $event->id,
            'type'         => $event->type,
            'title'        => $event->title,
            'description'  => $event->description,
            // the type's name (an older event: its free text), and the type itself
            'category'     => $event->typeName(),
            'calendar_type' => $event->calendar_type_id ? [
                'id'      => (int) $event->calendar_type_id,
                'name'    => $event->calendarType?->name,
                'deleted' => $event->calendarType?->trashed() ?? false,
            ] : null,
            'priority'     => $event->priority,
            'scope'        => $event->scope ?? 'custom',
            'date'         => $event->date->toDateString(),
            'start_time'   => $event->start_time ? substr($event->start_time, 0, 5) : null,
            'end_time'     => $event->end_time ? substr($event->end_time, 0, 5) : null,
            'link'         => $event->link,
            'created_by'   => (int) $event->created_by,
            'cancelled_at' => $event->cancelled_at?->toIso8601String(),
            'task'         => $event->task ? [
                'proof'           => $event->task->proof,
                'requires_review' => $event->task->requires_review,
                'done_at'         => $event->task->done_at?->toIso8601String(), // private tasks only
            ] : null,
            'reminder'     => $event->reminder ? [
                'remind_at'    => $event->reminder->remind_at->toIso8601String(),
                'status'       => $event->reminder->status,
                'target_ref'   => $event->reminder->target_ref,
                'target_title' => $event->reminder->target_title,
                'target_link'  => $event->reminder->target_link,
            ] : null,
            'stores'       => $event->stores->map(fn (CalendarEventStore $s) => [
                'store'      => $s->store?->store_number,
                'assignment' => $s->assignment ? [
                    'status'          => $s->assignment->status,
                    'submitted_at'    => $s->assignment->submitted_at?->toIso8601String(),
                    'submitted_late'  => $s->assignment->submitted_late,
                    'completion_note' => $s->assignment->completion_note,
                    'return_reason'   => $s->assignment->return_reason,
                ] : null,
            ])->values()->all(),
            // scope = people; [] otherwise
            'people'       => $event->people
                ->filter(fn (CalendarEventPerson $p) => $seeAll || (int) $p->user_id === $me)
                ->map(fn (CalendarEventPerson $p) => [
                    'user_id'    => (int) $p->user_id,
                    'name'       => $p->user?->name,
                    'assignment' => $p->status === null ? null : [
                        'status'          => $p->status,
                        'submitted_at'    => $p->submitted_at?->toIso8601String(),
                        'submitted_late'  => $p->submitted_late,
                        'completion_note' => $p->completion_note,
                        'return_reason'   => $p->return_reason,
                    ],
                ])->values()->all(),
        ];
    }
}
