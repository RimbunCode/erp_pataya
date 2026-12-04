import { useEffect, useState } from "react";

import axios from "axios";

const IDLE = { data: null, loading: false, failed: false };

/**
 * Permintaan baca yang diulang saat kuncinya berubah; jawaban basi diabaikan.
 * @param {string|null} key null = tidak meminta apa pun
 * @param {() => Promise<{data: unknown}>} request
 * @param {{delay?: number, keepPrevious?: boolean}} [options] `delay`: jeda
 *   sebelum meminta (ms), untuk isian yang diketik. `keepPrevious`: jawaban lama
 *   tetap tampil selama memuat.
 * @returns {{data: unknown, loading: boolean, failed: boolean}}
 */
function useRequest(key, request, { delay = 0, keepPrevious = false } = {}) {
  const [state, setState] = useState(IDLE);

  useEffect(() => {
    if (key === null) {
      setState(IDLE);
      return undefined;
    }
    let active = true;
    setState((previous) => ({
      data: keepPrevious ? previous.data : null,
      loading: true,
      failed: false,
    }));
    const timer = setTimeout(() => {
      request()
        .then(({ data }) => {
          if (active) setState({ data, loading: false, failed: false });
        })
        .catch(() => {
          if (active) setState({ data: null, loading: false, failed: true });
        });
    }, delay);

    return () => {
      active = false;
      clearTimeout(timer);
    };
    // `request` dibentuk dari nilai yang sama dengan `key`.
  }, [key, delay, keepPrevious]);

  return state;
}

// Tagihan terbuka; `params` null = tidak meminta.
export function useOpenDocuments(url, params) {
  const key = url ? JSON.stringify([url, params ?? {}]) : null;

  return useRequest(key, () => axios.get(url, { params: params ?? {} }));
}

// Kurs terpakai, estimasi selisih kurs, dan ringkasan yang dihitung server.
export function usePaymentPreview(payload, delay = 400) {
  const key = payload ? JSON.stringify(payload) : null;

  return useRequest(
    key,
    () => axios.post(window.route("paymentAllocations.preview"), payload),
    { delay, keepPrevious: true },
  );
}
