<?php

namespace Modules\Core\TwoStep;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Modules\Core\Models\TwoStepLogin;
use Modules\Core\Models\TwoStepRecoveryCode;
use Modules\Core\Security\SecurityConfig;

/**
 * The one-time recovery codes of a two-step log-in: made when the person sets it up, shown once, kept
 * only as hashes, and each used at most once in place of a code from the phone. renew() withdraws the old
 * ones, with a reason, and makes a new set.
 */
class RecoveryCodes
{
    private const ALPHABET = 'abcdefghjkmnpqrstuvwxyz23456789';

    /** @return list<string> */
    public function generate(): array
    {
        $codes = [];
        $max = strlen(self::ALPHABET) - 1;
        while (count($codes) < SecurityConfig::int('two_step_recovery_codes')) {
            $code = '';
            for ($i = 0; $i < 10; $i++) {
                $code .= self::ALPHABET[random_int(0, $max)];
                if ($i === 4) {
                    $code .= '-';
                }
            }
            $codes[$code] = $code;
        }

        return array_values($codes);
    }

    public function normalise(string $typed): string
    {
        $code = strtolower(str_replace(' ', '', $typed));
        if (! str_contains($code, '-') && strlen($code) > 5) {
            $code = substr($code, 0, 5).'-'.substr($code, 5);
        }

        return $code;
    }

    /**
     * The hashes of the codes, made before any transaction opens: bcrypt is slow on purpose, and an audited
     * transaction holds the trail's head lock, so hashing inside one would make every audited write wait (#170).
     *
     * @param  list<string>  $codes
     * @return list<string>
     */
    public function hash(array $codes): array
    {
        return array_map(fn (string $code) => Hash::make($code), $codes);
    }

    /** @param  list<string>  $codes */
    public function store(TwoStepLogin $login, array $codes): void
    {
        $hashes = $this->hash($codes);
        DB::transaction(fn () => $this->storeHashed($login, $hashes));
    }

    /**
     * Saves hashes made by hash(); call it inside the caller's transaction.
     *
     * @param  list<string>  $hashes
     */
    public function storeHashed(TwoStepLogin $login, array $hashes): void
    {
        foreach ($hashes as $hash) {
            TwoStepRecoveryCode::query()->forceCreate(['two_step_login_id' => $login->id, 'code_hash' => $hash]);
        }
    }

    public function use(TwoStepLogin $login, string $typed): bool
    {
        $code = $this->normalise($typed);

        return DB::transaction(function () use ($login, $code) {
            TwoStepLogin::query()->whereKey($login->id)->lockForUpdate()->first();
            $rows = TwoStepRecoveryCode::query()->current()->whereNull('used_at')->where('two_step_login_id', $login->id)->get();
            foreach ($rows as $row) {
                if (Hash::check($code, $row->code_hash)) {
                    $row->markUsed();

                    return true;
                }
            }

            return false;
        });
    }

    /** @return list<string> */
    public function renew(TwoStepLogin $login, string $reason): array
    {
        $codes = $this->generate();
        $hashes = $this->hash($codes);

        DB::transaction(function () use ($login, $reason, $hashes) {
            foreach ($login->recoveryCodes()->get() as $row) {
                $row->withdraw($reason);
            }
            $this->storeHashed($login, $hashes);
        });

        return $codes;
    }
}
