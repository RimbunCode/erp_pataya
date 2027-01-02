/**
 * Menjalankan `callback` (simpan lewat Ctrl/Cmd+S) sesudah ketikan di Select atau LinkModel diselesaikan. Keduanya baru
 * menetapkan nilai saat daftar ditutup; tanpa ini yang terkirim nilai lama. Isian lain langsung diteruskan.
 * @param {() => void} callback
 */
export default function commitPendingEdit(callback) {
  const input = document.activeElement;
  if (!input?.hasAttribute("data-pending-edit")) {
    callback();
    return;
  }
  input.blur();
  // FormTable mengirim nilai sel ke induk lewat requestAnimationFrame.
  requestAnimationFrame(() =>
    setTimeout(() => {
      callback();
      if (document.activeElement === document.body) input.focus();
    }),
  );
}
