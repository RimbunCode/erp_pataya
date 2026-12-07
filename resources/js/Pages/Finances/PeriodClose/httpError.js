/**
 * Penangan per-visit `onHttpException` untuk aksi halaman Tutup Periode: 403 (izin dicabut) dan 429 (terlalu sering)
 * ditampilkan inline oleh pemanggil, dan mengembalikan `false` supaya Inertia tidak membuka modal bawaan maupun
 * menembakkan event global `httpException` (yang memunculkan toast galat) untuk galat yang sama. Status lain dibiarkan
 * ke penanganan bawaan (toast). Dipasang hanya pada visit aksi halaman ini, bukan pada tautan atau visit lain.
 * @param {(status: number|null) => void} setStatus
 * @returns {(response: {status?: number}) => false | undefined}
 */
export function inlineHttpErrorHandler(setStatus) {
  return (response) => {
    const status = response?.status;
    if (status === 403 || status === 429) {
      setStatus(status);

      return false;
    }

    return undefined;
  };
}

/**
 * Kunci terjemahan pesan inline untuk status 403 atau 429.
 * @param {number} status
 * @returns {string}
 */
export function httpErrorKey(status) {
  return status === 429
    ? "finances.periodClose.http.too_many"
    : "finances.periodClose.http.forbidden";
}
