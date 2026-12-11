import { useLaravelReactI18n } from "laravel-react-i18n";

import { FormPageContent, useFormPageMeta } from "@/Pages/Core/FormPage";
import OpenDocumentsSection from "@/Pages/Finances/Components/Settlement/OpenDocumentsSection";
import {
  requestLines,
  splitAllocationErrors,
} from "@/Pages/Finances/Components/Settlement/settlement";
import useAmountFormat from "@/Pages/Finances/Components/Settlement/useAmountFormat";
import { useOpenDocuments } from "@/Pages/Finances/Components/Settlement/useSettlementRequests";

const LABEL = "finances.paymentAllocation.ui";

function Note({ children }) {
  return (
    <p role="status" className="px-1 py-1 text-sm text-muted-foreground">
      {children}
    </p>
  );
}

// Galat per dokumen dari pratinjau dan dari penyimpanan, tanpa pesan ganda.
function mergeRowErrors(...sources) {
  const merged = {};
  sources.forEach((rows) => {
    Object.entries(rows).forEach(([id, messages]) => {
      merged[id] = [...new Set([...(merged[id] ?? []), ...messages])];
    });
  });

  return merged;
}

// Rencana alokasi pada pembayaran yang sudah diajukan tetapi belum diterapkan.
function PlannedLines({ lines }) {
  const { t } = useLaravelReactI18n();
  const amount = useAmountFormat();

  return (
    <ul aria-label={t(`${LABEL}.planned`)} className="px-1 py-1 text-sm">
      {lines.map((line) => (
        <li key={line.id}>
          {line.code ?? line.id}: {amount(line.amount, line.currency_code)}
        </li>
      ))}
    </ul>
  );
}

/**
 * Alokasi pembayaran tanpa dokumen ke banyak faktur (Finance Fase 4,
 * Requirement 5.2 dan 11.1). Hanya selagi sakelar pelunasan nyala; sisa yang
 * tidak dialokasikan menjadi uang muka atau selisih kecil (lihat ringkasan).
 * @param {object} props
 * @param {object} props.data isian form
 * @param {(key: string|((previous: object) => object), value?: unknown) => void} props.setData
 * @param {{canAllocate?: boolean}} props.settings
 * @param {{data: object|null}} props.preview hasil `usePaymentPreview`
 * @param {boolean} props.isDraft
 * @returns {JSX.Element|null}
 */
export default function PaymentAllocationSection({
  data,
  setData,
  settings,
  preview,
  isDraft,
}) {
  const { t } = useLaravelReactI18n();
  const formErrors = useFormPageMeta()?.errors ?? {};
  const lines = data.allocations ?? [];
  const partyId = data.partyable?.id;
  const url =
    isDraft && settings.canAllocate && partyId
      ? window.route("paymentAllocations.openDocuments")
      : null;
  const request = useOpenDocuments(
    url,
    url
      ? {
          payment_type: data.payment_type,
          party_id: partyId,
          currency: data.currency?.code,
          // Faktur semua cabang yang dapat dijangkau, bukan hanya cabang aktif.
          across_branches: 1,
        }
      : null,
  );

  if (!isDraft) {
    if (lines.length === 0) return null;

    return (
      <FormPageContent title={t(`${LABEL}.planned`)} value="detail">
        <PlannedLines lines={lines} />
      </FormPageContent>
    );
  }

  const previewed = splitAllocationErrors(
    preview.data?.errors,
    requestLines(lines).map((line) => line.id),
  );
  const saved = splitAllocationErrors(
    formErrors,
    lines.map((line) => line.id),
  );

  return (
    <FormPageContent title={t(`${LABEL}.title`)} value="detail">
      <p className="px-1 text-sm text-muted-foreground">{t(`${LABEL}.hint`)}</p>
      {formErrors.allocations && (
        <p role="alert" className="px-1 text-sm text-red-600">
          {formErrors.allocations}
        </p>
      )}
      {!settings.canAllocate ? (
        <Note>{t(`${LABEL}.forbidden`)}</Note>
      ) : !partyId ? (
        <Note>{t(`${LABEL}.choose_party`)}</Note>
      ) : (
        <OpenDocumentsSection
          request={request}
          lines={lines}
          onChange={(next) =>
            setData((previous) => ({ ...previous, allocations: next }))
          }
          previewRows={preview.data?.rows}
          errors={mergeRowErrors(previewed.rows, saved.rows)}
          paymentCurrency={data.currency?.code}
        />
      )}
    </FormPageContent>
  );
}
