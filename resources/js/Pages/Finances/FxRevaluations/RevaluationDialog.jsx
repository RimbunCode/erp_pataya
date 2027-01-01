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
import { formatIsoDate } from "@/lib/utils";

/**
 * Dialog konfirmasi posting atau pembalikan manual revaluasi kurs (Finance Fase 6, Task 6.6). Posting mengirim sidik
 * jari pratinjau (server menghitung ulang dan menolak bila isinya berubah); pembalikan mewajibkan alasan.
 * @param {object} props
 * @param {{action: "post"|"reverse", period: string, asOf?: string, reverseOn?: string|null, periodId?: string, id?: string, fingerprint?: string} | null} props.target
 * @param {number} [props.maxReasonLength]
 * @param {() => void} props.onClose
 * @returns {import("react").JSX.Element}
 */
export default function RevaluationDialog({
  target,
  maxReasonLength = 1000,
  onClose,
}) {
  return (
    <Dialog open={target !== null} onOpenChange={(open) => !open && onClose()}>
      <DialogContent>
        {target && (
          <ActionForm
            key={`${target.action}:${target.periodId ?? target.id}`}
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
  const { t, currentLocale } = useLaravelReactI18n();
  const locale = currentLocale?.();
  const route = window.route;
  const isReverse = target.action === "reverse";
  const form = useForm(
    isReverse ? { reason: "" } : { fingerprint: target.fingerprint },
  );
  const base = `finances.fxRevaluation.dialogs.${target.action}`;

  const submit = (event) => {
    event.preventDefault();
    const url = isReverse
      ? route("fxRevaluations.reverse", target.id)
      : route("fxRevaluations.post", target.periodId);
    form.post(url, {
      preserveScroll: true,
      onSuccess: () => {
        form.reset();
        onClose();
      },
    });
  };

  const reasonMissing = isReverse && form.data.reason.trim() === "";
  const hasError = Object.values(form.errors ?? {}).some(Boolean);

  return (
    <form onSubmit={submit} className="grid gap-4">
      <DialogHeader>
        <DialogTitle>
          {t(`${base}.title`, { period: target.period })}
        </DialogTitle>
        <DialogDescription>
          {t(`${base}.description`, {
            date: formatIsoDate(target.asOf, locale) ?? "",
            reverse: formatIsoDate(target.reverseOn, locale) ?? "",
          })}
        </DialogDescription>
      </DialogHeader>
      {isReverse && (
        <div className="grid gap-2">
          <Label htmlFor="fx-revaluation-reason">{t(`${base}.reason`)}</Label>
          <Textarea
            id="fx-revaluation-reason"
            value={form.data.reason}
            required
            maxLength={maxReasonLength}
            placeholder={t(`${base}.reason_placeholder`)}
            aria-describedby="fx-revaluation-errors"
            aria-invalid={hasError ? "true" : undefined}
            onChange={(event) => form.setData("reason", event.target.value)}
          />
        </div>
      )}
      <div id="fx-revaluation-errors" className="grid gap-1">
        <InputError message={form.errors.reason} />
        <InputError message={form.errors.revaluation} />
        <InputError message={form.errors.fingerprint} />
      </div>
      <DialogFooter>
        <Button type="button" variant="outline" onClick={onClose}>
          {t("finances.fxRevaluation.actions.cancel")}
        </Button>
        <Button type="submit" disabled={form.processing || reasonMissing}>
          {t(`${base}.confirm`)}
        </Button>
      </DialogFooter>
    </form>
  );
}
