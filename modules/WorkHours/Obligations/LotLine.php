<?php

namespace Modules\WorkHours\Obligations;

use Modules\Core\Values\Hours;
use Modules\WorkHours\Obligations\Facts\LotFact;

/**
 * One lot of the period overview: who owed what, what was done, the shortfall and who is billed.
 */
final readonly class LotLine
{
    /** The "bill to" words for people to read (the payer's name, 'each person' and so on); code branches on $mode. */
    public string $billTo;

    /**
     * @param  BillMode  $mode  how the lot's line is billed
     * @param  ?string  $payerName  the payer's name when $mode is BillMode::Payer, otherwise null
     * @param  list<PersonLine>  $people
     * @param  list<Note>  $notes
     * @param  array<int, string>  $householdPayers  who receives each household's bills, by household id (0: the vacant-lot owner), when each household is billed
     * @param  ?string  $payerCurrency  the currency the billed owner pays in (Dollars, the alternative's name or 'not recorded'); null when residents are billed
     * @param  ?int  $payerContactId  the contact billed when $mode is BillMode::Payer, an organisation included; otherwise null (#191)
     * @param  array<int, ?int>  $householdPayerIds  the contacts of $householdPayers, by household id (#191)
     * @param  bool  $pooled  an organisation's lot whose short is its share of the organisation's pooled shortfall (#411)
     * @param  bool  $countsHouseholds  the lot pays for what each household is short, so a household can be missing hours or have some over (#450)
     * @param  ?float  $passOnHours  the hours worked that $passOn pays for; null when it is not for hours worked (#467)
     */
    public function __construct(
        public LotFact $lot,
        public LotKind $kind,
        public BillMode $mode,
        public ?string $payerName,
        public ?int $payerPersonId,
        public array $people,
        public float $owed,
        public float $done,
        public float $short,
        public float $amount,
        public float $passOn,
        public string $passOnTo,
        public array $notes,
        public array $householdPayers = [],
        public ?string $payerCurrency = null,
        public ?int $payerContactId = null,
        public array $householdPayerIds = [],
        public bool $pooled = false,
        public bool $countsHouseholds = false,
        public ?float $passOnHours = null,
    ) {
        $this->billTo = ObligationWords::billTo($mode, $payerName);
    }

    /**
     * The lot's households with somebody in them, by label. Where the lot does not pay for what each
     * household is short (an organisation with a deal, or exempt), none is missing any or has any over. A vacant-lot owner's line is in
     * none of them: see outsideHouseholds() (#450).
     *
     * @param  array<int, string>  $labels  by household id; without them the order is that of their first person
     * @return list<LotHousehold>
     */
    public function households(array $labels = []): array
    {
        $members = [];
        foreach ($this->people as $person) {
            if ($person->householdId !== null) {
                $members[$person->householdId][] = $person;
            }
        }

        $households = [];
        foreach ($members as $id => $people) {
            $sum = fn (string $what): Hours => Hours::sum(array_map(fn (PersonLine $p): Hours => Hours::fromFloat($p->{$what}), $people));
            $missing = $this->countsHouseholds ? $sum('billed') : Hours::zero();
            $over = $missing->isPositive() || ! $this->countsHouseholds ? Hours::zero() : $sum('done')->minus($sum('owed'))->atLeastZero();
            $households[] = new LotHousehold($id, $labels[$id] ?? '', $people, $sum('owed')->toFloat(), $sum('done')->toFloat(), $missing->toFloat(), $over->toFloat());
        }
        usort($households, fn (LotHousehold $a, LotHousehold $b): int => strnatcmp($a->label, $b->label));

        return $households;
    }

    /** @return list<PersonLine> */
    public function outsideHouseholds(): array
    {
        return array_values(array_filter($this->people, fn (PersonLine $p): bool => $p->householdId === null));
    }

    /** Whether a household's hours over are of no use to another that is short, which the lot's totals do not show. */
    public function householdsCountApart(): bool
    {
        return array_any($this->households(), fn (LotHousehold $h): bool => $h->over > 0)
            && array_any($this->households(), fn (LotHousehold $h): bool => $h->missing > 0);
    }

    /** What the people column says when nobody on the lot owes hours. */
    public function nobodyLabel(): string
    {
        return $this->kind === LotKind::Organisation ? 'Owned by an organisation' : 'Nobody';
    }

    /** Whether the line names the currency its one payer pays in: each household's own shows on the shortfall list. */
    public function showsPayerCurrency(): bool
    {
        return $this->payerCurrency !== null && $this->amount > 0 && $this->mode !== BillMode::EachHousehold;
    }
}
