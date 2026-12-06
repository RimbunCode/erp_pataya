<?php

namespace App\Services\Report\Finance;

use App\Services\Core\PermissionChecker;
use App\Services\Finances\Ledger\FiscalPeriodService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

/**
 * Filter buku besar pihak (Finance Fase 5, Task 7.2, Requirement 7.5-7.6): satu pihak, rentang tanggal atau periode
 * fiskal (tidak boleh keduanya), cabang, dan mata uang (hanya mata uang dasar). Tanpa tanggal maupun periode, rentangnya
 * sama dengan Laba Rugi: awal tahun fiskal yang mencakup hari ini sampai hari ini. Jenis pihak berasal dari laporannya,
 * bukan dari request. Tidak ada pilihan jurnal legacy: sub-ledger pihak selalu memuatnya.
 */
final class PartyStatementFilter extends FinanceReportFilter {
    /** Kunci parameter query yang dibaca laporan ini. */
    public const KEYS = ['date_from', 'date_to', 'fiscal_period_id', 'party_id', 'branch_id', 'currency'];

    private readonly ?string $partyId;
    private readonly bool $defaultRange;

    /**
     * @param  array<string, string|null>  $values
     */
    protected function __construct(array $values, private readonly PartySide $side, PermissionChecker $permissions) {
        $this->defaultRange = self::value($values, 'fiscal_period_id') === null && self::value($values, 'date_from') === null && self::value($values, 'date_to') === null;
        if ($this->defaultRange) {
            $today               = app(FiscalPeriodService::class)->businessDay(now());
            $values['date_from'] = ReportFiscalYear::startCovering($today);
            $values['date_to']   = $today;
        }
        parent::__construct(array_replace($values, ['include_legacy' => null]));

        $this->partyId = self::value($values, 'party_id');
        if ($this->partyId !== null && ! app(PartyDirectory::class)->exists($side, $this->partyId, $permissions)) {
            throw ValidationException::withMessages(['party_id' => __('validation.exists', ['attribute' => 'party_id'])]);
        }
    }

    /**
     * @param  array<string, string|null>  $values  nilai dari ReportFilterStore
     */
    public static function fromValues(array $values, PartySide $side, PermissionChecker $permissions): self {
        return new self($values, $side, $permissions);
    }

    public function side(): PartySide {
        return $this->side;
    }

    public function partyId(): ?string {
        return $this->partyId;
    }

    /**
     * Isian tanggal yang memakai nilai bawaan, untuk ditampilkan di halaman tanpa disimpan.
     *
     * @return array<string, string>
     */
    public function defaults(): array {
        return $this->defaultRange ? array_filter(['date_from' => $this->range()->from, 'date_to' => $this->range()->to]) : [];
    }

    public function applyTo(Builder $query): Builder {
        return $this->applyScope($this->applyStart($this->applyEnd($query)));
    }
}
