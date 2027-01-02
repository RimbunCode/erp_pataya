import { flushSync } from "react-dom";

/** Meminta FormTable mengirim ketikan sel yang tertunda ke induknya sekarang juga. */
export const FLUSH_PENDING_EDIT = "flush-pending-edit";

const nextFrame = (callback) =>
  requestAnimationFrame(() => setTimeout(callback));

/**
 * Menjalankan `callback` (simpan lewat Ctrl/Cmd+S) sesudah ketikan di Select atau LinkModel diselesaikan. Keduanya baru
 * menetapkan nilai saat daftar ditutup; tanpa ini yang terkirim nilai lama. Isian lain langsung diteruskan, sesudah kiriman
 * sel FormTable yang tertunda sampai ke form.
 * @param {() => void} callback
 */
export default function commitPendingEdit(callback) {
  const flushTables = () =>
    flushSync(() => window.dispatchEvent(new Event(FLUSH_PENDING_EDIT)));
  const input = document.activeElement;
  if (!input?.hasAttribute("data-pending-edit")) {
    flushTables();
    callback();
    return;
  }
  input.blur();
  nextFrame(() => {
    // Nilai sel sampai ke FormTable pada efek sesudah blur, lalu diteruskan ke form di dalam transition yang bisa selesai
    // belakangan; di sini dipaksa selesai. Frame berikutnya untuk `isDirty` yang dihitung form lewat efek.
    flushTables();
    nextFrame(() => {
      callback();
      if (document.activeElement === document.body) input.focus();
    });
  });
}
