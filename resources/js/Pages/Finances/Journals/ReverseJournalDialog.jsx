import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from "@/Components/ui/dialog";

import { Button } from "@/Components/ui/button";
import DatetimePicker from "@/Components/DatetimePicker";
import InputError from "@/Components/InputError";
import { Label } from "@/Components/ui/label";
import { Textarea } from "@/Components/ui/textarea";
import { useForm } from "@inertiajs/react";
import { useLaravelReactI18n } from "laravel-react-i18n";

import { formatIsoDate } from "@/lib/utils";

/**
 * Dialog Balik (reverse) jurnal (Requirement 11.2): meminta tanggal dan alasan,
 * lalu `POST journals.reverse`. Alasan wajib; tanggal dibatasi dari tanggal jurnal asal sampai hari ini dalam zona
 * waktu perusahaan (batas dan default dikirim server, diputuskan pemilik produk 2026-11-12). Kesalahan server (periode tertutup, jurnal
 * sudah dibalik) muncul sebagai pesan validasi pada field `date` / `reverse`.
 * @param {object} props
 * @param {boolean} props.open
 * @param {(open: boolean) => void} props.onOpenChange
 * @param {{id: string, code: string}} props.journal
 * @param {{min_date?: string, max_date?: string, default_date?: string}} [props.reversal]
 * @returns {import("react").JSX.Element}
 */
export default function ReverseJournalDialog({
  open,
  onOpenChange,
  journal,
  reversal = {},
}) {
  const { t, currentLocale } = useLaravelReactI18n();
  const route = window.route;
  const form = useForm({ date: reversal.default_date ?? "", reason: "" });

  // Jurnal bertanggal masa depan (mis. revaluasi): tanggal terawal lebih besar dari terlambat yang diizinkan, jadi belum
  // bisa dibalik sampai tanggal jurnalnya tiba (V-22).
  const windowEmpty =
    !!reversal.min_date &&
    !!reversal.max_date &&
    reversal.min_date > reversal.max_date;

  const submit = (event) => {
    event.preventDefault();
    form.post(route("journals.reverse", journal.id), {
      preserveScroll: true,
      onSuccess: () => onOpenChange(false),
    });
  };

  return (
    <Dialog open={open} onOpenChange={onOpenChange}>
      <DialogContent>
        <form onSubmit={submit} className="grid gap-4">
          <DialogHeader>
            <DialogTitle>{t("finances.journal.reverse.title")}</DialogTitle>
            <DialogDescription>
              {t("finances.journal.reverse.description", {
                code: journal.code,
              })}
            </DialogDescription>
          </DialogHeader>

          <div className="grid gap-2">
            <Label htmlFor="journal-reverse-date">
              {t("finances.journal.reverse.date")}
            </Label>
            <DatetimePicker
              id="journal-reverse-date"
              type="date"
              min={reversal.min_date}
              max={reversal.max_date}
              disabled={windowEmpty}
              value={form.data.date}
              onValueChange={(value) => form.setData("date", value ?? "")}
            />
            <InputError message={form.errors.date} />
            {windowEmpty && (
              <p className="text-sm text-destructive" role="alert">
                {t("finances.journal.reverse.window_empty", {
                  date: formatIsoDate(reversal.min_date, currentLocale?.()),
                })}
              </p>
            )}
          </div>

          <div className="grid gap-2">
            <Label htmlFor="journal-reverse-reason">
              {t("finances.journal.reverse.reason")}
            </Label>
            <Textarea
              id="journal-reverse-reason"
              required
              value={form.data.reason}
              placeholder={t("finances.journal.reverse.reason_placeholder")}
              onChange={(event) => form.setData("reason", event.target.value)}
            />
            <InputError message={form.errors.reason} />
          </div>

          <InputError message={form.errors.reverse} role="alert" />

          <DialogFooter>
            <Button
              type="button"
              variant="outline"
              onClick={() => onOpenChange(false)}
            >
              {t("finances.journal.reverse.cancel")}
            </Button>
            <Button
              type="submit"
              disabled={
                form.processing || windowEmpty || form.data.reason.trim() === ""
              }
            >
              {t("finances.journal.reverse.submit")}
            </Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
  );
}
