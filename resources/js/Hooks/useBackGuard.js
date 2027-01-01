import { useEffect, useRef } from "react";

import { removeFromLocalStorage } from "@/lib/utils";
import { useIsDirtyForm } from "./useIsDirtyForm";

// Satu listener untuk semua pemakai, supaya dua form kotor tidak meminta konfirmasi dua kali.
const guards = new Set();
let detach = null;

function attach(navigation) {
  let here = navigation.currentEntry.index;
  let restoring = false;
  let leaving = false;
  const dirty = () => Array.from(guards, (guard) => guard.current);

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
      dirty().forEach(({ draftKey }) => {
        if (!draftKey) return;
        store.setKeepDraftOnClean(draftKey, false);
        removeFromLocalStorage(draftKey);
      });
      go();
    });
    // Tanpa draf (dashboard) tombol "Simpan sebagai draf" tidak ditampilkan.
    store.setSaveAsDraft(
      dirty().some((guard) => guard.saveDraft)
        ? () => {
            dirty().forEach(({ draftKey, saveDraft }) => {
              saveDraft?.();
              if (draftKey) store.setKeepDraftOnClean(draftKey, true);
            });
            go();
          }
        : null,
    );
    store.setShowAlert(true);
  };

  // Fase capture: harus jalan sebelum listener `popstate` milik Inertia.
  window.addEventListener("popstate", onPopState, true);
  navigation.addEventListener("currententrychange", onEntryChange);
  return () => {
    window.removeEventListener("popstate", onPopState, true);
    navigation.removeEventListener("currententrychange", onEntryChange);
  };
}

/**
 * Tombol Back/Forward tidak melewati `Link`, jadi dijaga di sini dengan dialog "Tinggalkan Halaman" yang sama.
 * Arah perpindahan dibaca dari Navigation API; tanpa API itu tidak ada penjaga (`beforeunload` tetap berlaku).
 * @param {object} options
 * @param {boolean} options.active ada perubahan yang belum disimpan
 * @param {string} [options.draftKey]
 * @param {() => void} [options.saveDraft] tanpa ini tidak ada pilihan "Simpan sebagai draf"
 */
export default function useBackGuard({ active, draftKey, saveDraft }) {
  const latest = useRef();
  latest.current = { draftKey, saveDraft };

  useEffect(() => {
    const navigation = window.navigation;
    if (!active || !navigation?.currentEntry) return;

    guards.add(latest);
    detach ??= attach(navigation);
    return () => {
      guards.delete(latest);
      if (guards.size) return;
      detach();
      detach = null;
    };
  }, [active]);
}
