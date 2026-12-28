# Akses berkas

Keputusan pemilik produk 28 Desember 2026 (disetujui pemilik produk): lampiran dokumen hanya boleh dibuka pengguna yang boleh melihat dokumennya. Alasan: akses lampiran disamakan dengan akses dokumennya. Berlaku untuk pratinjau, unduhan, daftar pustaka, route `files/{file}/*`, lookup generik, melampirkan ulang lewat `filesId`, dan gambar yang disisipkan ke PDF. Sumber aturan: `App\Services\Core\FileAccess`.

## Kriteria penerimaan

1. Berkas publik dan logo perusahaan boleh dibuka siapa saja.
2. Berkas tanda tangan mengikuti aturan route tanda tangan, dan tidak bisa dilampirkan lewat `filesId`.
3. Lampiran dokumen: boleh dibuka bila pengguna punya izin `read` atas salah satu dokumennya (termasuk "hanya milik sendiri") dan dokumennya ada di cabang aktif (pengguna cabang utama tidak dibatasi; data tanpa cabang mengikuti aturan daftar modelnya). Menjadi pengunggah tidak cukup.
   - Ticket Helpdesk dan ToDo mengikuti rinciannya (tanpa izin peran); ToDo dengan dokumen rujukan mengikuti cabang dokumen itu.
   - Lampiran aktivitas servis aset mengikuti dokumen servisnya.
4. PDF hasil generate dinilai hanya lewat dokumen tempat PDF itu dibuat, termasuk pembatasan kolomnya.
5. Avatar boleh dilihat semua pengguna masuk. Gambar item dan varian: izin `read` atau `select` Item.
6. Berkas tanpa lampiran dan tanpa rujukan (draft) hanya untuk pengunggahnya. Berkas lama tanpa pengunggah tercatat tidak bisa dibuka.
7. Semua penolakan dijawab 404, tanpa halaman konfirmasi pindah cabang (alamat berkas dimuat sebagai gambar).
8. Unggahan mencatat `created_by_id`.
9. `filesId` diperiksa sekali per berkas per request.
10. Lookup `Fileable` ditolak (422).
11. Lookup generik hanya mengeluarkan folder, berkas publik, dan unggahan sendiri.
12. Berkas tidak muncul di pencarian command dan daftar "terakhir dibuka".
