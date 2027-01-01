import { Link, usePage } from "@inertiajs/react";
import axios from "axios";
import { useState } from "react";
import { useLaravelReactI18n } from "laravel-react-i18n";

import { Button } from "@/Components/ui/button";
import { cn, replaceIsoDates } from "@/lib/utils";

import { formatAmount } from "./formatAmount";

const WARNING_CLASS =
  "rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900 dark:border-amber-700 dark:bg-amber-950 dark:text-amber-100";
const DANGER_CLASS =
  "rounded-lg border border-destructive/50 bg-destructive/10 p-3 text-sm";

// Tombol "Laporkan masalah ini" untuk satu pemeriksaan yang gagal; memakai endpoint laporan masalah yang sama
// dengan laporan lain.
function ReportCheckButton({ checkKey, reportKey, rowCount, filters }) {
  const { t } = useLaravelReactI18n();
  const [submitting, setSubmitting] = useState(false);
  const [ticketCode, setTicketCode] = useState(null);
  const [failed, setFailed] = useState(false);

  async function report() {
    setSubmitting(true);
    setFailed(false);
    try {
      const { data } = await axios.post(window.route("reports.issues.store"), {
        report: reportKey,
        kpi_rows: rowCount,
        table_rows: rowCount,
        filter: filters,
        check: checkKey,
        url: window.location.href,
      });
      setTicketCode(data.ticketCode);
    } catch {
      setFailed(true);
    } finally {
      setSubmitting(false);
    }
  }

  if (ticketCode) {
    return (
      <p>
        {t("report.finance.page.report_issue_done", { ticket: ticketCode })}
      </p>
    );
  }

  return (
    <div className="flex flex-wrap items-center gap-2">
      <Button
        type="button"
        size="sm"
        variant="outline"
        disabled={submitting}
        onClick={report}
      >
        {t("report.finance.page.report_issue")}
      </Button>
      {failed && <span>{t("report.finance.page.report_issue_failed")}</span>}
    </div>
  );
}

// Banner laporan keuangan: galat filter (galat ekspor ditampilkan ReportLayout), peringatan (posting lag, ringkasan saldo, kualitas data), dan hasil
// pemeriksaan konsistensi.
export default function FinanceBanners({
  notices = [],
  checks = [],
  rowCount = 0,
}) {
  const { t, currentLocale } = useLaravelReactI18n();
  const locale = currentLocale?.();
  const { report, filters = {}, errors = {}, preferences } = usePage().props;
  const numberFormat = preferences?.default_number_format;
  const messages = Object.entries(errors)
    .filter(([key]) => key !== "export")
    .map(([, message]) => message);

  return (
    <div className="flex flex-col gap-2">
      {messages.length > 0 && (
        <div role="alert" className={DANGER_CLASS}>
          {messages.map((message) => (
            <p key={message}>{message}</p>
          ))}
        </div>
      )}
      {notices.map((notice) => (
        <div key={notice.key} role="status" className={WARNING_CLASS}>
          <span>{replaceIsoDates(notice.message, locale)}</span>
          {notice.url && (
            <Link href={notice.url} className="ml-2 font-medium underline">
              {notice.linkLabel}
            </Link>
          )}
        </div>
      ))}
      {checks.length > 0 && (
        <section
          aria-label={t("report.finance.page.checks")}
          className="flex flex-col gap-2"
        >
          {checks.map((check) => {
            const failed = check.status === "failed";
            return (
              <div
                key={check.key}
                role={failed ? "alert" : undefined}
                className={cn(
                  "flex flex-col gap-2",
                  failed ? DANGER_CLASS : "text-sm text-muted-foreground",
                )}
              >
                <p>
                  {check.name}:{" "}
                  <span className="font-medium">
                    {t(`report.finance.check.status.${check.status}`)}
                  </span>
                  {failed &&
                    check.expected !== null &&
                    ` (${t("report.finance.check.difference", {
                      expected: formatAmount(check.expected, numberFormat),
                      actual: formatAmount(check.actual, numberFormat),
                    })})`}
                </p>
                {check.detail && <p>{check.detail}</p>}
                {failed && (
                  <ReportCheckButton
                    checkKey={check.key}
                    reportKey={report.key}
                    rowCount={rowCount}
                    filters={filters}
                  />
                )}
              </div>
            );
          })}
        </section>
      )}
    </div>
  );
}
