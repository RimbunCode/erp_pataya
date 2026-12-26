import { useRef } from "react";
import { useLaravelReactI18n } from "laravel-react-i18n";

import { formatIsoDate } from "@/lib/utils";

import Link from "@/Components/Link";
import NumberInput from "@/Components/NumberInput";
import { Button } from "@/Components/ui/button";

import { SHOW_ROUTES, setAllocationLine, toRequestAmount } from "./settlement";
import useAmountFormat from "./useAmountFormat";

const LABEL = "finances.paymentAllocation.ui";

function Cell({ children, className = "" }) {
  return <td className={`px-3 py-2 align-top ${className}`}>{children}</td>;
}

function Head({ children, className = "" }) {
  return (
    <th scope="col" className={`px-3 py-2 font-medium ${className}`}>
      {children}
    </th>
  );
}

// Isian jumlah uang: yang disimpan string desimal dari ketikan, bukan float.
// Saat ditinggalkan, NumberInput mengirim ulang nilainya lewat float (digit nilai
// besar hilang), sehingga kiriman itu diabaikan.
function AmountInput({ amount, onAmount, ...props }) {
  const leaving = useRef(false);

  return (
    <NumberInput
      className="min-w-32 text-left"
      decimalScale={4}
      minDecimalScale={2}
      allowNegativeValue
      maxLength={20}
      {...props}
      value={
        amount === null || amount === undefined ? undefined : Number(amount)
      }
      onFocus={() => {
        leaving.current = false;
      }}
      onBlurCapture={() => {
        leaving.current = true;
      }}
      onValueChange={(_float, values) => {
        if (leaving.current) return;
        onAmount(toRequestAmount(values.value));
      }}
    />
  );
}

function RowErrors({ messages }) {
  if (!messages?.length) return null;

  return (
    <div role="alert" className="mt-1 text-sm text-red-600">
      {messages.map((message) => (
        <p key={message}>{message}</p>
      ))}
    </div>
  );
}

/**
 * Tabel tagihan terbuka dengan isian jumlah per baris (Finance Fase 4,
 * Requirement 11.1; UI-2: tiap tagihan dalam mata uang fakturnya beserta nilai
 * mata uang dasar). Estimasi selisih kurs dan galat berasal dari server.
 * @param {object} props
 * @param {Array<object>} props.documents tagihan terbuka dari server
 * @param {Array<object>} props.lines baris yang diisi
 * @param {(lines: Array<object>) => void} props.onChange
 * @param {Array<object>} [props.previewRows] estimasi per dokumen
 * @param {Record<string, string[]>} [props.errors] galat per id dokumen
 * @param {string} [props.baseCurrency]
 * @param {string} [props.paymentCurrency]
 * @param {boolean} [props.showFx] tampilkan kolom estimasi selisih kurs
 * @returns {JSX.Element}
 */
export default function AllocationLines({
  documents,
  lines,
  onChange,
  previewRows = [],
  errors = {},
  baseCurrency,
  paymentCurrency,
  showFx = true,
}) {
  const { t, currentLocale } = useLaravelReactI18n();
  const amount = useAmountFormat();
  const lineFor = (id) => (lines ?? []).find((line) => line.id === id);
  const listed = new Set(documents.map((document) => document.id));
  // Baris tersimpan yang tagihannya tidak lagi terbuka tetap ditampilkan agar
  // dapat dihapus.
  const stale = (lines ?? []).filter((line) => !listed.has(line.id));
  // Cabang faktur hanya ditampilkan bila daftarnya mencakup lebih dari satu cabang.
  const showBranch =
    new Set(documents.map((document) => document.branch_id ?? null)).size > 1;
  const needsPaymentAmount = documents.some(
    (document) => document.requires_payment_amount,
  );

  return (
    <div className="overflow-x-auto">
      <table className="w-full text-sm">
        <thead>
          <tr className="border-b text-left">
            <Head>{t(`${LABEL}.invoice`)}</Head>
            <Head>{t(`${LABEL}.date`)}</Head>
            <Head className="text-right">{t(`${LABEL}.outstanding`)}</Head>
            <Head className="text-right">{t(`${LABEL}.outstanding_base`)}</Head>
            <Head>{t(`${LABEL}.amount`)}</Head>
            {needsPaymentAmount && <Head>{t(`${LABEL}.payment_amount`)}</Head>}
            {showFx && (
              <Head className="text-right">{t(`${LABEL}.estimated_fx`)}</Head>
            )}
          </tr>
        </thead>
        <tbody>
          {documents.map((document) => {
            const line = lineFor(document.id);
            const estimate = previewRows.find(
              (row) => row.document_id === document.id,
            );
            const change = (patch) =>
              onChange(setAllocationLine(lines, document, patch));

            return (
              <tr key={document.id} className="border-b last:border-0">
                <Cell>
                  <Link
                    href={window.route(SHOW_ROUTES[document.type], document.id)}
                    className="text-blue-800 hover:underline dark:text-blue-200"
                  >
                    {document.code}
                  </Link>
                  {showBranch && document.branch_name && (
                    <p className="text-xs text-muted-foreground">
                      {document.branch_name}
                    </p>
                  )}
                  {!document.supported && (
                    <p className="text-xs text-muted-foreground">
                      {t(`${LABEL}.unsupported_currency`)}
                    </p>
                  )}
                  <RowErrors messages={errors[document.id]} />
                </Cell>
                <Cell>{formatIsoDate(document.date, currentLocale?.())}</Cell>
                <Cell className="text-right">
                  {amount(document.outstanding, document.currency_code)}
                </Cell>
                <Cell className="text-right">
                  {amount(document.outstanding_base, baseCurrency)}
                </Cell>
                <Cell>
                  <div className="flex items-center gap-1">
                    <AmountInput
                      aria-label={`${t(`${LABEL}.amount`)} ${document.code}`}
                      disabled={!document.supported}
                      amount={line?.amount}
                      onAmount={(value) => change({ amount: value })}
                    />
                    <Button
                      type="button"
                      size="sm"
                      variant="secondary"
                      disabled={!document.supported}
                      aria-label={`${t(`${LABEL}.fill`)} ${document.code}`}
                      onClick={() =>
                        change({
                          amount: toRequestAmount(document.outstanding),
                        })
                      }
                    >
                      {t(`${LABEL}.fill`)}
                    </Button>
                  </div>
                </Cell>
                {needsPaymentAmount && (
                  <Cell>
                    {document.requires_payment_amount && (
                      <AmountInput
                        aria-label={`${t(`${LABEL}.payment_amount`)} ${document.code}`}
                        prefix={paymentCurrency ? `${paymentCurrency} ` : ""}
                        amount={line?.payment_amount}
                        onAmount={(value) => change({ payment_amount: value })}
                      />
                    )}
                  </Cell>
                )}
                {showFx && (
                  <Cell className="text-right">
                    {estimate
                      ? amount(estimate.realized_fx, baseCurrency)
                      : "-"}
                  </Cell>
                )}
              </tr>
            );
          })}
          {stale.map((line) => (
            <tr key={line.id} className="border-b last:border-0">
              <Cell>
                {line.code ?? line.id}
                <p className="text-xs text-muted-foreground">
                  {t(`${LABEL}.not_open`)}
                </p>
                <RowErrors messages={errors[line.id]} />
              </Cell>
              <Cell />
              <Cell />
              <Cell />
              <Cell>
                <div className="flex items-center gap-2">
                  {amount(line.amount, line.currency_code)}
                  <Button
                    type="button"
                    size="sm"
                    variant="secondary"
                    aria-label={`${t(`${LABEL}.remove`)} ${line.code ?? line.id}`}
                    onClick={() =>
                      onChange(lines.filter((item) => item.id !== line.id))
                    }
                  >
                    {t(`${LABEL}.remove`)}
                  </Button>
                </div>
              </Cell>
              {needsPaymentAmount && <Cell />}
              {showFx && <Cell />}
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  );
}
