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
import { Label } from "@/Components/ui/label";
import { Textarea } from "@/Components/ui/textarea";
import InputError from "@/Components/InputError";

/**
 * Dialog "Tandai Faktur Pajak dibatalkan" (spek finance-tax-invoice-issue, Requirement 4.1): alasan wajib, keterangan
 * bahwa pembatalan dilakukan di Coretax dan ERP hanya mencatat, dan peringatan SPT bila tanggal faktur sebelum bulan berjalan.
 * @param {object} props
 * @param {boolean} props.open
 * @param {string} props.url alamat POST aksi
 * @param {{active: {serial_number: string}|null, period_warning: boolean}} props.data prop `taxInvoice`
 * @param {() => void} props.onClose
 * @returns {import("react").JSX.Element}
 */
export default function TaxInvoiceCancelDialog({ open, url, data, onClose }) {
  return (
    <Dialog open={open} onOpenChange={(next) => !next && onClose()}>
      <DialogContent>
        {open && <CancelForm url={url} data={data} onClose={onClose} />}
      </DialogContent>
    </Dialog>
  );
}

function CancelForm({ url, data, onClose }) {
  const { t } = useLaravelReactI18n();
  const form = useForm({ reason: "" });
  const base = "finances.taxInvoice.dialog.cancel";

  const submit = (event) => {
    event.preventDefault();
    event.stopPropagation();
    form.post(url, { preserveScroll: true, onSuccess: onClose });
  };

  return (
    <form onSubmit={submit} className="grid gap-4">
      <DialogHeader>
        <DialogTitle>{t(`${base}.title`)}</DialogTitle>
        <DialogDescription>{t(`${base}.description`)}</DialogDescription>
      </DialogHeader>
      {data.active && (
        <p className="text-sm font-medium">
          {t(`${base}.serial`, { serial: data.active.serial_number })}
        </p>
      )}
      {data.period_warning && (
        <p
          role="note"
          data-testid="tax-invoice-period-warning"
          className="text-sm text-amber-800 dark:text-amber-200"
        >
          {t("finances.taxInvoice.dialog.period_warning")}
        </p>
      )}
      <div className="grid gap-2">
        <Label htmlFor="tax-invoice-cancel-reason">
          {t("finances.taxInvoice.fields.reason")}
        </Label>
        <Textarea
          id="tax-invoice-cancel-reason"
          value={form.data.reason}
          required
          maxLength={1000}
          onChange={(event) => form.setData("reason", event.target.value)}
        />
        <InputError message={form.errors.reason} />
        <InputError message={form.errors.tax_invoice} role="alert" />
      </div>
      <DialogFooter>
        <Button type="button" variant="outline" onClick={onClose}>
          {t("finances.taxInvoice.actions.close")}
        </Button>
        <Button
          type="submit"
          variant="destructive"
          disabled={form.processing || form.data.reason.trim() === ""}
        >
          {t(`${base}.confirm`)}
        </Button>
      </DialogFooter>
    </form>
  );
}
