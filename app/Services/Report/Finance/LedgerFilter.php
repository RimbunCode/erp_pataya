<?php

namespace App\Services\Report\Finance;

use App\Models\Finances\Account;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * Filter Buku Besar (Finance Fase 5, Task 3.2, Requirement 2.4): baris di dalam rentang, dengan penyaring akun, pihak,
 * dan dokumen sumber.
 */
final class LedgerFilter extends FinanceReportFilter {
    /** Kunci parameter query yang dibaca laporan ini. */
    public const KEYS = [...self::BASE_KEYS, 'account_id', 'party_type', 'party_id', 'source_type', 'source_id'];

    private const COLUMNS = [
        'account_id'  => 'account_id',
        'party_type'  => 'partyable_type',
        'party_id'    => 'partyable_id',
        'source_type' => 'source_type',
        'source_id'   => 'source_id',
    ];

    /** @var array<string, string> kunci filter => nilai */
    private readonly array $selected;

    /**
     * @param  array<string, string|null>  $values
     */
    protected function __construct(array $values) {
        parent::__construct($values);

        $selected = [];
        foreach (array_keys(self::COLUMNS) as $key) {
            $selected[$key] = self::value($values, $key);
        }
        $this->selected = array_filter($selected, fn (?string $value) => $value !== null);
    }

    /**
     * @param  array<string, string|null>  $values  nilai dari ReportFilterStore
     */
    public static function fromValues(array $values): self {
        return new self($values);
    }

    public function accountId(): ?string {
        return $this->selected['account_id'] ?? null;
    }

    public function applyTo(Builder $query): Builder {
        $query = $this->applyScope($this->applyStart($this->applyEnd($query)));
        foreach ($this->selected as $key => $value) {
            $query->where(self::COLUMNS[$key], $value);
        }

        return $query;
    }

    public function toSummary(): array {
        $summary = parent::toSummary();

        foreach ($this->selected as $key => $value) {
            $summary[__('report.filter.' . $key)] = match ($key) {
                'account_id'                => (string) (Account::query()->withTrashed()->find($value)?->code ?? $value),
                'party_type', 'source_type' => Str::headline(class_basename($value)),
                default                     => $value,
            };
        }

        return $summary;
    }
}
