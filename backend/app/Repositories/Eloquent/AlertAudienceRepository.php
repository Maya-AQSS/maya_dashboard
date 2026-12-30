<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\DTOs\AlertAudienceDto;
use App\Models\User;
use App\Repositories\Contracts\AlertAudienceRepositoryInterface;
use Generator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

final class AlertAudienceRepository implements AlertAudienceRepositoryInterface
{
    public function cursorRecipientIdsForAudience(AlertAudienceDto $audience): Generator
    {
        if ($audience->notifyAll) {
            foreach (User::query()->where('is_active', true)->select('id')->cursor() as $user) {
                yield (string) $user->id;
            }

            return;
        }

        $query = User::query()
            ->where('is_active', true)
            ->select('users.id');

        $this->applyAudienceConstraint($query, $audience);

        foreach ($query->cursor() as $user) {
            yield (string) $user->id;
        }
    }

    public function constrainToUser(Builder $alerts, string $userId): void
    {
        // Los grupos del usuario están en Odoo: solo se piden si hay alguna alerta que los use.
        $groups = $alerts->clone()->where('audience->notify_all', false)->exists() ? $this->groupsOf($userId) : [];

        $alerts->where(function (Builder $query) use ($groups): void {
            $query->where('audience->notify_all', true);

            foreach ($groups as [$scope, $idKey, $ids]) {
                $query->orWhere(function (Builder $group) use ($scope, $idKey, $ids): void {
                    foreach ($scope as $key => $value) {
                        $group->where("audience->{$key}", $value);
                    }
                    $group->whereIn("audience->{$idKey}", $ids);
                });
            }
        });
    }

    /**
     * Grupos de un usuario activo, con los campos de la audiencia que los señalan.
     *
     * @return list<array{0: array<string, string>, 1: string, 2: list<string>}>
     */
    private function groupsOf(string $userId): array
    {
        if (! User::query()->where('id', $userId)->where('is_active', true)->exists()) {
            return [];
        }

        $ids = fn (string $table, string $column): array => DB::table($table)
            ->where('user_id', $userId)
            ->pluck($column)
            ->map(fn (mixed $id): string => (string) $id)
            ->all();

        return [
            [['audience_kind' => 'team'], 'audience_team_id', $ids('team_members', 'team_id')],
            [['audience_kind' => 'academic', 'academic_level' => 'study_type'], 'audience_study_type_id', $ids('user_study_types', 'study_type_id')],
            [['audience_kind' => 'academic', 'academic_level' => 'study'], 'audience_study_id', $ids('user_studies', 'study_id')],
            [['audience_kind' => 'academic', 'academic_level' => 'module'], 'audience_module_id', $ids('user_course_modules', 'module_id')],
        ];
    }

    /**
     * @param  Builder<User>  $query
     */
    private function applyAudienceConstraint($query, AlertAudienceDto $audience): void
    {
        if ($audience->audienceKind === 'team' && $audience->audienceTeamId !== null) {
            $query->whereExists(function ($sub) use ($audience): void {
                $sub->select(DB::raw('1'))
                    ->from('team_members')
                    ->whereColumn('team_members.user_id', 'users.id')
                    ->where('team_members.team_id', $audience->audienceTeamId);
            });

            return;
        }

        if ($audience->audienceKind !== 'academic') {
            $query->whereRaw('1 = 0');

            return;
        }

        match ($audience->academicLevel) {
            'study_type' => $query->whereExists(function ($sub) use ($audience): void {
                $sub->select(DB::raw('1'))
                    ->from('user_study_types')
                    ->whereColumn('user_study_types.user_id', 'users.id')
                    ->where('user_study_types.study_type_id', $audience->audienceStudyTypeId);
            }),
            'study' => $query->whereExists(function ($sub) use ($audience): void {
                $sub->select(DB::raw('1'))
                    ->from('user_studies')
                    ->whereColumn('user_studies.user_id', 'users.id')
                    ->where('user_studies.study_id', $audience->audienceStudyId);
            }),
            'module' => $query->whereExists(function ($sub) use ($audience): void {
                $sub->select(DB::raw('1'))
                    ->from('user_course_modules')
                    ->whereColumn('user_course_modules.user_id', 'users.id')
                    ->where('user_course_modules.module_id', $audience->audienceModuleId);
            }),
            default => $query->whereRaw('1 = 0'),
        };
    }
}
