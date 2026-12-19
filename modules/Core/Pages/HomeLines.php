<?php

namespace Modules\Core\Pages;

use Illuminate\Support\Facades\Gate;
use Modules\Core\CoreServiceProvider;
use Modules\Core\Models\Contact;
use Modules\Core\Models\PolicyVersion;
use Modules\Core\Models\RemovalRequest;

/**
 * Core's own waiting jobs on the home page's roles card (#396): policy drafts that need a second person, and
 * removal requests to prepare or confirm. Each shows only to someone who may act on it, and only when there is one.
 */
final class HomeLines
{
    public static function register(PageSlots $slots): void
    {
        $slots->add('home.roles', CoreServiceProvider::KEY, 'core::home.policies', function (array $context) {
            $viewer = $context['viewer'];
            if (! $viewer instanceof Contact || Gate::forUser($viewer)->denies('review-policies')) {
                return null;
            }
            // A person may not review their own draft.
            $count = PolicyVersion::query()->where('status', PolicyVersion::DRAFT)->where('created_by', '!=', $viewer->id)->count();

            return $count === 0 ? null : ['count' => $count];
        });

        $slots->add('home.roles', CoreServiceProvider::KEY, 'core::home.removals', function (array $context) {
            $viewer = $context['viewer'];
            if (! $viewer instanceof Contact || Gate::forUser($viewer)->denies('remove-personal-data')) {
                return null;
            }
            // Asked and not yet prepared, or prepared by someone else (the preparer may not confirm).
            $count = RemovalRequest::query()
                ->where(fn ($q) => $q->where('status', RemovalRequest::ASKED)
                    ->orWhere(fn ($q) => $q->where('status', RemovalRequest::PREPARED)->where('prepared_by', '!=', $viewer->id)))
                ->count();

            return $count === 0 ? null : ['count' => $count];
        });
    }
}
