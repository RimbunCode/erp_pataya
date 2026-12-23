import { useEffect, useState } from "react";
import { useLaravelReactI18n } from "laravel-react-i18n";

import FormInput from "@/Components/FormInput";
import Link from "@/Components/Link";
import NumberInput from "@/Components/NumberInput";
import { Alert, AlertContent, AlertDescription } from "@/Components/ui/alert";
import { Button } from "@/Components/ui/button";
import { Checkbox } from "@/Components/ui/checkbox";
import { Textarea } from "@/Components/ui/textarea";

import { trimRate } from "./settlement";

const LABEL = "finances.paymentAllocation.ui.rate";

// Terjemahan tipe dan sumber kurs memakai kunci modul Kurs; `manual_input`
// (kurs ketikan di dokumen) punya kunci sendiri. Nilai tak dikenal tampil apa adanya.
const RATE_TYPE_LABEL = "finances.exchangeRate.columns.rate_type.options";
const RATE_SOURCE_LABELS = [
  "finances.paymentAllocation.ui.rate.source_options",
  "finances.exchangeRate.columns.source.options",
];

function translateOrRaw(t, prefixes, value) {
  if (!value) return value;
  for (const prefix of prefixes) {
    const key = `${prefix}.${value}`;
    const label = t(key);
    if (label && label !== key) return label;
  }
  return value;
}

// Jejak kurs yang tersimpan atau dari pratinjau: nilai, tipe, tanggal, sumber.
export function RateTrail({ rate, reason }) {
  const { t } = useLaravelReactI18n();
  if (!rate?.exchange_rate_source) return null;
  const items = [
    ["value", trimRate(rate.exchange_rate)],
    ["type", translateOrRaw(t, [RATE_TYPE_LABEL], rate.exchange_rate_type)],
    ["date", String(rate.exchange_rate_date ?? "").slice(0, 10)],
    [
      "source",
      translateOrRaw(t, RATE_SOURCE_LABELS, rate.exchange_rate_source),
    ],
    ["reason", reason],
  ].filter(([, value]) => value);

  return (
    <dl className="grid grid-cols-[max-content_1fr] gap-x-3 text-sm text-muted-foreground">
      {items.map(([key, value]) => (
        <div key={key} className="contents">
          <dt>{t(`${LABEL}.${key}`)}</dt>
          <dd>{value}</dd>
        </div>
      ))}
    </dl>
  );
}

/**
 * Kurs pembayaran selagi sakelar pelunasan nyala (Finance Fase 4, Requirement
 * 11.2): kurs terpakai beserta jejaknya, penjelasan bila kurs tidak ada, dan
 * override ber-izin dengan alasan. Tanpa override isian kurs dikosongkan dan
 * server memakai kurs master tanggal pembayaran.
 * @param {object} props
 * @param {object} props.data isian form
 * @param {(key: string|((previous: object) => object), value?: unknown) => void} props.setData
 * @param {object|null} props.rate bagian `rate` dari pratinjau
 * @param {string|null} [props.revaluationAsOf] revaluasi terposting sesudah tanggal pembayaran
 * @param {{canOverrideRate?: boolean, canManageRates?: boolean}} props.settings
 * @returns {JSX.Element}
 */
export default function PaymentRateField({
  data,
  setData,
  rate,
  revaluationAsOf,
  settings,
}) {
  const { t } = useLaravelReactI18n();
  const [chosen, setChosen] = useState(null);
  // Draft tersimpan berkurs ketikan tanpa alasan (mis. dibuat selagi sakelar
  // mati, atau hasil revisi) harus disimpan ulang pengguna berizin, jadi isian
  // alasannya langsung terbuka. Sumbernya dari data tersimpan, bukan pratinjau,
  // agar isian tidak berganti selagi diketik.
  const override =
    chosen ??
    (Boolean(data.exchange_rate_override_reason) ||
      (Boolean(settings.canOverrideRate) &&
        data.exchange_rate_source === "manual_input"));
  const differs = !override && rate?.exchange_rate_source === "manual_input";

  // Server hanya menuntut kurs > 0 bila pengguna sendiri memilih override atau
  // mengetik kurs; alasan saja juga dipakai kurs tersirat alokasi (kurs kosong).
  useEffect(() => {
    const flag = chosen === true;
    if (flag !== Boolean(data.exchange_rate_overridden)) {
      setData("exchange_rate_overridden", flag);
    }
  }, [chosen, data.exchange_rate_overridden]);

  const master = Number(rate?.master_rate ?? 0);
  const tolerance = Number(settings.rateWarningPercent ?? 2);
  const typed = Number(data.exchange_rate);
  const farFromMaster =
    override &&
    master > 0 &&
    typed > 0 &&
    (Math.abs(typed - master) / master) * 100 > tolerance;

  const toggle = (checked) => {
    setChosen(checked);
    setData((previous) => ({
      ...previous,
      exchange_rate: checked
        ? (previous.exchange_rate ?? rate?.exchange_rate ?? null)
        : null,
      exchange_rate_override_reason: checked
        ? previous.exchange_rate_override_reason
        : null,
    }));
  };

  return (
    <div className="space-y-2">
      <FormInput
        name="exchange_rate"
        label={t("finances.paymentEntry.columns.exchange_rate")}
      >
        {override ? (
          <NumberInput
            aria-label={t("finances.paymentEntry.columns.exchange_rate")}
            className="text-left"
            decimalScale={8}
            maxLength={20}
            // Minus diteruskan supaya server menolaknya, bukan diam-diam jadi positif.
            allowNegativeValue
            value={data.exchange_rate ?? undefined}
            onValueChange={(value) => {
              setChosen(true);
              setData("exchange_rate", value);
            }}
          />
        ) : (
          <NumberInput
            aria-label={t("finances.paymentEntry.columns.exchange_rate")}
            className="text-left"
            decimalScale={8}
            maxLength={20}
            readOnly
            value={rate?.exchange_rate ? Number(rate.exchange_rate) : undefined}
          />
        )}
      </FormInput>
      <RateTrail rate={rate} />
      {revaluationAsOf && (
        <Alert variant="warning" appearance="light" size="sm">
          <AlertContent>
            <AlertDescription>
              <p>
                {t(`${LABEL}.before_revaluation`, { date: revaluationAsOf })}
              </p>
            </AlertDescription>
          </AlertContent>
        </Alert>
      )}
      {farFromMaster && (
        <Alert variant="warning" appearance="light" size="sm">
          <AlertContent>
            <AlertDescription>
              <p>
                {t(`${LABEL}.far_from_master`, {
                  typed: trimRate(data.exchange_rate),
                  master: trimRate(master),
                  percent: tolerance,
                })}
              </p>
            </AlertDescription>
          </AlertContent>
        </Alert>
      )}
      {rate?.error && (
        <Alert variant="warning" appearance="light" size="sm">
          <AlertContent>
            <AlertDescription>
              <p>{rate.error}</p>
              {settings.canManageRates ? (
                <Link
                  href={window.route("exchangeRates.index")}
                  className="text-blue-800 hover:underline dark:text-blue-200"
                >
                  {t(`${LABEL}.manage`)}
                </Link>
              ) : (
                <p>{t(`${LABEL}.ask_admin`)}</p>
              )}
            </AlertDescription>
          </AlertContent>
        </Alert>
      )}
      {differs && (
        <Alert variant="warning" appearance="light" size="sm">
          <AlertContent>
            <AlertDescription>
              <p>{t(`${LABEL}.differs`)}</p>
              <Button
                type="button"
                size="sm"
                variant="secondary"
                onClick={() => toggle(false)}
              >
                {t(`${LABEL}.use_master`)}
              </Button>
            </AlertDescription>
          </AlertContent>
        </Alert>
      )}
      {settings.canOverrideRate ? (
        <label className="flex items-center gap-2 text-sm">
          <Checkbox
            checked={override}
            onCheckedChange={(checked) => toggle(checked === true)}
          />
          {t(`${LABEL}.override`)}
        </label>
      ) : (
        <p className="text-sm text-muted-foreground">
          {t(`${LABEL}.override_not_allowed`)}
        </p>
      )}
      {override && (
        <FormInput
          name="exchange_rate_override_reason"
          required
          label={t(
            "finances.paymentEntry.columns.exchange_rate_override_reason",
          )}
        >
          <Textarea
            aria-label={t(
              "finances.paymentEntry.columns.exchange_rate_override_reason",
            )}
            rows={2}
            maxLength={500}
            value={data.exchange_rate_override_reason ?? ""}
            onChange={(event) =>
              setData("exchange_rate_override_reason", event.target.value)
            }
          />
        </FormInput>
      )}
    </div>
  );
}
