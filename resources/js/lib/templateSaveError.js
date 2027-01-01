/**
 * Pesan penolakan isi templat dari server. GrapesJS meneruskan badan respons gagal sebagai teks.
 * @param {unknown} error
 * @returns {string|null} null bila bukan penolakan isi (mis. masalah jaringan)
 */
export function templateRejectionMessage(error) {
  try {
    return JSON.parse(error)?.errors?.html?.[0] ?? null;
  } catch {
    return null;
  }
}
