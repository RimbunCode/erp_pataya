import { useState } from "react";
import { Head, router, usePage } from "@inertiajs/react";
import { TriangleAlert } from "lucide-react";
import { useLaravelReactI18n } from "laravel-react-i18n";

import AppLayout from "@/Layouts/AppLayout";
import { Badge } from "@/Components/ui/badge";
import { Button } from "@/Components/ui/button";
import InputError from "@/Components/InputError";
import { cn, formatDateTime, formatIsoDate } from "@/lib/utils";
import { formatAmount } from "@/Pages/Report/Components/formatAmount";
import YearEndDialog from "./YearEndDialog";

const NOTICE_CLASS =
  "flex items-start gap-2 rounded-md border border-amber-500/50 bg-amber-50 p-3 text-sm text-amber-900 dark:bg-amber-950/30 dark:text-amber-200";

function Notice({ children, testId }) {
  return (
    <div role="alert" data-testid={testId} className={NOTICE_CLASS}>
      <TriangleAlert className="mt-0.5 size-4 shrink-0" aria-hidden="true" />
      <div className="grid gap-1">{children}</div>
    </div>
  );
}

const isZero = (value) => Number(value) === 0;

/**
 * Halaman Tutup Tahun (Finance Fase 6, Requirement 6 dan 7.2, Task 8.5): pratinjau penutupan tahun buku terpilih (query
 * `year`), penutupan, pembukaan kembali, dan riwayat. Izin hanya menentukan tombol; server memeriksa ulang setiap aksi
 * dari database. Teks pengguna (nama akun, alasan) dirender sebagai teks biasa.
 * @param {object} props
 * @param {object[]} [props.fiscalYears]
 * @param {string|null} [props.selectedId]
 * @param {object|null} [props.preview]
 * @param {object[]} [props.history]
 * @param {boolean} [props.canPreview]
 * @param {boolean} [props.canClose]
 * @param {boolean} [props.canReopen]
 * @param {number} [props.maxReasonLength]
 * @returns {import("react").JSX.Element}
 */
export default function Index({
  fiscalYears = [],
  selectedId = null,
  preview = null,
  history = [],
  canPreview = false,
  canClose = false,
  canReopen = false,
  maxReasonLength = 1000,
}) {
  const { t, currentLocale } = useLaravelReactI18n();
  const route = window.route;
  const { errors = {}, preferences } = usePage().props;
  const numberFormat = preferences?.default_number_format;
  const [target, setTarget] = useState(null);

  const money = (value) => formatAmount(value, numberFormat);
  const selectYear = (id) => {
    router.get(
      route("yearEndClosings.index"),
      { year: id },
      { preserveScroll: true, preserveState: true },
    );
  };

  const closed = preview?.already_closed === true;
  const blocked = preview !== null && preview.blockers.length > 0;
  const closeDisabled =
    !preview?.can_close || preview?.fingerprint == null || !canClose;
  // Galat aksi dari server tampil di halaman bila dialog sudah tertutup.
  const pageError =
    target === null ? (errors.closing ?? errors.reopen ?? null) : null;

  const netKey =
    preview === null || preview.net_profit === null
      ? null
      : isZero(preview.net_profit)
        ? "net_zero"
        : String(preview.net_profit).startsWith("-")
          ? "net_loss"
          : "net_profit";
  const netValue =
    netKey === "net_loss"
      ? String(preview.net_profit).replace("-", "")
      : preview?.net_profit;

  return (
    <AppLayout>
      <Head title={t("finances.yearEndClosing.title")} />
      <div className="grid gap-6 pt-4">
        <div className="grid gap-1">
          <h1 className="text-xl font-bold">
            {t("finances.yearEndClosing.title")}
          </h1>
          <p className="text-sm text-muted-foreground">
            {t("finances.yearEndClosing.description")}
          </p>
        </div>

        {fiscalYears.length === 0 && (
          <p
            className="text-sm text-muted-foreground"
            data-testid="empty-state"
          >
            {t("finances.yearEndClosing.years.empty")}
          </p>
        )}

        <div className="grid gap-6 lg:grid-cols-[16rem_1fr]">
          <nav
            aria-label={t("finances.yearEndClosing.years.title")}
            className="grid content-start gap-1"
          >
            {fiscalYears.map((year) => (
              <Button
                variant={null}
                size={null}
                key={year.id}
                type="button"
                data-testid="year-row"
                aria-current={selectedId === year.id ? "true" : undefined}
                aria-label={t("finances.yearEndClosing.years.select", {
                  year: year.name,
                })}
                onClick={() => selectYear(year.id)}
                className={cn(
                  "font-normal whitespace-normal focus-visible:border!",
                  "flex w-full items-center justify-between gap-2 rounded-md border px-3 py-2 text-left text-sm hover:bg-muted/50",
                  selectedId === year.id && "bg-muted",
                )}
              >
                <span>{year.name}</span>
                <Badge
                  variant={year.status === "open" ? "default" : "secondary"}
                >
                  {t(
                    `finances.yearEndClosing.columns.status.options.${year.status}`,
                  )}
                </Badge>
              </Button>
            ))}
          </nav>

          <div className="grid content-start gap-4" data-testid="preview-panel">
            {!canPreview && (
              <p
                className="text-sm text-muted-foreground"
                data-testid="no-permission"
              >
                {t("finances.yearEndClosing.preview.no_permission")}
              </p>
            )}
            {canPreview && preview === null && fiscalYears.length > 0 && (
              <p className="text-sm text-muted-foreground">
                {t("finances.yearEndClosing.years.none")}
              </p>
            )}

            {pageError && (
              <div role="alert" data-testid="action-error">
                <InputError message={pageError} />
              </div>
            )}

            {preview !== null && (
              <>
                <div className="flex flex-wrap items-center gap-2">
                  <h2 className="text-lg font-semibold">
                    {t("finances.yearEndClosing.preview.title")}:{" "}
                    {preview.year.name}
                  </h2>
                  <Badge variant={closed ? "secondary" : "default"}>
                    {t(
                      `finances.yearEndClosing.columns.status.options.${preview.year.status}`,
                    )}
                  </Badge>
                </div>

                <dl
                  className="grid gap-x-6 gap-y-1 text-sm sm:grid-cols-2"
                  data-testid="preview-meta"
                >
                  <div className="flex gap-2">
                    <dt className="text-muted-foreground">
                      {t("finances.yearEndClosing.preview.closing_date")}
                    </dt>
                    <dd>
                      {formatIsoDate(preview.closing_date, currentLocale?.())}
                    </dd>
                  </div>
                  {preview.detail_visible && (
                    <>
                      <div className="flex gap-2">
                        <dt className="text-muted-foreground">
                          {t("finances.yearEndClosing.preview.retained")}
                        </dt>
                        <dd data-testid="retained-account">
                          {preview.retained_account ??
                            t("finances.yearEndClosing.preview.retained_none")}
                        </dd>
                      </div>
                      <div className="flex gap-2">
                        <dt className="text-muted-foreground">
                          {t("finances.yearEndClosing.preview.accounts")}
                        </dt>
                        <dd data-testid="account-count">
                          {preview.account_count}
                        </dd>
                      </div>
                    </>
                  )}
                  {netKey !== null && (
                    <div className="flex gap-2">
                      <dt className="text-muted-foreground">
                        {t(`finances.yearEndClosing.preview.${netKey}`)}
                      </dt>
                      <dd data-testid="net-result">{money(netValue)}</dd>
                    </div>
                  )}
                </dl>

                <section className="grid gap-1" data-testid="periods-section">
                  <h3 className="text-base font-semibold">
                    {t("finances.yearEndClosing.preview.periods")}
                  </h3>
                  <ul className="flex flex-wrap gap-2 text-sm">
                    {preview.periods.map((period) => (
                      <li key={period.id} data-testid="period-item">
                        <Badge
                          variant={
                            period.status === "open" ? "default" : "secondary"
                          }
                        >
                          {period.name}:{" "}
                          {t(
                            `finances.fiscalPeriod.columns.status.options.${period.status}`,
                          )}
                        </Badge>
                      </li>
                    ))}
                  </ul>
                </section>

                {closed && (
                  <p className="text-sm" data-testid="already-closed">
                    {t("finances.yearEndClosing.preview.already_closed")}
                    {!preview.needs_journal &&
                      ` ${t("finances.yearEndClosing.preview.no_journal")}`}
                  </p>
                )}

                {blocked && !closed && (
                  <Notice testId="blockers">
                    <p className="font-medium">
                      {t("finances.yearEndClosing.preview.blockers")}
                    </p>
                    {preview.blockers.map((blocker) => (
                      <p key={blocker.code} data-testid="blocker">
                        {blocker.message}
                      </p>
                    ))}
                  </Notice>
                )}

                {!blocked &&
                  !closed &&
                  preview.detail_visible &&
                  !preview.needs_journal && (
                    <p
                      className="text-sm text-muted-foreground"
                      data-testid="nothing-to-close"
                    >
                      {t("finances.yearEndClosing.preview.nothing")}
                    </p>
                  )}

                {!blocked && !closed && canClose && (
                  <p className="text-sm" data-testid="ready">
                    {t("finances.yearEndClosing.preview.ready")}
                  </p>
                )}

                {(canClose || canReopen) && (
                  <div className="flex flex-wrap gap-2" data-testid="actions">
                    {canClose && !closed && (
                      <Button
                        type="button"
                        disabled={closeDisabled}
                        onClick={() =>
                          setTarget({
                            action: "close",
                            year: preview.year.name,
                            yearId: preview.year.id,
                            closingDate: preview.closing_date,
                            fingerprint: preview.fingerprint,
                          })
                        }
                      >
                        {t("finances.yearEndClosing.actions.close")}
                      </Button>
                    )}
                    {canReopen && closed && (
                      <Button
                        type="button"
                        variant="outline"
                        onClick={() =>
                          setTarget({
                            action: "reopen",
                            year: preview.year.name,
                            yearId: preview.year.id,
                          })
                        }
                      >
                        {t("finances.yearEndClosing.actions.reopen")}
                      </Button>
                    )}
                  </div>
                )}

                <section className="grid gap-2" data-testid="accounts-section">
                  <h3 className="text-base font-semibold">
                    {t("finances.yearEndClosing.preview.accounts_table.title")}
                  </h3>
                  {!preview.detail_visible && (
                    <p
                      className="text-sm text-muted-foreground"
                      data-testid="detail-hidden"
                    >
                      {t(
                        "finances.yearEndClosing.preview.accounts_table.hidden",
                      )}
                    </p>
                  )}
                  {preview.detail_visible && preview.rows.length === 0 && (
                    <p className="text-sm text-muted-foreground">
                      {t(
                        "finances.yearEndClosing.preview.accounts_table.empty",
                      )}
                    </p>
                  )}
                  {preview.detail_visible && preview.rows.length > 0 && (
                    <div className="overflow-x-auto rounded-md border">
                      <table className="w-full text-sm">
                        <thead className="bg-muted/50 text-left">
                          <tr>
                            <th className="px-3 py-2">
                              {t(
                                "finances.yearEndClosing.preview.columns.account",
                              )}
                            </th>
                            <th className="px-3 py-2 text-right">
                              {t(
                                "finances.yearEndClosing.preview.columns.debit",
                              )}
                            </th>
                            <th className="px-3 py-2 text-right">
                              {t(
                                "finances.yearEndClosing.preview.columns.credit",
                              )}
                            </th>
                            <th className="px-3 py-2 text-right">
                              {t(
                                "finances.yearEndClosing.preview.columns.closing",
                              )}
                            </th>
                          </tr>
                        </thead>
                        <tbody>
                          {preview.rows.map((row) => (
                            <tr
                              key={row.account}
                              className="border-t"
                              data-testid="account-row"
                            >
                              <td className="px-3 py-2">{row.account}</td>
                              <td className="px-3 py-2 text-right tabular-nums">
                                {money(row.debit)}
                              </td>
                              <td className="px-3 py-2 text-right tabular-nums">
                                {money(row.credit)}
                              </td>
                              <td className="px-3 py-2 text-right tabular-nums">
                                {isZero(row.closing_debit)
                                  ? t(
                                      "finances.yearEndClosing.preview.accounts_table.credit",
                                      { amount: money(row.closing_credit) },
                                    )
                                  : t(
                                      "finances.yearEndClosing.preview.accounts_table.debit",
                                      { amount: money(row.closing_debit) },
                                    )}
                              </td>
                            </tr>
                          ))}
                        </tbody>
                      </table>
                    </div>
                  )}
                </section>
              </>
            )}

            <section className="grid gap-2" data-testid="history-section">
              <h3 className="text-base font-semibold">
                {t("finances.yearEndClosing.history.title")}
              </h3>
              {history.length === 0 ? (
                <p
                  className="text-sm text-muted-foreground"
                  data-testid="history-empty"
                >
                  {t("finances.yearEndClosing.history.empty")}
                </p>
              ) : (
                <div className="overflow-x-auto rounded-md border">
                  <table className="w-full text-sm">
                    <thead className="bg-muted/50 text-left">
                      <tr>
                        {["year", "closed_at", "closed_by", "journal"].map(
                          (column) => (
                            <th key={column} className="px-3 py-2">
                              {t(`finances.yearEndClosing.history.${column}`)}
                            </th>
                          ),
                        )}
                      </tr>
                    </thead>
                    <tbody>
                      {history.map((row) => (
                        <tr
                          key={row.id}
                          className="border-t"
                          data-testid="history-row"
                        >
                          <td className="px-3 py-2">{row.name}</td>
                          <td className="px-3 py-2">
                            {formatDateTime(row.closed_at, currentLocale?.())}
                          </td>
                          <td className="px-3 py-2">{row.closed_by}</td>
                          <td className="px-3 py-2">{row.journal}</td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              )}
            </section>
          </div>
        </div>
      </div>

      <YearEndDialog
        target={target}
        maxReasonLength={maxReasonLength}
        onClose={() => setTarget(null)}
      />
    </AppLayout>
  );
}
