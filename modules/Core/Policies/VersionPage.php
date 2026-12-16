<?php

namespace Modules\Core\Policies;

use Illuminate\Support\Facades\Gate;
use Modules\Core\Models\Contact;
use Modules\Core\Models\Policy;
use Modules\Core\Models\PolicyVersion;
use Modules\Core\Modules\ModuleRegistry;
use Modules\Core\Settings\SettingDefinition;
use Modules\Core\Settings\SettingRegistry;

/**
 * What a policy version's page shows, worked out here rather than in the view (#220): its settings by
 * module, who entered and reviewed it, how its status shows, and what the person looking may do with it.
 */
class VersionPage
{
    public function __construct(
        private readonly PolicyDrafts $drafts,
        private readonly SettingRegistry $settings,
        private readonly ModuleRegistry $modules,
    ) {}

    /** @return array<string, mixed> the view's variables */
    public function data(Policy $policy, PolicyVersion $version, Contact $viewer): array
    {
        $people = Contact::query()->whereIn('id', collect([$version->created_by, $version->reviewed_by])->filter())->get()->keyBy('id');

        return [
            'policy' => $policy,
            'version' => $version,
            'values' => $version->values(),
            'groups' => $policy->kind === Policy::SETTINGS ? $this->grouped($policy->key) : [],
            'modules' => $this->modules->all(),
            'enteredBy' => $people[$version->created_by]->name ?? null,
            'reviewedBy' => $people[$version->reviewed_by]->name ?? null,
            'statusBadge' => match ($version->status) {
                PolicyVersion::ACCEPTED => 'signed',
                PolicyVersion::DRAFT => 'warn',
                default => 'muted',
            },
            'canReview' => $this->drafts->mayReview($version, $viewer),
            'canWithdraw' => $this->drafts->mayWithdraw($version, $viewer),
            // Someone who may review, looking at their own draft: told why they cannot.
            'ownDraftToReview' => $version->status === PolicyVersion::DRAFT && Gate::forUser($viewer)->allows('review-policies')
                && (int) $version->created_by === (int) $viewer->id,
        ];
    }

    /** @return array<string, list<SettingDefinition>> the policy's settings by module */
    private function grouped(string $policyKey): array
    {
        $groups = [];
        foreach ($this->settings->forPolicy($policyKey) as $definition) {
            $groups[$definition->module][] = $definition;
        }

        return $groups;
    }
}
