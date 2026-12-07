import { useState } from "react";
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
 * Pengaturan tiap aksi: rute, kunci terjemahan dialog, dan apakah alasan wajib. Alasan wajib pada hard close, buka
 * kembali, dan override (juga divalidasi server); pada soft close alasan opsional.
 */
const ACTIONS = {
  softClose: {
    route: "periodClose.softClose",
    method: "put",
    text: "soft_close",
    required: false,
  },
  hardClose: {
    route: "periodClose.hardClose",
    method: "put",
    text: "hard_close",
    required: true,
  },
  reopen: {
    route: "periodClose.reopen",
    method: "put",
    text: "reopen",
    required: true,
  },
  override: {
    route: "periodClose.override",
    method: "post",
    text: "override",
    required: true,
  },
};

/**
 * Dialog konfirmasi aksi penutupan dengan kolom alasan: soft close, hard close, buka kembali, dan override warning
 * (putaran dan kunci check dikirim sebagai id; server memverifikasinya).
 * @param {object} props
 * @param {{action: keyof typeof ACTIONS, period: {id: string, name: string}, item?: {check_key: string, name: string}, runId?: string} | null} props.target
 * @param {number} [props.maxReasonLength]
 * @param {() => void} props.onClose
 * @param {() => void} [props.onSuccess] dipanggil sesudah aksi berhasil (bawaan: onClose)
 * @returns {import("react").JSX.Element}
 */
export default function PeriodActionDialog({
  target,
  maxReasonLength = 1000,
  onClose,
  onSuccess = onClose,
}) {
  return (
    <Dialog open={target !== null} onOpenChange={(open) => !open && onClose()}>
      <DialogContent>
        {target && (
          <ActionForm
            key={`${target.action}:${target.period.id}:${target.item?.check_key ?? ""}`}
            target={target}
            maxReasonLength={maxReasonLength}
            onClose={onClose}
            onSuccess={onSuccess}
          />
        )}
      </DialogContent>
    </Dialog>
  );
}

function ActionForm({ target, maxReasonLength, onClose, onSuccess }) {
  const { t } = useLaravelReactI18n();
  const route = window.route;
  const config = ACTIONS[target.action];
  const isOverride = target.action === "override";
  const form = useForm({
    reason: "",
    ...(isOverride
      ? { run_id: target.runId, check_key: target.item?.check_key }
      : {}),
  });
  const base = `finances.periodClose.dialogs.${config.text}`;

  const submit = (event) => {
    event.preventDefault();
    form[config.method](route(config.route, target.period.id), {
      preserveScroll: true,
      onHttpException: inlineHttpErrorHandler(setHttpError),
      onStart: () => setHttpError(null),
      onSuccess: () => {
        form.reset();
        onSuccess();
      },
    });
  };

  const reasonMissing = config.required && form.data.reason.trim() === "";
  const [httpError, setHttpError] = useState(null);

  return (
    <form onSubmit={submit} className="grid gap-4">
      <DialogHeader>
        <DialogTitle>{t(`${base}.title`)}</DialogTitle>
        <DialogDescription>
          {t(`${base}.description`, {
            period: target.period.name,
            check: target.item?.name ?? "",
          })}
        </DialogDescription>
      </DialogHeader>
      <div className="grid gap-2">
        <Label htmlFor="period-close-reason">{t(`${base}.reason`)}</Label>
        <Textarea
          id="period-close-reason"
          value={form.data.reason}
          required={config.required}
          maxLength={maxReasonLength}
          placeholder={t(`${base}.reason_placeholder`)}
          aria-describedby="period-close-reason-errors"
          aria-invalid={form.errors.reason ? "true" : undefined}
          onChange={(event) => form.setData("reason", event.target.value)}
        />
        {/* Semua galat dialog dikumpulkan di satu wilayah yang ditautkan ke kolom alasan untuk pembaca layar. */}
        <div id="period-close-reason-errors" className="grid gap-1">
          <InputError message={form.errors.reason} />
          {isOverride ? (
            <>
              <InputError message={form.errors.run} />
              <InputError message={form.errors.run_id} />
              <InputError message={form.errors.check_key} />
            </>
          ) : (
            <InputError message={form.errors.status} />
          )}
          {httpError && (
            <InputError
              role="alert"
              data-testid="dialog-http-error"
              message={t(httpErrorKey(httpError))}
            />
          )}
        </div>
      </div>
      <DialogFooter>
        <Button type="button" variant="outline" onClick={onClose}>
          {t("finances.periodClose.actions.cancel")}
        </Button>
        <Button type="submit" disabled={form.processing || reasonMissing}>
          {t(`${base}.confirm`)}
        </Button>
      </DialogFooter>
    </form>
  );
}
