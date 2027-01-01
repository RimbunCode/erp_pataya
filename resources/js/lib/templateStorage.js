// Pengganti RemoteStorage bawaan GrapesJS 0.22 (plugin `storageManager.type: "remote"`). Bawaannya menolak lewat
// `Promise.reject` yang terlepas dari `Promise`, sehingga pesan server hilang dan diganti TypeError.
async function request(url, init) {
  const response = await fetch(url, { credentials: "include", ...init });
  const text = await response.text();
  if (!response.ok) return Promise.reject(text);
  return text ? JSON.parse(text) : text;
}

export const templateStorage = {
  load: ({ urlLoad, headers }) => request(urlLoad, { headers }),
  store: (data, { urlStore, headers }) =>
    request(urlStore, {
      method: "POST",
      headers,
      body: JSON.stringify(data),
    }),
};

export default function gjsTemplateStorage(editor) {
  editor.Storage.add("remote", templateStorage);
  // GrapesJS tidak melepas penanda ini sesudah gagal, sehingga semua simpan berikutnya diabaikan diam-diam.
  editor.on("storage:error:store", () => {
    editor.getModel()._isStoring = false;
  });
}

// `editor.store()` tidak mengirim apa pun (undefined) selagi simpan otomatis berjalan: tunggu, lalu kirim isi terbaru.
export async function storeTemplate(editor, waitMs = 200) {
  while ((await editor.store()) === undefined) {
    await new Promise((resolve) => setTimeout(resolve, waitMs));
  }
}
