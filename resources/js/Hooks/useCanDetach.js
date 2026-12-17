import { checkPermission } from "@/lib/utils";
import { usePage } from "@inertiajs/react";

/**
 * Apakah pengguna boleh melepas lampiran, tag, atau penugasan dari dokumen yang sedang dibuka. Server mewajibkan izin
 * `write` atas model dokumen (pengetatan akses, 17 Desember 2026); tombolnya disembunyikan agar tidak berujung 403.
 * Tanpa data izin atau model pada props (mis. konteks lain), tombol tetap tampil dan server yang menolak.
 * @param {boolean} [isCreate] mode buat: pelepasan hanya pada buffer lokal, selalu boleh
 * @returns {boolean}
 */
export default function useCanDetach(isCreate = false) {
  const { model, permissions, ignorePermissionModels = [] } = usePage().props;
  if (isCreate || !model || !permissions) return true;

  return checkPermission(permissions, model, "write", 0, ignorePermissionModels)
    .allowed;
}
