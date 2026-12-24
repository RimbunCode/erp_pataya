import axios from "axios";
import { useState } from "react";

import { Button } from "@/Components/ui/button";
import { useLaravelReactI18n } from "laravel-react-i18n";

// Banner peringatan saat KPI laporan tidak cocok dengan isi tabel.
// Tombol "Laporkan masalah ini" tampil untuk semua pengguna yang melihat banner.
// Tombol "Hitung ulang akurat" hanya tampil bila canRecount (izin administratif, Req 5.5).
export default function ConsistencyWarning({
  reportKey,
  kpiRows,
  tableRows,
  filter = {},
  canRecount = false,
  onRecount = null,
}) {
  const { t } = useLaravelReactI18n();
  const [submitting, setSubmitting] = useState(false);
  const [ticketCode, setTicketCode] = useState(null);
  const [failed, setFailed] = useState(false);
  const [recounting, setRecounting] = useState(false);
  const [recountFailed, setRecountFailed] = useState(false);

  async function reportIssue() {
    setSubmitting(true);
    setFailed(false);
    try {
      const { data } = await axios.post(window.route("reports.issues.store"), {
        report: reportKey,
        kpi_rows: kpiRows,
        table_rows: tableRows,
        filter,
        url: window.location.href,
      });
      setTicketCode(data.ticketCode);
    } catch {
      setFailed(true);
    } finally {
      setSubmitting(false);
    }
  }

  async function recount() {
    setRecounting(true);
    setRecountFailed(false);
    try {
      await onRecount();
    } catch {
      setRecountFailed(true);
    } finally {
      setRecounting(false);
    }
  }

  return (
    <div
      role="alert"
      className="flex flex-col gap-2 rounded-lg border border-amber-300 bg-amber-50 p-4 text-sm text-amber-900 dark:border-amber-700 dark:bg-amber-950 dark:text-amber-100"
    >
      <p>
        {t("report.widget.mismatch", {
          kpi_rows: kpiRows,
          table_rows: tableRows,
        })}
      </p>
      <div className="flex flex-wrap items-center gap-2">
        {ticketCode ? (
          <span>
            {t("report.finance.page.report_issue_done", { ticket: ticketCode })}
          </span>
        ) : (
          <Button
            type="button"
            size="sm"
            variant="outline"
            disabled={submitting}
            onClick={reportIssue}
          >
            {t("report.finance.page.report_issue")}
          </Button>
        )}
        {canRecount && onRecount && (
          <Button
            type="button"
            size="sm"
            variant="outline"
            disabled={recounting}
            onClick={recount}
          >
            {t("report.widget.recount_accurate")}
          </Button>
        )}
        {failed && <span>{t("report.finance.page.report_issue_failed")}</span>}
        {recountFailed && <span>{t("report.widget.recount_failed")}</span>}
      </div>
    </div>
  );
}
