# Laporan QA e2e browser, 20 Desember 2026

Penguji: agent Haiku (Master, Sales, Purchase, Inventory, Finance, Setup, lalu gelombang ulang Sales2, Purchase2, Inventory2, Finance2). Pengawas dan penilai akhir: sesi utama. Lingkungan: database lokal `erp` yang dibersihkan lalu di-seed ulang (`migrate:fresh --drop-views --seed`), server `php artisan serve`, build produksi. Database `qc_dev` tidak disentuh. Catatan mentah per area ada di scratchpad sesi (`qa/*.md`); laporan ini memuat penilaian akhir.

Skala severity Nielsen: 0 bukan masalah, 1 kosmetik, 2 minor, 3 mayor, 4 katastrofik atau memblokir.

## 1. Temuan yang diverifikasi pengawas

| ID | Temuan | Heuristik | Severity | Status |
|---|---|---|---|---|
| V-01 | Setelah `migrate:fresh --seed` pertama, `core_settings.default_currency_id` kosong. `PreferenceSeeder` berjalan sebelum `CountrySeeder`, jadi mata uang belum ada. Form SO, PO, PI dan SI memanggil `default_currency_id.toUpperCase()` dan seluruh halaman menjadi kosong tanpa pesan. Alur Sales dan Purchase terblokir di instalasi baru. Pada gelombang 2 ini memunculkan temuan T-SALES-01, T-PURCHASE-01 dan T-PURCHASE-02 sebagai bug terpisah, padahal satu akar. | H1, H9 | 4 | Akar terbukti (galat `toUpperCase` di konsol, hilang setelah `db:seed --class=PreferenceSeeder`). Belum diperbaiki di kode. |
| V-02 | Kolom pertama daftar (order 0) berpindah ke kanan. `createHeaders` memakai `colFromCookie?.order \|\| col.order`, sehingga 0 dianggap kosong. Kolom tautan (isLink) yang tersimpan di urutan 0 jatuh ke paling kanan. Ini penyebab keluhan di `/taxes`. | H4 | 3 | Diperbaiki (`??`) dengan tes merah-hijau, diverifikasi di browser sesudah reload. |
| V-03 | Label tab form berbunyi `detail` (kunci mentah). | H2 | 2 | Diperbaiki (`core.form.tab_detail`), diverifikasi di browser. |
| V-04 | Dialog Tambah Pajak sempit (input sekitar 130 px). Penilaian Haiku "tidak sesak" salah. | H8 | 2 | Diperbaiki (`max-w-4xl`, input sekitar 500 px). |
| V-05 | Dialog kurs memakai `<select>`, `input[type=date]` dan teks bebas untuk mata uang, bukan komponen proyek. | H4 | 2 | Diperbaiki (Select, DatetimePicker, CurrencyLinkModel). Dua regresi dari perbaikan ini ditemukan dan diperbaiki lewat uji browser: halaman kosong karena Tooltip tanpa provider, dan `trim is not a function` karena LinkModel mengembalikan objek. Tes unit yang me-mock komponen tidak menangkap keduanya. |
| V-06 | SO dengan harga negatif (-5.000) lolos Submit. Terbukti di DB: `PSN/SO-0002/26` total -11.100, status `to_deliver` dan `to_bill`. | H5 | 3 | Terbukti, belum diperbaiki. Perlu keputusan aturan validasi (harga minimum 0). |
| V-07 | Penyetelan Posting Profile tidak dipandu. Submit Stock Entry gagal dengan `The account role "stock" cannot be resolved ... master account: none`. Pesannya jujur tetapi instalasi baru tidak punya Posting Profile bawaan. Activate juga diterima walau peran wajib masih kosong (WHT Receivable, Document Expense, WHT Payable, Input Tax). | H5, H6 | 3 | Terverifikasi oleh agent Setup, profil dibuat lewat UI. |

## 2. Temuan agent yang dinilai ulang (diturunkan atau dibatalkan)

| ID | Klaim agent | Penilaian pengawas |
|---|---|---|
| T-FINANCE2-04 | Laba Rugi memuat untung fiktif 3.750.000 (severity 4) | Diturunkan ke 1. Item Receipt tanpa dokumen sumber memang memposting Dr 1241 persediaan, Cr 5110 penyesuaian stok. Itu perilaku yang dirancang. Saran produk: saldo awal sebaiknya lewat dokumen pembelian atau jurnal saldo awal. |
| T-SALES2-01 | Jurnal SI tanpa baris PPN (severity 3) | Diturunkan ke konfigurasi. `tax_split_from` masih NULL (pemisahan pajak belum diaktifkan), jadi satu baris pendapatan adalah perilaku sebelum tanggal cutover. `tax_breakdown` pada SI memuat PPN 93.500 dengan benar. Perlu dicek ulang sesudah `tax_split_from` diisi. |
| T-FINANCE-09 | Dialog tidak sesak | Dibatalkan, lihat V-04. |
| T-SALES-02, T-SALES2-04 | Halaman edit dokumen Submitted kosong atau menampilkan `MethodNotAllowedHttpException` | Dinilai valid (severity 2), penyebab belum ditelusuri. |
| T-MASTER-01, T-FINANCE-05, T-FINANCE-06 | Tarif pajak -5 dan 150 | Gelombang 3 melaporkan 150 dan -5 sekarang ditolak. Belum saya ulang sendiri. |

## 3. Temuan lain dari agent (belum saya verifikasi sendiri)

Severity 3:
- Arus Kas: Bank Rupiah -1.000 dan saldo kas akhir 0 padahal buku besar +1.000 (T-FINANCE-03, T-FINANCE2-03). Direproduksi di dua gelombang oleh dua agent.
- Tombol Simpan diklik tiga kali menghasilkan tiga pajak duplikat (T-FINANCE2-07).
- Dialog item Quotation memaksa scroll horizontal pada sepuluh kolom (T-SALES-04).
- Aksi pada Purchase Order dari PR (T-PURCHASE-01) kemungkinan satu akar dengan V-01, perlu diulang.

Severity 2 (ringkas): `:rate%` bocor di judul pajak bertarif 0 (T-MASTER-02, T-FINANCE-07); nama metode bayar ganda diterima; tanggal jurnal bergeser ke 21 Des 05:00 dan jurnal tanpa periode fiskal (T-SALES2-03, T-SETUP-06); diskon 150% dan probabilitas 150 diam-diam dipotong ke 100; qty melebihi stok diterima form dan baru ditolak saat Submit; pesan validasi memuat timestamp ISO dan `items.0.quantity`; judul dialog hapus `Delete Work_order`; tombol Simpan gagal tanpa pesan bila Tax kosong; baris item kosong ikut tersimpan di draft; campuran bahasa (`Close`, header Internal Orders, `Select a item`, label `Customer`); `/stockLedgers` tanpa kolom gudang; kolom Aksi mendahului kolom tautan di beberapa daftar (perlu keputusan apakah Aksi dikecualikan dari aturan isLink pertama).

Severity 0 (lulus): XSS tersimpan tampil sebagai teks (nama pemasok, nama pajak); 404 seragam untuk ID acak; validasi debit tidak sama kredit; Trial Balance dan Neraca seimbang; total Quotation dan SO cocok dengan hitungan manual (SO-0001: net 850.000, PPN 93.500, total 943.500); stok Issue melebihi saldo ditolak; dua baris item dan gudang sama yang melebihi stok ditolak; transfer antar gudang cocok di ledger; cancel DN ditolak selagi SI aktif.

## 4. Cakupan yang belum selesai

- Purchase: alur PR, PO, Penerimaan, PI belum berjalan di gelombang ulang. Agent gagal mengisi combobox item di form PR lewat otomasi, jadi perhitungan PO dan PI belum terverifikasi.
- Sales: double-klik Simpan, harga nol, input jahat, tanggal maju, cancel SO, responsif 768 dan 1440, bahasa Indonesia untuk sebagian layar.
- Inventory: create dan edit Item, varian, alternatif, barcode, Units konversi, reservasi dan approval, internal order, data jahat, 1024 px.
- Finance: alokasi Payment Entry (tidak ada SI atau PI aktif saat itu), Tutup Tahun dan FX Revaluation (belum ada tahun buku), Receivable Aging, akses pengguna terbatas.
- Lintas modul: modul Asset, CRM lengkap, Services, Helpdesk, Settings, Users dan Roles, Desk. Keamanan tingkat tinggi (CSRF, otorisasi per peran, rate limit) belum diuji.
- Keterbatasan metode: Haiku dibatasi otomasi (combobox, picker), beberapa "temuan" berasal dari otomasi (ditandai dugaan oleh agent). Bahasa akun admin berganti-ganti saat banyak agent menguji bersamaan, sehingga hasil uji bahasa kurang bisa dipegang.

## 5. Rekomendasi

1. Perbaiki V-01: pindahkan penetapan mata uang dasar ke setelah `CountrySeeder` atau seed ulang `PreferenceSeeder` di akhir `DatabaseSeeder`, dan jaga form agar tidak gagal total bila mata uang dasar kosong. Perlu keputusan pemilik produk.
2. Validasi harga dan kuantitas minimum 0 pada SO, PO, SI dan PI (V-06).
3. Cegah klik ganda pada tombol Simpan form dialog (pajak duplikat).
4. Telusuri tanda saldo kas di Arus Kas.
5. Beri Posting Profile bawaan atau tolak Activate bila peran wajib kosong.
6. Lanjutkan pengujian bagian 4 setelah item 1 diperbaiki.

## 6. Perubahan kode dari sesi ini

Commit lokal pada `chore/setup-project-vps` (PR #423 sudah merged, belum di-push): `8ffcb432` label tab detail, `990a34d5` urutan kolom isLink dan lebar dialog pajak, `a71f4fb9` dialog kurs memakai komponen standar, `51b59a0a` kode mata uang dialog kurs. Tes Vitest terkait lulus (1770 tes pada 71 berkas, ditambah 21 tes ExchangeRates).

## 7. Gelombang 4 (Purchase, Sales dan pembayaran, Admin, Asset dan Helpdesk)

Diverifikasi pengawas:

| ID | Temuan | Severity | Status |
|---|---|---|---|
| V-08 | Tiket Helpdesk tidak bisa dibuat: section Subjek dan Konten tersembunyi karena `!defaultData` salah pada mode create (T-21 agent). Terbukti di browser sebelum dan sesudah perbaikan. | 4 | Diperbaiki (`isCreate \|\| !defaultData`), tes ditambah. |

Dilaporkan agent, belum diverifikasi pengawas:
- Severity 3: Submit Purchase Invoice gagal dengan pesan umum "internal server error" karena peran `expense` belum dipetakan di Posting Profile (konfigurasi, tetapi pesan tidak bisa ditindaklanjuti); klik ganda Simpan kategori aset menghasilkan 500 `UniqueConstraintViolation` dengan SQL tampil (mode debug); unduh PDF SO selalu "Gagal membuat PDF"; logo perusahaan menerima teks berekstensi `.png` dan upload 11 MB ditolak dengan "Unable to reach the server"; halaman `/logs` kosong; form New User menampilkan Roles dan Branches "Loading..." terus.
- Severity 2: kunci terjemahan mentah (`purchase.purchaseOrder.columns.net_total (IDR)`, `user.user.columns.picture`); penerimaan melebihi PO diterima (toleransi bawaan tidak terbatas); baris Receipt di Stock Ledger bernilai 0 untuk Valuation Rate dan Change In Stock Value; cetak SO tidak memuat Subtotal dan PPN; konversi lead menjadi customer tanpa konfirmasi; total biaya aset tampil `120000000.000.00`; jadwal penyusutan tidak tampil di UI.
- Dinilai ulang pengawas: T-SALESPAY3-01 (pajak per baris saling menghapus) kemungkinan artefak otomasi karena SO-0001 dengan PPN di tiga baris berhasil disimpan di gelombang 3; diturunkan ke dugaan. "PPN 12%" yang berhasil 11% efektif adalah DPP Nilai Lain 11/12, perilaku yang dirancang, tetapi labelnya membingungkan (severity 1 sampai 2).
- Tidak teruji: Payment Entry (tidak ada SI aktif), login `kasirb` dan seluruh uji akses terbatas (user belum bisa dibuat penuh lewat UI undangan), perhitungan PI, Helpdesk balas dan tutup, Movements, Maintenance, Value Adjustment, scrap atau jual aset.

## 8. Gelombang 5 (RBAC, Purchase Invoice dan pembayaran, Helpdesk dan Asset sisa)

Diverifikasi pengawas:

| ID | Temuan | Severity | Status |
|---|---|---|---|
| V-09 | Tombol Unduh PDF di halaman cetak selalu gagal ("Gagal membuat PDF"). `Print.jsx` memanggil `route("*.print.pdf", { printTemplate })` tanpa parameter dokumen, Ziggy melempar galat dan tidak ada request terkirim. | 3 | Diperbaiki (parameter route saat ini ikut dikirim). Terbukti: request POST terkirim, server memakai fallback dompdf, berkas 3.567 byte terunduh. |
| V-10 | Dialog "Update Ticket" menampilkan nilai bawaan (Progress 0%) alih-alih nilai tiket (progress 100). Direproduksi di browser. Akar belum ditemukan: dialog memakai komponen `Form` yang sama dan nilai bawaan `useFormPage` sendiri tampaknya menimpa `defaultValue` dialog. | 3 sampai 4 (Simpan bisa menimpa data) | Terbuka, perlu penelusuran. |
| V-11 | Jurnal Purchase Invoice memasukkan seluruh DPP dan PPN (1.098.900) ke satu akun beban peran Document Expense (5220) tanpa baris PPN Masukan. Sama dengan Sales Invoice tanpa PPN Keluaran. Pemisahan pajak (`tax_split_from`) masih NULL, jadi ini perilaku sebelum tanggal cutover, bukan bug pasti. | 2 (konfigurasi) | Perlu diuji ulang setelah `tax_split_from` diisi. |

Dilaporkan agent, belum diverifikasi pengawas:
- Severity 4: payment USD dengan kurs 1 menjurnal 5 USD sebagai IDR; dua PI dari PO yang sama menghasilkan jurnal berbeda dan akun persediaan/2214 tidak dibersihkan.
- Severity 3: tombol Select alokasi menimpa Paid Amount; PO tetap berstatus Billed setelah PI dibatalkan; kurs SO/SI USD 18.424 padahal tabel kurs 16000; tanda saldo kas di Arus Kas masih terbalik (tiga agent, tiga gelombang); Batas Waktu sebelum Tanggal Mulai diterima di tiket; tiket Selesai tidak bisa dibuka kembali; upload `shell.php` dan SVG berisi script diterima, 0 byte diterima, PNG 11 MB diterima padahal batas 10 MB; daftar tiket kosong di 375 px; Konten awal tiket tidak tampil di rincian.
- Severity 2 (RBAC): respons 404 ID acak membocorkan nama model dan exception; respons DELETE 403 membocorkan exception dan path berkas (mode debug); tidak ada jalur UI untuk menonaktifkan cabang. Baik: menu kasirb sesuai izin, throttle login enam kali berfungsi, logout lalu Back tidak menampilkan halaman, X-Branch-Id basi menghasilkan 409.
- Tidak teruji: N:M pada pembayaran, aturan cabang penuh untuk kasirb (SO di cabang CBU tidak berhasil disimpan lewat otomasi), ganti cabang, scrap dan jual aset, Value Adjustment, Movements, penyusutan.

Perubahan kode tambahan dari gelombang 4 dan 5: `10db0764` form tiket baru, commit Print PDF (V-09). Akun `kasirb` (role Kasir Uji, cabang Cabang B Uji) diaktifkan lewat DB lokal untuk uji RBAC dengan izin pemilik produk untuk DB lokal.

## 9. Penilaian ulang pengawas: Arus Kas "tanda terbalik"

Tiga agent di tiga gelombang melaporkan Arus Kas dengan saldo kas 0 dan Bank Rupiah bertanda terbalik (T-FINANCE-03, T-FINANCE2-03, T-PIPAY). Pengawas membuka laporan langsung: halaman itu sendiri menjelaskan sebabnya. Tidak ada akun yang berkategori arus kas "Cash and cash equivalents" (akun 1211 dan 1221 kosong), sehingga saldo kas tidak bisa dihitung, perubahan kas tampil 0,00, dan angka 2.688.606,40 masuk ke baris "Unclassified". Pemeriksaan mandiri laporan menandai dirinya `FAILED` dan menyarankan kategori yang benar. Jadi ini bukan kesalahan tanda, melainkan celah seed: `AccountSeeder` tidak mengisi `cash_flow_category` untuk akun kas dan bank, dan tahun buku belum dibuat (28 baris jurnal tanpa periode fiskal). Severity diturunkan dari 3 ke 2. Rekomendasi: isi kategori arus kas bawaan pada akun kas dan bank di seeder (perlu keputusan pemilik produk), atau tampilkan petunjuk setup yang lebih menonjol.

Saldo Bank Rupiah negatif (debit 334.000, kredit 1.098.900) berasal dari pembayaran PI di data uji, tanpa penerimaan kas; ini data uji, bukan bug.

## 10. Penilaian ulang pengawas: temuan kurs dan jurnal Purchase Invoice

- Kurs SI USD (T-PIPAY, 18.424 padahal tabel 16.000): di DB `SalesInvoice-0003` bersumber `manual_input`, artinya angka itu diketik pengguna uji, bukan diambil dari tabel kurs. Dinilai artefak pengujian, severity 0.
- Payment USD berkurs 1 (T-PIPAY-15): `PaymentEntry-0006/26` memang berisi `currency_code=USD`, `exchange_rate=1`, `paid_amount=5` dan `base_currency_code=IDR`, lalu dibatalkan oleh agent. Kurs bawaan 1 untuk mata uang asing tampak tidak diambil dari tabel kurs; belum direproduksi ulang oleh pengawas. Severity dipertahankan 3 sampai terbukti.
- Jurnal PI berbeda untuk PO yang sama: `PurchaseINV-0003` menjurnal Dr 1241 396.000, Dr 5220 1.098.900, Cr 2214 396.000, Cr 2211 1.098.900. `PurchaseINV-0004` hanya Dr 5220 dan Cr 2211. Terbukti di DB. Keduanya memasukkan seluruh nilai (termasuk barang stok dan PPN) ke akun beban 5220 karena peran Document Expense dipetakan agent ke akun itu dan pemisahan pajak belum aktif. Ini campuran konfigurasi uji dengan perilaku yang perlu ditinjau spesifikasi posting pembelian (barang stok seharusnya tidak masuk beban). Severity 3, perlu pemilik produk.

## 11. Gelombang 6 (Asset, tahun buku dan revaluasi, aturan cabang lanjutan)

Diverifikasi pengawas:

| ID | Temuan | Severity | Status |
|---|---|---|---|
| V-12 | Batalkan Asset Movement yang Submitted menghasilkan 500 `Call to a member function cancel() on null`. `Controller::cancel()` memakai `$this->service`, sedangkan `AssetMovementController` hanya mengisi properti privatnya sendiri. | 4 | Diperbaiki (properti service dasar ikut diisi). Terbukti: PUT cancel pada movement 0001 mengubah status menjadi `canceled`. Tes otomatis belum ada karena konstruktor controller bergantung pada route aktif. |
| V-13 | Payment Entry mata uang asing berkurs bawaan 1. Direproduksi agent CLOSING4 dari awal tanpa mengetik kurs dan didukung data (`PaymentEntry-0006`, USD, kurs 1, 5 USD tercatat sebagai 5 IDR; JV 11,10 USD tercatat sebagai 11,10 IDR). Form memakai `exchange_rate: val?.exchange_rate ?? 1` dan nilai 1 itu lolos ke server. | 4 | Terbuka, perlu keputusan: tolak kurs 1 untuk mata uang asing atau biarkan kosong agar server mengambil dari tabel kurs. |

Dilaporkan agent, belum diverifikasi pengawas:
- Severity 4: Submit Value Adjustment aset gagal 500 karena `AssetCategoryAccount` tidak ada, dan kategori aset tidak punya jalur UI untuk mengisi akun (memblokir penyesuaian nilai, scrap dan jual aset, dan kemungkinan penyusutan).
- Severity 3: Asset Movement menerima lokasi asal sama dengan tujuan; kunci terjemahan mentah `asset.movement.columns.*`; tugas Asset Maintenance tidak bisa diisi (input `task_name` ganda); sakelar alokasi banyak faktur (`finance_payment_allocation_enabled`) hanya bisa diubah lewat CLI sehingga panel N:M tidak bisa diuji di UI; role `retained_earnings` kosong sehingga Year End Closing tertahan.
- Berhasil: tahun buku 2026 dan 2027 dibuat lewat UI (`/settings/fiscalPeriods`); pembayaran N:1 dan pembatalan sesuai; FX Revaluation terposting (selisih 26.906,40, baris per akun belum terverifikasi karena halaman detail jurnal kosong); transfer lokasi aset berhasil.
- Aturan cabang untuk `kasirb`: SO PATAYA dan ID acak memberi GET 404 identik, PUT 404 identik dan DELETE 403 identik, tanpa efek pada data. Respons 404 dan 403 membocorkan nama model, exception dan path berkas (mode debug). Uji lanjutan (SO di cabang CBU, halaman konfirmasi pindah cabang, nonaktifkan cabang) terblokir: admin tidak terafiliasi ke CBU, CBU tidak punya gudang, dan tidak ada jalur UI untuk menonaktifkan cabang.

Catatan data uji: tahun buku 2026 dan 2027, Posting Profile v3, akun 4320 dan 5320, kurs closing 31 Des 2026 sebesar 16.000 (asumsi uji), dan revaluasi JV-0028 dibuat agent. Keputusan memakai atau menghapusnya ada di pemilik produk; semuanya hanya ada di DB lokal.

## 12. Gelombang 7: alokasi pembayaran N:M dan aturan cabang

Sakelar `finance_payment_allocation_enabled` diaktifkan pengawas lewat `finance:payment-allocation enable` (DB lokal, izin pemilik produk). Admin diafiliasikan ke CBU.

Terverifikasi agent PAYN dan dinilai pengawas:

- Lolos: satu pembayaran ke dua faktur (PE-0011 ke SI-0006 dan SI-0007, satu jurnal), dua pembayaran ke satu faktur (SI-0005 menjadi Paid), alokasi melebihi sisa ditolak, pembatalan pembayaran mengembalikan outstanding, tombol Cancel faktur hilang bila sudah dialokasikan, Receivable Aging dan Customer Statement sama-sama 615.000.
- Konfigurasi, bukan bug kode (severity 3, celah seed): role `customer_advance` dan `fx_loss` belum dipetakan di Posting Profile aktif, sehingga uang muka, kelebihan bayar, dan selisih kurs realisasi tidak bisa disubmit (PE USD 11,10 terblokir). Perlu keputusan pemilik produk: akun apa yang dipakai.
- T-PAYN-02 dinilai ulang: `DocumentExchangeRateResolver` memang memakai `RateType::Transaction`; tabel kurs hasil seed hanya berisi Spot/Closing. Setelah kurs Transaction 16.000 dibuat, kurs terisi otomatis. Ini celah data awal, bukan bug resolver; pesan "No transaction rate ... found" sudah jelas. Severity 2.
- T-PAYN-04 (opsi override kurs tidak berfungsi): belum diverifikasi pengawas; kemungkinan penolakan memang sesuai `PaymentImpliedRateGuard`. Perlu dibaca spek override sebelum dinilai.
- T-PAYN-03 (tanggal dokumen 20 Des 21:xx UTC dibaca 21 Des): sama dengan T-PIPAY-10/17. Server UTC, zona proyek Asia/Jakarta, jadi 21 Des WIB adalah perilaku benar (`documentDay`). Kemungkinan bukan bug; tampilan jam di form perlu dicek.
- Sisa dugaan, belum diisolasi: draf alokasi 0 tidak tersimpan (T-PAYN-06); "11.10" dibaca 1.110 (format Indonesia, severity 1, by design).
- Tidak teruji: Purchase Invoice dan pembayaran keluar (field Required Date PO tidak bisa diisi lewat otomasi).

Aturan cabang (agent BRANCH3):

- Lolos: SO, gudang, dan pelanggan CBU dibuat lewat UI; Delivery Note dari SO CBU tersimpan di CBU dan cabang aktif tidak pindah.
- BR3-01: admin (pengguna cabang utama) yang aktif di PATAYA dapat mengubah SO CBU (PUT diproses validasi, 422, bukan 404). `BranchAccess::assertDocumentsAccessible` memang langsung `return` untuk pengguna cabang utama. Butir 3 Aturan Cabang berbunyi "tanpa pengecualian: cabang aktif wajib sama", sedangkan butir 1 dan 2 memberi pengecualian cabang utama. Spek ambigu; perlu keputusan pemilik produk.
- BR3-02 (daftar dan Ctrl+K admin memuat dokumen CBU): sesuai butir 1 (pengguna cabang utama melihat semua cabang). Bukan bug. `/logs` tidak memuatnya; konsistensi `/logs` dengan butir 1 perlu dikonfirmasi.
- Tidak teruji: halaman konfirmasi pindah cabang (admin cabang utama dikecualikan, jadi harus diuji dengan pengguna non-utama), kasirb pada SO CBU (sesi incognito dipakai bersama), nonaktifkan cabang (tidak ada UI).

## 13. Gelombang 8: pengguna cabang non-utama (kasirb)

- Lolos: daftar SO hanya memuat dokumen CBU; SO cabang PATAYA memberi 404 seragam dengan ID acak; Ctrl+K hanya memuat dokumen CBU; `/logs` 403; header `X-Branch-Id` salah memberi 409 pada PUT dan POST.
- BR4-01 (severity 3), diverifikasi di kode dan diperbaiki: halaman buat baru (`/salesOrders/create`) tidak menampilkan tombol Simpan bagi pengguna yang hanya punya izin `create`, karena `FormPage.jsx` memeriksa `can("write")` juga pada mode buat. Sekarang memeriksa `create` pada mode buat. Tes RTL baru di `FormPage.rtl.test.jsx` (merah tanpa perbaikan, hijau dengan perbaikan).
- BR4-02 (severity 2): sheet "Sales Order Baru" dari daftar memang bisa disimpan; ketidakkonsistenan itu hilang setelah perbaikan BR4-01.
- BR4-04 (severity 2, dugaan): halaman debug 405 bertumpuk jejak di `/edit` dan `/show` untuk SO; sama dengan keluhan kebocoran mode debug (T-RBAC-01/02), berlaku selama `APP_DEBUG=true`.
- Tidak teruji: halaman konfirmasi pindah cabang (membutuhkan pengguna dengan dua afiliasi cabang non-utama; mengubah DB di luar izin ini).

## 14. Gelombang 8: override kurs, alokasi draf, format angka (agent OVR)

- T-PAYN-04 dinilai ulang: tidak terulang. Admin (izin `override_exchange_rate` ada di DB) menyimpan draft PE USD dengan kurs 16.500, 16.100, dan 1 beserta alasan; semua tersimpan dan terbaca ulang setelah reload. Temuan awal dicabut (kemungkinan artefak input agent pertama). Sisa catatan, severity 2: kurs 1 untuk USD (selisih 99,99% dari kurs master) diterima tanpa peringatan di draft; ini bagian dari keputusan terbuka V-13 (kurs bawaan 1). Kasus tanpa kurs master belum diuji ulang.
- T-PAYN-06 dinilai ulang: ubah alokasi SI-0008 dari 240.000 ke 200.000 tersimpan benar (Allocated 260.000, Unallocated 40.000). Sisa: toast "There are no allocations yet." muncul saat Simpan padahal alokasi ada (severity 2, pesan menyesatkan, H1/H9). Kasus alokasi 0 belum diulang.
- Format angka (`cleanNumber`): "1.234,56" dan "11,10" benar; "abc" kosong. "11.10" menjadi 1.110,00 karena titik adalah pemisah ribuan pada format Indonesia (sesuai desain `cleanNumber`; severity 1, tidak ada peringatan visual); "1e3" menjadi 13 karena huruf dibuang (severity 1). "-5" dan "0" tampil tanpa error di form; penerimaan server belum diuji (terkait keputusan terbuka angka negatif).

## 15. Gelombang 8: alur pembelian PO sampai pembayaran keluar (agent POPI)

Alur lengkap berjalan tanpa blokir: PO-0002, Receipt-0003, PI-0005 (lunas), PO-0003 dan PI-0006 (belum dibayar 222.000), PO-0004 dengan over-receipt dan PI-0007 (dibatalkan), PE-0015 parsial 500.000, PE-0016 N:M 776.500 ke dua PI (dibatalkan), PE-0017 lunas 610.000. Hitungan total di layar cocok dengan hitungan manual (PPN 12% memakai DPP 11/12). Alokasi melebihi outstanding ditolak, pembatalan pembayaran mengembalikan outstanding, tombol Cancel hilang pada PI yang Paid. Required Date PO bisa diisi (klik, kosongkan, ketik 12/30/2026 10:00 AM, Tab), jadi hambatan sebelumnya adalah keterbatasan otomasi, bukan bug UI.

Dinilai pengawas:
- P-06 dan P-07 (jurnal PI tanpa PPN Masukan, semua ke 5220): sama dengan penilaian ulang di bagian 9. Akar masalahnya konfigurasi (`tax_split_from` kosong, role Document Expense dipetakan agent ke 5220), bukan kode. Tetap perlu keputusan pemilik produk soal pemetaan akun dan pemisahan pajak. Severity 3 (celah konfigurasi awal).
- P-11 (Payable Aging GL 223.000 vs aging 222.000): selisih 1.000 berasal dari JV-0001 lama yang tidak masuk sub-ledger, bukan alur pembelian ini. Severity 2, data uji.
- P-13 (over-receipt diterima, severity 2): perlu diperiksa terhadap spek toleransi penerimaan sebelum dinilai bug.
- Sisanya (dua metode "Transfer Bank BCA", pesan validasi memakai nama field mentah, alert N+1 query, Penerimaan tidak menjurnal, submitted_at berubah saat pembayaran) tercatat severity 1-2 dan belum diverifikasi pengawas.
- Belum diuji: klik ganda Simpan, harga nol atau negatif di PO/PI, viewport 375-1440, Bahasa Indonesia, alokasi lintas supplier.

## 16. Gelombang 8: sapuan Bahasa Indonesia (agent LANG)

Diverifikasi di kode dan diperbaiki (severity 2):
- `/assetMovements`: kolom Tujuan menampilkan kunci mentah `movement.purpose.transfer`. Akar masalah: `AssetMovement::$configColumns['purpose']['valueTrans']` bernilai `movement.purpose`, tanpa prefiks `asset.`, padahal berkas bahasanya `asset/movement.php`. Sekarang `asset.movement.purpose`. Kasus yang sama ditemukan pengawas di `AssetService` (`service.type` menjadi `asset.service.type`).
- `/users`: judul kolom foto menampilkan `user.user.columns.picture`. Ditambahkan `picture` di `lang/{id,en}/user/user.php`.

Dilaporkan agent, belum diverifikasi pengawas:
- Saat bahasa Indonesia aktif: sidebar seluruhnya Inggris; halaman `/items`, `/purchaseOrders` (termasuk status), `/taxes` dan form buat pajak, `/salesInvoices` tampil Inggris. Perlu dibedakan terjemahan yang belum ada dari halaman yang memakai cache sesi bahasa lama.
- Severity 1: frasa campur ("Sales Order Baru", "Kelola Pelanggan (Customer)", "Peran (Roles)", "Ticket Baru"), status campur dalam satu sel, format "100,00" tanpa tanda persen di Helpdesk, deskripsi seed peran berbahasa Inggris.
- Dugaan: `/journals` kolom Sumber menampilkan nilai ISO mentah (`2026-12-31T00:00:00.000000Z all`).
- Tidak teruji: dialog, pesan validasi, laporan selain income statement, Module Settings, Company, Manual Book, Notifications.

## 17. Gelombang 8: responsif 375/768/1440 (agent RESP)

Cakupan: 375 px penuh (13 daftar dan form utama); 768 dan 1440 px daftar penuh, form hanya Sales Order. Diukur dari DOM, tanpa screenshot. Tidak ada overflow horizontal pada halaman; semua temuan severity 0-2.

Dinilai pengawas:
- Di 768 px sidebar memakan sekitar 256 px sehingga tabel bergulir di kontainer 446 px (kolom kanan tak terlihat tanpa scroll). Tidak overflow halaman; severity 2 (H8, desain minimalis), keputusan desain: sidebar dilipat di tablet atau tidak.
- 11 sampai 21 elemen berukuran di bawah 40 px per daftar di 375 px (target sentuh), severity 2, bergantung pada komponen tabel bersama.
- Breadcrumb judul form ("New Payment Entry") terpotong di 375 px; tabel item Sales Order bergulir horizontal di 375 dan 768 px (sudah lazim untuk tabel lebar); severity 2.
- Kolom isLink bukan pertama pada beberapa daftar: kolom Action mendahului. Ini keputusan terbuka nomor 3 (apakah Aksi dikecualikan).
- RESP-5 (tanggal Payment Entry tampil ISO mentah di daftar): belum dapat dikonfirmasi pengawas. `PaymentEntry` dan `SalesOrder` memakai konfigurasi kolom `date` dan cast `datetime` yang sama, jadi perbedaannya tidak terlihat dari kode; perlu diperiksa ulang di browser. Severity 2 bila benar.
- RESP-9 (`/customers/create` kosong): Customer memakai panel dari `/customers`, bukan halaman penuh; status HTTP belum dikonfirmasi. Severity 1.
- Alert N+1 saat membuka `/paymentEntries` (Customer->country): sudah tercatat sebagai pembaruan debug-only (P-18).
- Belum diuji: form buat-baru selain Sales Order di 768 dan 1440 px, screenshot visual.

## 18. Gelombang 9: verifikasi independen klaim keamanan (agent SEC5)

Agent verifikator mereproduksi tiap klaim dari nol (REPRODUCED / NOT REPRODUCED):

- S5-01b, severity 4, diperbaiki: SVG berisi `<script>` yang diunggah sebagai lampiran terbuka di `/files/{id}/preview` dan menjalankan skrip di origin aplikasi (`window.__svgxss === 1`). `FileController::preview` kini menyajikan inline hanya `image/png`, `image/jpeg`, `image/gif`, `image/webp`, dan `application/pdf`; tipe lain (SVG, HTML, PHP, dan sebagainya) diunduh (`Content-Disposition: attachment`), plus `X-Content-Type-Options: nosniff`. Tes baru `FilePreviewDispositionTest` (merah tanpa perbaikan, hijau dengan perbaikan). Catatan: SVG tidak lagi bisa dipratinjau inline di lampiran; dicatat sebagai perubahan perilaku keamanan.
- S5-01a, severity 3: `shell.php` diterima dan disajikan sebagai teks (source terbaca, tidak dieksekusi); kini diunduh, tidak lagi tampil inline. Penolakan ekstensi berbahaya saat unggah belum diputuskan (di luar spek, perlu konfirmasi pemilik produk).
- S5-01c, severity 2: berkas 0 byte diterima. Belum diperbaiki.
- S5-01d: PNG 11 MB TIDAK diterima; ditolak PHP `post_max_size` 8 MB (batas efektif 8 MB, bukan 10 MB) dan pesan peringatan PHP bocor di respons (debug). Severity 2.
- S5-02, severity 3: logo perusahaan berisi teks bernama `.png` diterima dan disajikan `text/plain`. Belum diperbaiki.
- S5-03, severity 2: respons 404/405/422 membocorkan nama model, path, dan trace; terkait `APP_DEBUG=true` di `.env` lokal. Di produksi harus `APP_DEBUG=false`.
- S5-04a, severity 3: klik ganda Simpan Asset Category menghasilkan 500 `Duplicate entry` tanpa baris ganda (unique di DB menyelamatkan data, tetapi tanpa aturan validasi `unique` pada request). S5-04b, severity 3: dua POST bersamaan ke Tax menghasilkan dua baris identik (tidak ada unique). Belum diperbaiki.
- S5-05, severity 3: form New User, Roles tetap "Loading ..." lebih dari 20 detik dan Branches kosong. Belum diselidiki akarnya.
- Tidak terulang: XSS tersimpan pada nama Tax (ter-escape di daftar, rincian, Ctrl+K); mass assignment pada Tax diabaikan; IDOR admin tidak ada akses tak wajar. Belum diuji: customer/LinkModel untuk XSS, mass assignment pada SO/PO, IDOR lintas cabang.
- Sisa data uji: dua Tax uji tidak terhapus (DELETE 422), satu bernama payload XSS.

## 19. Gelombang 9: Year End Closing (agent YEC)

Perubahan data uji oleh agent (DB lokal, perlu dikonfirmasi pemilik produk bila ingin dipertahankan): akun 3300 Laba Ditahan; Posting Profile v4 (efektif 23 Des 2026) dengan role `retained_earnings` = 3300 (versi aktif v3 tidak dapat diubah, jadi dibuat versi baru lalu diaktifkan); "Enforce Fiscal Periods" dinyalakan (global); soft close 2026-01 sampai 12; tahun 2026 ditutup.

Diverifikasi pengawas lewat DB (read-only):
- Jurnal penutup JV-0047/26: status `posted`, `is_closing = 1`, 31 Des 2026, debit = kredit = 6.897.006,40. Baris: 4110 Dr 2.147.006,40; 4210 Cr 900.000; 5110 Dr 4.750.000; 5220 Cr 2.430.900; 5320 Cr 26.906,40; 3300 Cr 3.539.200 (laba ditahan). Seimbang.
- Setelah penutupan, saldo bersih akun pendapatan dan beban di buku besar semuanya 0,00 (4110, 4210, 5110, 5220, 5320).
- Laba 3.539.200 berasal dari data uji (Item Receipt tanpa dokumen sumber memposting Cr 5110), bukan dari penjualan; sudah dinilai sebagai perilaku sesuai desain (bagian 7).
- Posting ke periode Desember 2026 yang ditutup ditolak dengan pesan "hard closed ... Reopen the period first". Pesan menyebut 2026-12-21 untuk form 20 Des (zona waktu UTC vs WIB, lihat T-PAYN-03; kemungkinan hari dokumen WIB).

Dilaporkan agent, belum diverifikasi pengawas:
- Y-05 (severity 3): halaman rincian JV-0047 kosong, sama dengan T-CLOSING4-05; halaman rincian jurnal (JV) sudah dua kali dilaporkan kosong dan perlu diselidiki akarnya.
- Y-01/Y-02 (severity 2): role `retained_earnings` hanya bisa diisi lewat Posting Profile versi baru dan akun laba ditahan belum disediakan seed.
- Y-03 (severity 2): pesan blokir tanpa tautan ke dokumen; Y-04 (severity 2): 8 dokumen draft Desember hanya peringatan, tidak memblokir; Y-09 (severity 2): Posting Profile bisa diaktifkan walau role wajib kosong.
- Tidak selesai: posting normal di 2027 (form JV tidak bisa diisi otomasi), Helpdesk dialog Update Ticket Progress 0% (browser tidak stabil).

## 20. Gelombang 9: rincian jurnal kosong dan siklus aset (agent ASSET5)

Diverifikasi pengawas dan diperbaiki (severity 3): halaman rincian jurnal penutup tahun (`/journals/{id}` untuk JV-0047) kosong total, dilaporkan dua kali (T-CLOSING4-05 dan Y-05). Akar masalah: `Finances/Journals/Form.jsx` membuat tautan sumber dengan `route("fiscalYears.show", id)`, padahal tidak ada route `fiscalYears.show` (hanya `yearEndClosings.*`); Ziggy melempar galat dan seluruh halaman tidak dirender. Server membalas 200 dengan props benar. Sekarang tautan hanya dibuat bila `route().has(...)`, selain itu sumber tampil sebagai teks. Tes RTL baru (merah tanpa perbaikan, hijau dengan perbaikan), 29 tes jurnal lulus, dan terbukti di browser setelah `npm run build`.

Laporan agent ASSET5 (belum diverifikasi pengawas kecuali dicatat):
- Lolos: aset Kendaraan garis lurus 120.000.000, 12 periode: 12 baris jadwal, total 120 juta (diverifikasi DB oleh agent), dimulai 1 Jan 2027.
- ASSET5-04a (severity 4, konfigurasi): Value Adjustment gagal submit karena role `asset_revaluation` belum dipetakan di Posting Profile (log: "The account role asset_revaluation cannot be resolved ... role not mapped"); UI hanya menampilkan "internal server error" (severity 3). Pesan galat sebenarnya bagus tetapi tidak sampai ke pengguna.
- Scrap gagal dengan toast "Failed" tanpa pesan (severity 3): dugaan tanggal 20 Des 2026 jatuh di periode 2026-12 yang kini hard closed oleh uji penutupan; pesan penolakan tidak tampil.
- Umur penyusutan 0: submit 500 "Total number of depreciations is required to generate the depreciation schedule" (log dikonfirmasi pengawas), severity 3; nilai perolehan 0 tersimpan sebagai draft; nilai negatif menampilkan pesan mentah "must be at least 0" (severity 2).
- Tidak teruji: penyusutan periode pertama (hanya via scheduler, jatuh 2027), jual aset lewat Sales Invoice, nilai sisa lebih besar dari perolehan, metode selain garis lurus.
- Data uji tertinggal: aset 0002 dan 0003 (Active), 0004 (Draft), satu Value Adjustment draft.

## 21. Gelombang 10: halaman konfirmasi pindah cabang dan uji lanjutan

Untuk menguji butir 2, 4, dan 6 Aturan Cabang dibuat Cabang C Uji (CCU) lewat UI beserta gudang, pelanggan, dan SO draft, lalu `kasirb` diafiliasikan ke CBU dan CCU lewat DB lokal (keduanya bukan cabang utama).

Lolos (agent BRANCH5, data SO diperiksa pengawas di DB: SO CBU dan SO CCU tidak berubah, tidak terhapus):
- SO CCU dibuka dari cabang aktif CBU: tampil halaman konfirmasi "Dokumen ini ada di cabang Cabang C Uji. Pindah dari cabang Cabang B Uji ke cabang Cabang C Uji untuk membukanya?" dengan tombol "Pindah dan buka" dan "Batal"; cabang aktif tidak berubah sebelum konfirmasi. Batal mengarah ke dasbor, cabang tetap CBU.
- "Pindah dan buka" memindahkan cabang aktif dan membuka SO; kebalikannya (SO CBU dari CCU) juga menampilkan konfirmasi.
- PUT dan DELETE ke SO cabang lain tanpa pindah: 404 dan 403, sama dengan ID acak, tanpa efek (catatan: kasirb tidak punya izin write/delete, jadi uji ini tidak memisahkan penolakan cabang dari penolakan izin).
- SO cabang yang tidak boleh dijangkau (PATAYA) memberi 404 seragam tanpa nama cabang. Open redirect pada `branch.switch` (`https://evil.example`, `//evil.example`, `\evil.example`, `javascript:`) diabaikan. `X-Branch-Id` basi memberi 409.

Catatan severity 2 (dugaan, belum diulang): dasbor kasirb menampilkan "Gagal memuat data." di empat widget (kemungkinan widget yang butuh izin yang tidak dimiliki role uji; pesan tidak menjelaskan alasannya, H9). Dugaan severity 2: simpan SO baru di CCU gagal "Source Warehouse is required for stock items" walau gudang header terisi (harus diisi per baris).

Dialog Update Ticket (bug Progress 0%): tidak terulang. Pada ticket #26/0002 dengan progress 100, dialog menampilkan "Progress (100%)" sama dengan halaman. Temuan lama dicabut.

XSS (agent XSS6, sebagian): nama Customer berisi `<img src=x onerror=...>` tampil sebagai teks di daftar; `window.__xss` tidak terisi. Tidak diuji: Item, Warehouse, dropdown LinkModel, Ctrl+K, print, mass assignment SO/PO, layout form buat-baru di 768 dan 1440 px.

Mass assignment (ditinjau pengawas lewat kode, bukan browser): `Controller::store/update` memakai `$request->validated()` (`Controller.php:425`, `:574`), jadi field di luar aturan `FormRequest` (status, branch_id, created_by_id, grand_total, code) tidak ikut tersimpan walau dikirim. Belum dibuktikan dengan permintaan nyata ke SO dan PO; di Tax sudah dibuktikan diabaikan (SEC5).

## 22. Keputusan pemilik produk 21 Desember 2026 dan pengerjaannya

| Keputusan | Pengerjaan |
|---|---|
| Akun untuk peran yang belum dipetakan ditambahkan ke `AccountSeeder`. | Akun 2240 Uang Muka Pelanggan, 3300 Surplus Revaluasi Aset, 5320 Rugi Selisih Kurs. Pemetaan peran di Posting Profile tetap manual (peran uang muka dan selisih kurs tidak pernah dipetakan otomatis). |
| Cabang utama boleh mengubah dokumen cabang lain (menutup BR3-01). | Butir 3 Aturan Cabang di `CLAUDE.md` diubah; kode sudah sesuai. |
| Unggahan wajib disaring dari berkas berbahaya. | Aturan `SafeUpload` (skrip, HTML, SVG, program, berkas 0 byte) pada semua unggahan lampiran; logo, foto profil, dan gambar item hanya PNG/JPG/GIF/WebP. |
| Nama Tax dan Asset Category unik. | Aturan `unique` (termasuk baris terhapus lunak), indeks `taxes_name_unique` (dilewati dengan peringatan bila data lama punya nama ganda), bentrok bersamaan dijawab 422. |
| Harga dan jumlah negatif ditolak. | `min:0` pada harga SO, biaya tambahan Stock Entry, dan nilai penyusutan aset; `NumberInput` tidak menerima ketikan minus kecuali `allowNegativeValue`. |
| Urutan kolom tautan diatur lewat `order` di model. | Penyusunan ulang di `DataTable2` dicabut; `order => 0` pada Tax, Attribute, User. Kolom Aksi bawaan tabel tidak diatur `order`. |
| Seeder dijalankan berurutan yang benar. | `CountrySeeder` sebelum `PreferenceSeeder`. |

Kurs bawaan 1 pada Payment Entry (V-13) diperbaiki 21 Desember 2026: form mengirim kurs kosong bila faktur tidak membawa kurs, sehingga server mengambil dari tabel kurs. Masih terbuka: `cash_flow_category` di seeder, dan PR baru.

Review independen (Claude Opus, 21 Desember 2026) atas perubahan ini menemukan 13 butir; semuanya diperbaiki, kecuali batasan berikut: indeks `taxes_name_unique` dilewati bila data lama punya nama ganda. Langkah setelah nama dirapikan: jalankan `php artisan migrate:refresh --path=database/migrations/2026_12_21_100001_add_unique_name_to_taxes_table.php`. Reviewer Antigravity tidak dijalankan (quota habis).
