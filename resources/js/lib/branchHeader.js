import { http, router } from "@inertiajs/react";

/** Header yang dibaca server (`BranchAccess::BRANCH_HEADER`). */
export const BRANCH_HEADER = "X-Branch-Id";

const SAFE_METHODS = ["get", "head", "options"];

let activeBranchId = null;

/**
 * Menyimpan cabang yang tampil saat halaman dimuat. Dikirim kembali pada setiap
 * permintaan ubah data supaya server menolak tab basi (cabang aktif sudah
 * diganti di tab lain) dengan pesan jelas, bukan menyimpan ke cabang lain.
 * @param {string|null|undefined} id
 */
export const setActiveBranchId = (id) => {
  activeBranchId = typeof id === "string" && id !== "" ? id : null;
};

/**
 * @param {string|undefined} method
 * @param {Record<string, string>|undefined} headers
 * @returns {Record<string, string>} headers (baru) dengan X-Branch-Id bila perlu
 */
export const withBranchHeader = (method, headers) => {
  const verb = String(method ?? "get").toLowerCase();
  if (activeBranchId === null || SAFE_METHODS.includes(verb)) {
    return headers ?? {};
  }
  return { ...(headers ?? {}), [BRANCH_HEADER]: activeBranchId };
};

/**
 * Dipasang sekali di entry point (app.jsx).
 * @param {{ activeBranchId?: string|null }} initialProps
 * @returns {() => void} teardown
 */
export const setupBranchHeader = (initialProps = {}) => {
  setActiveBranchId(initialProps.activeBranchId);

  const follow = (event) => {
    setActiveBranchId(event?.detail?.page?.props?.activeBranchId);
  };
  // `navigate` tidak dipicu bila tujuan sama dengan URL sekarang (pindah cabang memakai `back()`); `success` selalu (GAPA-1).
  const offNavigate = router.on("navigate", follow);
  const offSuccess = router.on("success", follow);
  const offRequest = http.onRequest((config) => ({
    ...config,
    headers: withBranchHeader(config.method, config.headers),
  }));

  return () => {
    offNavigate?.();
    offSuccess?.();
    offRequest?.();
  };
};

/**
 * Pesan server untuk 409 (mis. tab basi) dari permintaan axios; selain itu `fallback`.
 * @param {any} error
 * @param {string} fallback
 * @returns {string}
 */
export const staleTabMessage = (error, fallback) =>
  (error?.response?.status === 409 && error.response.data?.message) || fallback;
