import {
  getFromLocalStorage,
  isDeepEmpty,
  removeFromLocalStorage,
  saveToLocalStorage,
} from "@/lib/utils";
import { cloneDeep, isEqual, set } from "lodash";
import { useCallback, useEffect, useLayoutEffect, useRef } from "react";
import { useForm, usePage } from "@inertiajs/react";

import { create } from "zustand";
import useBackGuard from "./useBackGuard";
import useDidMountEffect from "./useDidMountEffect";
import { useIsDirtyForm } from "./useIsDirtyForm";

const DRAFT_AUTOSAVE_DEBOUNCE_MS = 600;

const isPlainObject = (value) =>
  value !== null && typeof value === "object" && !Array.isArray(value);

/**
 * Draf di localStorage bisa rusak atau dari versi lama; yang tak terbaca dibuang agar halaman tetap tampil (V-34).
 * @param key
 */
const readDraft = (key) => {
  try {
    const draft = getFromLocalStorage(key);
    if (!draft || isPlainObject(draft)) return draft;
  } catch (error) {
    console.error("Discarding unreadable draft", key, error);
  }
  removeFromLocalStorage(key);
  return null;
};

/**
 * Draf ditimpakan di atas data awal; field yang seharusnya array tidak boleh berubah bentuk (V-34).
 * @param initialData
 * @param draft
 */
const mergeDraft = (initialData, draft) => {
  const merged = { ...initialData, ...draft };
  Object.entries(initialData ?? {}).forEach(([field, initial]) => {
    if (Array.isArray(initial)) {
      merged[field] = Array.isArray(merged[field])
        ? merged[field].filter((row) => row !== null)
        : initial;
    }
  });
  return merged;
};

export const useAlertDraftForm = create((set) => ({
  showAlert: false,
  // Draf dibuat dari versi dokumen yang sudah diganti di server (W9C-9).
  stale: false,
  setStale: (value) => set({ stale: value }),
  setShowAlert: (value) => set({ showAlert: value }),
  cancel: () => {},
  setCancel: (value) => set({ cancel: value }),
  continue: () => {},
  setContinue: (value) => set({ continue: value }),
}));
/**
 *
 * @callback onContinueDraft
 * @returns {void}
 */

/**
 * @param {string} name kunci untuk menyimpan data pada cookie
 * @param {object} initialData
 * @typedef {object} OptionsProps
 * @property {number=} expiredDays jumlah hari berlaku cookie
 * @property {onContinueDraft} onContinueDraft callback ketika data berhasil disimpan
 * @param {OptionsProps} options
 * @returns {import("@inertiajs/react").InertiaFormProps<Record<string, unknown>>}
 */
export const useDraftForm = (
  name,
  initialData,
  {
    expiredDays = 7,
    onContinueDraft,
    isCreate = false,
    isDialog = false,
    ignoreDraft = false,
  } = {},
) => {
  const { setShowAlert, setCancel, setContinue, setStale } =
    useAlertDraftForm();
  const {
    setIsDirty,
    setProcessing,
    setRecentlySuccessful,
    keepDraftOnClean,
    setKeepDraftOnClean,
  } = useIsDirtyForm();
  const skipSaveRef = useRef(false);
  // Kunci selama request ubah data berjalan agar klik ganda tidak membuat dua dokumen (P-1). Diambil di `onStart` (sinkron),
  // jadi visit yang dibatalkan `onBefore` tidak meninggalkan kunci.
  const inFlightRef = useRef(false);
  const skipRemovalRef = useRef(false);
  const checkedDraftKeyRef = useRef(null);
  const autosaveTimeoutRef = useRef(null);
  const lastSavedFingerprintRef = useRef(null);
  const user = usePage().props.auth.user;
  let key = user ? `${name}_${user.id}` : null;
  if (key) {
    key = isCreate
      ? `${key}_create`
      : `${key}_update_${initialData?.id ?? initialData?.code ?? ""}`;
  }
  const {
    submit: submitForm,
    get: getForm,
    patch: patchForm,
    post: postForm,
    put: putForm,
    delete: deleteForm,
    setData: setFormData,
    reset: resetForm,
    ...inertiaForm
  } = useForm(initialData ?? {});
  // Inertia menghitung perubahan dari data yang sedang TAMPIL. Bila perubahan terbaru masih menunggu di dalam transition
  // (ketikan di FormTable), perubahan berikutnya membuangnya, dan efek yang menulis form bisa berputar terus (React #185).
  // Karena itu data terbaru dipegang di sini; versi lama buatan sendiri yang baru tampil tidak menggantikannya.
  const latestDataRef = useRef(inertiaForm.data);
  const ownVersionsRef = useRef(new WeakSet());
  useLayoutEffect(() => {
    if (!ownVersionsRef.current.has(inertiaForm.data)) {
      latestDataRef.current = inertiaForm.data;
    }
  }, [inertiaForm.data]);
  const setData = useCallback(
    (keyOrData, value) => {
      const latest = latestDataRef.current;
      let next = keyOrData;
      if (typeof keyOrData === "function") next = keyOrData(latest);
      if (typeof keyOrData === "string") {
        next = set(cloneDeep(latest), keyOrData, value);
      }
      if (next === latest) return;
      if (next !== null && typeof next === "object") {
        ownVersionsRef.current.add(next);
      }
      latestDataRef.current = next;
      setFormData(next);
    },
    [setFormData],
  );
  const reset = useCallback(
    (...fields) => {
      setFormData(latestDataRef.current);
      resetForm(...fields);
      // Hasil reset langsung menjadi acuan, tidak menunggu render berikutnya.
      setFormData((current) => {
        ownVersionsRef.current.add(current);
        latestDataRef.current = current;
        return current;
      });
    },
    [resetForm, setFormData],
  );
  const form = { ...inertiaForm, setData, reset };
  const dataRef = useRef(form.data);
  const initialDataRef = useRef(initialData);
  initialDataRef.current = initialData;
  const resetRef = useRef(form.reset);
  const sentDataRef = useRef(null);
  const typedInFlightRef = useRef(new Set());
  const setDataRef = useRef(form.setData);
  // Barisnya berubah di server lewat aksi di luar form (mis. unggah tanda tangan). Selama tidak ada ketikan, form ikut versi
  // baru supaya Simpan berikutnya tidak dianggap basi; bila ada ketikan, server yang menolak (409).
  const serverVersionRef = useRef(initialData?.updated_at);
  useEffect(() => {
    const version = initialDataRef.current?.updated_at;
    if (serverVersionRef.current === version) return;
    serverVersionRef.current = version;
    if (isDialog || !version || inertiaForm.isDirty) return;
    const next = { ...latestDataRef.current, ...initialDataRef.current };
    inertiaForm.setDefaults(next);
    setData(next);
  }, [initialData?.updated_at]);
  // pastikan alert draft tidak tersisa saat unmount
  useEffect(() => {
    return () => {
      setShowAlert(false);
    };
  }, [setShowAlert]);
  useEffect(() => {
    dataRef.current = form.data;
  }, [form.data]);
  useEffect(() => {
    resetRef.current = form.reset;
    setDataRef.current = form.setData;
  }, [form.reset, form.setData]);
  useEffect(() => {
    if (!key || isDialog) return;
    window.keyForm = key;
    return () => {
      if (window.keyForm === key) {
        delete window.keyForm;
      }
    };
  }, [key, isDialog]);
  const keepDraftFlag = key ? keepDraftOnClean?.[key] : false;
  const clearAutosaveTimer = useCallback(() => {
    if (!autosaveTimeoutRef.current) {
      return;
    }
    clearTimeout(autosaveTimeoutRef.current);
    autosaveTimeoutRef.current = null;
  }, []);
  const flushDraftSave = useCallback(() => {
    if (!key || !form.isDirty || skipSaveRef.current) {
      return;
    }

    const payload = dataRef.current ?? {};
    const fingerprint = JSON.stringify(payload);
    if (lastSavedFingerprintRef.current === fingerprint) {
      return;
    }

    saveToLocalStorage(key, payload, expiredDays);
    lastSavedFingerprintRef.current = fingerprint;
  }, [expiredDays, form.isDirty, key]);
  const scheduleDraftSave = useCallback(() => {
    if (!key || !form.isDirty || skipSaveRef.current) {
      return;
    }

    clearAutosaveTimer();
    autosaveTimeoutRef.current = setTimeout(() => {
      autosaveTimeoutRef.current = null;
      flushDraftSave();
    }, DRAFT_AUTOSAVE_DEBOUNCE_MS);
  }, [clearAutosaveTimer, flushDraftSave, form.isDirty, key]);
  useEffect(() => {
    lastSavedFingerprintRef.current = null;
  }, [key]);

  useDidMountEffect(() => {
    setIsDirty(form.isDirty);
    if (form.isDirty) {
      skipSaveRef.current = false;
    }
    if (!form.isDirty && key) {
      if (keepDraftFlag) {
        setKeepDraftOnClean(key, false);
        skipRemovalRef.current = true;
        return;
      }
      if (skipRemovalRef.current) {
        skipRemovalRef.current = false;
        return;
      } else {
        clearAutosaveTimer();
        lastSavedFingerprintRef.current = null;
        removeFromLocalStorage(key);
      }
    }
  }, [
    clearAutosaveTimer,
    form.isDirty,
    keepDraftFlag,
    key,
    setIsDirty,
    setKeepDraftOnClean,
    skipRemovalRef,
  ]);
  useEffect(() => {
    if (!key || !form.isDirty) return;
    const handleBeforeUnload = (event) => {
      clearAutosaveTimer();
      flushDraftSave();
      event.preventDefault();
      event.returnValue = "";
    };
    window.addEventListener("beforeunload", handleBeforeUnload);
    return () => {
      window.removeEventListener("beforeunload", handleBeforeUnload);
    };
  }, [clearAutosaveTimer, flushDraftSave, form.isDirty, key]);
  useBackGuard({
    active: form.isDirty,
    draftKey: key,
    saveDraft: flushDraftSave,
  });
  useDidMountEffect(() => {
    setProcessing(form.processing);
  }, [form.processing]);
  useDidMountEffect(() => {
    setRecentlySuccessful(form.recentlySuccessful);
  }, [form.recentlySuccessful]);

  useEffect(() => {
    if (!form.recentlySuccessful) return;
    if (isCreate) {
      form.reset();
    } else {
      // Update: reset hanya field data form asli (mengikuti shape initialData
      // terkini, yang sudah fresh dari props Inertia terbaru), biarkan state
      // runtime (mis. buffer file/tag) tetap ada karena component tidak remount.
      // Isian yang diketik selagi simpan berjalan tidak ikut di-reset.
      const fields = Object.keys(initialData ?? {}).filter(
        (field) => !typedInFlightRef.current.has(field),
      );
      // `reset()` tanpa argumen me-reset semuanya, termasuk yang baru diketik.
      if (fields.length > 0) form.reset(...fields);
    }
  }, [form.recentlySuccessful]);
  useDidMountEffect(() => {
    scheduleDraftSave();
  }, [
    form.data,
    form.isDirty,
    keepDraftFlag,
    key,
    scheduleDraftSave,
    setKeepDraftOnClean,
    skipSaveRef,
  ]);
  useEffect(() => {
    return () => {
      clearAutosaveTimer();
    };
  }, [clearAutosaveTimer]);

  const loadDraft = useCallback(() => {
    if (!key) return;
    const dataCookie = readDraft(key);
    if (!dataCookie || isDeepEmpty(dataCookie)) return;
    setCancel(() => {
      setShowAlert(false);
      resetRef.current?.();
      removeFromLocalStorage(key);
    });
    const serverVersion = initialDataRef.current?.updated_at;
    const stale =
      !!serverVersion &&
      !!dataCookie.updated_at &&
      dataCookie.updated_at !== serverVersion;
    setStale?.(stale);
    setContinue(() => {
      const merged = mergeDraft(initialDataRef.current, dataCookie);
      // Pengguna sudah diperingatkan; simpan sesudahnya memakai versi server yang sekarang.
      if (stale) merged.updated_at = serverVersion;
      setDataRef.current?.(merged);
      removeFromLocalStorage(key);
      setShowAlert(false);
      onContinueDraft?.();
    });
    // sedikit delay agar tidak ditimpa effect lain pada tick yang sama
    setTimeout(() => setShowAlert(true), 0);
  }, [key, onContinueDraft, setCancel, setContinue, setShowAlert, setStale]);
  useEffect(() => {
    if (isDialog) return;
    if (ignoreDraft) return;
    if (!key) return;
    if (checkedDraftKeyRef.current === key) return;
    checkedDraftKeyRef.current = key;
    loadDraft();
  }, [ignoreDraft, isDialog, key, loadDraft]);

  const getOptions = useCallback(
    (options) => {
      let succeeded = false;
      return {
        ...(isDialog || isCreate
          ? {
              // Dialog/create: biar state & error tidak hilang saat submit
              preserveState: true,
              preserveScroll: true,
              preserveUrl: false,
            }
          : {
              // Halaman update: component tidak boleh remount, baik sukses maupun error,
              // supaya state non-form (mis. buffer file/tag) tidak ikut hilang.
              preserveState: true,
              preserveScroll: true,
            }),
        replace: true,
        ...options,
        onSuccess: (e) => {
          inFlightRef.current = false;
          setShowAlert(false); // pastikan alert unfinished ditutup saat sukses submit
          // Sesi habis: server mengalihkan ke halaman masuk, yang bagi Inertia tetap "sukses". Tidak ada yang tersimpan,
          // jadi draf dibiarkan.
          if (e?.component?.startsWith("Auth/")) return;
          succeeded = true;
          let typed = new Set();
          if (!isDialog) {
            // `form.setDefaults(object)` di Inertia v2.3.18 itu MERGE, bukan
            // replace: `Object.assign(cloneDeep(defaults), fieldOrFields)`.
            // Kalau langsung dikasih `e.props[name]` (data fresh dari server),
            // key yang cuma hidup di `data` dan memang tidak pernah dikirim
            // balik server (mis. `latestDiscountKey` yang ditulis
            // AdditionalDiscount.jsx, atau `target_warehouse`/
            // `source_warehouse` level header di form PO/SO yang cuma alat
            // bulk-set gudang tiap baris item) tidak akan pernah ikut masuk
            // ke `defaults`. Efek `form.reset(...Object.keys(initialData))`
            // di bawah juga tidak menolong karena `reset(...fields)` di
            // Inertia mulai dari `{ ...data }` lalu cuma menimpa key yang
            // ADA di `defaults` — key FE-only itu selamat di `data` tapi
            // tetap tidak pernah ada di `defaults`. Hasilnya `isDirty`
            // (deep compare data vs defaults) permanen `true` walau submit
            // sukses, sehingga badge "Not Saved" nyangkut selamanya dan
            // tombol Submit tidak pernah muncul (FormPage.jsx mensyaratkan
            // `!isDirty` untuk menampilkannya).
            // Fix: pakai snapshot data form saat submit (`dataRef.current`,
            // sudah termasuk key FE-only) sebagai basis, lalu timpa dengan
            // field fresh dari server supaya field milik server (code,
            // amount, status, updated_at, dst) tetap yang menang. Kalau
            // server tidak mengirim apa-apa untuk key ini, tetap panggil
            // `setDefaults(undefined)` (bukan skip) supaya lewat jalur
            // `setDataAsDefaults` bawaan Inertia (defaults = data saat ini),
            // karena Inertia melacak flag `setDefaultsCalledInOnSuccess` dan
            // skip total akan mengubah perilaku itu.
            const fresh = e.props[name];
            const latest = latestDataRef.current ?? {};
            // Diketik selagi simpan berjalan: berbeda dari yang dikirim DAN dari balasan server.
            const sent = sentDataRef.current;
            typed = new Set(
              sent && !isCreate
                ? Object.keys(latest).filter(
                    (field) =>
                      !isEqual(latest[field], sent[field]) &&
                      !(fresh && isEqual(latest[field], fresh[field])),
                  )
                : [],
            );
            typedInFlightRef.current = typed;
            // Acuan isian yang diketik tetap versi tersimpan, supaya form masih dianggap berubah.
            const unsaved = Object.fromEntries(
              [...typed].map((field) => [field, sent[field]]),
            );
            form.setDefaults(
              fresh || typed.size
                ? { ...latest, ...unsaved, ...fresh }
                : undefined,
            );
            // Versi baris disamakan di sini, bukan menunggu render atau `recentlySuccessful`: Simpan berikutnya tidak
            // boleh ditolak sebagai data basi.
            const version =
              fresh?.updated_at ?? initialDataRef.current?.updated_at;
            if (!isCreate && version) {
              serverVersionRef.current = version;
              // Langsung, tanpa menunggu updater di bawah dijalankan: draf yang disimpan sesudah ini memakai versi baru.
              latestDataRef.current = { ...latest, updated_at: version };
              setFormData((current) => {
                const next = { ...current, updated_at: version };
                ownVersionsRef.current.add(next);
                latestDataRef.current = next;
                return next;
              });
              inertiaForm.setDefaults("updated_at", version);
            }
          }
          setIsDirty(typed.size > 0);
          // jangan tulis ulang draft sesaat setelah sukses, kecuali masih ada ketikan yang belum tersimpan
          skipSaveRef.current = typed.size === 0;
          clearAutosaveTimer();
          lastSavedFingerprintRef.current = null;
          if (key && typed.size > 0) {
            saveToLocalStorage(key, latestDataRef.current, expiredDays);
          } else if (key) {
            removeFromLocalStorage(key);
          }
          if (options?.onSuccess) options.onSuccess(e);
        },
        onBefore: (e) => {
          succeeded = false;
          sentDataRef.current = cloneDeep(latestDataRef.current);
          typedInFlightRef.current = new Set();
          setShowAlert(false);
          skipSaveRef.current = true; // hentikan autosave selama submit
          clearAutosaveTimer();
          lastSavedFingerprintRef.current = null;
          // Draf baru dihapus sesudah sukses: 419, 409, 500, atau jaringan putus tidak memanggil onSuccess maupun onError.
          if (key && form.isDirty) {
            saveToLocalStorage(key, latestDataRef.current ?? {}, expiredDays);
          }
          if (options?.onBefore) options.onBefore(e);
        },
        onError: (errors) => {
          inFlightRef.current = false;
          // jangan biarkan alert unfinished menggantung pada error
          setShowAlert(false);
          skipSaveRef.current = false; // aktifkan kembali autosave jika gagal
          if (!options?.isSubmit && key) {
            flushDraftSave();
          }
          if (options?.onError) options.onError(errors);
        },
        onStart: (visit) => {
          inFlightRef.current = true;
          options?.onStart?.(visit);
        },
        onFinish: (visit) => {
          inFlightRef.current = false;
          if (!succeeded) skipSaveRef.current = false; // autosave hidup lagi
          options?.onFinish?.(visit);
        },
      };
    },
    [
      clearAutosaveTimer,
      expiredDays,
      flushDraftSave,
      form,
      isCreate,
      isDialog,
      key,
      name,
      setIsDirty,
    ],
  );

  return {
    ...form,
    key,
    submit(method, url, options) {
      if (inFlightRef.current) return;
      skipSaveRef.current = true;
      setShowAlert(false);
      setFormData(latestDataRef.current);
      submitForm(method, url, getOptions(options));
    },
    get(url, options) {
      skipSaveRef.current = true;
      setShowAlert(false);
      getForm(url, getOptions(options));
    },
    patch(url, options) {
      if (inFlightRef.current) return;
      skipSaveRef.current = true;
      setShowAlert(false);
      setFormData(latestDataRef.current);
      patchForm(url, getOptions(options));
    },
    post(url, options) {
      if (inFlightRef.current) return;
      skipSaveRef.current = true;
      setShowAlert(false);
      setFormData(latestDataRef.current);
      postForm(url, getOptions(options));
    },
    put(url, options) {
      if (inFlightRef.current) return;
      skipSaveRef.current = true;
      setShowAlert(false);
      setFormData(latestDataRef.current);
      putForm(url, getOptions(options));
    },
    delete(url, options) {
      skipSaveRef.current = true;
      setShowAlert(false);
      deleteForm(
        url,
        getOptions({
          ...options,
          onSuccess: (e) => {
            if (key) removeFromLocalStorage(key);
            options?.onSuccess?.(e);
          },
        }),
      );
    },
    loadDraft,
  };

  // return {
  //   data: form.data,
  //   isDirty: boolean,
  //   errors: Partial<Record<keyof TForm, string>>,
  //   hasErrors: boolean,
  //   processing: boolean,
  //   progress: Progress | null,
  //   wasSuccessful: boolean,
  //   recentlySuccessful: boolean,
  //   setData: setDataByObject<TForm> & setDataByMethod<TForm> & setDataByKeyValuePair<TForm>,
  //   transform: (callback: (data: TForm) => object) => void,
  //   setDefaults(): void,
  //   setDefaults(field: keyof TForm, value: FormDataConvertible): void,
  //   setDefaults(fields: Partial<TForm>): void,
  //   reset: (...fields: (keyof TForm)[]) => void,
  //   clearErrors: (...fields: (keyof TForm)[]) => void,
  //   setError(field: keyof TForm, value: string): void,
  //   setError(errors: Record<keyof TForm, string>): void,
  //   submit: (method: Method, url: string, options?: FormOptions) => void,
  //   get: (url: string, options?: FormOptions) => void,
  //   patch: (url: string, options?: FormOptions) => void,
  //   post: (url: string, options?: FormOptions) => void,
  //   put: (url: string, options?: FormOptions) => void,
  //   delete: (url: string, options?: FormOptions) => void,
  // cancel: () => void,
  // };
};
