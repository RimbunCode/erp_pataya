import { useEffect, useState } from "react";
import { Head, router, usePage } from "@inertiajs/react";
import { TriangleAlert } from "lucide-react";
import { useLaravelReactI18n } from "laravel-react-i18n";

import AppLayout from "@/Layouts/AppLayout";
import { Badge } from "@/Components/ui/badge";
import { Button } from "@/Components/ui/button";
import InputError from "@/Components/InputError";
import Link from "@/Components/Link";
import { cn, formatIsoDate } from "@/lib/utils";
import { formatAmount } from "@/Pages/Report/Components/formatAmount";
import RevaluationDialog from "./RevaluationDialog";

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

/**
 * Halaman Revaluasi Kurs (Finance Fase 6, Requirement 4, Task 6.6): pratinjau revaluasi unrealized FX periode terpilih
 * (query `period`), posting, riwayat, dan pembalikan manual. Izin hanya menentukan tombol; server memeriksa ulang setiap
 * aksi dari database. Teks pengguna (nama pihak, kode dokumen, alasan) dirender sebagai teks biasa.
 * @param {object} props
 * @param {object[]} [props.fiscalYears]
 * @param {string|null} [props.selectedId]
 * @param {object|null} [props.preview]
 * @param {object[]} [props.history]
 * @param {boolean} [props.canPreview]
 * @param {boolean} [props.canPost]
 * @param {number} [props.maxReasonLength]
 * @returns {import("react").JSX.Element}
 */
export default function Index({
  fiscalYears = [],
  selectedId = null,
  preview = null,
  history = [],
  canPreview = false,
  canPost = false,
  maxReasonLength = 1000,
}) {
  const { t, currentLocale } = useLaravelReactI18n();
  const locale = currentLocale?.();
  const formatDate = (value) => formatIsoDate(value, locale);
  const route = window.route;
  const { errors = {}, preferences } = usePage().props;
  const numberFormat = preferences?.default_number_format;
  const [target, setTarget] = useState(null);
  const [httpError, setHttpError] = useState(null);

  useEffect(
    () =>
      router.on("httpException", (event) => {
        const status = event.detail?.response?.status;
        if (status === 403 || status === 429) {
          event.preventDefault();
          setHttpError(status);
        }
      }),
    [],
  );

  const money = (value) => formatAmount(value, numberFormat);
  const selectPeriod = (id) => {
    router.get(
      route("fxRevaluations.index"),
      { period: id },
      { preserveScroll: true, preserveState: true },
    );
  };

  const blocked = preview !== null && preview.blockers.length > 0;
  const missing = preview?.missing_currencies ?? [];
  const staleRates = Object.entries(preview?.stale_rates ?? {});
  const postDisabled =
    !preview?.can_post || blocked || missing.length > 0 || !canPost;
  // Galat aksi dari server (kunci `revaluation`) tampil di halaman bila dialog sudah tertutup.
  const pageError = target === null ? (errors.revaluation ?? null) : null;

  return (
    <AppLayout>
      <Head title={t("finances.fxRevaluation.title")} />
      <div className="grid gap-6 pt-4">
        <div className="grid gap-1">
          <h1 className="text-xl font-bold">
            {t("finances.fxRevaluation.title")}
          </h1>
          <p className="text-sm text-muted-foreground">
            {t("finances.fxRevaluation.description")}
          </p>
        </div>

        {fiscalYears.length === 0 && (
          <p
            className="text-sm text-muted-foreground"
            data-testid="empty-state"
          >
            {t("finances.fxRevaluation.periods.empty")}
          </p>
        )}

        <div className="grid gap-6 lg:grid-cols-[16rem_1fr]">
          <nav
            aria-label={t("finances.fxRevaluation.periods.title")}
            className="grid content-start gap-4"
          >
            {fiscalYears.map((year) => (
              <section
                key={year.id}
                className="grid gap-1"
                data-testid="fiscal-year"
              >
                <h2 className="text-sm font-semibold">{year.name}</h2>
                <ul className="grid gap-1">
                  {year.periods.map((period) => (
                    <li key={period.id}>
                      <Button
                        variant={null}
                        size={null}
                        type="button"
                        data-testid="period-row"
                        aria-current={
                          selectedId === period.id ? "true" : undefined
                        }
                        aria-label={t("finances.fxRevaluation.periods.select", {
                          period: period.name,
                        })}
                        onClick={() => selectPeriod(period.id)}
                        className={cn(
                          "font-normal whitespace-normal focus-visible:border!",
                          "flex w-full items-center justify-between gap-2 rounded-md border px-3 py-2 text-left text-sm hover:bg-muted/50",
                          selectedId === period.id && "bg-muted",
                        )}
                      >
                        <span>{period.name}</span>
                        <Badge
                          variant={
                            period.status === "open" ? "default" : "secondary"
                          }
                        >
                          {t(
                            `finances.fiscalPeriod.columns.status.options.${period.status}`,
                          )}
                        </Badge>
                      </Button>
                    </li>
                  ))}
                </ul>
              </section>
            ))}
          </nav>

          <div className="grid content-start gap-4" data-testid="preview-panel">
            {!canPreview && (
              <p
                className="text-sm text-muted-foreground"
                data-testid="no-permission"
              >
                {t("finances.fxRevaluation.preview.no_permission")}
              </p>
            )}
            {canPreview && preview === null && fiscalYears.length > 0 && (
              <p className="text-sm text-muted-foreground">
                {t("finances.fxRevaluation.periods.none")}
              </p>
            )}

            {httpError && (
              <div role="alert" data-testid="http-error">
                <InputError
                  message={t(
                    httpError === 429
                      ? "finances.fxRevaluation.http.too_many"
                      : "finances.fxRevaluation.http.forbidden",
                  )}
                />
              </div>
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
                    {t("finances.fxRevaluation.preview.title")}:{" "}
                    {preview.period.name}
                  </h2>
                  <Badge variant="secondary">
                    {t(
                      `finances.fiscalPeriod.columns.status.options.${preview.period.status}`,
                    )}
                  </Badge>
                </div>

                <dl
                  className="grid gap-x-6 gap-y-1 text-sm sm:grid-cols-2"
                  data-testid="preview-meta"
                >
                  <div className="flex gap-2">
                    <dt className="text-muted-foreground">
                      {t("finances.fxRevaluation.preview.as_of")}
                    </dt>
                    <dd>{formatDate(preview.as_of)}</dd>
                  </div>
                  <div className="flex gap-2">
                    <dt className="text-muted-foreground">
                      {t("finances.fxRevaluation.preview.base_currency")}
                    </dt>
                    <dd>{preview.base_currency}</dd>
                  </div>
                  <div className="flex gap-2">
                    <dt className="text-muted-foreground">
                      {t("finances.fxRevaluation.preview.reverse_on")}
                    </dt>
                    <dd>{formatDate(preview.reverse_on)}</dd>
                  </div>
                  <div className="flex gap-2">
                    <dt className="text-muted-foreground">
                      {t("finances.fxRevaluation.preview.next_period")}
                    </dt>
                    <dd>{preview.next_period}</dd>
                  </div>
                  <div className="flex gap-2">
                    <dt className="text-muted-foreground">
                      {t("finances.fxRevaluation.preview.gain")}
                    </dt>
                    <dd data-testid="total-gain">
                      {money(preview.total_gain)}
                    </dd>
                  </div>
                  <div className="flex gap-2">
                    <dt className="text-muted-foreground">
                      {t("finances.fxRevaluation.preview.loss")}
                    </dt>
                    <dd data-testid="total-loss">
                      {money(preview.total_loss)}
                    </dd>
                  </div>
                  <div className="flex gap-2">
                    <dt className="text-muted-foreground">
                      {t("finances.fxRevaluation.preview.count")}
                    </dt>
                    <dd data-testid="total-count">{preview.count}</dd>
                  </div>
                </dl>

                {blocked && (
                  <Notice testId="blockers">
                    {preview.blockers.map((code) => (
                      <p key={code}>
                        {t(`finances.fxRevaluation.preview.blockers.${code}`)}
                      </p>
                    ))}
                    {preview.unmapped_roles.length > 0 && (
                      <p>
                        {t("finances.fxRevaluation.preview.unmapped_roles", {
                          roles: preview.unmapped_roles.join(", "),
                        })}
                      </p>
                    )}
                  </Notice>
                )}

                {staleRates.length > 0 && (
                  <Notice testId="stale-rates">
                    <p>
                      {t("finances.fxRevaluation.preview.stale_rates", {
                        date: formatDate(preview.as_of),
                        rates: staleRates
                          .map(
                            ([currency, date]) =>
                              `${currency} (${formatDate(date)})`,
                          )
                          .join(", "),
                      })}
                    </p>
                  </Notice>
                )}

                {missing.length > 0 && (
                  <Notice testId="missing-rates">
                    <p>
                      {t("finances.fxRevaluation.preview.missing_rates", {
                        currencies: missing.join(", "),
                        date: formatDate(preview.as_of),
                        days: preview.rate_max_age_days ?? 0,
                      })}
                    </p>
                    <Link
                      href={route("exchangeRates.index")}
                      className="underline"
                    >
                      {t("finances.fxRevaluation.preview.missing_link")}
                    </Link>
                  </Notice>
                )}

                {preview.skipped_advances > 0 && (
                  <p
                    className="text-sm text-muted-foreground"
                    data-testid="skipped-advances"
                  >
                    {t("finances.fxRevaluation.preview.skipped", {
                      count: preview.skipped_advances,
                    })}
                  </p>
                )}

                {preview.complete && (
                  <p className="text-sm" data-testid="complete">
                    {t("finances.fxRevaluation.preview.complete")}
                  </p>
                )}

                {canPost && (
                  <div className="flex flex-wrap gap-2" data-testid="actions">
                    <Button
                      type="button"
                      disabled={postDisabled}
                      onClick={() =>
                        setTarget({
                          action: "post",
                          period: preview.period.name,
                          periodId: preview.period.id,
                          asOf: preview.as_of,
                          reverseOn: preview.reverse_on,
                          fingerprint: preview.fingerprint,
                        })
                      }
                    >
                      {t("finances.fxRevaluation.actions.post")}
                    </Button>
                  </div>
                )}

                {preview.summary.length > 0 && (
                  <section className="grid gap-2" data-testid="summary-section">
                    <h3 className="text-base font-semibold">
                      {t("finances.fxRevaluation.preview.summary.title")}
                    </h3>
                    <div className="overflow-x-auto rounded-md border">
                      <table className="w-full text-sm">
                        <thead className="bg-muted/50 text-left">
                          <tr>
                            <th className="px-3 py-2">
                              {t("finances.fxRevaluation.preview.columns.kind")}
                            </th>
                            <th className="px-3 py-2">
                              {t(
                                "finances.fxRevaluation.preview.columns.currency",
                              )}
                            </th>
                            <th className="px-3 py-2 text-right">
                              {t(
                                "finances.fxRevaluation.preview.columns.count",
                              )}
                            </th>
                            <th className="px-3 py-2 text-right">
                              {t(
                                "finances.fxRevaluation.preview.columns.adjustment",
                              )}
                            </th>
                          </tr>
                        </thead>
                        <tbody>
                          {preview.summary.map((row) => (
                            <tr
                              key={`${row.kind}|${row.currency}`}
                              className="border-t"
                              data-testid="summary-row"
                            >
                              <td className="px-3 py-2">
                                {t(
                                  `finances.fxRevaluation.preview.kinds.${row.kind}`,
                                )}
                              </td>
                              <td className="px-3 py-2">{row.currency}</td>
                              <td className="px-3 py-2 text-right tabular-nums">
                                {row.count}
                              </td>
                              <td className="px-3 py-2 text-right tabular-nums">
                                {money(row.adjustment)}
                              </td>
                            </tr>
                          ))}
                        </tbody>
                      </table>
                    </div>
                  </section>
                )}

                <section className="grid gap-2" data-testid="positions-section">
                  <h3 className="text-base font-semibold">
                    {t("finances.fxRevaluation.preview.positions.title")}
                  </h3>
                  {!preview.detail_visible && (
                    <p
                      className="text-sm text-muted-foreground"
                      data-testid="detail-hidden"
                    >
                      {t("finances.fxRevaluation.preview.positions.hidden")}
                    </p>
                  )}
                  {preview.detail_visible && preview.positions.length === 0 && (
                    <p className="text-sm text-muted-foreground">
                      {t("finances.fxRevaluation.preview.positions.empty")}
                    </p>
                  )}
                  {preview.detail_visible && preview.positions.length > 0 && (
                    <div className="overflow-x-auto rounded-md border">
                      <table className="w-full text-sm">
                        <thead className="bg-muted/50 text-left">
                          <tr>
                            {[
                              "kind",
                              "account",
                              "party",
                              "document",
                              "currency",
                            ].map((column) => (
                              <th key={column} className="px-3 py-2">
                                {t(
                                  `finances.fxRevaluation.preview.columns.${column}`,
                                )}
                              </th>
                            ))}
                            {[
                              "foreign",
                              "carrying",
                              "target",
                              "adjustment",
                              "rate",
                              "rate_date",
                            ].map((column) => (
                              <th key={column} className="px-3 py-2 text-right">
                                {t(
                                  `finances.fxRevaluation.preview.columns.${column}`,
                                )}
                              </th>
                            ))}
                          </tr>
                        </thead>
                        <tbody>
                          {preview.positions.map((position) => (
                            <tr
                              key={position.key}
                              className="border-t"
                              data-testid="position-row"
                            >
                              <td className="px-3 py-2">
                                {t(
                                  `finances.fxRevaluation.preview.kinds.${position.kind}`,
                                )}
                              </td>
                              <td className="px-3 py-2">{position.account}</td>
                              <td className="px-3 py-2">
                                {position.party ?? "-"}
                              </td>
                              <td className="px-3 py-2">
                                {position.document ?? "-"}
                              </td>
                              <td className="px-3 py-2">{position.currency}</td>
                              <td className="px-3 py-2 text-right tabular-nums">
                                {money(position.foreign_amount)}
                              </td>
                              <td className="px-3 py-2 text-right tabular-nums">
                                {money(position.carrying_base)}
                              </td>
                              <td className="px-3 py-2 text-right tabular-nums">
                                {money(position.target_base)}
                              </td>
                              <td className="px-3 py-2 text-right tabular-nums">
                                {money(position.adjustment)}
                              </td>
                              <td className="px-3 py-2 text-right tabular-nums">
                                {position.rate}
                              </td>
                              <td
                                className="px-3 py-2 text-right tabular-nums"
                                data-testid="position-rate-date"
                              >
                                {formatDate(position.rate_date)}
                              </td>
                            </tr>
                          ))}
                        </tbody>
                      </table>
                    </div>
                  )}
                </section>

                {preview.non_revaluable.length > 0 && (
                  <section
                    className="grid gap-2"
                    data-testid="non-revaluable-section"
                  >
                    <h3 className="text-base font-semibold">
                      {t("finances.fxRevaluation.preview.non_revaluable.title")}
                    </h3>
                    <p className="text-sm text-muted-foreground">
                      {t("finances.fxRevaluation.preview.non_revaluable.note")}
                    </p>
                    <ul className="grid gap-1 text-sm">
                      {preview.non_revaluable.map((row, index) => (
                        <li key={index} data-testid="non-revaluable-row">
                          {[
                            t(
                              `finances.fxRevaluation.preview.kinds.${row.kind}`,
                            ),
                            row.account,
                            row.document,
                            row.party,
                            row.currency,
                          ]
                            .filter(Boolean)
                            .join(" - ")}
                          {": "}
                          {t(
                            `finances.fxRevaluation.preview.non_revaluable.reasons.${row.reason}`,
                            { count: row.count },
                          )}
                        </li>
                      ))}
                    </ul>
                  </section>
                )}
              </>
            )}

            <section className="grid gap-2" data-testid="history-section">
              <h3 className="text-base font-semibold">
                {t("finances.fxRevaluation.history.title")}
              </h3>
              {history.length === 0 ? (
                <p
                  className="text-sm text-muted-foreground"
                  data-testid="history-empty"
                >
                  {t("finances.fxRevaluation.history.empty")}
                </p>
              ) : (
                <div className="overflow-x-auto rounded-md border">
                  <table className="w-full text-sm">
                    <thead className="bg-muted/50 text-left">
                      <tr>
                        {[
                          "period",
                          "as_of",
                          "status",
                          "reverse",
                          "gain",
                          "loss",
                          "journal",
                          "reversal",
                          "by",
                        ].map((column) => (
                          <th key={column} className="px-3 py-2">
                            {t(`finances.fxRevaluation.history.${column}`)}
                          </th>
                        ))}
                        {canPost && (
                          <th className="px-3 py-2">
                            {t("finances.fxRevaluation.history.actions")}
                          </th>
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
                          <td className="px-3 py-2">{row.period}</td>
                          <td className="px-3 py-2">
                            {formatDate(row.as_of_date)}
                          </td>
                          <td className="px-3 py-2">
                            <Badge
                              variant={
                                row.status === "posted"
                                  ? "default"
                                  : "secondary"
                              }
                            >
                              {t(
                                `finances.fxRevaluation.columns.status.options.${row.status}`,
                              )}
                            </Badge>
                          </td>
                          <td className="px-3 py-2">
                            {formatDate(row.reverse_on)}
                          </td>
                          <td className="px-3 py-2 text-right tabular-nums">
                            {money(row.total_gain)}
                          </td>
                          <td className="px-3 py-2 text-right tabular-nums">
                            {money(row.total_loss)}
                          </td>
                          <td className="px-3 py-2">{row.journal}</td>
                          <td className="px-3 py-2">{row.reversal}</td>
                          <td className="px-3 py-2">{row.created_by}</td>
                          {canPost && (
                            <td className="px-3 py-2">
                              {row.status === "posted" && (
                                <Button
                                  type="button"
                                  variant="outline"
                                  size="sm"
                                  onClick={() =>
                                    setTarget({
                                      action: "reverse",
                                      period: row.period ?? "",
                                      id: row.id,
                                      reverseOn: row.reverse_on,
                                    })
                                  }
                                >
                                  {t("finances.fxRevaluation.actions.reverse")}
                                </Button>
                              )}
                            </td>
                          )}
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

      <RevaluationDialog
        target={target}
        maxReasonLength={maxReasonLength}
        onClose={() => setTarget(null)}
      />
    </AppLayout>
  );
}
