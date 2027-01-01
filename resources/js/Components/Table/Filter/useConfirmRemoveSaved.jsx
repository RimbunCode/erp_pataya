import React, { useState } from "react";
import { useLaravelReactI18n } from "laravel-react-i18n";

import ActionConfirmDialog from "@/Components/Table/RowActions/ActionConfirmDialog";

/**
 * Filter tersimpan tidak bisa dikembalikan, jadi dihapus hanya sesudah dikonfirmasi (STK-59).
 * @param {(id: string|number) => void} remove
 * @returns {[(id: string|number) => void, React.JSX.Element]} pemicu hapus dan dialognya
 */
export default function useConfirmRemoveSaved(remove) {
  const { t } = useLaravelReactI18n();
  const [pendingId, setPendingId] = useState(null);

  const dialog = (
    <ActionConfirmDialog
      open={pendingId !== null}
      destructive
      title={t("core.datatable.filter.delete.label")}
      description={t("core.datatable.filter.saved.delete_confirm")}
      confirmLabel={t("core.datatable.delete")}
      onOpenChange={(open) => !open && setPendingId(null)}
      onConfirm={() => {
        setPendingId(null);
        remove(pendingId);
      }}
    />
  );

  return [setPendingId, dialog];
}
