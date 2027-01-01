import {
  AlertDialog,
  AlertDialogCancel,
  AlertDialogContent,
  AlertDialogDescription,
  AlertDialogFooter,
  AlertDialogHeader,
  AlertDialogTitle,
} from "@/Components/ui/alert-dialog";
import React, { useEffect, useState } from "react";
import { router, usePage } from "@inertiajs/react";

import { Button } from "@/Components/ui/button";
import FormInput from "@/Components/FormInput";
import PasswordInput from "@/Components/PasswordInput";
import useDeleteModal from "@/Hooks/useDeleteModal";
import { useLaravelReactI18n } from "laravel-react-i18n";

function DeleteDialog() {
  const route = window.route;
  const { t } = useLaravelReactI18n();
  const { translateKey } = usePage().props;
  const {
    isOpen: isOpenDeleteDialog,
    close: closeDeleteDialog,
    route: deleteRoute,
    id: deleteId,
    attributes: deleteAttributes,
    opener,
  } = useDeleteModal();
  const [password, setPassword] = useState("");
  const [errors, setErrors] = useState({});
  const [processing, setProcessing] = useState(false);
  // Banyak berkas bahasa tidak punya blok `delete`; pakai teks umum daripada menampilkan kunci mentah.
  const label = (suffix) => {
    const key = `${translateKey}.${suffix}`;
    const translated = t(key);
    return translated === key ? t(`core.common.${suffix}`) : translated;
  };

  useEffect(() => {
    if (!isOpenDeleteDialog) {
      setPassword("");
      setErrors({});
    }
  }, [isOpenDeleteDialog]);

  const onDelete = (e) => {
    e.preventDefault();

    if (!deleteRoute || deleteId == null) {
      return;
    }

    const payload = deleteAttributes?.usePasswordConfirmation
      ? { password }
      : {};

    router.delete(route(deleteRoute, deleteId), {
      data: payload,
      onStart: () => {
        setProcessing(true);
        setErrors({});
      },
      onError: setErrors,
      onFinish: () => setProcessing(false),
      onSuccess: () => {
        closeDeleteDialog();
      },
    });
  };

  function handleKeyDown(e) {
    if (e.key === "Escape") {
      closeDeleteDialog();
    }
  }

  const dialogForm = (
    <form onSubmit={onDelete}>
      <AlertDialogHeader>
        <AlertDialogTitle>{label("delete")}</AlertDialogTitle>
        <AlertDialogDescription>
          {label("delete.description")}
          {deleteAttributes?.itemName && (
            <span className="mt-1 block font-medium text-foreground wrap-break-word">
              {deleteAttributes.itemName}
            </span>
          )}
        </AlertDialogDescription>
      </AlertDialogHeader>
      {deleteAttributes?.usePasswordConfirmation && (
        <FormInput
          required
          label={t("auth.your_password")}
          className="mt-2 mb-4"
          error={errors.password}
        >
          <PasswordInput value={password} onValueChange={setPassword} />
        </FormInput>
      )}
      {errors.delete && (
        <p
          role="alert"
          className="mt-2 mb-4 rounded-md border border-destructive/30 bg-destructive/10 p-3 text-sm text-destructive"
        >
          {errors.delete}
        </p>
      )}
      <AlertDialogFooter>
        <AlertDialogCancel onClick={closeDeleteDialog}>
          {t("core.form.leave.cancel")}
        </AlertDialogCancel>
        <Button
          type="submit"
          variant="destructive"
          size="lg"
          className="p-2 md:size-fit"
          disabled={processing}
        >
          {label("delete.confirm")}
        </Button>
      </AlertDialogFooter>
    </form>
  );

  return (
    <AlertDialog
      open={isOpenDeleteDialog}
      onOpenChange={(v) => {
        if (!v) {
          closeDeleteDialog();
        }
      }}
    >
      <AlertDialogContent
        forceAsDialog
        align="center"
        onKeyDown={handleKeyDown}
        onCloseAutoFocus={(e) => {
          if (!opener?.isConnected) return;
          e.preventDefault();
          opener.focus();
        }}
      >
        {dialogForm}
      </AlertDialogContent>
    </AlertDialog>
  );
}

export default DeleteDialog;
