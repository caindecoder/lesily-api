<?php

namespace App\Foundation\Notifications\UseCases\Interactors;

use App\Models\User;
use Carbon\CarbonPeriod;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use App\Foundation\Notifications\Enums\NotificationType;
use App\Foundation\Notifications\Values\NotificationInbox;
use App\Foundation\Notifications\UseCases\Commands\ListNotificationsCommand;

class ListNotificationsInteractor
{
    public function execute(ListNotificationsCommand $listNotificationsCommand, User $actor): NotificationInbox
    {
        /** @var list<string> $liveCompanyIds */
        $liveCompanyIds = $actor->companies()->pluck('companies.id')->all();

        return new NotificationInbox(
            $this->visibleNotifications($actor, $liveCompanyIds)
                ->when($listNotificationsCommand->unread === true, fn (Builder $builder): Builder => $builder->whereNull('read_at'))
                ->when($listNotificationsCommand->notificationType, fn (Builder $builder, NotificationType $notificationType): Builder => $builder->where('data->notification_type', $notificationType))
                ->when($listNotificationsCommand->within, fn (Builder $builder, CarbonPeriod $carbonPeriod): Builder => $builder
                    ->where('created_at', '>=', $carbonPeriod->getStartDate())
                    ->where('created_at', '<', $carbonPeriod->getIncludedEndDate()->toImmutable()->addDay()))
                ->reorder()
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->paginate(perPage: $listNotificationsCommand->perPage ?? 15, page: $listNotificationsCommand->page ?? 1),
            $this->visibleNotifications($actor, $liveCompanyIds)->whereNull('read_at')->count(),
        );
    }

    /**
     * The person's own notices that belong to no company or to a company they are still a member of.
     *
     * @param  list<string>  $liveCompanyIds
     * @return MorphMany<DatabaseNotification, User>
     */
    protected function visibleNotifications(User $actor, array $liveCompanyIds): MorphMany
    {
        return $actor->notifications()
            ->where(fn (Builder $builder): Builder => $builder
                ->whereNull('company_id')
                ->orWhereIn('company_id', $liveCompanyIds));
    }
}
