import { useState } from "react";
import { Head, router, usePage } from "@inertiajs/react";
import { TriangleAlert } from "lucide-react";
import { format } from "date-fns";
import { useLaravelReactI18n } from "laravel-react-i18n";

import AppLayout from "@/Layouts/AppLayout";
import { Badge } from "@/Components/ui/badge";
import { Button } from "@/Components/ui/button";
import InputError from "@/Components/InputError";
import Link from "@/Components/Link";
import { cn, formatIsoDate, getLocaleDate } from "@/lib/utils";
import CheckItem, { STATUS_CLASS } from "./CheckItem";
import PeriodActionDialog from "./PeriodActionDialog";
import { httpErrorKey, inlineHttpErrorHandler } from "./httpError";

/**
 * Halaman Tutup Periode (Finance Fase 6, Requirement 3, Task 5). Daftar periode di kiri; periode terpilih (query
 * `period`) menampilkan hasil putaran pemeriksaan terbaru, aksi sesuai status dan izin, dan riwayat transisi. Izin dan
 * gerbang hanya menentukan tombol; server memeriksa ulang setiap aksi dari database.
 * @param {object} props
 * @param {object[]} [props.fiscalYears]
 * @param {object|null} [props.selected] periode terpilih beserta putaran, gerbang, dan riwayat
 * @param {boolean} [props.enforceFiscalPeriod]
 * @param {boolean} [props.canRunChecks]
 * @param {boolean} [props.canSoftClose]
 * @param {boolean} [props.canHardClose]
 * @param {boolean} [props.canReopen]
 * @param {boolean} [props.canOverride]
 * @param {number} [props.maxReasonLength]
 * @returns {import("react").JSX.Element}
 */
export default function Index({
  fiscalYears = [],
  selected = null,
  enforceFiscalPeriod = false,
  canRunChecks = false,
  canSoftClose = false,
  canHardClose = false,
  canReopen = false,
  canOverride = false,
  maxReasonLength = 1000,
}) {
  const { t, currentLocale } = useLaravelReactI18n();
  const route = window.route;
  const { errors = {} } = usePage().props;
  const [target, setTarget] = useState(null);
  const [running, setRunning] = useState(false);
  // Galat `run` dari tombol Jalankan Pemeriksaan disembunyikan sesudah dialog dipakai (props galat Inertia tidak
  // dibersihkan oleh dialog). Galat HTTP 403/429 dari tombol itu tampil di halaman lewat opsi per-visit (bukan
  // listener global); galat dari dialog tampil di dalam dialog.
  const [runErrorDismissed, setRunErrorDismissed] = useState(false);
  const [httpError, setHttpError] = useState(null);

  const title = t("finances.periodClose.title");
  const formatDate = (value) =>
    value
      ? format(new Date(value), "PPPp", {
          locale: getLocaleDate(currentLocale?.()),
        })
      : "";

  const selectPeriod = (id) => {
    router.get(
      route("periodClose.index"),
      { period: id },
      { preserveScroll: true, preserveState: true },
    );
  };

  const closeDialog = () => {
    setTarget(null);
    setRunErrorDismissed(true);
  };

  const runChecks = () => {
    setHttpError(null);
    setRunErrorDismissed(false);
    router.post(
      route("periodClose.runChecks", selected.id),
      {},
      {
        preserveScroll: true,
        onHttpException: inlineHttpErrorHandler(setHttpError),
        onStart: () => setRunning(true),
        onFinish: () => setRunning(false),
      },
    );
  };

  const run = selected?.run ?? null;
  const gate = selected?.gate ?? null;
  const status = selected?.status;
  const hardClosed = status === "hard_closed";
  // Galat tombol Jalankan Pemeriksaan (kunci `run`); galat dialog tampil di dalam dialognya.
  const actionError =
    target === null && !runErrorDismissed ? (errors.run ?? null) : null;
  const unfinished = run !== null && run.finished_at === null;
  // Alasan gerbang hanya tampil bagi pengguna yang dapat melakukan aksinya.
  const gateVisible =
    gate !== null &&
    !gate.ready &&
    ((status === "open" && canSoftClose) ||
      (status === "soft_closed" && canHardClose));
  // Override hanya pada putaran terbaru yang segar dan periode yang belum hard close.
  const overrideAllowed =
    canOverride && run !== null && !run.stale && !hardClosed;

  return (
    <AppLayout>
      <Head title={title} />
      <div className="grid gap-6 pt-4">
        <div className="grid gap-1">
          <h1 className="text-xl font-bold">{title}</h1>
          <p className="text-sm text-muted-foreground">
            {t("finances.periodClose.description")}
          </p>
        </div>

        {!enforceFiscalPeriod && (
          <div
            role="alert"
            data-testid="enforcement-banner"
            className="flex items-start gap-2 rounded-md border border-amber-500/50 bg-amber-50 p-3 text-sm text-amber-900 dark:bg-amber-950/30 dark:text-amber-200"
          >
            <TriangleAlert
              className="mt-0.5 size-4 shrink-0"
              aria-hidden="true"
            />
            <div className="grid gap-1">
              <p className="font-semibold">
                {t("finances.periodClose.banner.enforcement_title")}
              </p>
              <p>{t("finances.periodClose.banner.enforcement_description")}</p>
              <Link href={route("fiscalPeriods.index")} className="underline">
                {t("finances.periodClose.banner.enforcement_link")}
              </Link>
            </div>
          </div>
        )}

        {fiscalYears.length === 0 && (
          <p
            className="text-sm text-muted-foreground"
            data-testid="empty-state"
          >
            {t("finances.periodClose.periods.empty")}
          </p>
        )}

        <div className="grid gap-6 lg:grid-cols-[18rem_1fr]">
          <nav
            aria-label={t("finances.periodClose.periods.title")}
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
                          selected?.id === period.id ? "true" : undefined
                        }
                        aria-label={t("finances.periodClose.periods.select", {
                          period: period.name,
                        })}
                        onClick={() => selectPeriod(period.id)}
                        className={cn(
                          "font-normal whitespace-normal focus-visible:border!",
                          "flex w-full items-center justify-between gap-2 rounded-md border px-3 py-2 text-left text-sm hover:bg-muted/50",
                          selected?.id === period.id && "bg-muted",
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

          <div className="grid content-start gap-4" data-testid="period-panel">
            {selected === null && fiscalYears.length > 0 && (
              <p className="text-sm text-muted-foreground">
                {t("finances.periodClose.periods.none")}
              </p>
            )}

            {selected !== null && (
              <>
                <div className="flex flex-wrap items-center gap-2">
                  <h2 className="text-lg font-semibold">{selected.name}</h2>
                  <span className="text-xs text-muted-foreground">
                    {t("finances.periodClose.periods.range", {
                      start: formatIsoDate(
                        selected.start_date,
                        currentLocale?.(),
                      ),
                      end: formatIsoDate(selected.end_date, currentLocale?.()),
                    })}
                  </span>
                  <Badge
                    variant={status === "open" ? "default" : "secondary"}
                    data-testid="selected-status"
                  >
                    {t(
                      `finances.fiscalPeriod.columns.status.options.${status}`,
                    )}
                  </Badge>
                </div>

                <div className="flex flex-wrap gap-2" data-testid="actions">
                  {canRunChecks && !hardClosed && (
                    <Button
                      type="button"
                      variant="outline"
                      disabled={running}
                      onClick={runChecks}
                    >
                      {t("finances.periodClose.actions.run_checks")}
                    </Button>
                  )}
                  {canSoftClose && status === "open" && (
                    <Button
                      type="button"
                      disabled={!gate?.ready}
                      onClick={() =>
                        setTarget({ action: "softClose", period: selected })
                      }
                    >
                      {t("finances.periodClose.actions.soft_close")}
                    </Button>
                  )}
                  {canHardClose && status === "soft_closed" && (
                    <Button
                      type="button"
                      disabled={!gate?.ready}
                      onClick={() =>
                        setTarget({ action: "hardClose", period: selected })
                      }
                    >
                      {t("finances.periodClose.actions.hard_close")}
                    </Button>
                  )}
                  {canReopen && status !== "open" && (
                    <Button
                      type="button"
                      variant="outline"
                      onClick={() =>
                        setTarget({ action: "reopen", period: selected })
                      }
                    >
                      {t("finances.periodClose.actions.reopen")}
                    </Button>
                  )}
                </div>

                {gateVisible && (
                  <p
                    className="text-sm text-muted-foreground"
                    data-testid="gate-problem"
                  >
                    {t(
                      `finances.periodClose.gate.${gate.kind}.${gate.problem}`,
                      { previous: gate.previous ?? "" },
                    )}
                  </p>
                )}

                {httpError && (
                  <div role="alert" data-testid="http-error">
                    <InputError message={t(httpErrorKey(httpError))} />
                  </div>
                )}

                {actionError && (
                  <div role="alert" data-testid="action-error">
                    <InputError message={actionError} />
                  </div>
                )}

                <section className="grid gap-3" data-testid="run-section">
                  <h3 className="text-base font-semibold">
                    {t("finances.periodClose.run.title")}
                  </h3>

                  {run === null && (
                    <p
                      className="text-sm text-muted-foreground"
                      data-testid="run-none"
                    >
                      {t("finances.periodClose.run.none")}
                    </p>
                  )}

                  {unfinished && (
                    <div
                      role="alert"
                      data-testid="run-unfinished"
                      className="rounded-md border border-amber-500/50 bg-amber-50 p-3 text-sm text-amber-900 dark:bg-amber-950/30 dark:text-amber-200"
                    >
                      {t("finances.periodClose.run.unfinished")}
                    </div>
                  )}

                  {run !== null && !unfinished && (
                    <>
                      <dl className="flex flex-wrap items-center gap-x-6 gap-y-1 text-sm">
                        <div className="flex items-center gap-2">
                          <dt className="text-muted-foreground">
                            {t("finances.periodClose.run.status")}
                          </dt>
                          <dd>
                            <Badge
                              className={cn(STATUS_CLASS[run.status])}
                              data-testid="run-status"
                            >
                              {t(`finances.periodClose.status.${run.status}`)}
                            </Badge>
                          </dd>
                        </div>
                        <div className="flex items-center gap-2">
                          <dt className="text-muted-foreground">
                            {t("finances.periodClose.run.started_at")}
                          </dt>
                          <dd>{formatDate(run.started_at)}</dd>
                        </div>
                        <div className="flex items-center gap-2">
                          <dt className="text-muted-foreground">
                            {t("finances.periodClose.run.finished_at")}
                          </dt>
                          <dd>{formatDate(run.finished_at)}</dd>
                        </div>
                        {run.triggered_by && (
                          <div className="flex items-center gap-2">
                            <dt className="text-muted-foreground">
                              {t("finances.periodClose.run.triggered_by")}
                            </dt>
                            <dd>{run.triggered_by}</dd>
                          </div>
                        )}
                      </dl>

                      {run.stale && (
                        <div
                          role="alert"
                          data-testid="stale-warning"
                          className="rounded-md border border-amber-500/50 bg-amber-50 p-3 text-sm text-amber-900 dark:bg-amber-950/30 dark:text-amber-200"
                        >
                          {t("finances.periodClose.run.stale")}
                        </div>
                      )}

                      {hardClosed && (
                        <p
                          className="text-sm text-muted-foreground"
                          data-testid="hard-closed-note"
                        >
                          {t("finances.periodClose.run.hard_closed")}
                        </p>
                      )}

                      <ul className="grid gap-2" data-testid="check-list">
                        {run.items.map((item) => (
                          <CheckItem
                            key={item.check_key}
                            item={item}
                            canOverride={overrideAllowed}
                            onOverride={(overridden) =>
                              setTarget({
                                action: "override",
                                period: selected,
                                item: overridden,
                                runId: run.id,
                              })
                            }
                          />
                        ))}
                      </ul>
                    </>
                  )}
                </section>

                <section className="grid gap-2" data-testid="history-section">
                  <h3 className="text-base font-semibold">
                    {t("finances.periodClose.history.title")}
                  </h3>
                  {selected.transitions.length === 0 ? (
                    <p className="text-sm text-muted-foreground">
                      {t("finances.periodClose.history.empty")}
                    </p>
                  ) : (
                    <div className="overflow-x-auto rounded-md border">
                      <table className="w-full text-sm">
                        <thead className="bg-muted/50 text-left">
                          <tr>
                            <th className="px-3 py-2">
                              {t("finances.periodClose.history.when")}
                            </th>
                            <th className="px-3 py-2">
                              {t("finances.periodClose.history.from")}
                            </th>
                            <th className="px-3 py-2">
                              {t("finances.periodClose.history.to")}
                            </th>
                            <th className="px-3 py-2">
                              {t("finances.periodClose.history.user")}
                            </th>
                            <th className="px-3 py-2">
                              {t("finances.periodClose.history.reason")}
                            </th>
                          </tr>
                        </thead>
                        <tbody>
                          {selected.transitions.map((transition) => (
                            <tr
                              key={transition.id}
                              className="border-t"
                              data-testid="transition-row"
                            >
                              <td className="px-3 py-2">
                                {formatDate(transition.created_at)}
                              </td>
                              <td className="px-3 py-2">
                                {t(
                                  `finances.fiscalPeriod.columns.status.options.${transition.from}`,
                                )}
                              </td>
                              <td className="px-3 py-2">
                                {t(
                                  `finances.fiscalPeriod.columns.status.options.${transition.to}`,
                                )}
                              </td>
                              <td className="px-3 py-2">
                                {transition.user ??
                                  t("finances.periodClose.history.no_user")}
                              </td>
                              <td className="px-3 py-2">{transition.reason}</td>
                            </tr>
                          ))}
                        </tbody>
                      </table>
                    </div>
                  )}
                </section>
              </>
            )}
          </div>
        </div>
      </div>

      <PeriodActionDialog
        target={target}
        maxReasonLength={maxReasonLength}
        onClose={closeDialog}
      />
    </AppLayout>
  );
}
