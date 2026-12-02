<?php
// Money owed to Bend – the rules.
//   What is owed: the latest aged-receivables import from the accounting software (Xero will feed it later).
//   Steps: from the debtors policy (setting debtors.steps, "days overdue:step|…"); the BMS suggests the next one,
//          a person does it. Personal contact only where the policy says (the exceptions).
//   Payment plans (Act s 90, Regulation cl 17I–18B): up to debtors.plan_max_months (12); no fees; an answer within
//          28 days; refused only if the plan would leave a fund short (cl 17I), with reasons; no recovery steps while
//          a plan is kept (s 91).
//   Interest on overdue levies: setting debtors.levy_interest – none (the NA resolved no interest) or the Act's 10%
//          simple after one month (s 90). Shown, never added silently.
declare(strict_types=1);
require_once __DIR__ . '/../workhours/model.php';   // req_setting()

function debtors_import(): ?array { $i = q("SELECT * FROM receivable_imports ORDER BY as_at DESC, id DESC LIMIT 1")->fetch(); return $i ?: null; }

function debtors_steps(string $on): array {
    $out = [];
    foreach (array_filter(explode('|', req_setting('debtors.steps', $on))) as $s) { [$d, $t] = array_map('trim', explode(':', $s, 2)) + [1 => '']; $out[] = ['days' => (int)$d, 'step' => $t]; }
    usort($out, fn($a, $b) => $a['days'] <=> $b['days']);
    return $out;
}

/** One line per contact: what they owe, how overdue, their plan, steps done, and the next step the policy suggests. */
function debtors_contacts(?string $asAt = null): array {
    $imp = debtors_import(); if (!$imp) return ['import' => null, 'rows' => []];
    $asAt = $asAt ?: $imp['as_at'];
    $steps = debtors_steps($asAt);
    $rate = req_setting('debtors.levy_interest', $asAt) === 'act_10' ? 0.10 : 0.0;
    $rows = [];
    foreach (q("SELECT contact, SUM(outstanding) owed, MIN(due) oldest, SUM(CASE WHEN due < ? THEN outstanding ELSE 0 END) overdue FROM receivables WHERE import_id=? GROUP BY contact ORDER BY MIN(due)", [$asAt, $imp['id']])->fetchAll() as $c) {
        $days = max(0, (int)floor((strtotime($asAt) - strtotime($c['oldest'])) / 86400));
        $plan = q("SELECT * FROM payment_plans WHERE contact=? AND status IN ('requested','agreed') ORDER BY id DESC LIMIT 1", [$c['contact']])->fetch() ?: null;
        $done = q("SELECT * FROM debt_steps WHERE contact=? AND done_at >= ? ORDER BY done_at", [$c['contact'], $c['oldest']])->fetchAll();
        $doneDays = array_map(fn($d) => (int)$d['step_days'], array_filter($done, fn($d) => $d['step_days'] !== null));
        $next = null;
        if ((float)$c['overdue'] > 0.005 && !($plan && $plan['status'] === 'agreed')) foreach ($steps as $s) if ($days >= $s['days'] && !in_array($s['days'], $doneDays, true)) { $next = $s; break; }   // step by step: the earliest one due and not yet done
        // interest the Act would allow on overdue levies (simple, after one month) – shown only if the setting says it is charged
        $interest = 0.0;
        if ($rate > 0) foreach (q("SELECT due, outstanding FROM receivables WHERE import_id=? AND contact=? AND kind='levy'", [$imp['id'], $c['contact']])->fetchAll() as $r) {
            $d = (strtotime($asAt) - strtotime($r['due'])) / 86400; if ($d > 30) $interest += round((float)$r['outstanding'] * $rate * $d / 365, 2);
        }
        $rows[] = ['contact' => $c['contact'], 'owed' => (float)$c['owed'], 'overdue' => (float)$c['overdue'], 'oldest' => $c['oldest'], 'days' => $days, 'plan' => $plan, 'done' => $done, 'next' => $next, 'interest' => $interest];
    }
    return ['import' => $imp, 'as_at' => $asAt, 'rows' => $rows];
}

/** For Reporting: totals only, no names. */
function debtors_summary(string $asAt): array {
    $d = debtors_contacts();
    $s = ['total' => 0.0, 'households' => 0, 'over90' => 0.0, 'on_plan' => 0.0, 'as_at' => $d['import']['as_at'] ?? null];
    foreach ($d['rows'] as $r) {
        if ($r['owed'] <= 0.005) continue;
        $s['total'] += $r['owed']; $s['households']++;
        if ($r['days'] > 90) $s['over90'] += $r['overdue'];
        if ($r['plan'] && $r['plan']['status'] === 'agreed') $s['on_plan'] += $r['owed'];
    }
    $s['cost_per_year'] = round($s['total'] * (float)req_setting('debtors.forgone_rate', $asAt) / 100, 2);
    return $s;
}

/** The latest a payment-plan request may be answered (Regulation cl 18B: 28 days). */
function debtors_answer_by(string $requested): string { return date('Y-m-d', strtotime("$requested +28 days")); }
