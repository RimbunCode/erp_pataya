<?php

namespace App\Services\Finances\Posting;

use App\Enums\AccountRole;
use App\Services\Finances\Ledger\ForeignAmount;
use App\Services\Finances\Posting\Contexts\LineAttributes;

/**
 * Satu baris jurnal berperan (Finance Fase 2, Requirement 4.2): peran + sisi + jumlah, bukan akun. Retur ditangani
 * Posting Rule dengan menukar `side`, bukan oleh pemanggil.
 *
 * `$line` diisi untuk peran peka-barang: resolver mengevaluasi aturan akun bersyarat terhadap atribut barang baris
 * itu, lalu `PostingService` menggabungkan baris dengan akun dan sisi yang sama (Requirement 12.4).
 *
 * `$taxRuleVersionId` (Finance Fase 3, Requirement 5.4 dan 7.4) diisi pada baris pajak terpisah dan diteruskan ke
 * `general_ledgers.tax_rule_version_id`; baris dengan versi berbeda tidak digabung walau akunnya sama.
 *
 * `$party` (Finance Fase 4, Requirement 4.1 dan keputusan K1/K3, 2 Desember 2026) diisi rule hanya pada baris akun
 * kontrol (`receivable`/`payable`, dan sejak Task 7 `customer_advance`/`supplier_advance`) dan diteruskan ke
 * `general_ledgers.partyable_*`. Kunci penggabungan baris tidak memuat pihak: `PostingService` membawa pihak ke seluruh
 * kelompok yang memuat baris berpihak, tanpa bergantung pada urutan baris.
 *
 * `$groupKey` (Finance Fase 4, Requirement 7.2-7.3) memisahkan baris yang tidak boleh digabung walau akun dan sisinya
 * sama (mis. satu baris per alokasi pada jurnal pelunasan); null = penggabungan biasa.
 */
final readonly class RoleLine {
    public const DEBIT  = 'debit';
    public const CREDIT = 'credit';

    /**
     * @param  array{type: string, id: string}|null  $party  pihak baris kontrol (`partyable_type` FQCN model, `partyable_id`)
     */
    public function __construct(
        public AccountRole|string $role,
        public string $side,
        public float|int|string $amount,
        public ?string $description = null,
        public ?LineAttributes $line = null,
        public ?string $taxRuleVersionId = null,
        public ?ForeignAmount $foreign = null,
        public ?array $party = null,
        public ?string $groupKey = null,
    ) {}

    /**
     * @param  array{type: string, id: string}|null  $party
     */
    public static function debit(AccountRole|string $role, float|int|string $amount, ?string $description = null, ?LineAttributes $line = null, ?string $taxRuleVersionId = null, ?ForeignAmount $foreign = null, ?array $party = null): self {
        return new self($role, self::DEBIT, $amount, $description, $line, $taxRuleVersionId, $foreign, $party);
    }

    /**
     * @param  array{type: string, id: string}|null  $party
     */
    public static function credit(AccountRole|string $role, float|int|string $amount, ?string $description = null, ?LineAttributes $line = null, ?string $taxRuleVersionId = null, ?ForeignAmount $foreign = null, ?array $party = null): self {
        return new self($role, self::CREDIT, $amount, $description, $line, $taxRuleVersionId, $foreign, $party);
    }

    public function roleValue(): string {
        return $this->role instanceof AccountRole ? $this->role->value : $this->role;
    }
}
