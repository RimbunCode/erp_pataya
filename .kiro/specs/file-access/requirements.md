# Akses berkas

Keputusan pemilik produk 28 Desember 2026 (disetujui pemilik produk): lampiran dokumen hanya boleh dibuka pengguna yang boleh melihat dokumennya. Alasan: akses lampiran disamakan dengan akses dokumennya. Berlaku untuk pratinjau, unduhan, daftar pustaka, route `files/{file}/*`, lookup generik, melampirkan ulang lewat `filesId`, dan gambar yang ditanam ke PDF atau surel (butir 17). Sumber aturan: `App\Services\Core\FileAccess`.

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
    - Menghapus gambar dari teks tidak melepas lampirannya.
    - Isian yang sudah tersimpan diisi ulang sekali lewat migrasi (idempoten; keputusan pemilik produk 29 Desember 2026, disetujui pemilik produk: gambar lama harus tetap tampil). Hanya gambar; bukan tanda tangan atau PDF hasil generate. Batasan (diterima pemilik produk 29 Desember 2026): berkas yang sudah terlampir di dokumen lain dilewati dan jumlahnya dicatat di log, supaya aksesnya tidak melebar otomatis; lampiran yang pernah dilepas tidak dipulihkan.
    - Disengaja (keputusan pemilik produk 29 Desember 2026, "biarkan", disetujui pemilik produk): isi ulang tidak diperketat lagi. Alasan: sebelumnya berkas tidak dibatasi per dokumen, jadi lampiran hasil isi ulang tidak memberi akses yang lebih luas dari keadaan lama; banyak berkas lama juga tidak punya pengunggah tercatat.
    - Catatan deploy: alamat absolut yang host-nya berbeda dari `APP_URL` saat migrasi dijalankan tidak ikut diisi ulang. Pastikan `APP_URL` benar sebelum migrasi; `EditorImages::backfill()` idempoten sehingga bisa dijalankan ulang.
    - Memakai template bagian tidak melampirkan gambar yang alamatnya ada di template tetapi tidak terlampir pada template mana pun yang memuatnya.
    - Revisi dokumen (`amend`) hanya membawa gambar yang sudah terlampir di dokumen asal.
14. Pembaca tanpa izin `read` atas rekamannya melihat GAMBAR isiannya saja (lampiran lain tetap butuh izin): template cetak (termasuk kop) untuk yang boleh mencetak model template yang memakainya; template email untuk yang boleh mencetak/mengirim model template itu (template tanpa model tetap butuh `read`); template bagian penawaran untuk yang boleh membuat atau mengubah Quotation; gambar dashboard untuk yang melihat Desk-nya; keterangan chart/number card untuk yang melihat Desk yang memuatnya dan boleh memakai sumbernya. Gambar yang disisipkan dari template bagian ikut dilampirkan ke Quotation saat disimpan; isi surel tidak disimpan di dokumen, jadi tidak ada lampiran untuk gambarnya; gambarnya ditanam ke surel saat dikirim (butir 17).
15. Tautan dokumen bertanda tangan yang sah membuka lampiran dokumen itu lewat pratinjau berkas, di sesi itu, sampai tautannya kedaluwarsa. Hanya menggantikan syarat izin peran dan hanya-pembuat; cabang dan pembatasan kolom PDF tetap berlaku. Tidak berlaku untuk `filesId`, gambar editor, atau PDF.
16. Log berkas mengikuti aturan membuka berkasnya, untuk semua pengguna termasuk cabang utama: daftar dan rincian log, widget, dan lookup generik (termasuk relasi `logs`). Log folder tetap tampil; log berkas terhapus dinilai dengan aturan yang sama. Penyaringannya satu subquery atas `files`, jumlah query tidak naik seiring jumlah berkas. Di pencarian command dan "terakhir dibuka", log berkas tidak muncul sama sekali.
17. Gambar unggahan yang ditanam server ke PDF (`data:`) dan surel (bagian inline `cid:`, termasuk uji kirim template) hanya: berkas publik, logo, gambar item/varian, atau berkas yang terlampir pada dokumen yang dirender, template yang dipakai, kop-nya, atau (surel) template email model itu. Pemicu tetap harus boleh membukanya menurut aturan di atas; tanda tangan selalu ditolak (tanda tangan approval punya jalurnya sendiri). Khusus surel (bukan PDF), gambar yang diunggah pengirim sendiri juga ditanam walau tidak terlampir, selama pengirim masih boleh membukanya; berkas orang lain tetap tidak, tanda tangan tetap ditolak (keputusan pemilik produk 29 Desember 2026, disetujui pemilik produk; alasan: gambar yang diunggah di dialog kirim surel harus sampai ke penerima). Gambar lain dibiarkan sebagai alamat. Keputusan pemilik produk 29 Desember 2026 (disetujui pemilik produk), "hanya lampiran". Alasan: gambar yang ikut keluar harus bagian dari dokumen atau templatenya. Menggantikan butir lama yang menanam semua gambar yang boleh dibuka pemicu.
18. Daftar pustaka berkas memakai penyaring query yang sama dengan log berkas; jumlah query tidak naik seiring jumlah berkas (29 Desember 2026).

## Keputusan pemilik produk 28 Desember 2026 (disetujui pemilik produk)

- **Diterima:** gambar lampiran terbatas yang disisipkan pengguna berhak ke Ticket atau ToDo, atau dijadikan gambar item/varian, menjadi terlihat oleh semua pembaca rekaman itu (pada Ticket, ToDo, dan item: semua pengguna masuk). Alasan: menyisipkannya adalah tindakan sengaja pengguna yang boleh melihat berkas itu.
- **Disengaja:** pencarian command tidak memuat log berkas sama sekali. Alasan: menilai per berkas terlalu mahal untuk tiap pencarian, dan hasilnya lebih ketat.
- **Disengaja:** gambar template cetak dan kop terlihat oleh yang boleh mencetak. Alasan: gambar itu bagian dari hasil cetak mereka.
- **Disengaja:** gambar dashboard, chart, dan number card mengikuti pelihat Desk. Alasan: di sanalah isian itu ditampilkan.

## Pembaruan 1 Januari 2027

- Halaman daftar, rincian, dan hapus langsung `/files` tidak tersedia; menu Files dibuang (AUTH-2, UIX-22).
- Berkas gambar non-publik yang dipilih sebagai logo perusahaan ditandai publik saat disimpan; hanya satu berkas per pemilihan, dan hanya berkas yang boleh dibuka pemilihnya (1 Januari 2027, disetujui pemilik produk; alasan: logo tampil sebelum login).
