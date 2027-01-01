import { useEffect, useRef } from "react";

import { removeFromLocalStorage } from "@/lib/utils";
import { useIsDirtyForm } from "./useIsDirtyForm";

/**
 * Tombol Back/Forward tidak melewati `Link`, jadi dijaga di sini dengan dialog "Tinggalkan Halaman" yang sama.
 * Arah perpindahan dibaca dari Navigation API; tanpa API itu tidak ada penjaga (`beforeunload` tetap berlaku).
 * @param {object} options
 * @param {boolean} options.active ada perubahan yang belum disimpan
 * @param {string} [options.draftKey]
 * @param {() => void} options.saveDraft
 */
export default function useBackGuard({ active, draftKey, saveDraft }) {
  const latest = useRef();
  latest.current = { draftKey, saveDraft };

  useEffect(() => {
    const navigation = window.navigation;
    if (!active || !navigation?.currentEntry) return;

    let here = navigation.currentEntry.index;
    let restoring = false;
    let leaving = false;

    const onEntryChange = (e) => {
      if (e.navigationType !== "traverse") here = navigation.currentEntry.index;
    };
    const onPopState = (e) => {
      if (leaving) return;
      if (restoring) {
        restoring = false;
        e.stopImmediatePropagation();
        return;
      }
      const delta = navigation.currentEntry.index - here;
      if (!delta) return;
      e.stopImmediatePropagation();
      restoring = true;
      window.history.go(-delta);

      const store = useIsDirtyForm.getState();
      const close = () => store.setShowAlert(false);
      const go = () => {
        close();
        store.setIsDirty(false);
        leaving = true;
        window.history.go(delta);
      };
      store.setCancel(close);
      store.setLeave(() => {
        const { draftKey } = latest.current;
        if (draftKey) {
          store.setKeepDraftOnClean(draftKey, false);
          removeFromLocalStorage(draftKey);
        }
        go();
      });
      store.setSaveAsDraft(() => {
        const { draftKey, saveDraft } = latest.current;
        saveDraft();
        if (draftKey) store.setKeepDraftOnClean(draftKey, true);
        go();
      });
      store.setShowAlert(true);
    };

    // Fase capture: harus jalan sebelum listener `popstate` milik Inertia.
    window.addEventListener("popstate", onPopState, true);
    navigation.addEventListener("currententrychange", onEntryChange);
    return () => {
      window.removeEventListener("popstate", onPopState, true);
      navigation.removeEventListener("currententrychange", onEntryChange);
    };
  }, [active]);
}
