<?php

namespace Modules\Core\Policies;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Core\Models\Contact;
use Modules\Core\Models\Policy;
use Modules\Core\Models\PolicyVersion;
use Modules\Core\Models\PolicyVersionSetting;
use Modules\Core\Settings\SettingRegistry;
use Modules\Core\Settings\SettingValueRules;
use Modules\Core\Support\BendDate;
use RuntimeException;
use Throwable;

/**
 * Creates drafts of a policy, checks them, and lets a second person accept or reject them.
 * Every record is saved through its model, so each step is in the audit trail.
 */
class PolicyDrafts
{
    public function __construct(private readonly PolicyRegistry $registry, private readonly SettingRegistry $settings) {}

    /**
     * @param  array{adopted_on?: mixed, adopted_by?: mixed, in_effect_from?: mixed, note?: mixed}  $fields
     * @param  array<string, mixed>  $values  setting key => value (settings policies only)
     */
    public function draft(Policy $policy, array $fields, array $values, ?UploadedFile $file, Contact $author): PolicyVersion
    {
        Gate::forUser($author)->authorize('draft-policies');

        $today = BendDate::todayString();
        $errors = $this->checkFields($fields, $file, $policy, $today);

        // The file is stored before the transaction, under a name of its own, so no disk work holds the audit
        // trail's head (CLAUDE.md rule 14, #322); it is removed again if the draft is not saved.
        $path = null;
        if ($file !== null && $errors === []) {
            $path = $file->storeAs("policies/{$policy->key}", 'version-'.Str::uuid()->toString().'.pdf', 'local');
            if ($path === false) {
                throw new RuntimeException("The policy file could not be saved under policies/{$policy->key}. Nothing was recorded; try again.");
            }
        }

        try {
            return $this->saveDraft($policy, $fields, $values, $path, $author, $errors, $today);
        } catch (Throwable $e) {
            if ($path !== null) {
                Storage::disk('local')->delete($path);
            }
            throw $e;
        }
    }

    /**
     * @param  array{adopted_on?: mixed, adopted_by?: mixed, in_effect_from?: mixed, note?: mixed}  $fields
     * @param  array<string, mixed>  $values
     * @param  array<string, list<string>>  $errors
     */
    private function saveDraft(Policy $policy, array $fields, array $values, ?string $path, Contact $author, array $errors, string $today): PolicyVersion
    {
        return DB::transaction(function () use ($policy, $fields, $values, $path, $author, $errors, $today) {
            // Lock the policy so two drafts cannot be saved at once.
            $locked = Policy::query()->lockForUpdate()->findOrFail($policy->id);

            $start = (string) ($fields['in_effect_from'] ?? '');
            if (! isset($errors['in_effect_from']) && $start < $today && ! self::mayStartInPast($locked)) {
                $errors['in_effect_from'][] = 'The start date must be today or later. Only the first version of a policy may start in the past.';
            }

            if ($locked->versions()->where('status', PolicyVersion::DRAFT)->exists()) {
                $errors['draft'][] = 'This policy already has a draft. Withdraw or review it before entering another.';
            }

            $inEffectFrom = (string) ($fields['in_effect_from'] ?? '');
            $clean = [];
            if ($locked->kind === Policy::SETTINGS) {
                [$clean, $valueErrors] = $this->checkValues($locked, $values, $inEffectFrom, $errors);
                $errors = array_merge($errors, $valueErrors);
            }

            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }

            $number = ((int) $locked->versions()->max('number')) + 1;

            $version = new PolicyVersion;
            $version->policy_id = $locked->id;
            $version->number = $number;
            $version->status = PolicyVersion::DRAFT;
            $version->adopted_on = $fields['adopted_on'];
            $version->adopted_by = trim((string) $fields['adopted_by']);
            $version->in_effect_from = $inEffectFrom;
            $version->note = trim((string) $fields['note']);
            $version->file_path = $path;
            $version->created_by = $author->id;
            $version->save();

            foreach ($clean as $key => $value) {
                $line = new PolicyVersionSetting;
                $line->policy_version_id = $version->id;
                $line->setting_key = $key;
                $line->value = $value;
                $line->save();
            }

            return $version;
        }, 3);
    }

    public function accept(PolicyVersion $version, Contact $reviewer): void
    {
        Gate::forUser($reviewer)->authorize('review-policies');

        DB::transaction(function () use ($version, $reviewer) {
            $locked = $this->lockDraft($version);
            $this->refuseOwn($locked, $reviewer, 'accept');

            $today = BendDate::todayString();
            $from = $locked->in_effect_from->toDateString();
            if ($from < $today && ! self::mayStartInPast($locked->policy)) {
                throw ValidationException::withMessages(['draft' => "This draft's start date has passed. Reject it and enter a new draft with a later date."]);
            }

            $clash = PolicyVersion::query()
                ->where('policy_id', $locked->policy_id)
                ->where('status', PolicyVersion::ACCEPTED)
                ->whereDate('in_effect_from', $from)
                ->first();
            if ($clash !== null) {
                throw ValidationException::withMessages(['draft' => "Version {$clash->number} of this policy already takes effect on {$from}."]);
            }

            $policy = $locked->policy;
            // A setting may have been defined since the draft was entered (#177).
            if ($policy->kind === Policy::SETTINGS) {
                $missing = array_diff_key(
                    array_column(array_map(fn ($d) => ['key' => $d->key, 'label' => $d->label], $this->settings->forPolicy($policy->key)), 'label', 'key'),
                    $locked->values(),
                );
                if ($missing !== []) {
                    throw ValidationException::withMessages(['draft' => 'This draft has no value for '.implode(', ', $missing).', which was added since it was entered. Reject it and enter a new draft.']);
                }
            }
            $problem = $this->wholeDraftProblem($policy, $locked->values(), $from);
            if ($problem !== null) {
                throw ValidationException::withMessages(['draft' => $problem]);
            }

            $locked->status = PolicyVersion::ACCEPTED;
            $locked->reviewed_by = $reviewer->id;
            $locked->accepted_on = $today;
            $locked->save();
        }, 3);
    }

    public function reject(PolicyVersion $version, Contact $reviewer, string $reason): void
    {
        Gate::forUser($reviewer)->authorize('review-policies');
        $reason = $this->reason($reason, 'Give a reason for rejecting this draft.');

        DB::transaction(function () use ($version, $reviewer, $reason) {
            $locked = $this->lockDraft($version);
            $this->refuseOwn($locked, $reviewer, 'reject');

            $locked->status = PolicyVersion::REJECTED;
            $locked->reviewed_by = $reviewer->id;
            $locked->status_reason = $reason;
            $locked->save();
        }, 3);
    }

    public function withdraw(PolicyVersion $version, Contact $actor, string $reason): void
    {
        $reason = $this->reason($reason, 'Give a reason for withdrawing this version.');

        DB::transaction(function () use ($version, $actor, $reason) {
            Policy::query()->lockForUpdate()->findOrFail($version->policy_id);
            $locked = PolicyVersion::query()->lockForUpdate()->findOrFail($version->id);

            if ($locked->status === PolicyVersion::DRAFT) {
                Gate::forUser($actor)->authorize('draft-policies');
                if ((int) $locked->created_by !== (int) $actor->id) {
                    throw ValidationException::withMessages(['draft' => 'Only the author can withdraw a draft.']);
                }
            } elseif ($locked->status === PolicyVersion::ACCEPTED) {
                Gate::forUser($actor)->authorize('draft-policies');
                if ($locked->in_effect_from->toDateString() <= BendDate::todayString()) {
                    throw ValidationException::withMessages(['draft' => 'This version is already in effect and can no longer be withdrawn.']);
                }
            } else {
                throw ValidationException::withMessages(['draft' => 'Only a draft, or an accepted version that has not taken effect, can be withdrawn.']);
            }

            $locked->status = PolicyVersion::WITHDRAWN;
            $locked->status_reason = $reason;
            $locked->save();
        }, 3);
    }

    /** Whether $reviewer may accept or reject $version: a draft, and someone who may review but did not enter it. */
    public function mayReview(PolicyVersion $version, Contact $reviewer): bool
    {
        return $version->status === PolicyVersion::DRAFT
            && Gate::forUser($reviewer)->allows('review-policies')
            && (int) $version->created_by !== (int) $reviewer->id;
    }

    /** Whether $actor may withdraw $version: their own draft, or an accepted version that has not taken effect. */
    public function mayWithdraw(PolicyVersion $version, Contact $actor): bool
    {
        if (! Gate::forUser($actor)->allows('draft-policies')) {
            return false;
        }

        return match ($version->status) {
            PolicyVersion::DRAFT => (int) $version->created_by === (int) $actor->id,
            PolicyVersion::ACCEPTED => $version->in_effect_from->toDateString() > BendDate::todayString(),
            default => false,
        };
    }

    /**
     * The first version of a policy may start in the past: nothing has been
     * in force before it, so no period, bill or signature can change. Once a
     * version is accepted, every later one starts today or later.
     */
    public static function mayStartInPast(Policy $policy): bool
    {
        return ! $policy->versions()->where('status', PolicyVersion::ACCEPTED)->exists();
    }

    private function checkFields(array $fields, ?UploadedFile $file, Policy $policy, string $today): array
    {
        $validator = Validator::make(
            ['adopted_on' => $fields['adopted_on'] ?? null, 'adopted_by' => $fields['adopted_by'] ?? null, 'in_effect_from' => $fields['in_effect_from'] ?? null, 'note' => $fields['note'] ?? null, 'file' => $file],
            [
                'adopted_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.$today],
                'adopted_by' => ['required', 'string', 'max:120'],
                'in_effect_from' => ['required', 'date_format:Y-m-d'],
                'note' => ['required', 'string', 'max:500'],
                'file' => [$policy->kind === Policy::DOCUMENT ? 'required' : 'nullable', 'mimes:pdf', 'max:20480'],
            ],
            [
                'adopted_on.required' => 'Give the date the policy was adopted.',
                'adopted_on.date_format' => 'Give the adoption date as year-month-day.',
                'adopted_on.before_or_equal' => 'The adoption date cannot be in the future.',
                'adopted_by.required' => 'Say which body adopted it.',
                'in_effect_from.required' => 'Give the date the policy takes effect.',
                'in_effect_from.date_format' => 'Give the start date as year-month-day.',
                'note.required' => 'Name the decision this comes from.',
                'file.required' => 'A document policy needs its file.',
                'file.mimes' => 'The file must be a PDF.',
                'file.max' => 'The file must be 20 MB or smaller.',
            ],
        );

        return $validator->fails() ? $validator->errors()->toArray() : [];
    }

    /** @return array{0: array<string, string>, 1: array<string, array<int, string>>} */
    private function checkValues(Policy $policy, array $values, string $inEffectFrom, array $earlier): array
    {
        $errors = [];
        $clean = [];
        $definitions = $this->settings->forPolicy($policy->key);

        foreach ($definitions as $definition) {
            $key = $definition->key;
            if (! array_key_exists($key, $values)) {
                $errors["values.{$key}"][] = "{$definition->label} needs a value.";

                continue;
            }
            $raw = $values[$key];
            if ($raw !== null && ! is_scalar($raw)) {
                $errors["values.{$key}"][] = "{$definition->label} is not a valid value.";

                continue;
            }
            $validator = Validator::make(['value' => $raw], ['value' => SettingValueRules::rules($definition)], [], ['value' => $definition->label]);
            if ($validator->fails()) {
                $errors["values.{$key}"][] = $validator->errors()->first('value');

                continue;
            }
            $value = SettingValueRules::normalise($definition, (string) ($raw ?? ''));
            $clean[$key] = $value;

            if ($definition->check !== null && ! isset($earlier['in_effect_from'])) {
                $problem = ($definition->check)($value, $inEffectFrom);
                if ($problem !== null) {
                    $errors["values.{$key}"][] = $problem;
                }
            }
        }

        if ($errors === [] && ! isset($earlier['in_effect_from'])) {
            $problem = $this->wholeDraftProblem($policy, $clean, $inEffectFrom);
            if ($problem !== null) {
                $errors['draft'][] = $problem;
            }
        }

        return [$clean, $errors];
    }

    private function wholeDraftProblem(Policy $policy, array $values, string $inEffectFrom): ?string
    {
        if ($policy->kind !== Policy::SETTINGS || ! $this->registry->has($policy->key)) {
            return null;
        }
        $check = $this->registry->find($policy->key)->draftCheck;
        if ($check === null) {
            return null;
        }
        $inForce = PolicyVersion::inForce($policy, $inEffectFrom);

        $next = PolicyVersion::query()
            ->where('policy_id', $policy->id)
            ->where('status', PolicyVersion::ACCEPTED)
            ->whereDate('in_effect_from', '>', $inEffectFrom)
            ->orderBy('in_effect_from')
            ->first();

        return $check($values, $inEffectFrom, $inForce, $inForce === null, $next);
    }

    private function lockDraft(PolicyVersion $version): PolicyVersion
    {
        Policy::query()->lockForUpdate()->findOrFail($version->policy_id);
        $locked = PolicyVersion::query()->lockForUpdate()->findOrFail($version->id);
        if ($locked->status !== PolicyVersion::DRAFT) {
            throw ValidationException::withMessages(['draft' => 'Only a draft can be reviewed.']);
        }

        return $locked;
    }

    private function refuseOwn(PolicyVersion $version, Contact $reviewer, string $verb): void
    {
        if ((int) $version->created_by === (int) $reviewer->id) {
            throw ValidationException::withMessages(['draft' => "You entered this draft, so someone else must {$verb} it."]);
        }
    }

    private function reason(string $reason, string $message): string
    {
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 255) {
            throw ValidationException::withMessages(['reason' => $reason === '' ? $message : 'The reason may be at most 255 characters.']);
        }

        return $reason;
    }
}
