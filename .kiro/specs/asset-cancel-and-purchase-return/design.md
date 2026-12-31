# Design: Pembatalan Asset dan Retur Pembelian Aset

## Prinsip
Tanpa tabel atau layer baru. Izin `cancel`/`amend`, tombol Batal/Amend (`FormPage`), route, dan guard cabang sudah ada untuk model submitable.

## Urutan kunci
Header sumber, baris pesanan, baris penerimaan, aset. Sesudah mengunci, baca dengan `lockForUpdate` (snapshot biasa bisa basi). Sama dengan `AssetPurchaseValuation::lockRows`.

## Requirement 1
- `Asset::canCancel()`: benar kecuali draft, need_approval, rejected, canceled. Status terlarang ditolak `AssetService::cancel` dengan pesan per penyebab.
- Dokumen pemakai: query `asset_id` join header, tanpa scope cabang, semua status kecuali draft/rejected/canceled (termasuk need_approval).
- Penyusutan: balik jurnal `posted`, tutup semua status jadwal menjadi `skipped`, soft-delete jadwal. `ClosedPeriodException` menjadi 422.
- `PostDepreciationEntry`: jadwal terhapus atau aset batal menjadi `skipped`; `failed()` tidak menimpa status terminal.
- Perawatan: `generateDueTask` melewati aset batal. `AssetMaintenance` tidak dihapus.
- Aset batal tidak bisa dijual/disewakan (`addSoldQuantity`, `addRentedQuantity`) atau difakturkan.
- Submit Asset Movement dan Asset Value Adjustment menolak aset batal (`Asset::assertNoneCanceled`).
- Amend: `Asset::amend` mengunci header penerimaan, baris PO, lalu baris penerimaan, lalu membatasi `asset_quantity` pada unit bersih yang belum dipegang aset hidup lain; penerimaan tidak berlaku berarti 0.

## Requirement 2
- Unit bersih = `quantity - returned_quantity` baris penerimaan. Dipakai untuk kapasitas alokasi, nilai, pembuatan aset, amend, dan `isSplitPiece`. Faktor konversi tetap dari `quantity`.
- `AssetPurchaseReturn` (service kecil): cek unit non-draft (submit dan approve), kurangi aset draft (approve), pulihkan (batal retur). Jejak `{asset_id: unit}` di `stock_return_applications.effects`.
- Aset tanpa penerimaan: `AssetPurchaseReturn` menerima baris penerimaan atau baris faktur. Jejak retur faktur disimpan di `return_billing_applications` dengan `target_type = asset` (bukan `stock_return_applications`, yang dibaca penilaian stok faktur). Nilai draft dihitung dari baris faktur. Urutan kunci retur faktur: header PO, baris faktur asal, baris PO, aset (urutan `ReturnedQuantityRestorer`).
- Job aset dari faktur mengunci header PO, baris PO, baris faktur, supaya bergiliran dengan persetujuan yang memegang header PO.
- Batal aset mengunci header PO, header penerimaan, baris PO, baris penerimaan, lalu aset.
- Retur faktur: `allocate` memakai unit baris faktur dikurangi `returned_quantity`; record berlebih dipangkas dari penerimaan terakhir. Harga per unit tetap dari unit asli. Hitung ulang lewat `RecalculateAssetPurchaseValuationJob` sesudah commit.
- Pembatalan Purchase Receipt: aset draft ikut batal; aset hidup non-draft menolak.

## Requirement 3
`assertNoApprovedAssetDelivery` hanya memeriksa baris tanpa `sales_order_item_id`.
