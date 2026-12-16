<?php

namespace Modules\Register\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Str;
use Modules\Core\Access\LoginKind;
use Modules\Core\Access\StarterGroups;
use Modules\Core\Models\Contact;
use Modules\Core\Seeders\CoreSeeder;
use Modules\Core\Seeders\PolicySeeding;
use Modules\Register\Models\CarerLink;
use Modules\Register\Models\ElectricityAgreement;
use Modules\Register\Models\FinalAccount;
use Modules\Register\Models\Group;
use Modules\Register\Models\GroupMembership;
use Modules\Register\Models\Household;
use Modules\Register\Models\HouseholdAgent;
use Modules\Register\Models\Lot;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\Occupancy;
use Modules\Register\Models\PolicySignature;
use Modules\Register\Signatures\PolicySignatures;
use RuntimeException;

/**
 * A made-up register: 12 lots, about 30 contacts, households, current and past
 * occupancies, two groups, agreements and one open final account. It adds 20 made-up resident log-ins and gives them and some of
 * Core's seeded log-ins a phone and a home, so every starter access group can be tried.
 * It also adds a tenant with no email and an off-site carer, an organisation sharing its contact person's email, two agencies
 * (one managing the co-op's tenancy, one receiving notices for the co-op as owner), and a leaving user.
 * Run CoreSeeder first. Skips when lots already exist.
 */
class RegisterSeeder extends Seeder
{
    private int $phone = 0;

    public function run(): void
    {
        if (app()->environment('production')) {
            throw new RuntimeException('Refusing to seed: APP_ENV is production. Seeders generate made-up data and never run there.');
        }

        $this->policySetting();

        if (Lot::query()->exists()) {
            $this->command?->info('The register already has lots; leaving it as it is.');

            return;
        }

        $users = Contact::query()->orderBy('id')->get()->keyBy('email');
        foreach (['residents', 'house-sitters', 'admin-team', 'finance-team'] as $name) {
            if (! $users->has("{$name}@example.test")) {
                throw new RuntimeException("Run CoreSeeder first: {$name}@example.test is missing.");
            }
        }

        $password = CoreSeeder::seedPassword();
        $neighbours = [];
        // Fixed made-up names, not Faker: Faker is a dev package, and staging installs without those.
        $first = ['Ada', 'Ben', 'Cleo', 'Dev', 'Esme', 'Finn', 'Gia', 'Hugo', 'Ines', 'Jai',
            'Kira', 'Leo', 'Mina', 'Ned', 'Oona', 'Pip', 'Quin', 'Rosa', 'Sol', 'Tess'];
        $last = ['Ashdown', 'Birchley', 'Coldwell', 'Dunmore', 'Eldridge', 'Fernhill', 'Greystone', 'Hollins', 'Ivybank', 'Juniper',
            'Kestrel', 'Larkspur', 'Millbrook', 'Northcote', 'Oakhurst', 'Pinewood', 'Quarry', 'Redfern', 'Stillwater', 'Thornby'];
        foreach ($first as $i => $firstName) {
            $email = strtolower($firstName.'.'.$last[$i]).'@example.test';
            $neighbours[] = $this->residentLogin($firstName, $last[$i], $email, $password);
        }
        $users = Contact::query()->orderBy('id')->get()->keyBy('email');

        // Lots: numbers 1 to 24, odd ones only. 19 has two households,
        // 21 belongs to a housing co-op and 23 stands empty.
        $lots = [];
        foreach (['1', '3', '5', '7', '9', '11', '13', '15', '17', '19', '21', '23'] as $n) {
            $lot = new Lot;
            $lot->lot_no = $n;
            $lot->unit_entitlement = 10 + ((int) $n % 5);
            $lot->households_count = $n === '19' ? 2 : 1;
            $lot->save();
            $lots[$n] = $lot;
        }

        $households = [];
        foreach ($lots as $n => $lot) {
            $n = (string) $n; // numeric array keys come back as integers
            $labels = $n === '19' ? ['Front', 'Back'] : ['Main'];
            foreach ($labels as $label) {
                $households["{$n}{$label}"] = $this->household($lot, $label === 'Main' ? "House {$n}" : "House {$n} {$label}");
            }
        }

        // Residents with log-ins, spread over ten households (lots 1 to 19).
        $homes = array_values(array_filter($households, fn (Household $h) => ! in_array($h->lot->lot_no, ['21', '23'], true)));
        $linked = [];
        $linked[] = $this->resident($users['finance-team@example.test'], true);
        $linked[] = $this->resident($users['admin-team@example.test'], true);
        $linked[] = $this->resident($users['residents@example.test'], false);
        foreach ($neighbours as $user) {
            $linked[] = $this->resident($user, true);
        }

        $first = [];
        foreach ($linked as $k => $resident) {
            $household = $homes[$k % count($homes)];
            $isFirst = ! isset($first[$household->id]);
            $first[$household->id] = true;
            $this->occupy($resident, $household, $isFirst ? 'owner' : 'family', (2019 + $k % 6).'-0'.(1 + $k % 9).'-15');
            if ($isFirst) {
                $this->owns($lots[$household->lot->lot_no], $resident, (2019 + $k % 6).'-0'.(1 + $k % 9).'-01');
            }
        }

        // Made-up people with no log-in.
        $child = $this->made('Child', 'Fiction');
        $child->details_confirmed_at = null;
        $child->save();
        // Both parents look after the child, one of them from off Bend.
        $this->cares($child, $linked[0], '2018-04-09');
        $otherParent = $this->made('Parent', 'Elsewhere');
        $this->cares($child, $otherParent, '2018-04-09');
        $this->occupy($child, $homes[0], 'family', '2021-03-01');

        $partner = $this->made('Partner', 'Placeholder');
        $this->occupy($partner, $homes[3], 'family', '2022-02-01');

        // A tenant with no email, who never uses the system: a carer living off Bend acts for them
        // and keeps a log-in because of it.
        $tenant = $this->made('Tenant', 'Example', noEmail: true);
        $this->occupy($tenant, $homes[5], 'tenant', '2024-07-01');
        $offSiteCarer = $this->residentLogin('Made-up Carer', 'Elsewhere', 'carer.elsewhere@example.test', $password);
        $offSiteCarer->phone = $this->nextPhone();
        $offSiteCarer->save();
        $this->cares($tenant, $offSiteCarer, '2024-07-01');

        // The co-op's contact person has a contact of their own, as well as the co-op's.
        $this->made('Contact', 'Example');
        $org = $this->made('Contact', 'Example', email: 'contact.example@example.test');
        $org->organisation_name = 'Made-up Housing Co-op';
        $org->save();
        $coopTenant = $this->made('Coop', 'Placeholder');
        $this->occupy($coopTenant, $households['21Main'], 'tenant', '2025-01-10');
        $this->owns($lots['21'], $org, '2020-01-01');

        // Two made-up agencies: one manages the co-op's tenancy, one receives notices for the co-op as owner.
        $managing = $this->agency('Made-up Realty', 'Jo', 'Example', '2 Example St, Bellingen NSW 2454');
        $householdAgent = new HouseholdAgent;
        $householdAgent->household_id = $households['21Main']->id;
        $householdAgent->agent_contact_id = $managing->id;
        $householdAgent->applies_from = '2025-01-10';
        $householdAgent->save();
        $notices = $this->agency('Made-up Strata Agents', null, null, 'PO Box 1, Bellingen NSW 2454');
        $coopOwnership = LotOwner::query()->where('lot_id', $lots['21']->id)->firstOrFail();
        $coopOwnership->agent_contact_id = $notices->id;
        $coopOwnership->save();

        $visitor = $this->made('Visitor', 'Fiction');
        $this->occupy($visitor, $homes[1], 'visitor', '2026-11-20', expectedUntil: '2026-12-20');

        $sitter = $this->resident($users['house-sitters@example.test'], true);
        $this->occupy($sitter, $homes[4], 'house_sitter', '2026-09-01', expectedUntil: '2027-03-01');

        // Past residents. One moved out of the empty lot and still owes a final account.
        $recent = $this->made('Former', 'Placeholder');
        $recentStay = $this->occupy($recent, $households['23Main'], 'owner', '2021-05-01', '2026-11-15');
        $this->owns($lots['23'], $recent, '2021-05-01');
        $account = new FinalAccount;
        $account->occupancy_id = $recentStay->id;
        // They lived alone there, so they received the household's bills (#191).
        $account->recipient_contact_id = $recent->id;
        $account->raised_on = '2026-11-16';
        $account->save();

        // A leaving user who left recently: still able to sign in, switched off three months on.
        $former = CoreSeeder::makeUser('Made-up Former', 'Resident', 'leaving-user@example.test', LoginKind::LeavingUser, $password);
        $former->phone = $this->nextPhone();
        $former->left_on = '2026-11-30';
        $former->save();
        $this->occupy($former, $homes[6], 'tenant', '2023-02-01', '2026-12-01');

        $earlier = $this->made('Earlier', 'Fiction');
        $earlierStay = $this->occupy($earlier, $homes[2], 'tenant', '2022-01-01', '2025-06-30');
        $done = new FinalAccount;
        $done->occupancy_id = $earlierStay->id;
        $done->raised_on = '2025-07-01';
        $done->done_on = '2025-07-20';
        $done->notes = 'Made-up seed data.';
        $done->save();

        // Version 1 of the Electricity Agreement, in effect from before the first signature.
        $version = PolicySignatures::firstElectricityVersion('2023-02-01');

        // Agreements on most households (not the co-op's, not the empty lot's).
        foreach ($households as $key => $household) {
            if (in_array($key, ['21Main', '23Main'], true)) {
                continue;
            }
            // Signed by whoever receives the household's bills.
            $payer = Occupancy::currentHomesIn($household->id)->where('receives_bills', true)->value('contact_id');
            if ($payer === null) {
                continue;
            }
            $signature = new PolicySignature;
            $signature->policy_version_id = $version->id;
            $signature->contact_id = $payer;
            $signature->household_id = $household->id;
            $signature->signed_on = '2023-02-01';
            $signature->save();

            $infoPack = new ElectricityAgreement;
            $infoPack->household_id = $household->id;
            $infoPack->info_pack_given_on = '2023-02-01';
            $infoPack->save();
        }

        // Groups.
        $garden = $this->group('focus_group', 'Made-up Gardening');
        $finance = $this->group('committee', 'Made-up Finance Committee');
        $this->join($linked[0], $finance, 'convenor');
        $this->join($linked[1], $finance);
        $this->join($linked[2], $garden);
        foreach (array_slice($linked, 3, 5) as $i => $contact) {
            $this->join($contact, $garden, $i === 0 ? 'convenor' : 'member');
        }
    }

    /** The BMS Application Policy (leaving Bend), the same version CoreSeeder accepts; nothing if it has one already. */
    private function policySetting(): void
    {
        PolicySeeding::seed('bms-application');
    }

    private function household(Lot $lot, string $label): Household
    {
        $household = new Household;
        $household->lot_id = $lot->id;
        $household->label = $label;
        $household->save();

        return $household->setRelation('lot', $lot);
    }

    /** A seeded log-in who lives here: it gets a phone. Only the neighbour is left to confirm their details. */
    private function resident(Contact $user, bool $confirmed): Contact
    {
        $user->phone = $this->nextPhone();
        $user->details_confirmed_at = $confirmed ? now() : null;
        $user->save();

        return $user;
    }

    /** A made-up user log-in in the Residents access group. */
    private function residentLogin(string $first, string $last, string $email, string $password): Contact
    {
        $user = CoreSeeder::makeUser($first, $last, $email, LoginKind::User, $password);
        StarterGroups::ensure('residents')->addMember($user, null);

        return $user;
    }

    /** A made-up contact with no log-in. */
    private function made(string $first, string $last, ?string $email = null, bool $noEmail = false): Contact
    {
        $contact = new Contact;
        $contact->first_name = "Made-up {$first}";
        $contact->last_name = $last;
        $contact->email = $noEmail ? null : ($email ?? strtolower("{$first}.{$last}").'@example.test');
        $contact->password = null;
        $contact->login = LoginKind::None;
        $contact->phone = $this->nextPhone();
        $contact->details_confirmed_at = now();
        $contact->save();

        return $contact;
    }

    private function nextPhone(): string
    {
        return sprintf('0400 000 %03d', ++$this->phone);
    }

    private function occupy(Contact $contact, Household $household, string $role, string $in, ?string $out = null, ?string $expectedUntil = null): Occupancy
    {
        $occupancy = new Occupancy;
        $occupancy->contact_id = $contact->id;
        $occupancy->household_id = $household->id;
        $occupancy->role = $role;
        $occupancy->moved_in = $in;
        $occupancy->moved_out = $out;
        $occupancy->expected_until = $expectedUntil;
        $occupancy->save();

        return $occupancy;
    }

    /** A made-up agency: an organisation contact, with or without a contact person. */
    private function agency(string $name, ?string $first, ?string $last, string $serviceAddress): Contact
    {
        $agency = new Contact;
        $agency->organisation_name = $name;
        $agency->first_name = $first;
        $agency->last_name = $last;
        $agency->address_for_service = $serviceAddress;
        $agency->phone = $this->nextPhone();
        $agency->email = Str::slug($name, '.').'@example.test';
        $agency->login = LoginKind::None;
        $agency->save();

        return $agency;
    }

    private function owns(Lot $lot, Contact $contact, string $from): void
    {
        $owner = new LotOwner;
        $owner->lot_id = $lot->id;
        $owner->contact_id = $contact->id;
        $owner->owned_from = $from;
        $owner->save();
    }

    private function cares(Contact $contact, Contact $carer, string $from): void
    {
        $link = new CarerLink;
        $link->contact_id = $contact->id;
        $link->carer_contact_id = $carer->id;
        $link->from = $from;
        $link->save();
    }

    private function group(string $kind, string $name): Group
    {
        $group = new Group;
        $group->kind = $kind;
        $group->name = $name;
        $group->save();

        return $group;
    }

    private function join(Contact $contact, Group $group, string $role = 'member'): void
    {
        $membership = new GroupMembership;
        $membership->contact_id = $contact->id;
        $membership->group_id = $group->id;
        $membership->group_role = $role;
        $membership->save();
    }
}
