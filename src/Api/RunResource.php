<?php

declare(strict_types=1);

namespace ErnestDefoe\Encore\Api;

use ErnestDefoe\Encore\Run;
use Flarum\Api\Context;
use Flarum\Api\Endpoint;
use Flarum\Api\Resource\AbstractDatabaseResource;
use Flarum\Api\Schema;
use Flarum\Api\Sort\SortColumn;
use Flarum\Discussion\Discussion;
use Flarum\Http\SlugManager;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Tobyz\JsonApiServer\Context as BaseContext;

/**
 * The `encore-runs` type: the run log, newest first, read-only, for schedule managers.
 *
 * @extends AbstractDatabaseResource<Run>
 */
class RunResource extends AbstractDatabaseResource
{
    public function __construct(private readonly SlugManager $slugs)
    {
    }

    public function type(): string
    {
        return 'encore-runs';
    }

    public function model(): string
    {
        return Run::class;
    }

    /** @param Builder<Run> $query */
    public function scope(Builder $query, BaseContext $context): void
    {
        if (! $context->getActor()->can(ScheduleResource::PERMISSION)) {
            // Nothing for anyone else (Laravel compiles an empty whereIn to a false condition).
            $query->whereIn('id', []);
        }
    }

    public function endpoints(): array
    {
        return [
            Endpoint\Index::make()
                ->authenticated()
                ->can(ScheduleResource::PERMISSION)
                // Only a discussion the viewer may see lends the log its link.
                ->eagerLoadWhere('discussion', fn (BelongsTo $query, Context $context) => $query->whereVisibleTo($context->getActor()))
                ->defaultSort('-createdAt')
                ->paginate(20, 50),
        ];
    }

    public function fields(): array
    {
        return [
            Schema\Integer::make('scheduleId'),
            Schema\Str::make('title'),
            Schema\Str::make('status'),
            Schema\Str::make('message')->nullable(),
            Schema\Integer::make('missed'),
            Schema\Boolean::make('manual')->get(fn (Run $run): bool => str_starts_with($run->slot_key, 'manual ')),
            Schema\DateTime::make('slotAt'),
            Schema\DateTime::make('createdAt'),
            Schema\Integer::make('discussionId')->nullable(),
            Schema\Str::make('discussionSlug')
                ->nullable()
                ->get(fn (Run $run): ?string => $run->discussion instanceof Discussion
                    ? $this->slugs->forResource(Discussion::class)->toSlug($run->discussion)
                    : null),
        ];
    }

    /** @return list<SortColumn> */
    public function sorts(): array
    {
        return [SortColumn::make('createdAt')];
    }
}
