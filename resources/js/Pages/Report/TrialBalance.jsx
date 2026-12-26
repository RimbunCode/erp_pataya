import { Head, Link, usePage } from "@inertiajs/react";
import { ChevronDown, ChevronRight } from "lucide-react";
import { useMemo, useState } from "react";
import { useLaravelReactI18n } from "laravel-react-i18n";

import { Button } from "@/Components/ui/button";
import AppLayout from "@/Layouts/AppLayout";

import FinanceBanners from "./Components/FinanceBanners";
import { formatAmount } from "./Components/formatAmount";
import ReportFilterBar from "./Components/ReportFilterBar";
import ReportLayout from "./Components/ReportLayout";

const BASE_COLUMNS = ["opening", "debit", "credit", "closing"];
// Jurnal penutup tahun buku dipisah dari mutasi dan tampil hanya bila rentang memuatnya (saldo awal + mutasi + penutup
// = saldo akhir).
const CLOSING_ENTRY_COLUMNS = ["closing_entry_debit", "closing_entry_credit"];

// Baris disembunyikan bila salah satu induknya diciutkan. Server mengirim induk selalu sebelum anaknya.
function visibleRows(rows, collapsed) {
  const hidden = new Set();
  return rows.filter((row) => {
    if (
      row.parentId &&
      (hidden.has(row.parentId) || collapsed.has(row.parentId))
    ) {
      hidden.add(row.id);
      return false;
    }
    return true;
  });
}

export default function TrialBalance() {
  const { t } = useLaravelReactI18n();
  const {
    report,
    kpi,
    rows = [],
    totals,
    hasClosingEntries = false,
    checks,
    notices,
    filterFields,
    filterValues,
    ledgerQuery = {},
    preferences,
  } = usePage().props;
  const numberFormat = preferences?.default_number_format;
  const amountColumns = hasClosingEntries
    ? ["opening", "debit", "credit", ...CLOSING_ENTRY_COLUMNS, "closing"]
    : BASE_COLUMNS;
  const [collapsed, setCollapsed] = useState(() => new Set());
  const shown = useMemo(() => visibleRows(rows, collapsed), [rows, collapsed]);

  function toggle(id) {
    setCollapsed((current) => {
      const next = new Set(current);
      if (!next.delete(id)) {
        next.add(id);
      }
      return next;
    });
  }

  function collapseAll() {
    setCollapsed(
      new Set(rows.filter((row) => row.hasChildren).map((row) => row.id)),
    );
  }

  // `route` global, bukan `window.route`: halaman juga dirender di server.
  const ledgerUrl = (accountId) =>
    route("reports.generalLedger", { ...ledgerQuery, account_id: accountId });

  return (
    <AppLayout>
      <Head title={report.name} />
      <div className="flex flex-col gap-4">
        <h1 className="text-2xl font-semibold">{report.name}</h1>
        <FinanceBanners
          notices={notices}
          checks={checks}
          rowCount={rows.length}
        />
        <ReportLayout
          kpi={kpi}
          filters={
            <ReportFilterBar fields={filterFields} values={filterValues} />
          }
        />
        <div className="flex flex-wrap gap-2">
          <Button
            type="button"
            size="sm"
            variant="outline"
            onClick={() => setCollapsed(new Set())}
          >
            {t("report.finance.page.expand_all")}
          </Button>
          <Button
            type="button"
            size="sm"
            variant="outline"
            onClick={collapseAll}
          >
            {t("report.finance.page.collapse_all")}
          </Button>
        </div>
        <div className="overflow-x-auto rounded-lg border bg-card">
          <table className="w-full text-sm">
            <thead className="border-b bg-muted/50">
              <tr>
                <th className="px-3 py-2 text-left">
                  {t("report.finance.columns.account_name")}
                </th>
                <th className="px-3 py-2 text-left">
                  {t("report.finance.columns.balance_type")}
                </th>
                {amountColumns.map((column) => (
                  <th key={column} className="px-3 py-2 text-right">
                    {t(`report.finance.columns.${column}`)}
                  </th>
                ))}
              </tr>
            </thead>
            <tbody>
              {shown.length === 0 && (
                <tr>
                  <td
                    colSpan={2 + amountColumns.length}
                    className="px-3 py-6 text-center text-muted-foreground"
                  >
                    {t("report.finance.page.empty")}
                  </td>
                </tr>
              )}
              {shown.map((row) => {
                const label = `${row.number} - ${row.name}`;
                const Toggle = collapsed.has(row.id)
                  ? ChevronRight
                  : ChevronDown;
                return (
                  <tr
                    key={row.id}
                    className={
                      row.hasChildren ? "border-b font-semibold" : "border-b"
                    }
                  >
                    <td className="px-3 py-1.5">
                      <div
                        className="flex items-center gap-1"
                        style={{ paddingLeft: `${row.level * 1.25}rem` }}
                      >
                        {row.hasChildren ? (
                          <>
                            <Button
                              variant={null}
                              size={null}
                              type="button"
                              aria-expanded={!collapsed.has(row.id)}
                              aria-label={t("report.finance.page.toggle", {
                                name: label,
                              })}
                              onClick={() => toggle(row.id)}
                              className="justify-center gap-0 font-normal rounded hover:bg-accent"
                            >
                              <Toggle className="size-4" aria-hidden="true" />
                            </Button>
                            <span>{label}</span>
                          </>
                        ) : (
                          <Link
                            href={ledgerUrl(row.id)}
                            className="pl-5 underline-offset-2 hover:underline"
                          >
                            {label}
                          </Link>
                        )}
                      </div>
                      {/* Angka baris induk mencakup turunannya; bagian akun itu sendiri ditampilkan agar dapat
                          dicocokkan dengan Buku Besarnya. */}
                      {row.own && (
                        <p
                          className="text-xs font-normal text-muted-foreground"
                          style={{
                            paddingLeft: `${row.level * 1.25 + 1.25}rem`,
                          }}
                        >
                          {t(
                            hasClosingEntries
                              ? "report.finance.page.own_balance_with_closing"
                              : "report.finance.page.own_balance",
                            Object.fromEntries(
                              amountColumns.map((column) => [
                                column.replace("closing_entry_", "entry_"),
                                formatAmount(row.own[column], numberFormat),
                              ]),
                            ),
                          )}{" "}
                          <Link href={ledgerUrl(row.id)} className="underline">
                            {t("report.finance.page.own_ledger", {
                              name: label,
                            })}
                          </Link>
                        </p>
                      )}
                    </td>
                    <td className="px-3 py-1.5">
                      {t(`report.finance.balance_type.${row.balanceType}`)}
                    </td>
                    {amountColumns.map((column) => (
                      <td
                        key={column}
                        className="px-3 py-1.5 text-right tabular-nums"
                      >
                        {formatAmount(row[column], numberFormat)}
                      </td>
                    ))}
                  </tr>
                );
              })}
            </tbody>
            {totals && (
              <tfoot className="border-t-2 font-semibold">
                <tr>
                  <td className="px-3 py-2" colSpan={3}>
                    {t("report.finance.total")}
                  </td>
                  <td className="px-3 py-2 text-right tabular-nums">
                    {formatAmount(totals.debit, numberFormat)}
                  </td>
                  <td className="px-3 py-2 text-right tabular-nums">
                    {formatAmount(totals.credit, numberFormat)}
                  </td>
                  {hasClosingEntries &&
                    CLOSING_ENTRY_COLUMNS.map((column) => (
                      <td
                        key={column}
                        className="px-3 py-2 text-right tabular-nums"
                      >
                        {formatAmount(totals[column], numberFormat)}
                      </td>
                    ))}
                  <td />
                </tr>
              </tfoot>
            )}
          </table>
        </div>
      </div>
    </AppLayout>
  );
}
