import { staleTabMessage } from "@/lib/branchHeader";
import { useEffect, useState } from "react";

import AppLayout from "@/Layouts/AppLayout";
import useBackGuard from "@/Hooks/useBackGuard";
import { useIsDirtyForm } from "@/Hooks/useIsDirtyForm";
import { Button } from "@/Components/ui/button";
import DashboardCanvas from "@/Components/DashboardCanvas";
import { Head, router } from "@inertiajs/react";
import { PencilIcon } from "lucide-react";
import axios from "axios";
import { gooeyToast } from "@/lib/gooeyToast";
import { defaultLabel } from "@/lib/defaultLabel";
import { useLaravelReactI18n } from "laravel-react-i18n";

// desk-dashboard-builder: halaman "dashboard" (route existing, dulu union
// SEMUA Dashboard milik user via user_dashboards) sekarang MERUPAKAN Desk
// Home — 1 Desk aktif = 1 Dashboard (Desk::resolveDashboard()), diganti
// TOTAL (mekanisme lama, multi-dashboard-per-user, dihapus). State
// top-level NESTED (block.children) — flatten hanya sesaat sebelum
// dikirim ke endpoint update (design.md: "Bentuk state FE vs payload BE").
// Bug ditemukan (verifikasi manual, 2 lapis):
// 1) Sebelum number-card-chart-redesign, baris ini baca `row.widget`
//    (Widget lama, satu field utk chart+card) — field itu sudah tidak ada
//    di response backend (diganti `numberCard`/`chart` terpisah).
// 2) Setelah fix #1, `chart` tetap kosong utk block "card": Eloquent
//    men-serialize NAMA RELASI `numberCard()` (camelCase) jadi
//    `number_card` (snake_case) di JSON — beda dari `chart()` (satu kata,
//    tak berubah case-nya). Baca `row.number_card` (bukan `row.numberCard`)
//    di sisi LOAD ini; sisi SAVE (flattenBlocks, payload ke
//    DeskController::updateDashboardWidgets) tetap `numberCard` camelCase
//    apa adanya — itu murni state client, tidak lewat Eloquent serialize.
function toStateBlock(row) {
  return {
    ref: row.id,
    id: row.id,
    type: row.type,
    numberCard: row.number_card,
    chart: row.chart,
    config: row.config,
    width: row.width,
    is_visible: row.is_visible,
    children: (row.children ?? []).map(toStateBlock),
  };
}

// Flatten rekursif: tiap block.children[i] jadi baris root-level dengan
// parent_ref menunjuk ref induknya langsung — payload backend flat, bukan
// nested (design.md, 3-pass create di updateDashboardWidgets).
function flattenBlocks(blocks, parentRef = null) {
  return blocks.flatMap((block) => {
    // isNew: penanda client-only (Dialog auto-open utk block baru) —
    // TIDAK relevan/tidak boleh terkirim ke backend.
    const { children, isNew: _isNew, ...rest } = block;

    return [
      { ...rest, parent_ref: parentRef },
      ...flattenBlocks(children ?? [], block.ref ?? block.id),
    ];
  });
}

// canEditPermission (dari backend, DeskController::canEditDashboard) adalah
// HAK AKSES — apakah user BOLEH mengedit sama sekali. isEditing adalah MODE
// UI aktif SAAT INI — kanvas selalu terbuka read-only dulu (feedback user:
// jangan langsung masuk mode edit begitu buka halaman), tombol "Edit"
// eksplisit yang membuka draft lokal, "Simpan"/"Batal" yang commit/revert.
export default function Dashboard({ dashboard, canEdit: canEditPermission }) {
  const { t } = useLaravelReactI18n();
  const initialWidgets = () => (dashboard?.widgets ?? []).map(toStateBlock);
  const [widgets, setWidgets] = useState(initialWidgets);
  const [isEditing, setIsEditing] = useState(false);
  const [isSaving, setIsSaving] = useState(false);
  const [draftBeforeEdit, setDraftBeforeEdit] = useState(null);

  useEffect(() => {
    if (isEditing) return; // jangan timpa draft yang sedang diedit
    setWidgets(initialWidgets());
  }, [dashboard]);

  // Susunan yang belum disimpan tidak boleh hilang tanpa konfirmasi (REP-5).
  const hasUnsaved = isEditing && widgets !== draftBeforeEdit;
  useBackGuard({ active: hasUnsaved });
  useEffect(() => {
    if (!hasUnsaved) return;
    const onBeforeUnload = (event) => {
      event.preventDefault();
      event.returnValue = "";
    };
    window.addEventListener("beforeunload", onBeforeUnload);
    let leaving = false;
    const off = router.on?.("before", (event) => {
      const { visit } = event.detail;
      // Muat ulang sebagian (sesudah simpan) dan prefetch tetap di halaman ini.
      if (leaving || visit.only?.length || visit.prefetch) return true;
      const store = useIsDirtyForm.getState();
      const close = () => store.setShowAlert(false);
      store.setCancel(close);
      store.setSaveAsDraft(null);
      store.setLeave(() => {
        close();
        leaving = true;
        // shortcut: callback kunjungan asal (onSuccess dkk.) tidak ikut diulang; tautan dan menu tidak memakainya.
        router.visit(visit.url, visit);
        leaving = false;
      });
      store.setShowAlert(true);
      return false;
    });
    return () => {
      window.removeEventListener("beforeunload", onBeforeUnload);
      off?.();
    };
  }, [hasUnsaved]);

  const startEditing = () => {
    setDraftBeforeEdit(widgets);
    setIsEditing(true);
  };

  const cancelEditing = () => {
    if (draftBeforeEdit) setWidgets(draftBeforeEdit);
    setDraftBeforeEdit(null);
    setIsEditing(false);
  };

  const saveEditing = () => {
    setIsSaving(true);
    axios
      .post(window.route("dashboard.widgets.update"), {
        widgets: flattenBlocks(widgets),
      })
      .then(() => {
        setDraftBeforeEdit(null);
        setIsEditing(false);
        gooeyToast.success(t("core.toast.dashboard_saved"));
        // Muat ulang props dasbor supaya widget baru memakai id dari server
        // (bukan id sementara) pada simpan berikutnya.
        // isSaving tetap true sampai props baru tiba, supaya Edit tidak terbuka
        // sebelum id dari server terpasang.
        router.reload({
          only: ["dashboard"],
          onFinish: () => setIsSaving(false),
        });
      })
      .catch((error) => {
        gooeyToast.error(
          error?.response?.status === 422
            ? error.response.data.message
            : staleTabMessage(error, t("core.toast.dashboard_save_failed")),
        );
        setIsSaving(false);
      });
  };

  return (
    <AppLayout
      actions={
        canEditPermission ? (
          isEditing ? (
            <div className="flex gap-2">
              <Button
                type="button"
                variant="outline"
                onClick={cancelEditing}
                disabled={isSaving}
              >
                {t("core.form.cancel")}
              </Button>
              <Button type="button" onClick={saveEditing} disabled={isSaving}>
                {isSaving ? t("core.form.saving") : t("core.form.save")}
              </Button>
            </div>
          ) : (
            <Button
              type="button"
              variant="outline"
              onClick={startEditing}
              disabled={isSaving}
            >
              <PencilIcon className="size-4" />
              Edit
            </Button>
          )
        ) : undefined
      }
    >
      <Head title={defaultLabel(t, dashboard?.title) ?? "Dashboard"} />
      <div className="p-4">
        <DashboardCanvas
          widgets={widgets}
          canEdit={isEditing}
          onChange={setWidgets}
          depth={0}
        />
      </div>
    </AppLayout>
  );
}
