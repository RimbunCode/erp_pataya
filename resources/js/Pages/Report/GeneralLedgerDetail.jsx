import { Head, Link, router, usePage } from "@inertiajs/react";
import { useLaravelReactI18n } from "laravel-react-i18n";

import { Badge } from "@/Components/ui/badge";
import Pagination from "@/Components/Table/Pagination";
import AppLayout from "@/Layouts/AppLayout";
import { formatIsoDateTime } from "@/lib/utils";

import FinanceBanners from "./Components/FinanceBanners";
import { formatAmount } from "./Components/formatAmount";
import ReportFilterBar from "./Components/ReportFilterBar";
import ReportLayout from "./Components/ReportLayout";
import { Button } from "@/Components/ui/button";

const COLUMNS = [
  "date",
  "journal_code",
  "source",
  "party",
  "description",
  "debit",
  "credit",
  "balance",
];
const NUMERIC = ["debit", "credit", "balance"];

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

function AccountSection({ account, rows, numberFormat, onFilterSource }) {
  const { t, currentLocale } = useLaravelReactI18n();
  const locale = currentLocale?.();
  const title = `${account.number} - ${account.name}`;
  const amount = (value) => formatAmount(value, numberFormat);

  return (
    <section
      aria-label={title}
      className="overflow-x-auto rounded-lg border bg-card"
    >
      <h2 className="border-b bg-muted/50 px-3 py-2 font-semibold">{title}</h2>
      <table className="w-full text-sm">
        <thead className="border-b">
          <tr>
            {COLUMNS.map((column) => (
              <th
                key={column}
                className={`px-3 py-2 ${NUMERIC.includes(column) ? "text-right" : "text-left"}`}
              >
                {t(`report.finance.columns.${column}`)}
              </th>
            ))}
          </tr>
        </thead>
        <tbody>
          <tr className="border-b italic">
            <td className="px-3 py-1.5" colSpan={7}>
              {t(
                account.continuesBefore
                  ? "report.finance.page.carried"
                  : "report.finance.page.opening",
              )}
            </td>
            <td className="px-3 py-1.5 text-right tabular-nums">
              {amount(
                account.continuesBefore ? account.carried : account.opening,
              )}
            </td>
          </tr>
          {rows.map((row) => (
            <tr key={row.id} className="border-b">
              <td className="whitespace-nowrap px-3 py-1.5">
                {formatIsoDateTime(row.date, locale)}
              </td>
              <td className="px-3 py-1.5">
                {row.journalUrl ? (
                  <Link href={row.journalUrl} className="underline">
                    {row.journalCode}
                  </Link>
                ) : (
                  row.journalCode
                )}
                {row.legacy && (
                  <Badge variant="outline" className="ml-1">
                    {t("report.finance.page.legacy")}
                  </Badge>
                )}
              </td>
              <td className="px-3 py-1.5">
                {row.source && (
                  <div className="flex flex-col">
                    {row.source.url ? (
                      <Link href={row.source.url} className="underline">
                        {`${row.source.typeLabel} ${row.source.code ?? ""}`}
                      </Link>
                    ) : (
                      <span>
                        {`${row.source.typeLabel} ${row.source.code ?? ""}`}
                      </span>
                    )}
                    <Button
                      variant={null}
                      size={null}
                      type="button"
                      onClick={() => onFilterSource(row.source)}
                      className="justify-start gap-0 font-normal whitespace-normal self-start text-xs text-muted-foreground hover:underline"
                    >
                      {t("report.finance.page.filter_source")}
                    </Button>
                  </div>
                )}
              </td>
              <td className="px-3 py-1.5">
                {row.party && (row.party.name ?? row.party.typeLabel)}
              </td>
              <td className="px-3 py-1.5">{row.description}</td>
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
            <td className="px-3 py-2" colSpan={5}>
              {t("report.finance.page.total_account")}
            </td>
            <td className="px-3 py-2 text-right tabular-nums">
              {amount(account.debit)}
            </td>
            <td className="px-3 py-2 text-right tabular-nums">
              {amount(account.credit)}
            </td>
            <td className="px-3 py-2 text-right tabular-nums">
              {amount(account.closing)}
            </td>
          </tr>
        </tfoot>
      </table>
      {account.continuesAfter && (
        <p className="border-t px-3 py-2 text-xs text-muted-foreground">
          {t("report.finance.page.continues")}
        </p>
      )}
    </section>
  );
}

export default function GeneralLedgerDetail() {
  const { t } = useLaravelReactI18n();
  const {
    report,
    kpi,
    rows = [],
    accounts = [],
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
        {accounts.length === 0 && (
          <p className="rounded-lg border bg-card p-6 text-center text-muted-foreground">
            {t("report.finance.page.empty")}
          </p>
        )}
        {accounts.map((account) => (
          <AccountSection
            key={account.id}
            account={account}
            rows={rows.filter((row) => row.accountId === account.id)}
            numberFormat={numberFormat}
            onFilterSource={(source) =>
              visit(filterValues, {
                source_type: source.type,
                source_id: source.id,
              })
            }
          />
        ))}
        <Pagination
          currentPage={page}
          totalPages={Math.ceil(total / perPage)}
          onPageChanged={(next) => visit(filterValues, { page: next })}
        />
      </div>
    </AppLayout>
  );
}
