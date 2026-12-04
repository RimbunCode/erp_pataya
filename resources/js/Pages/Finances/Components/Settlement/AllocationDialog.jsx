import { useState } from "react";
import { router } from "@inertiajs/react";
import { useLaravelReactI18n } from "laravel-react-i18n";

import { Button } from "@/Components/ui/button";
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from "@/Components/ui/dialog";

import OpenDocumentsSection from "./OpenDocumentsSection";
import { requestLines, splitAllocationErrors } from "./settlement";
import useAmountFormat from "./useAmountFormat";
import { useOpenDocuments } from "./useSettlementRequests";

const LABEL = "finances.paymentAllocation.ui";

// Sumber tagihan dan tujuan kirim per mode.
function endpoints(mode, source, documentType, documentId) {
  if (mode === "advance") {
    return {
      url: window.route("paymentAllocations.openDocuments"),
      params: {
        payment_type: source.payment_type,
        party_id: source.party_id,
        currency: source.currency_code,
      },
      action: window.route("paymentAllocations.applyAdvance", documentId),
    };
  }
  const target = { type: documentType, document: documentId };

  return {
    url: window.route("paymentAllocations.openCreditTargets", target),
    params: {},
    action: window.route("paymentAllocations.allocateCredit", target),
  };
}

// Isi dialog; baru dibuat saat dibuka sehingga tagihannya selalu dimuat ulang.
function DialogBody({ mode, source, documentType, documentId, onClose }) {
  const { t } = useLaravelReactI18n();
  const amount = useAmountFormat();
  const { url, params, action } = endpoints(
    mode,
    source,
    documentType,
    documentId,
  );
  const request = useOpenDocuments(url, params);
  const [lines, setLines] = useState([]);
  const [sent, setSent] = useState({ errors: {}, ids: [] });
  const [processing, setProcessing] = useState(false);
  const errors = splitAllocationErrors(sent.errors, sent.ids);
  const payload = requestLines(lines);

  const submit = () => {
    const ids = payload.map((line) => line.id);
    router.post(
      action,
      { allocations: payload },
      {
        preserveScroll: true,
        onStart: () => setProcessing(true),
        onFinish: () => setProcessing(false),
        onError: (next) => setSent({ errors: next, ids }),
        onSuccess: onClose,
      },
    );
  };

  return (
    <>
      <DialogHeader>
        <DialogTitle>{t(`${LABEL}.${mode}.title`)}</DialogTitle>
        <DialogDescription>
          {t(`${LABEL}.${mode}.available`)}{" "}
          {amount(source.available, source.currency_code)}
        </DialogDescription>
      </DialogHeader>
      <div className="max-h-[60vh] overflow-y-auto">
        {errors.general.length > 0 && (
          <div role="alert" className="text-sm text-red-600">
            {errors.general.map((message) => (
              <p key={message}>{message}</p>
            ))}
          </div>
        )}
        <OpenDocumentsSection
          request={request}
          lines={lines}
          onChange={setLines}
          errors={errors.rows}
          paymentCurrency={source.currency_code}
          showFx={false}
        />
      </div>
      <DialogFooter>
        <Button type="button" variant="secondary" onClick={onClose}>
          {t(`${LABEL}.close`)}
        </Button>
        <Button
          type="button"
          disabled={processing || payload.length === 0}
          onClick={submit}
        >
          {t(`${LABEL}.${mode}.submit`)}
        </Button>
      </DialogFooter>
    </>
  );
}

/**
 * Memakai uang muka sebuah pembayaran atau kredit sebuah retur ke faktur
 * terbuka (Finance Fase 4, Requirement 5.8 dan 6.2). Server memvalidasi dan
 * memeriksa izin serta cabang.
 * @param {object} props
 * @param {"advance"|"credit"|null} props.mode null = tertutup
 * @param {object} props.source `advance` atau `credit` dari panel alokasi
 * @param {string} props.documentType
 * @param {string} props.documentId
 * @param {() => void} props.onClose
 * @returns {JSX.Element}
 */
export default function AllocationDialog({ mode, onClose, ...props }) {
  return (
    <Dialog open={Boolean(mode)} onOpenChange={(open) => !open && onClose()}>
      <DialogContent className="sm:max-w-4xl">
        {mode && <DialogBody mode={mode} onClose={onClose} {...props} />}
      </DialogContent>
    </Dialog>
  );
}
