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
  // Perubahan selagi simpan berjalan dihitung GrapesJS tetapi tidak dikirim: kirim lagi sesudah penandanya dilepas.
  editor.on("storage:after:store", () => {
    setTimeout(() => {
      // Kegagalannya ditampilkan lewat `storage:error:store`.
      if (editor.getDirtyCount() > 0) editor.store().catch(() => {});
    }, 50);
  });
}

// `editor.store()` tidak mengirim apa pun (undefined) selagi simpan otomatis berjalan: tunggu, lalu kirim isi terbaru.
// Batasnya mencegah tombol simpan berputar selamanya bila simpan otomatis itu tidak pernah selesai.
export async function storeTemplate(editor, waitMs = 200, maxAttempts = 150) {
  for (let attempt = 0; attempt < maxAttempts; attempt++) {
    if ((await editor.store()) !== undefined) return;
    await new Promise((resolve) => setTimeout(resolve, waitMs));
  }
  const error = new Error("Previous template save never finished");
  // Jalur galat yang sama dengan simpan gagal: pesannya tampil dan penandanya dilepas, jadi simpan berikutnya terkirim.
  editor.trigger("storage:error:store", error);
  throw error;
}
