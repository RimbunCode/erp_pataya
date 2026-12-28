# Akses berkas

Keputusan pemilik produk 28 Desember 2026 (disetujui pemilik produk): lampiran dokumen hanya boleh dibuka pengguna yang boleh melihat dokumennya. Alasan: akses lampiran disamakan dengan akses dokumennya. Berlaku untuk pratinjau, unduhan, daftar pustaka, route `files/{file}/*`, lookup generik, melampirkan ulang lewat `filesId`, dan gambar yang disisipkan ke PDF. Sumber aturan: `App\Services\Core\FileAccess`.

## Kriteria penerimaan

1. Berkas publik dan logo perusahaan boleh dibuka siapa saja.
2. Berkas tanda tangan mengikuti aturan route tanda tangan, dan tidak bisa dilampirkan lewat `filesId`.
3. Lampiran dokumen: boleh dibuka bila pengguna punya izin `read` atas salah satu dokumennya (termasuk "hanya milik sendiri") dan dokumennya ada di cabang aktif (pengguna cabang utama tidak dibatasi; data tanpa cabang mengikuti aturan daftar modelnya). Menjadi pengunggah tidak cukup.
   - Ticket Helpdesk dan ToDo mengikuti rinciannya (tanpa izin peran); ToDo dengan dokumen rujukan mengikuti cabang dokumen itu.
   - Lampiran aktivitas servis aset mengikuti dokumen servisnya.
4. PDF hasil generate dinilai hanya lewat dokumen tempat PDF itu dibuat, termasuk pembatasan kolomnya.
5. Avatar serta gambar item dan varian (hanya berkas gambar yang menjadi gambar Item/ItemVariant) boleh dilihat semua pengguna masuk; lampiran lain pada item tetap mengikuti butir 3.
6. Berkas tanpa lampiran dan tanpa rujukan (draft) hanya untuk pengunggahnya. Berkas lama tanpa pengunggah tercatat tidak bisa dibuka.
7. Semua penolakan dijawab 404, tanpa halaman konfirmasi pindah cabang (alamat berkas dimuat sebagai gambar).
8. Unggahan mencatat `created_by_id`.
9. `filesId` diperiksa sekali per berkas per request.
10. Lookup `Fileable` ditolak (422).
11. Lookup generik hanya mengeluarkan folder, berkas publik, dan unggahan sendiri.
12. Berkas tidak muncul di pencarian command dan daftar "terakhir dibuka".
13. Gambar unggahan yang disisipkan lewat editor dilampirkan ke dokumennya saat disimpan, sehingga pembaca dokumen itu bisa melihatnya: komentar ke dokumen yang dikomentari; isi dan tanggapan tiket ke Ticket; bagian Quotation ke Quotation; widget ke Dashboard; ToDo, template email, template bagian Quotation, template cetak, chart, dan number card ke rekamannya sendiri.
    - Hanya alamat yang baru ditambahkan pada penyimpanan itu, berupa gambar, bukan tanda tangan, dan boleh dibuka penyimpannya. Selain itu simpan tetap jalan tanpa lampiran.
    - Lampiran di dokumen lain tidak dipindahkan; ditambah baris lampiran pada dokumen ini.
    - Menghapus gambar dari teks tidak melepas lampirannya. Isi lama tidak diisi ulang (backfill).
    - Revisi dokumen (`amend`) hanya membawa gambar yang sudah terlampir di dokumen asal.
14. Pembaca tanpa izin `read` atas rekamannya: template cetak (termasuk kop) untuk yang boleh mencetak model template yang memakainya; gambar dashboard untuk yang melihat Desk-nya; keterangan chart/number card untuk yang melihat Desk yang memuatnya dan boleh memakai sumbernya.
15. Tautan dokumen bertanda tangan yang sah membuka lampiran dokumen itu lewat pratinjau berkas, di sesi itu, sampai tautannya kedaluwarsa. Hanya menggantikan syarat izin peran dan hanya-pembuat; cabang dan pembatasan kolom PDF tetap berlaku. Tidak berlaku untuk `filesId`, gambar editor, atau PDF.
16. Log berkas mengikuti aturan membuka berkasnya, untuk semua pengguna termasuk cabang utama: daftar dan rincian log, widget, dan lookup generik (termasuk relasi `logs`). Log folder tetap tampil; log berkas terhapus dinilai dengan aturan yang sama. Di pencarian command dan "terakhir dibuka", log berkas tidak muncul sama sekali.
