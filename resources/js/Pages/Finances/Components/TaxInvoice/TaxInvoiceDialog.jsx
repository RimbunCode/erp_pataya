import { useForm, usePage } from "@inertiajs/react";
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
import { Input } from "@/Components/ui/input";
import { Label } from "@/Components/ui/label";
import { Textarea } from "@/Components/ui/textarea";
import InputError from "@/Components/InputError";
import { formatAmount } from "./formatAmount";
import { replacementSerialWarnings } from "./replacementSerialWarnings";
import DatetimePicker from "@/Components/DatetimePicker";
import {
  Select,
  SelectContent,
  SelectItem,
  SelectTrigger,
  SelectValue,
} from "@/Components/ui/select";

const MODES = {
  record: { text: "record", withReason: false },
  replace: { text: "replace", withReason: true },
  input: { text: "input", withReason: false },
};

/**
 * Dialog pencatatan Faktur Pajak (spek finance-tax-invoice-issue, Requirement 6.2): kode transaksi, nomor, dan tanggal
 * dari Coretax (keluaran) atau dokumen pemasok (masukan), perkiraan DPP/PPN dari server, dan nomor yang diganti pada
 * mode `replace`. Galat 422 tampil pada isiannya; galat keadaan memakai kunci `tax_invoice`.
 * @param {object} props
 * @param {boolean} props.open
 * @param {"record"|"replace"|"input"} props.mode
 * @param {string} props.url alamat POST aksi
 * @param {object} props.data prop `taxInvoice` dari server
 * @param {() => void} props.onClose
 * @returns {import("react").JSX.Element}
 */
export default function TaxInvoiceDialog({ open, mode, url, data, onClose }) {
  return (
    <Dialog open={open} onOpenChange={(next) => !next && onClose()}>
      <DialogContent>
        {open && (
          <DialogForm
            mode={mode}
            url={url}
            data={data}
            onClose={onClose}
            key={mode}
          />
        )}
      </DialogContent>
    </Dialog>
  );
}

function DialogForm({ mode, url, data, onClose }) {
  const { t } = useLaravelReactI18n();
  const config = MODES[mode];
  const base = `finances.taxInvoice.dialog.${config.text}`;
  const existing = mode === "input" ? data.active : null;
  const form = useForm({
    tax_invoice_transaction_code:
      existing?.transaction_code ?? data.default_transaction_code ?? "01",
    tax_invoice_serial_number: existing?.serial_number ?? "",
    tax_invoice_date:
      existing?.tax_invoice_date ??
      (mode === "replace" ? data.replace_default_date : null) ??
      data.default_date ??
      "",
    ...(config.withReason ? { reason: "" } : {}),
  });
  const numberFormat = usePage().props.preferences?.default_number_format;
  const estimate = data.estimate;
  const target = data.replace_target;
  const minDate =
    mode === "replace"
      ? (data.replace_min_date ?? data.min_date)
      : data.min_date;
  const serialWarnings =
    mode === "replace" && target
      ? replacementSerialWarnings(
          form.data.tax_invoice_serial_number,
          target.serial_number,
        )
      : [];

  const submit = (event) => {
    event.preventDefault();
    event.stopPropagation();
    form.post(url, { preserveScroll: true, onSuccess: onClose });
  };

  return (
    <form onSubmit={submit} className="grid gap-4">
      <DialogHeader>
        <DialogTitle>
          {mode === "input" && existing
            ? t("finances.taxInvoice.actions.edit_input")
            : t(`${base}.title`)}
        </DialogTitle>
        <DialogDescription>{t(`${base}.description`)}</DialogDescription>
      </DialogHeader>

      {mode === "replace" && target && (
        <p className="text-sm font-medium" data-testid="tax-invoice-replaces">
          {target.own
            ? t(`${base}.replaces`, { serial: target.serial_number })
            : t(`${base}.replaces_on`, {
                serial: target.serial_number,
                invoice: target.invoice_code,
              })}
        </p>
      )}

      {mode === "replace" && (
        <p
          className="text-xs text-muted-foreground"
          data-testid="tax-invoice-replace-timing"
        >
          {t(`${base}.timing_note`)}
        </p>
      )}

      {estimate && (
        <div
          className="rounded-md border bg-muted/40 p-2 text-sm"
          data-testid="tax-invoice-estimate"
        >
          <p>
            {t("finances.taxInvoice.dialog.estimate", {
              dpp: formatAmount(estimate.dpp, numberFormat),
              ppn: formatAmount(estimate.ppn, numberFormat),
              currency: estimate.currency_code ?? "",
            })}
          </p>
          {estimate.exchange_rate && (
            <p>
              {t("finances.taxInvoice.dialog.estimate_base", {
                currency: estimate.base_currency_code ?? "",
                dpp: formatAmount(estimate.dpp_base, numberFormat),
                ppn: formatAmount(estimate.ppn_base, numberFormat),
              })}
            </p>
          )}
        </div>
      )}

      {data.period_warning && mode !== "input" && (
        <p role="note" className="text-sm text-amber-800 dark:text-amber-200">
          {t("finances.taxInvoice.dialog.period_warning")}
        </p>
      )}

      <div className="grid gap-2">
        <Label htmlFor="tax-invoice-code">
          {t("finances.taxInvoice.fields.transaction_code")}
        </Label>
        <Select
          value={form.data.tax_invoice_transaction_code}
          onValueChange={(value) =>
            form.setData("tax_invoice_transaction_code", value)
          }
        >
          <SelectTrigger id="tax-invoice-code">
            <SelectValue />
          </SelectTrigger>
          <SelectContent>
            {(data.transaction_codes ?? []).map((code) => (
              <SelectItem key={code} value={code}>
                {t(`finances.taxInvoice.transaction_code.options.${code}`)}
              </SelectItem>
            ))}
          </SelectContent>
        </Select>
        <InputError message={form.errors.tax_invoice_transaction_code} />
      </div>

      <div className="grid gap-2">
        <Label htmlFor="tax-invoice-serial">
          {t("finances.taxInvoice.fields.serial_number")}
        </Label>
        <Input
          id="tax-invoice-serial"
          value={form.data.tax_invoice_serial_number}
          maxLength={32}
          required
          autoComplete="off"
          aria-describedby="tax-invoice-serial-hint"
          onChange={(event) =>
            form.setData("tax_invoice_serial_number", event.target.value)
          }
        />
        <p
          id="tax-invoice-serial-hint"
          className="text-xs text-muted-foreground"
        >
          {t("finances.taxInvoice.fields.serial_hint")}
        </p>
        {serialWarnings.map((code) => (
          <p
            key={code}
            role="note"
            data-testid="tax-invoice-serial-warning"
            className="text-sm text-amber-800 dark:text-amber-200"
          >
            {t(`${base}.warning_${code}`)}
          </p>
        ))}
        <InputError message={form.errors.tax_invoice_serial_number} />
      </div>

      <div className="grid gap-2">
        <Label htmlFor="tax-invoice-date">
          {t("finances.taxInvoice.fields.date")}
        </Label>
        <DatetimePicker
          id="tax-invoice-date"
          type="date"
          value={form.data.tax_invoice_date}
          min={mode === "input" ? undefined : minDate}
          max={data.max_date}
          required
          onValueChange={(value) =>
            form.setData("tax_invoice_date", value ?? "")
          }
        />
        <InputError message={form.errors.tax_invoice_date} />
      </div>

      {config.withReason && (
        <div className="grid gap-2">
          <Label htmlFor="tax-invoice-reason">
            {t("finances.taxInvoice.fields.reason_optional")}
          </Label>
          <Textarea
            id="tax-invoice-reason"
            value={form.data.reason}
            maxLength={1000}
            onChange={(event) => form.setData("reason", event.target.value)}
          />
          <InputError message={form.errors.reason} />
        </div>
      )}

      <InputError message={form.errors.tax_invoice} role="alert" />

      <DialogFooter>
        <Button type="button" variant="outline" onClick={onClose}>
          {t("finances.taxInvoice.actions.close")}
        </Button>
        <Button
          type="submit"
          disabled={
            form.processing || form.data.tax_invoice_serial_number.trim() === ""
          }
        >
          {t(`${base}.confirm`)}
        </Button>
      </DialogFooter>
    </form>
  );
}
