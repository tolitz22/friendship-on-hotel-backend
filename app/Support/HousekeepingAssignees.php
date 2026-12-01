<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Hotel;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** The legacy primary assignee remains authoritative for unassigned/claim checks. */
final class HousekeepingAssignees
{
    public static function whereAssigned(Builder $query, int|string $userId, string $alias = 't'): Builder
    {
        return $query->where(function (Builder $match) use ($userId, $alias): void {
            $match->where($alias.'.assigned_user_id', $userId)
                ->orWhereExists(function (Builder $extra) use ($userId, $alias): void {
                    $extra->selectRaw('1')->from('housekeeping_additional_assignees as ha')
                        ->whereColumn('ha.hotel_id', $alias.'.hotel_id')->whereColumn('ha.task_id', $alias.'.id')
                        ->where('ha.user_id', $userId);
                });
        });
    }

    /** One row per assigned person, with a null row for an unassigned task. */
    public static function roster(Hotel $hotel): Builder
    {
        $primary = DB::table('housekeeping_tasks')->where('hotel_id', $hotel->id)
            ->select('id as task_id', 'assigned_user_id as user_id');
        return $primary->unionAll(DB::table('housekeeping_additional_assignees')->where('hotel_id', $hotel->id)
            ->select('task_id', 'user_id'));
    }

    public static function ids(object $task): array
    {
        if ($task->assigned_user_id === null) {
            return [];
        }
        return [(string) $task->assigned_user_id, ...DB::table('housekeeping_additional_assignees')
            ->where('hotel_id', $task->hotel_id)->where('task_id', $task->id)
            ->orderBy('user_id')->pluck('user_id')->map(fn ($id) => (string) $id)->all()];
    }

    public static function normalize(Hotel $hotel, array $input): array
    {
        $ids = array_key_exists('assignedUserIds', $input)
            ? array_map('strval', $input['assignedUserIds'])
            : (isset($input['assignedUserId']) ? [(string) $input['assignedUserId']] : []);
        if (array_key_exists('assignedUserIds', $input) && array_key_exists('assignedUserId', $input)
            && ($ids[0] ?? null) !== (isset($input['assignedUserId']) ? (string) $input['assignedUserId'] : null)) {
            throw ValidationException::withMessages(['assignedUserIds' => ['The primary assignee must match the first selected staff member.']]);
        }
        foreach ($ids as $id) {
            TaskStaffAccess::verifyAssignee($hotel, (int) $id, 'housekeeping');
        }
        if ($ids === []) {
            return [];
        }
        $primary = array_shift($ids);
        sort($ids, SORT_NUMERIC);
        return [$primary, ...$ids];
    }

    public static function sync(Hotel $hotel, int $taskId, array $ids): void
    {
        DB::table('housekeeping_additional_assignees')->where('hotel_id', $hotel->id)->where('task_id', $taskId)->delete();
        $extra = array_slice($ids, 1);
        if ($extra !== []) {
            DB::table('housekeeping_additional_assignees')->insert(array_map(fn ($id) => [
                'hotel_id' => $hotel->id, 'task_id' => $taskId, 'user_id' => $id,
            ], $extra));
        }
    }

    /** Batch-load names for list responses, avoiding a query per task. */
    public static function attach(Hotel $hotel, iterable $tasks): void
    {
        $rows = collect($tasks);
        if ($rows->isEmpty()) {
            return;
        }
        $members = DB::query()->fromSub(self::roster($hotel), 'roster')
            ->join('users', 'users.id', '=', 'roster.user_id')
            ->whereIn('roster.task_id', $rows->pluck('id')->all())
            ->select('roster.task_id', 'users.id', 'users.name')->orderBy('users.id')->get()->groupBy('task_id');
        foreach ($rows as $row) {
            $team = $members->get($row->id, collect());
            $row->assigned_team = $team->sortBy(fn ($member) => (string) $member->id === (string) $row->assigned_user_id ? 0 : 1)
                ->map(fn ($member) => ['id' => (string) $member->id, 'name' => $member->name])->values()->all();
        }
    }
}
