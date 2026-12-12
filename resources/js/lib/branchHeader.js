import { http, router } from "@inertiajs/react";

import { gooeyToast as toast } from "@/lib/gooeyToast";

/** Header yang dibaca server (`BranchAccess::BRANCH_HEADER`). */
export const BRANCH_HEADER = "X-Branch-Id";

const SAFE_METHODS = ["get", "head", "options"];

let activeBranchId = null;
let lastNotice = null;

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

const showNotice = (notice) => {
  if (typeof notice !== "string" || notice === "") {
    lastNotice = null;
    return;
  }
  // Reload parsial mempertahankan prop lama: tampilkan hanya bila pesannya baru.
  if (notice === lastNotice) {
    return;
  }
  lastNotice = notice;
  toast.info(notice, { duration: 8000 });
};

/**
 * Dipasang sekali di entry point (app.jsx).
 * @param {{ activeBranchId?: string|null, branchFollowNotice?: string|null }} initialProps
 * @returns {() => void} teardown
 */
export const setupBranchHeader = (initialProps = {}) => {
  setActiveBranchId(initialProps.activeBranchId);
  showNotice(initialProps.branchFollowNotice);

  const offNavigate = router.on("navigate", (event) => {
    const props = event?.detail?.page?.props ?? {};
    setActiveBranchId(props.activeBranchId);
    showNotice(props.branchFollowNotice);
  });
  const offRequest = http.onRequest((config) => ({
    ...config,
    headers: withBranchHeader(config.method, config.headers),
  }));

  return () => {
    offNavigate?.();
    offRequest?.();
  };
};
