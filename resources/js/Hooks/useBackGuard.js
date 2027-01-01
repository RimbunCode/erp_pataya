import { useEffect, useRef } from "react";

import { removeFromLocalStorage } from "@/lib/utils";
import { useIsDirtyForm } from "./useIsDirtyForm";

// Form dan dashboard yang punya perubahan belum disimpan.
const guards = new Set();

/**
 * Pasang satu kali di `app.jsx` SEBELUM `createInertiaApp`. Listener `popstate` di `window` dijalankan browser menurut urutan
 * pendaftaran (opsi capture tidak mendahulukan), jadi bila didaftarkan sesudah Inertia, halaman sudah telanjur dipasang ulang
 * dan isi form hilang.
 * @returns {() => void} melepas listener
 */
export function setupBackGuard() {
  const navigation = typeof window === "undefined" ? null : window.navigation;
  if (!navigation?.currentEntry) return () => {};

  let here = navigation.currentEntry.index;
  let restoring = false;
  let leaving = false;
  const dirty = () => Array.from(guards, (guard) => guard.current);

  const onEntryChange = (e) => {
    if (e.navigationType !== "traverse") here = navigation.currentEntry.index;
  };
  const onPopState = (e) => {
    if (restoring) {
      restoring = false;
      e.stopImmediatePropagation();
      return;
    }
    const delta = navigation.currentEntry.index - here;
    if (leaving || !guards.size) {
      leaving = false;
      here = navigation.currentEntry.index;
      return;
    }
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

  window.addEventListener("popstate", onPopState);
  navigation.addEventListener("currententrychange", onEntryChange);
  return () => {
    window.removeEventListener("popstate", onPopState);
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
    if (!active) return;
    guards.add(latest);
    return () => guards.delete(latest);
  }, [active]);
}
