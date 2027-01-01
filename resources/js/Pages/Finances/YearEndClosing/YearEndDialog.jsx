import { useRef, useState } from "react";
import { useForm } from "@inertiajs/react";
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
import InputError from "@/Components/InputError";
import { Label } from "@/Components/ui/label";
import { Textarea } from "@/Components/ui/textarea";
import { httpErrorKey, inlineHttpErrorHandler } from "./httpError";

/**
 * Dialog konfirmasi penutupan atau pembukaan kembali tahun buku (Finance Fase 6, Task 8.5). Penutupan mengirim sidik
 * jari pratinjau (server menghitung ulang dan menolak bila isinya berubah); pembukaan kembali mewajibkan alasan.
 * @param {object} props
 * @param {{action: "close"|"reopen", year: string, yearId: string, closingDate?: string, fingerprint?: string} | null} props.target
 * @param {number} [props.maxReasonLength]
 * @param {() => void} props.onClose
 * @returns {import("react").JSX.Element}
 */
export default function YearEndDialog({
  target,
  maxReasonLength = 1000,
  onClose,
}) {
  // Dialog dibuka tanpa DialogTrigger, jadi tombol pembukanya diingat untuk dikembalikan fokusnya.
  const openerRef = useRef(null);

  return (
    <Dialog open={target !== null} onOpenChange={(open) => !open && onClose()}>
      <DialogContent
        onOpenAutoFocus={() => {
          openerRef.current = document.activeElement;
        }}
        onCloseAutoFocus={(event) => {
          if (openerRef.current?.isConnected) {
            event.preventDefault();
            openerRef.current.focus();
          }
        }}
      >
        {target && (
          <ActionForm
            key={`${target.action}:${target.yearId}`}
            target={target}
            maxReasonLength={maxReasonLength}
            onClose={onClose}
          />
        )}
      </DialogContent>
    </Dialog>
  );
}

function ActionForm({ target, maxReasonLength, onClose }) {
  const { t } = useLaravelReactI18n();
  const route = window.route;
  const isReopen = target.action === "reopen";
  const form = useForm(
    isReopen ? { reason: "" } : { fingerprint: target.fingerprint },
  );
  const base = `finances.yearEndClosing.dialogs.${target.action}`;
  const [httpError, setHttpError] = useState(null);

  const submit = (event) => {
    event.preventDefault();
    const url = isReopen
      ? route("yearEndClosings.reopen", target.yearId)
      : route("yearEndClosings.close", target.yearId);
    form.post(url, {
      preserveScroll: true,
      // 403 dan 429 tampil inline di dialog tanpa modal bawaan dan tanpa toast ganda; hanya visit ini yang dicegat.
      onHttpException: inlineHttpErrorHandler(setHttpError),
      onStart: () => setHttpError(null),
      onSuccess: () => {
        form.reset();
        onClose();
      },
    });
  };

  const reasonMissing = isReopen && form.data.reason.trim() === "";
  const hasError = Object.values(form.errors ?? {}).some(Boolean);

  return (
    <form onSubmit={submit} className="grid gap-4">
      <DialogHeader>
        <DialogTitle>{t(`${base}.title`, { year: target.year })}</DialogTitle>
        <DialogDescription>
          {t(`${base}.description`, { date: target.closingDate ?? "" })}
        </DialogDescription>
      </DialogHeader>
      {isReopen && (
        <div className="grid gap-2">
          <Label htmlFor="year-end-reason">{t(`${base}.reason`)}</Label>
          <Textarea
            id="year-end-reason"
            value={form.data.reason}
            required
            maxLength={maxReasonLength}
            placeholder={t(`${base}.reason_placeholder`)}
            aria-describedby="year-end-errors"
            aria-invalid={hasError ? "true" : undefined}
            onChange={(event) => form.setData("reason", event.target.value)}
          />
        </div>
      )}
      <div id="year-end-errors" className="grid gap-1">
        <InputError message={form.errors.reason} />
        <InputError message={form.errors.closing} />
        <InputError message={form.errors.reopen} />
        <InputError message={form.errors.fingerprint} />
        <InputError message={form.errors.status} />
        {httpError && (
          <div role="alert" data-testid="http-error">
            <InputError message={t(httpErrorKey(httpError))} />
          </div>
        )}
      </div>
      <DialogFooter>
        <Button type="button" variant="outline" onClick={onClose}>
          {t("finances.yearEndClosing.actions.cancel")}
        </Button>
        <Button type="submit" disabled={form.processing || reasonMissing}>
          {t(`${base}.confirm`)}
        </Button>
      </DialogFooter>
    </form>
  );
}
