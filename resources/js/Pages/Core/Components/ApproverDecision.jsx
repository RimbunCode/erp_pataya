import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
  DialogTrigger,
} from "@/Components/ui/dialog";
import React, { useCallback, useState } from "react";
import { useForm, usePage } from "@inertiajs/react";

import { Button } from "@/Components/ui/button";
import FormInput from "@/Components/FormInput";
import LoadingIcon from "@/Components/LoadingIcon";
import Select from "@/Components/Select";
import { Textarea } from "@/Components/ui/textarea";
import { gooeyToast as toast } from "@/lib/gooeyToast";
import { memo } from "react";
import { useLaravelReactI18n } from "laravel-react-i18n";

function ApproverDecision({ name, approval }) {
  const route = window.route;
  const user = usePage().props?.auth?.user;
  const { t } = useLaravelReactI18n();
  const { data, setData, post, reset, processing } = useForm({});
  const [open, setOpen] = useState(false);
  // Yang bisa diputuskan hanyalah step berstatus pending pada instance yang masih pending.
  // Bukan steps[current_sequence]: pada auto-approve penuh current_sequence tetap 0 (menunjuk
  // step yang di-skip) dan setelah approval selesai instance tak punya step pending lagi,
  // tetapi tombol keputusan tetap tampil bagi user yang cocok dengan step lama itu.
  const currentStep =
    approval?.status === "pending"
      ? (approval.steps?.find((step) => step.status === "pending") ?? null)
      : null;

  const onSubmit = useCallback(
    (e) => {
      e.preventDefault();
      e.stopPropagation();

      post(route("approvalInstances.decision", currentStep?.id), {
        reset: [name, "logs", "flash"],
        preserveState: true,
        preverseScroll: true,
        replace: true,
        onSuccess(page) {
          // Backend menjawab redirect + flash.alert bila step sudah tak bisa diputuskan
          // (klik ulang / halaman basi); tanpa ini user tak mendapat umpan balik apa pun.
          const message = page?.props?.flash?.alert?.message;
          if (message) {
            toast.warning(message);
          }
          setOpen(false);
          reset();
        },
        // Galat validasi dari onApproved (mis. peran akun belum ter-resolve, Requirement 13.7) tidak punya
        // field di dialog ini; tampilkan pesannya agar approver tahu apa yang harus dilengkapi.
        onError(errors) {
          const first = Object.values(errors ?? {})[0];
          const message = Array.isArray(first) ? first[0] : first;
          if (message) {
            toast.error(String(message));
          }
        },
      });
    },
    [data],
  );
  if (!currentStep) return;

  const userCanDecide = currentStep.is_advanced
    ? currentStep.approvers?.some(
        (a) =>
          (a.approver_type === "user" && a.approver?.id === user?.id) ||
          (a.approver_type === "role" &&
            user?.id_roles?.find((r) => r === a.approver?.id)),
      )
    : user?.id == currentStep.approver?.id ||
      user?.id_roles?.find((x) => x == currentStep.approver?.id);

  if (!userCanDecide) return null;

  return (
    <Dialog open={open} onOpenChange={setOpen}>
      <DialogTrigger asChild>
        <Button>{t("core.form.approvalDecision.trigger")}</Button>
      </DialogTrigger>
      <DialogContent>
        <DialogHeader className="border-b border-muted-foreground/30">
          <DialogTitle>{t("core.form.approvalDecision.title")}</DialogTitle>
          <DialogDescription className="sr-only" />
        </DialogHeader>
        <form className="grid grid-cols-1 gap-y-4" onSubmit={onSubmit}>
          <FormInput
            name="decision"
            readOnly={processing}
            required
            label={t("core.form.approvalDecision.decision")}
          >
            <Select
              value={data.decision}
              onValueChange={(val) => setData("decision", val)}
              options={["approve", "reject"]}
              optionTrans="core.form.approvalDecision.decision.options"
            />
          </FormInput>
          <FormInput
            name="notes"
            readOnly={processing}
            required={data.decision === "reject"}
            label={t("core.form.approvalDecision.notes")}
          >
            <Textarea
              rows="3"
              value={data.notes ?? ""}
              onValueChange={(val) => setData("notes", val)}
            />
          </FormInput>
          <DialogFooter className="pt-2 -mb-2 border-t border-muted-foreground/30">
            <Button
              type="button"
              variant="secondary"
              disabled={processing}
              onClick={() => setOpen(false)}
            >
              {t("core.form.cancel")}
            </Button>
            <Button type="submit" disabled={processing}>
              {processing && <LoadingIcon />}
              {t("core.form.submit")}
            </Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
  );
}

export default memo(ApproverDecision);
