# Daftar Istilah Aplikasi

Keputusan pemilik produk — 1 Januari 2027 (UIX-12 & UIX-19, disetujui pemilik produk).

**Alasan:** Menyeragamkan istilah antarmuka per bahasa (Indonesia dan Inggris), menghilangkan teks campur bahasa di `lang/id` dan `lang/en`, serta menyamakan pola label tombol dan judul dialog pembuatan dokumen.

---

## 1. Istilah Inti

| Konsep | Indonesia | Inggris | Catatan |
| --- | --- | --- | --- |
| Item (barang/produk) | Barang | Item | Jangan ubah "item" yang berarti butir umum (mis. butir checklist, baris array validasi, open item akuntansi, item menu/panel) atau placeholder `:item`. |
| Item Code | Kode Barang | Item Code | Menggantikan variasi lama: "Kode Item", "No. Part", "Part No", "Part No.". Templat cetak memakai "Item Code", kecuali Quotation yang tetap "Part No" karena dibaca pelanggan suku cadang (disetujui pemilik produk, 1 Januari 2027). |
| Customer | Pelanggan | Customer | — |
| Supplier | Pemasok | Supplier | — |
| Warehouse | Gudang | Warehouse | — |
| Branch | Cabang | Branch | — |
| Unit (satuan ukur) | Satuan | Unit | Jangan ubah "unit" yang berarti unit mesin/alat/kendaraan (mis. "Unit Baru", "Harga / unit", "unit aset") atau "minor unit" mata uang. |
| Company | Perusahaan | Company | — |
| Approval | Persetujuan | Approval | — |
| Invoice (umum/berdiri sendiri) | Faktur | Invoice | Untuk nama dokumen spesifik tetap memakai "Sales Invoice" / "Purchase Invoice" (lihat bagian 2). |

---

## 2. Nama Dokumen

Ditetapkan berdasarkan bentuk yang paling banyak dipakai pada judul halaman dan menu di `lang/id`.

| Konsep | Indonesia | Inggris | Catatan |
| --- | --- | --- | --- |
| Sales Order | Sales Order | Sales Order | Menggantikan "Pesanan Penjualan" pada teks operasional. |
| Purchase Order | Purchase Order | Purchase Order | Menggantikan "Pesanan Pembelian" pada teks operasional. |
| Work Order | Work Order | Work Order | Tunggal di judul Indonesia (bukan "Work Orders"). Model lama: "Work Order (Lama)" / "Work Order (Legacy)". |
| Delivery Note | Delivery Note | Delivery Note | Menggantikan "Surat Jalan" pada teks operasional. |
| Sales Invoice | Sales Invoice | Sales Invoice | Judul laporan & dokumen disamakan dari "Invoice Penjualan". |
| Purchase Invoice | Purchase Invoice | Purchase Invoice | Judul laporan & dokumen disamakan dari "Invoice Pembelian". |
| Purchase Receipt | Purchase Receipt | Purchase Receipt | Menggantikan "Penerimaan Pembelian" / "Penerimaan Barang" sebagai nama dokumen. |
| Purchase Request | Purchase Request | Purchase Request | Menggantikan "Permintaan Pembelian" sebagai nama dokumen. |
| Internal Order | Internal Order | Internal Order | — |
| Quotation | Quotation | Quotation | Menggantikan "Penawaran" pada judul panel/teks dokumen. |
| Opportunity | Opportunity | Opportunity | — |
| Lead | Lead | Lead | — |
| Stock Entry | Entri Stok | Stock Entry | Menggantikan "Stock Entry" di `lang/id`. |
| Stock Ledger | Buku Besar Stok | Stock Ledger | — |
| Journal Voucher | Voucher Jurnal | Journal Voucher | Menggantikan "Journal Voucher" di `lang/id`. |
| Payment Entry | Pembayaran | Payment Entry | Menggantikan "Entri Pembayaran" / "Payment Entry" di `lang/id`. |
| Credit Note | Nota Kredit | Credit Note | — |
| Debit Note | Nota Debit | Debit Note | — |
| Asset Movement | Perpindahan Aset | Asset Movement | — |
| Asset Value Adjustment | Penyesuaian Nilai Aset | Asset Value Adjustment | — |
| Item Request | Permintaan Barang | Item Request | Disetujui pemilik produk, 1 Januari 2027; sama dengan menu. |
| Asset Maintenance | Perawatan Aset | Asset Maintenance | Disetujui pemilik produk, 1 Januari 2027; menggantikan "Maintenance" dan "Pemeliharaan", sama dengan status aset. |
| Helpdesk Ticket | Tiket | Ticket | Menggantikan "Ticket" di `lang/id`. |

---

## 3. Tombol dan Judul Dialog Pembuatan

- **Indonesia:** `<Entitas> Baru` (bentuk tunggal, sama untuk tombol dan judul dialog; menggantikan `Tambah <Entitas>`, `Buat <Entitas>`, `Tambah <Entitas> Baru`).
- **Inggris:** `New <Entity>` (bentuk tunggal, sama untuk tombol dan judul dialog; menggantikan `Add <Entity>`, `Create <Entity>`, `New <Entities>` jamak).
- **Judul halaman daftar (`title`):** Tetap seperti sekarang (tidak diubah polanya).
- **Aksi tambah baris/sub-bagian di dalam form** (seperti `Tambah Baris` / `Add Row`, `Tambah Filter` / `Add Filter`, `Tambah Aturan` / `Add Rule`): Tetap memakai kata kerja `Tambah` / `Add`.

---

## 4. Istilah Teknis & Singkatan yang Sengaja Dibiarkan

Istilah berikut tetap dipertahankan sama di kedua bahasa karena merupakan istilah teknis, standar akuntansi/pajak, nama properti CSS/HTML, atau singkatan operasional yang baku:

- Singkatan & akronim: `ID`, `SKU`, `PIC`, `DPP`, `PPN`, `AR`, `AP`, `PR`, `PO`, `SO`, `GL`, `FX`, `Cc`, `Bcc`, `CSS`, `HTML`, `Email`, `Barcode`.
- Istilah akuntansi & penutupan buku: `Debit`, `Kredit`/`Credit`, `Soft Close`, `Hard Close`, `Override`, `Draft`, `Posting`, `Posting Profile`, `Legacy`, `Blocking`, `Spot`, `Manual`, `Open item`.
- Istilah antarmuka/teknis baku: `Status`, `Total`, `Sub Total`, `Filter`, `Detail`, `Default`, `Log`, `Model`, `Template`, `Editor`, `Token`, `Layout`, `Outline`, `Colspan`, `Rowspan`, `Justify Content`, `Align Content`, `Align Items`, `Column Gap`, `Row Gap`, `Grid Columns`, `Justify Items`, `Chart`, `Number Card`, `Dashboard`/`Dasbor`, `Desk`, `ToDo`, `Manual Book`, `Changelog`, `Helpdesk`, `Core`, `Transfer`, `Normal`, `Minimum`, `Level`, `Label`, `Icon`, `Group By`, `Custom`, `Pie`, `Donut`, `Heatmap`, `Engine`, `Proposal`, `Qualified`.
