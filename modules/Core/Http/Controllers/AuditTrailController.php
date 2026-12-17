<?php

namespace Modules\Core\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Modules\Core\Audit\AuditTrail;
use Modules\Core\Audit\ChainCheck;
use Modules\Core\Audit\ChainCheckpoint;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AuditTrailController extends Controller
{
    private const FILTERS = ['from', 'to', 'module', 'user', 'q'];

    private const CSV_HEAD = ['seq', 'happened_at', 'user', 'ip', 'module', 'action', 'subject_type', 'subject_id', 'summary', 'before_values', 'after_values', 'prev_hash', 'row_hash'];

    public function index(Request $request): View
    {
        Gate::authorize('view-audit');
        $filters = $this->filters($request);
        // The entries since the last check, or all of them when asked for (#168).
        $chain = ChainCheck::current(whole: $request->query('check') === 'whole');
        $wholeCheck = self::wholeCheck();

        return view('core::audit.index', [
            'chain' => $chain,
            'line' => $chain->line(),
            // What the last check of the whole chain found: listing the wipes reads every owned slot (#168).
            'wipes' => $wholeCheck['wipes'] ?? null,
            'wholeCheck' => $wholeCheck,
            'entries' => $this->query($filters)->orderByDesc('audit_entries.seq')->paginate(50)->withQueryString(),
            'filters' => $filters,
            'modules' => DB::table('audit_entries')->distinct()->orderBy('module')->pluck('module'),
            'people' => Contact::query()->whereIn('id', DB::table('audit_entries')->whereNotNull('user_id')->distinct()->select('user_id'))->orderBy('first_name')->orderBy('last_name')->get(['id', 'first_name', 'last_name', 'removed_at']),
        ]);
    }

    public function csv(Request $request): StreamedResponse
    {
        Gate::authorize('view-audit');
        $filters = $this->filters($request);
        $chain = ChainCheck::current();
        $maxSeq = $chain->intact ? $chain->checked : null;

        // The free-text search can be a person's name, so only the fact that it was used is kept.
        $used = collect($filters)->filter(fn ($v) => $v !== '')->map(fn ($v, $k) => $k === 'q' ? 'q=yes' : $k.'='.AuditTrail::freeText($v))->implode(', ');
        AuditTrail::record('core', 'download', 'Downloaded the audit trail as CSV'.($used === '' ? ' (no filters)' : " ({$used})"));

        $name = 'audit-trail-'.now()->format('Y-m-d').'.csv';

        return response()->streamDownload(function () use ($chain, $filters, $maxSeq) {
            $out = fopen('php://output', 'w');
            fputcsv($out, [$chain->line()], ',', '"', '');
            fputcsv($out, ['Latest fingerprint: '.($chain->latestHash ?? 'none')], ',', '"', '');
            fputcsv($out, self::CSV_HEAD, ',', '"', '');

            $this->query($filters)->when($maxSeq !== null, fn ($q) => $q->where('audit_entries.seq', '<=', $maxSeq))->orderBy('audit_entries.seq')->lazyById(500, 'audit_entries.seq', 'seq')->each(function (AuditEntry $e) use ($out) {
                $name = $e->actorShown() ?? $e->current_name;
                $email = $e->personalShown('actor_email');
                $who = $name === null ? '' : ($email === null ? $name : "{$name} <{$email}>");
                $before = $e->beforeShown();
                $after = $e->afterShown();
                fputcsv($out, array_map(self::guard(...), [
                    $e->seq,
                    $e->happened_at->format(AuditTrail::DATE_FORMAT),
                    $who,
                    $e->personalShown('ip'),
                    $e->module,
                    $e->action,
                    $e->subject_type,
                    $e->subject_id,
                    $e->text(),
                    $before === null ? null : json_encode($before, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    $after === null ? null : json_encode($after, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    $e->prev_hash,
                    $e->row_hash,
                ]), ',', '"', '');
            });
            fclose($out);
        }, $name, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * When the whole chain was last checked, and what that check found, for the page; null when it
     * never was.
     *
     * @return array{at: string, intact: bool, line: string, wipes: ?string}|null
     */
    private static function wholeCheck(): ?array
    {
        $whole = ChainCheckpoint::whole();

        return $whole === null ? null : [...$whole, 'at' => Carbon::parse($whole['at'])->format('j M Y, H:i')];
    }

    private static function guard(mixed $value): mixed
    {
        if (is_string($value) && $value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'".$value;
        }

        return $value;
    }

    /** @return array<string, string> */
    private function filters(Request $request): array
    {
        $out = [];
        foreach (self::FILTERS as $key) {
            $value = $request->query($key);
            $out[$key] = is_string($value) ? trim($value) : '';
        }
        foreach (['from', 'to'] as $key) {
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $out[$key]) !== 1 || ! checkdate((int) substr($out[$key], 5, 2), (int) substr($out[$key], 8, 2), (int) substr($out[$key], 0, 4))) {
                $out[$key] = '';
            }
        }
        if (! ctype_digit($out['user'])) {
            $out['user'] = '';
        }

        return $out;
    }

    private function query(array $f): Builder
    {
        return AuditEntry::query()
            ->with('personal')
            ->leftJoin('contacts', 'contacts.id', '=', 'audit_entries.user_id')
            // Who acted comes from the entry (actorShown); today's name only to say "now", never a removed person's.
            ->select('audit_entries.*', DB::raw("CASE WHEN contacts.removed_at IS NULL THEN CONCAT(contacts.first_name, ' ', contacts.last_name) END as current_name"))
            ->when($f['from'] !== '', fn ($q) => $q->where('audit_entries.happened_at', '>=', $f['from'].' 00:00:00'))
            ->when($f['to'] !== '', fn ($q) => $q->where('audit_entries.happened_at', '<=', $f['to'].' 23:59:59'))
            ->when($f['module'] !== '', fn ($q) => $q->where('audit_entries.module', $f['module']))
            ->when($f['user'] !== '', fn ($q) => $q->where('audit_entries.user_id', (int) $f['user']))
            ->when($f['q'] !== '', function ($q) use ($f) {
                $like = '%'.addcslashes($f['q'], '\\%_').'%';
                // The summary holds {slot} where a name was, so the names are searched beside it.
                $q->where(fn ($w) => $w->where('audit_entries.summary', 'like', $like)
                    ->orWhereExists(fn ($e) => $e->from('audit_personal')
                        ->whereColumn('audit_personal.audit_entry_id', 'audit_entries.id')
                        ->where('audit_personal.value', 'like', $like)));
            });
    }
}
