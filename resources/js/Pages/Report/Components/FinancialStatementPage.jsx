import { Head, Link, usePage } from "@inertiajs/react";
import { ChevronDown, ChevronRight } from "lucide-react";
import { useMemo, useState } from "react";
import { useLaravelReactI18n } from "laravel-react-i18n";

import { Button } from "@/Components/ui/button";
import AppLayout from "@/Layouts/AppLayout";
import { cn, replaceIsoDates } from "@/lib/utils";

import FinanceBanners from "./FinanceBanners";
import { formatAmount } from "./formatAmount";
import ReportFilterBar from "./ReportFilterBar";
import ReportLayout from "./ReportLayout";

const EMPHASIZED = ["section", "total", "result"];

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

// Halaman laporan hierarkis Laba Rugi, Neraca, dan Arus Kas: bagian, akun bertingkat, subtotal, dan kolom pembanding.
export default function FinancialStatementPage({
  noteKey = "report.finance.statement.basic_version",
}) {
  const { t, currentLocale } = useLaravelReactI18n();
  const locale = currentLocale?.();
  const {
    report,
    kpi,
    rows = [],
    columns,
    checks,
    notices,
    filterFields,
    filterValues,
    ledgerQuery = {},
    preferences,
  } = usePage().props;
  const numberFormat = preferences?.default_number_format;
  const [collapsed, setCollapsed] = useState(() => new Set());
  const shown = useMemo(() => visibleRows(rows, collapsed), [rows, collapsed]);
  const compared = Boolean(columns?.comparative);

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

  const amountCell = (value, suffix = "") => (
    <td className="px-3 py-1.5 text-right tabular-nums">
      {value === null || value === undefined
        ? ""
        : `${formatAmount(value, numberFormat)}${suffix}`}
    </td>
  );

  return (
    <AppLayout>
      <Head title={report.name} />
      <div className="flex flex-col gap-4">
        <div>
          <h1 className="text-2xl font-semibold">{report.name}</h1>
          <p className="text-sm text-muted-foreground">{t(noteKey)}</p>
        </div>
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
                <th className="px-3 py-2 text-right">
                  {replaceIsoDates(columns?.current, locale)}
                </th>
                {compared && (
                  <>
                    <th className="px-3 py-2 text-right">
                      {replaceIsoDates(columns.comparative, locale)}
                    </th>
                    <th className="px-3 py-2 text-right">
                      {t("report.finance.columns.difference")}
                    </th>
                    <th className="px-3 py-2 text-right">
                      {t("report.finance.columns.percent")}
                    </th>
                  </>
                )}
              </tr>
            </thead>
            <tbody>
              {shown.map((row) => {
                const label = row.code
                  ? `${row.code} - ${row.label}`
                  : row.label;
                const Toggle = collapsed.has(row.id)
                  ? ChevronRight
                  : ChevronDown;
                // Akun tanpa anak dan baris "akun ini sendiri" dapat ditelusuri ke Buku Besar.
                const linked = row.accountId && !row.hasChildren;
                return (
                  <tr
                    key={row.id}
                    className={cn(
                      "border-b",
                      (row.hasChildren || EMPHASIZED.includes(row.kind)) &&
                        "font-semibold",
                      row.kind === "result" && "border-t-2 bg-muted/30",
                    )}
                  >
                    <td className="px-3 py-1.5">
                      <div
                        className="flex items-center gap-1"
                        style={{ paddingLeft: `${row.level * 1.25}rem` }}
                      >
                        {row.hasChildren && (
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
                        )}
                        {linked ? (
                          <Link
                            href={ledgerUrl(row.accountId)}
                            className="pl-5 underline-offset-2 hover:underline"
                          >
                            {label}
                          </Link>
                        ) : (
                          <span>{label}</span>
                        )}
                      </div>
                    </td>
                    {amountCell(row.amount)}
                    {compared && (
                      <>
                        {amountCell(row.comparative)}
                        {amountCell(row.difference)}
                        {amountCell(row.percent, "%")}
                      </>
                    )}
                  </tr>
                );
              })}
            </tbody>
          </table>
        </div>
      </div>
    </AppLayout>
  );
}
