/**
 * Label bawaan (menu, desk, widget, seri, template) tersimpan di database dalam satu bahasa, jadi diterjemahkan saat
 * ditampilkan. Label buatan atau ubahan pengguna tidak ada di `lang/{id,en}/core/default_label.php` dan tampil apa adanya.
 * Jangan dipakai pada isian form: yang disimpan tetap label aslinya.
 * @param {(key: string) => string} t
 * @param {string|null|undefined} label
 * @returns {string|null|undefined}
 */
export function defaultLabel(t, label) {
  if (!label) return label;
  const slug = String(label)
    .toLowerCase()
    .replace(/[^a-z0-9]+/g, "_")
    .replace(/^_|_$/g, "");
  const key = `core.default_label.${slug}`;
  const text = t(key);
  return text && !text.includes(key) ? text : label;
}

/**
 * Sama dengan `defaultLabel` untuk label berformat HTML (judul section): hanya teksnya yang diganti.
 * @param {(key: string) => string} t
 * @param {string|null|undefined} html
 * @returns {string|null|undefined}
 */
export function defaultLabelHtml(t, html) {
  const text = html?.replace(/<[^>]*>/g, "").trim();
  return text ? html.replace(text, () => defaultLabel(t, text)) : html;
}
