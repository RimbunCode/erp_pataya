import { Head, Link, router, usePage } from "@inertiajs/react";
import { useLaravelReactI18n } from "laravel-react-i18n";

import Pagination from "@/Components/Table/Pagination";
import AppLayout from "@/Layouts/AppLayout";

import FinanceBanners from "./Components/FinanceBanners";
import { formatAmount } from "./Components/formatAmount";
import ReportFilterBar from "./Components/ReportFilterBar";
import ReportLayout from "./Components/ReportLayout";

// Semua nilai filter ikut dikirim (kosong = tidak dipakai), supaya pindah halaman tidak menghilangkan filter.
function visit(values, changes) {
  const query = {};
  for (const [key, value] of Object.entries(values ?? {})) {
    query[key] = value ?? "";
  }
  router.get(
    window.location.pathname,
    { ...query, ...changes },
    { preserveState: true, replace: true },
  );
}

// Satu baris angka: judul di kiri, lalu kolom umur, uang muka, kredit, dan neto.
function AmountRow({
  label,
  amounts,
  columns,
  numberFormat,
  className = "",
  indent = false,
}) {
  return (
    <tr className={`border-b ${className}`}>
      <th
        scope="row"
        className={`px-3 py-1.5 text-left font-[inherit] ${indent ? "pl-8" : ""}`}
      >
        {label}
      </th>
      {columns.map((column) => (
        <td
          key={column.key}
          className="whitespace-nowrap px-3 py-1.5 text-right tabular-nums"
        >
          {formatAmount(amounts[column.key], numberFormat)}
        </td>
      ))}
    </tr>
  );
}

// Baris mata uang asing: jumlah asli dan nilai dasarnya.
function CurrencyRows({ currencies, columns, numberFormat }) {
  const { t } = useLaravelReactI18n();

  return currencies.flatMap((currency) =>
    ["original", "base"].map((basis) => (
      <AmountRow
        key={`${currency.code}-${basis}`}
        label={t(`report.finance.page.aging.${basis}`, { code: currency.code })}
        amounts={currency[basis]}
        columns={columns}
        numberFormat={numberFormat}
        className="text-muted-foreground"
        indent
      />
    )),
  );
}

function Reconciliation({ reconciliation, numberFormat }) {
  const { t } = useLaravelReactI18n();
  const title = t("report.finance.page.aging.reconciliation");
  const lines = [
    ["gl", t("report.finance.page.aging.gl"), reconciliation.gl],
    ["aging", t("report.finance.page.aging.aging"), reconciliation.aging],
    [
      "difference",
      t("report.finance.page.aging.difference"),
      reconciliation.difference,
    ],
  ];

  return (
    <section aria-label={title} className="rounded-lg border bg-card">
      <h2 className="border-b bg-muted/50 px-3 py-2 font-semibold">{title}</h2>
      <table className="w-full text-sm">
        <tbody>
          {lines.map(([key, label, amount]) => (
            <tr key={key} className="border-b font-medium">
              <th scope="row" className="px-3 py-1.5 text-left font-[inherit]">
                {label}
              </th>
              <td className="px-3 py-1.5 text-right tabular-nums">
                {formatAmount(amount, numberFormat)}
              </td>
            </tr>
          ))}
          {reconciliation.components.map((component) => (
            <tr key={component.key} className="border-b">
              <th
                scope="row"
                className="px-3 py-1.5 pl-8 text-left font-normal"
              >
                {component.label}
              </th>
              <td className="px-3 py-1.5 text-right tabular-nums">
                {formatAmount(component.amount, numberFormat)}
              </td>
            </tr>
          ))}
        </tbody>
      </table>
    </section>
  );
}

export default function Aging() {
  const { t } = useLaravelReactI18n();
  const {
    report,
    side,
    kpi,
    rows = [],
    bucketColumns = [],
    totals,
    currencyTotals = [],
    reconciliation,
    page,
    perPage,
    total,
    checks,
    notices,
    filterFields,
    filterValues,
    preferences,
  } = usePage().props;
  const numberFormat = preferences?.default_number_format;
  const partyName = (row) =>
    row.name ??
    t(`report.finance.page.aging.unnamed_${side}`, { id: row.partyId });

  return (
    <AppLayout>
      <Head title={report.name} />
      <div className="flex flex-col gap-4">
        <h1 className="text-2xl font-semibold">{report.name}</h1>
        <FinanceBanners notices={notices} checks={checks} rowCount={total} />
        <ReportLayout
          kpi={kpi}
          filters={
            <ReportFilterBar fields={filterFields} values={filterValues} />
          }
        />
        {total === 0 ? (
          <p className="rounded-lg border bg-card p-6 text-center text-muted-foreground">
            {t("report.finance.page.empty")}
          </p>
        ) : (
          <div className="overflow-x-auto rounded-lg border bg-card">
            <table className="w-full text-sm">
              <thead className="border-b bg-muted/50">
                <tr>
                  <th className="px-3 py-2 text-left">
                    {t("report.finance.page.aging.party")}
                  </th>
                  {bucketColumns.map((column) => (
                    <th key={column.key} className="px-3 py-2 text-right">
                      {column.label}
                    </th>
                  ))}
                </tr>
              </thead>
              {rows.map((row) => (
                <tbody key={row.partyId}>
                  <AmountRow
                    label={
                      <Link
                        href={row.url}
                        className="underline"
                        title={t("report.finance.page.aging.ledger")}
                      >
                        {partyName(row)}
                      </Link>
                    }
                    amounts={row.amounts}
                    columns={bucketColumns}
                    numberFormat={numberFormat}
                  />
                  <CurrencyRows
                    currencies={row.currencies}
                    columns={bucketColumns}
                    numberFormat={numberFormat}
                  />
                </tbody>
              ))}
              <tfoot className="font-semibold">
                <AmountRow
                  label={t("report.finance.page.aging.total")}
                  amounts={totals}
                  columns={bucketColumns}
                  numberFormat={numberFormat}
                />
                <CurrencyRows
                  currencies={currencyTotals}
                  columns={bucketColumns}
                  numberFormat={numberFormat}
                />
              </tfoot>
            </table>
          </div>
        )}
        <Pagination
          currentPage={page}
          totalPages={Math.ceil(total / perPage)}
          onPageChanged={(next) => visit(filterValues, { page: next })}
        />
        {reconciliation && (
          <Reconciliation
            reconciliation={reconciliation}
            numberFormat={numberFormat}
          />
        )}
      </div>
    </AppLayout>
  );
}
