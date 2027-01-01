import { Head, Link, router, usePage } from "@inertiajs/react";
import { useLaravelReactI18n } from "laravel-react-i18n";

import { formatIsoDateTime } from "@/lib/utils";

import Pagination from "@/Components/Table/Pagination";
import AppLayout from "@/Layouts/AppLayout";

import FinanceBanners from "./Components/FinanceBanners";
import { formatAmount } from "./Components/formatAmount";
import ReportFilterBar from "./Components/ReportFilterBar";
import ReportLayout from "./Components/ReportLayout";

const COLUMNS = [
  "date",
  "journal_code",
  "account",
  "source",
  "description",
  "debit",
  "credit",
  "balance",
];
const NUMERIC = ["debit", "credit", "balance"];
// Isi buku besar: server hanya mengirimnya dengan izin lihat Buku Besar (`ledgerDetail`).
const LEDGER_ONLY = ["journal_code", "account", "description"];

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

export default function PartyStatement() {
  const { t, currentLocale } = useLaravelReactI18n();
  const {
    report,
    side,
    party,
    ledgerDetail = false,
    kpi,
    rows = [],
    carried,
    closing,
    debit,
    credit,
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
  const amount = (value) => formatAmount(value, numberFormat);
  const name =
    party &&
    (party.name ??
      t(`report.finance.page.aging.unnamed_${side}`, { id: party.id }));
  const columns = ledgerDetail
    ? COLUMNS
    : COLUMNS.filter((column) => !LEDGER_ONLY.includes(column));
  const labelSpan = columns.length - NUMERIC.length;
  const columnLabel = (column) =>
    column === "account"
      ? t("report.finance.page.statement.account")
      : t(`report.finance.columns.${column}`);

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
        {!party ? (
          <p className="rounded-lg border bg-card p-6 text-center text-muted-foreground">
            {t("report.finance.page.statement.choose")}
          </p>
        ) : (
          <section
            aria-label={name}
            className="overflow-x-auto rounded-lg border bg-card"
          >
            <h2 className="border-b bg-muted/50 px-3 py-2 font-semibold">
              {name}
            </h2>
            <table className="w-full text-sm">
              <thead className="border-b">
                <tr>
                  {columns.map((column) => (
                    <th
                      key={column}
                      className={`px-3 py-2 ${NUMERIC.includes(column) ? "text-right" : "text-left"}`}
                    >
                      {columnLabel(column)}
                    </th>
                  ))}
                </tr>
              </thead>
              <tbody>
                <tr className="border-b italic">
                  <td className="px-3 py-1.5" colSpan={columns.length - 1}>
                    {t(
                      page > 1
                        ? "report.finance.page.carried"
                        : "report.finance.page.opening",
                    )}
                  </td>
                  <td className="px-3 py-1.5 text-right tabular-nums">
                    {amount(carried)}
                  </td>
                </tr>
                {rows.map((row) => (
                  <tr key={row.id} className="border-b">
                    <td className="whitespace-nowrap px-3 py-1.5">
                      {formatIsoDateTime(row.date, currentLocale?.())}
                    </td>
                    {ledgerDetail && (
                      <>
                        <td className="px-3 py-1.5">
                          {row.journalUrl ? (
                            <Link href={row.journalUrl} className="underline">
                              {row.journalCode}
                            </Link>
                          ) : (
                            row.journalCode
                          )}
                        </td>
                        <td className="px-3 py-1.5">
                          {`${row.accountNumber} - ${row.accountName}`}
                        </td>
                      </>
                    )}
                    <td className="px-3 py-1.5">
                      {row.source &&
                        (row.source.url ? (
                          <Link href={row.source.url} className="underline">
                            {`${row.source.typeLabel} ${row.source.code ?? ""}`}
                          </Link>
                        ) : (
                          `${row.source.typeLabel} ${row.source.code ?? ""}`
                        ))}
                    </td>
                    {ledgerDetail && (
                      <td className="px-3 py-1.5">{row.description}</td>
                    )}
                    {NUMERIC.map((column) => (
                      <td
                        key={column}
                        className="px-3 py-1.5 text-right tabular-nums"
                      >
                        {amount(row[column])}
                      </td>
                    ))}
                  </tr>
                ))}
              </tbody>
              <tfoot className="font-semibold">
                <tr>
                  <td className="px-3 py-2" colSpan={labelSpan}>
                    {t("report.finance.page.statement.total")}
                  </td>
                  <td className="px-3 py-2 text-right tabular-nums">
                    {amount(debit)}
                  </td>
                  <td className="px-3 py-2 text-right tabular-nums">
                    {amount(credit)}
                  </td>
                  <td className="px-3 py-2 text-right tabular-nums">
                    {amount(closing)}
                  </td>
                </tr>
              </tfoot>
            </table>
          </section>
        )}
        <Pagination
          currentPage={page}
          totalPages={Math.ceil(total / perPage)}
          onPageChanged={(next) => visit(filterValues, { page: next })}
        />
      </div>
    </AppLayout>
  );
}
