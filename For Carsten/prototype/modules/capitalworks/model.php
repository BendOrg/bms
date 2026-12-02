<?php
// Capital works plan – the rules (as the FY27 capital-works workbook, cw-workbook-explained.md):
//   replacement cost now = replacement cost × (1 + index %)^(years since its base year)       (setting cw.index_percent)
//   per year             = replacement cost now ÷ life
//   target by now        = per year × age (never more than the replacement cost)
//   shortfall            = target − provided so far
//   catch-up             = shortfall ÷ years left until the replacement year (0 if that year has come)
//   contribution         = per year + catch-up, never below 0, and 0 once fully provided
// The replacement year is a prompt to look, not a deadline: nothing that still works is replaced just because its year has come.
declare(strict_types=1);
require_once __DIR__ . '/../budget/model.php';

function cw_year_num(array $y): int { return (int)date('Y', strtotime($y['start_date'])); }   // FY28 (from May 2027) → 2027

/** Every active asset with its figures for a budget year, plus totals by group and category. */
function cw_compute(array $y): array {
    $on = $y['start_date']; $yr = cw_year_num($y);
    $rate = (float)req_setting('cw.index_percent', $on) / 100;
    $due = (int)req_setting('cw.due_window_years', $on);
    $rows = []; $byGroup = []; $byCat = []; $tot = ['repl' => 0.0, 'provided' => 0.0, 'contribution' => 0.0, 'per_year' => 0.0];
    $assets = q("SELECT a.*, g.name AS gname, pg.name AS pname FROM assets a JOIN groups_tree g ON g.id=a.group_id LEFT JOIN groups_tree pg ON pg.id=g.parent_id WHERE a.status='active' ORDER BY a.asset_no")->fetchAll();
    foreach ($assets as $a) {
        // provided so far: the opening provision plus every earlier year's contribution (not this year's)
        $provided = (float)q("SELECT COALESCE(SUM(p.amount),0) FROM asset_provisions p LEFT JOIN budget_years by2 ON by2.fy=p.fy WHERE p.asset_id=? AND (p.fy='opening' OR by2.end_date < ?)", [$a['id'], $y['start_date']])->fetchColumn();
        $repl = round((float)$a['replacement_cost'] * pow(1 + $rate, max(0, $yr - (int)$a['base_year'])), 2);
        $life = max(0.1, (float)$a['life_years']);
        $age = max(0, $yr - (int)date('Y', strtotime($a['acquired'])));
        $perYear = round($repl / $life, 2);
        $target = min($repl, round($perYear * $age, 2));
        $short = round($target - $provided, 2);
        $left = (int)$a['replace_year'] - $yr;
        $catch = ($left > 0 && $short > 0) ? round($short / $left, 2) : 0.0;
        $full = $provided >= $repl - 0.005;
        $contrib = $full ? 0.0 : max(0.0, round($perYear + $catch, 2));
        $state = $left < 0 ? 'past' : ($left <= $due ? 'due' : 'ok');
        $r = $a + ['repl_now' => $repl, 'provided' => $provided, 'per_year' => $perYear, 'target' => $target, 'shortfall' => $short, 'years_left' => $left, 'catch_up' => $catch, 'contribution' => $contrib, 'fully' => $full, 'state' => $state, 'age' => $age];
        $rows[] = $r;
        $gk = (int)$a['group_id'];
        $byGroup[$gk] ??= ['name' => ($a['pname'] ? $a['pname'] . ' › ' : '') . $a['gname'], 'contribution' => 0.0, 'repl' => 0.0, 'provided' => 0.0, 'assets' => 0];
        $byGroup[$gk]['contribution'] += $contrib; $byGroup[$gk]['repl'] += $repl; $byGroup[$gk]['provided'] += $provided; $byGroup[$gk]['assets']++;
        $byCat[$a['category']] ??= ['contribution' => 0.0, 'repl' => 0.0, 'provided' => 0.0];
        $byCat[$a['category']]['contribution'] += $contrib; $byCat[$a['category']]['repl'] += $repl; $byCat[$a['category']]['provided'] += $provided;
        $tot['repl'] += $repl; $tot['provided'] += $provided; $tot['contribution'] += $contrib; $tot['per_year'] += $perYear;
    }
    ksort($byCat);
    $fund = q("SELECT * FROM cw_fund_checks ORDER BY as_at DESC, id DESC LIMIT 1")->fetch() ?: null;
    // the check compares like with like: provisions up to the start of the year the fund balance falls in
    $provAtFund = $fund ? (float)q("SELECT COALESCE(SUM(p.amount),0) FROM asset_provisions p JOIN assets a ON a.id=p.asset_id AND a.status='active' LEFT JOIN budget_years by2 ON by2.fy=p.fy WHERE p.fy='opening' OR by2.end_date < ?", [$fund['as_at']])->fetchColumn() : 0;
    $check = $fund ? ['as_at' => $fund['as_at'], 'balance' => (float)$fund['fund_balance'], 'committed' => (float)$fund['committed'], 'available' => (float)$fund['fund_balance'] - (float)$fund['committed'],
                      'provisions' => $provAtFund, 'unallocated' => round((float)$fund['fund_balance'] - (float)$fund['committed'] - $provAtFund, 2), 'source' => $fund['source']] : null;
    return ['year' => $y, 'yr' => $yr, 'rate' => $rate, 'rows' => $rows, 'by_group' => $byGroup, 'by_cat' => $byCat, 'tot' => $tot, 'check' => $check];
}

/** Hand the contributions to the budget: one capital-works line per group (code CWP-<group>), raised in full. */
function cw_send_to_budget(array $y, array $u): int {
    $c = cw_compute($y); $n = 0;
    $split = (float)req_setting('cw.split_ue', $y['start_date']);
    foreach ($c['by_group'] as $gid => $g) {
        $code = 'CWP-' . $gid; $amt = round($g['contribution'], 0);
        $ex = q("SELECT id, new_budget FROM budget_lines WHERE year_id=? AND line_code=?", [$y['id'], $code])->fetch();
        if ($ex) { if ((float)$ex['new_budget'] != $amt) { q("UPDATE budget_lines SET new_budget=? WHERE id=?", [$amt, $ex['id']]); $n++; } }
        else {
            q("INSERT INTO budget_lines (year_id,line_code,group_id,name,fund_code,account_code,kind,split_mode,split_ue,new_budget,note,sort,source) VALUES (?,?,?,?,'cw',NULL,'expense','fixed',?,?,?,90,'cw_plan')",
              [$y['id'], $code, $gid, 'Capital works contribution (from the plan)', $split, $amt, 'Saving for replacing ' . $g['assets'] . ' assets']);
            $n++;
        }
    }
    audit('capitalworks', 'to_budget', 'budget_years', (int)$y['id'], $y['fy'] . ': capital works contributions handed to the budget – ' . bmoney($c['tot']['contribution']) . ' across ' . count($c['by_group']) . ' groups (' . $n . ' lines changed)');
    return $n;
}

/** Book an adopted year's contributions as provisions per asset (what was actually set aside). */
function cw_book_provisions(array $y, array $u): int {
    $c = cw_compute($y); $n = 0;
    foreach ($c['rows'] as $r) {
        if ($r['contribution'] <= 0) continue;
        q("INSERT INTO asset_provisions (asset_id,fy,amount) VALUES (?,?,?) ON DUPLICATE KEY UPDATE amount=VALUES(amount)", [$r['id'], $y['fy'], $r['contribution']]);
        $n++;
    }
    audit('capitalworks', 'book', 'asset_provisions', null, $y['fy'] . ': ' . $n . ' asset provisions booked, ' . bmoney($c['tot']['contribution']));
    return $n;
}
