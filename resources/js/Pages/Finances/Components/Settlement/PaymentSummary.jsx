import { useLaravelReactI18n } from "laravel-react-i18n";

import useAmountFormat from "./useAmountFormat";

const LABEL = "finances.paymentAllocation.ui.summary";

/**
 * Ringkasan dibayar, teralokasi, sisa, dan estimasi selisih kurs (Finance Fase
 * 4, Requirement 11.1-11.2), seluruhnya dari pratinjau server.
 * @param {{summary: object|null, errors: string[], currency?: string, baseCurrency?: string, loading?: boolean, failed?: boolean}} props
 * @returns {JSX.Element}
 */
export default function PaymentSummary({
  summary,
  errors,
  currency,
  baseCurrency,
  loading = false,
  failed = false,
}) {
  const { t } = useLaravelReactI18n();
  const amount = useAmountFormat();

  return (
    <div className="space-y-2 text-sm" aria-busy={loading}>
      {failed && <p role="alert">{t(`${LABEL}.failed`)}</p>}
      {errors.length > 0 && (
        <div role="alert" className="text-red-600">
          {errors.map((message) => (
            <p key={message}>{message}</p>
          ))}
        </div>
      )}
      {summary && (
        <dl
          aria-label={t(`${LABEL}.title`)}
          className="grid grid-cols-[max-content_1fr] gap-x-4 gap-y-1"
        >
          <dt>{t(`${LABEL}.paid`)}</dt>
          <dd>{amount(summary.paid, currency)}</dd>
          <dt>{t(`${LABEL}.allocated`)}</dt>
          <dd>{amount(summary.allocated, currency)}</dd>
          <dt>{t(`${LABEL}.unallocated`)}</dt>
          <dd>
            {amount(summary.unallocated, currency)}{" "}
            {summary.treatment && summary.treatment !== "none" && (
              <span className="text-muted-foreground">
                {t(`${LABEL}.treatment.${summary.treatment}`)}
              </span>
            )}
          </dd>
          <dt>{t(`${LABEL}.estimated_fx`)}</dt>
          <dd>{amount(summary.total_realized_fx, baseCurrency)}</dd>
        </dl>
      )}
    </div>
  );
}
