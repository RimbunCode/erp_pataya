<?php

namespace App\Services\Report\Finance;

use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Models\Model;
use App\Models\Purchase\Supplier;
use App\Models\Sales\Customer;
use Brick\Math\BigDecimal;

/**
 * Sisi laporan pihak (Finance Fase 5, Requirement 7 dan 11.2): piutang (pelanggan, izin Sales Invoice) atau utang
 * (pemasok, izin Purchase Invoice). Jenis pihak, izin, dan tanda hanya berasal dari sini, tidak dari request.
 */
enum PartySide: string {
    case Receivable = 'receivable';
    case Payable    = 'payable';

    /**
     * @return class-string<Customer|Supplier>
     */
    public function partyClass(): string {
        return $this === self::Receivable ? Customer::class : Supplier::class;
    }

    public function morphClass(): string {
        $class = $this->partyClass();

        return (new $class)->getMorphClass();
    }

    /**
     * @return class-string<Model> modul sumber, untuk izin `select`
     */
    public function permissionModel(): string {
        return $this === self::Receivable ? SalesInvoice::class : PurchaseInvoice::class;
    }

    public function agingKey(): string {
        return $this === self::Receivable ? 'receivable_aging' : 'payable_aging';
    }

    public function statementKey(): string {
        return $this === self::Receivable ? 'customer_statement' : 'supplier_statement';
    }

    public function agingRoute(): string {
        return $this === self::Receivable ? 'reports.receivableAging' : 'reports.payableAging';
    }

    public function statementRoute(): string {
        return $this === self::Receivable ? 'reports.customerStatement' : 'reports.supplierStatement';
    }

    /** Saldo buku besar (debit - kredit) disajikan positif = masih terutang pada kedua sisi. */
    public function present(BigDecimal $signed): BigDecimal {
        return $this === self::Receivable ? $signed : $signed->negated();
    }
}
