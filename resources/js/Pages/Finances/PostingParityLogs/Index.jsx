import { useState } from "react";
import { Head, router, useForm, usePage } from "@inertiajs/react";
import { useLaravelReactI18n } from "laravel-react-i18n";

import AppLayout from "@/Layouts/AppLayout";
import { Badge } from "@/Components/ui/badge";
import { Button } from "@/Components/ui/button";
import { Label } from "@/Components/ui/label";
import DatetimePicker from "@/Components/DatetimePicker";
import Select from "@/Components/Select";

const STATUS_VARIANT = {
  match: "default",
  rounding: "secondary",
  config_diff: "secondary",
  mismatch: "destructive",
  engine_error: "destructive",
};

/**
 * Halaman Parity Log baca-saja sebagai riwayat (Finance Fase 2, Requirement 8.3): filter jenis dokumen/status/tanggal.
 * Kontrol ubah mode off/shadow/on dihapus 2026-11-22 (Q-P2-23, opsi A): engine selalu aktif dan tidak ada catatan baru.
 * @param {object} props
 * @param {object} [props.logs] paginator Laravel
 * @param {{document_type: string, status: string, date_from: string, date_to: string}} [props.filters]
 * @param {string[]} [props.documentTypes]
 * @param {string[]} [props.statuses]
 * @returns {import("react").JSX.Element}
 */
export default function Index({
  logs = { data: [], total: 0 },
  filters = {},
  documentTypes = [],
  statuses = [],
}) {
  const { t, currentLocale } = useLaravelReactI18n();
  const route = window.route;
  const pageErrors = Object.values(usePage()?.props?.errors ?? {});
  const [openDiff, setOpenDiff] = useState(null);
  const filterForm = useForm({
    document_type: filters.document_type ?? "",
    status: filters.status ?? "",
    date_from: filters.date_from ?? "",
    date_to: filters.date_to ?? "",
  });

  const title = t("finances.postingParityLog.title");
  const docLabel = (type) =>
    t(`finances.postingParityLog.columns.document_type.options.${type}`);

  const applyFilters = (event) => {
    event.preventDefault();
    const query = Object.fromEntries(
      Object.entries(filterForm.data).filter(([, value]) => value !== ""),
    );
    router.get(route("postingParityLogs.index"), query, {
      preserveState: true,
      preserveScroll: true,
    });
  };

  const resetFilters = () => {
    filterForm.setData({
      document_type: "",
      status: "",
      date_from: "",
      date_to: "",
    });
    router.get(
      route("postingParityLogs.index"),
      {},
      { preserveState: true, preserveScroll: true },
    );
  };

  const formatDate = (value) => {
    if (!value) {
      return "";
    }
    try {
      return new Date(value).toLocaleString(currentLocale?.());
    } catch {
      return value;
    }
  };

  return (
    <AppLayout>
      <Head title={title} />
      <div className="grid gap-6 pt-4">
        <h1 className="text-xl font-bold">{title}</h1>

        {pageErrors.length > 0 && (
          <div
            role="alert"
            data-testid="page-errors"
            className="grid gap-1 rounded-md border border-destructive/50 bg-destructive/10 p-3 text-sm text-destructive"
          >
            {pageErrors.map((message) => (
              <span key={message}>{message}</span>
            ))}
          </div>
        )}

        <form
          onSubmit={applyFilters}
          className="flex flex-wrap items-end gap-3 rounded-md border p-4"
          data-testid="filter-form"
        >
          <div className="grid gap-2">
            <Label htmlFor="filter-document-type">
              {t("finances.postingParityLog.filters.document_type")}
            </Label>
            <Select
              id="filter-document-type"
              className="w-48"
              placeholder={t("finances.postingParityLog.filters.all")}
              value={filterForm.data.document_type}
              onValueChange={(value) =>
                filterForm.setData("document_type", value ?? "")
              }
              options={[
                {
                  value: "",
                  label: t("finances.postingParityLog.filters.all"),
                },
                ...documentTypes.map((type) => ({
                  value: type,
                  label: docLabel(type),
                })),
              ]}
            />
          </div>
          <div className="grid gap-2">
            <Label htmlFor="filter-status">
              {t("finances.postingParityLog.filters.status")}
            </Label>
            <Select
              id="filter-status"
              className="w-48"
              placeholder={t("finances.postingParityLog.filters.all")}
              value={filterForm.data.status}
              onValueChange={(value) =>
                filterForm.setData("status", value ?? "")
              }
              options={[
                {
                  value: "",
                  label: t("finances.postingParityLog.filters.all"),
                },
                ...statuses.map((status) => ({
                  value: status,
                  label: t(
                    `finances.postingParityLog.columns.status.options.${status}`,
                  ),
                })),
              ]}
            />
          </div>
          <div className="grid gap-2">
            <Label htmlFor="filter-date-from">
              {t("finances.postingParityLog.filters.date_from")}
            </Label>
            <DatetimePicker
              id="filter-date-from"
              type="date"
              className="w-48"
              value={filterForm.data.date_from}
              onValueChange={(value) =>
                filterForm.setData("date_from", value ?? "")
              }
            />
          </div>
          <div className="grid gap-2">
            <Label htmlFor="filter-date-to">
              {t("finances.postingParityLog.filters.date_to")}
            </Label>
            <DatetimePicker
              id="filter-date-to"
              type="date"
              className="w-48"
              value={filterForm.data.date_to}
              onValueChange={(value) =>
                filterForm.setData("date_to", value ?? "")
              }
            />
          </div>
          <Button type="submit">
            {t("finances.postingParityLog.filters.apply")}
          </Button>
          <Button type="button" variant="outline" onClick={resetFilters}>
            {t("finances.postingParityLog.filters.reset")}
          </Button>
        </form>

        <section className="grid gap-2">
          <p className="text-sm text-muted-foreground">
            {t("finances.postingParityLog.list.total", {
              count: logs.total ?? logs.data.length,
            })}
          </p>
          {logs.data.length === 0 ? (
            <p
              className="text-sm text-muted-foreground"
              data-testid="empty-state"
            >
              {t("finances.postingParityLog.list.empty")}
            </p>
          ) : (
            <div className="overflow-x-auto rounded-md border">
              <table className="w-full text-sm">
                <thead className="bg-muted/50 text-left">
                  <tr>
                    <th className="px-3 py-2">
                      {t("finances.postingParityLog.columns.document_type")}
                    </th>
                    <th className="px-3 py-2">
                      {t("finances.postingParityLog.columns.status")}
                    </th>
                    <th className="px-3 py-2">
                      {t("finances.postingParityLog.columns.source_type")}
                    </th>
                    <th className="px-3 py-2">
                      {t("finances.postingParityLog.columns.source_id")}
                    </th>
                    <th className="px-3 py-2">
                      {t("finances.postingParityLog.columns.created_at")}
                    </th>
                    <th className="px-3 py-2">
                      <span className="sr-only">
                        {t("finances.postingParityLog.columns.diff")}
                      </span>
                    </th>
                  </tr>
                </thead>
                <tbody>
                  {logs.data.map((log) => {
                    const hasDiff =
                      log.diff && Object.keys(log.diff).length > 0;

                    return (
                      <tr
                        key={log.id}
                        className="border-t align-top"
                        data-testid="parity-log"
                      >
                        <td className="px-3 py-2">
                          {docLabel(log.document_type)}
                        </td>
                        <td className="px-3 py-2">
                          <Badge variant={STATUS_VARIANT[log.status]}>
                            {t(
                              `finances.postingParityLog.columns.status.options.${log.status}`,
                            )}
                          </Badge>
                        </td>
                        <td className="px-3 py-2">{log.source_type}</td>
                        <td className="px-3 py-2 font-mono text-xs">
                          {log.source_id}
                        </td>
                        <td className="px-3 py-2">
                          {formatDate(log.created_at)}
                        </td>
                        <td className="px-3 py-2">
                          {hasDiff && (
                            <div className="grid gap-1">
                              <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                onClick={() =>
                                  setOpenDiff(
                                    openDiff === log.id ? null : log.id,
                                  )
                                }
                              >
                                {openDiff === log.id
                                  ? t(
                                      "finances.postingParityLog.list.hide_diff",
                                    )
                                  : t(
                                      "finances.postingParityLog.list.show_diff",
                                    )}
                              </Button>
                              {openDiff === log.id && (
                                <pre className="max-w-xl overflow-x-auto rounded bg-muted p-2 text-xs">
                                  {JSON.stringify(log.diff, null, 2)}
                                </pre>
                              )}
                            </div>
                          )}
                        </td>
                      </tr>
                    );
                  })}
                </tbody>
              </table>
            </div>
          )}

          {(logs.prev_page_url || logs.next_page_url) && (
            <div className="flex justify-end gap-2">
              <Button
                type="button"
                variant="outline"
                size="sm"
                disabled={!logs.prev_page_url}
                aria-label={t("finances.postingParityLog.list.previous")}
                onClick={() => router.get(logs.prev_page_url)}
              >
                &laquo;
              </Button>
              <Button
                type="button"
                variant="outline"
                size="sm"
                disabled={!logs.next_page_url}
                aria-label={t("finances.postingParityLog.list.next")}
                onClick={() => router.get(logs.next_page_url)}
              >
                &raquo;
              </Button>
            </div>
          )}
        </section>
      </div>
    </AppLayout>
  );
}
