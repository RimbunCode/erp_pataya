<?php

namespace App\Services\Finances\Settlement;

use App\Models\Core\Branch;
use App\Models\Finances\PaymentEntry;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\PurchaseInvoiceItem;
use App\Models\Finances\SalesInvoice;
use App\Models\Finances\SalesInvoiceItem;
use App\Models\User\User;
use App\Services\Asset\Accounting\AssetBranchSource;
use App\Services\Core\BranchAccess;
use App\Services\Core\SchemaColumnCache;
use App\Services\Finances\Ledger\Branch\BranchSubject;
use App\Services\Finances\Ledger\Branch\SourceBranchRegistry;
use Illuminate\Contracts\Database\Query\Builder as BuilderContract;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use WeakMap;

/**
 * Batas cabang pelunasan (Finance Fase 4, Task 10; keputusan pemilik produk 4 Desember 2026, UI-1): pengguna hanya
 * melihat, membayar, dan mengalokasikan faktur dari cabang yang boleh ia akses; cabang utama mengakses semua cabang.
 *
 * Batas ini diterapkan eksplisit: global scope `HasBranch` (ikut terbawa lewat `Submitable`) hanya menyaring menurut
 * cabang yang dipilih di sesi, sedangkan `UserHasBranchAccess` melihat cabang MILIK pengguna (`user_branch`).
 * Yang dipakai irisan keduanya (paling ketat):
 *
 * - belum memilih cabang (`currentBranch` kosong, atau hanya cadangan otomatis bagi pengguna bukan cabang utama, lihat
 *   `BranchAccess::chosenBranch()`): cabang bawaan pengguna dipakai sebagai cabang terpilih, hanya bila cabang
 *   perusahaan aktif miliknya (`BranchAccess::usableDefault()`; nonaktif, alamat pelanggan/pemasok, atau bukan miliknya
 *   tidak dipakai, SEC-16); tanpa itu pengguna cabang utama mengakses semua dan pengguna lain ditolak (keputusan pemilik produk
 *   5 Desember 2026, P2);
 * - cabang terpilih cabang utama: pengguna cabang utama mengakses semua, pengguna lain ditolak (gagal-tertutup,
 *   sama dengan listing, SEC-5; ia tidak mungkin memiliki cabang utama);
 * - cabang terpilih bukan cabang utama: hanya cabang itu, dan hanya bila miliknya atau ia pengguna cabang utama.
 *
 * Pilihan cabang di sesi saja tidak dipercaya (nilainya bisa basi, lihat SEC-9 dan SEC-10). Cabang utama = cabang
 * perusahaan (`is_main_branch` tanpa `branchable`), bukan cabang utama pelanggan/pemasok. Dokumen tanpa cabang hanya
 * dapat diakses saat tidak ada pembatasan. Tanpa pengguna login (queue, perintah server) tidak ada pembatasan (`allowedBranchIds()`); `allowedBranchIdsFor()` untuk pelaku lain yang diberikan sengaja TIDAK mengikuti aturan itu dan gagal-tertutup (dinilai dari cabang bawaannya; pengguna cabang utama dengan cabang bawaan biasa ikut berbatas).
 */
final class FinanceBranchAccess {
    /**
     * Hasil per request, lalu per pengguna, cabang terpilih, dan cabang bawaan. Layanan ini `scoped`, sehingga job
     * antrean juga mulai dari kosong.
     *
     * @var WeakMap<Request, array<string, array{0: ?string, 1: list<string>|null}>>
     */
    private WeakMap $resolved;

    /**
     * Cabang yang dapat dijangkau per request, lalu per pengguna (`reachableBranchIds()`).
     *
     * @var WeakMap<Request, array<string, list<string>>>
     */
    private WeakMap $reachable;

    public function __construct() {
        $this->resolved  = new WeakMap;
        $this->reachable = new WeakMap;
    }

    /**
     * @return list<string>|null null = semua cabang; array kosong = tidak ada cabang
     */
    public function allowedBranchIds(): ?array {
        return $this->current()[1];
    }

    /**
     * Cabang yang boleh diakses `$user` (null = semua cabang). Pengguna yang sedang login pada request ini dinilai seperti
     * `allowedBranchIds()` (memakai pilihan cabang sesinya). Pengguna lain (mis. pelaku yang dikirim ke job atau perintah)
     * tidak punya sesi di request ini, jadi dinilai sebagai "belum memilih cabang": cabang bawaannya yang sah dipakai,
     * dan bila tidak ada hanya pengguna cabang utama yang tanpa batas (gagal-tertutup bila cabang bawaannya cabang biasa).
     *
     * @return list<string>|null
     */
    public function allowedBranchIdsFor(User $user): ?array {
        $current = Auth::user();
        if ($current !== null && (string) $current->getAuthIdentifier() === (string) $user->getKey()) {
            return $this->allowedBranchIds();
        }

        return $this->resolve($user, null)[1];
    }

    /**
     * Cabang yang berlaku bagi pengguna: yang dipilih, atau bila belum memilih cabang bawaannya yang memang miliknya
     * (P2). Dipakai sebagai cabang Payment Entry baru.
     */
    public function effectiveBranchId(): ?string {
        return $this->current()[0];
    }

    /**
     * @return array{0: ?string, 1: list<string>|null} cabang yang berlaku, lalu cabang yang boleh diakses
     */
    private function current(): array {
        $selected = session('currentBranch');
        $selected = \is_string($selected) && $selected !== '' ? $selected : null;
        $user     = Auth::user();
        if ($user === null) {
            return [$selected, null];
        }
        // Tanpa model pengguna aplikasi tidak ada dasar kepemilikan cabang: gagal-tertutup.
        if (! $user instanceof User) {
            return [$selected, []];
        }
        // Cadangan otomatis SEC-9 bukan pilihan pengguna: berlaku aturan "belum memilih cabang" (P2, U-10-7, SEC-16).
        $selected = BranchAccess::chosenBranch($user);

        $request = request();
        $known   = $this->resolved[$request] ?? [];
        $key     = "{$user->getAuthIdentifier()}|{$selected}|{$user->default_branch_id}";
        if (! \array_key_exists($key, $known)) {
            $known[$key]              = $this->resolve($user, $selected);
            $this->resolved[$request] = $known;
        }

        return $known[$key];
    }

    /**
     * Kepemilikan, status cabang utama, dan cabang bawaan yang sah semuanya dari `BranchAccess`, sama dengan listing dan
     * laporan keuangan (`FinanceBranchScope`), supaya aksi dan laporan tidak bisa berbeda.
     *
     * @return array{0: ?string, 1: list<string>|null}
     */
    private function resolve(User $user, ?string $selected): array {
        $isMainUser = BranchAccess::isMainBranchUser($user);
        if ($selected === null) {
            $selected = BranchAccess::usableDefault($user);
        } elseif (! BranchAccess::isEnabled($selected)) {
            // Cabang nonaktif tidak bisa menjadi cabang aktif (SEC-19); nilainya hanya bertahan di sesi pengguna yang
            // semua cabangnya nonaktif, dan bagi mereka gagal-tertutup.
            return [$selected, []];
        }

        if ($selected === null) {
            return [null, $isMainUser ? null : []];
        }
        if ($this->isMainBranch($selected)) {
            return [$selected, $isMainUser ? null : []];
        }

        return [$selected, $isMainUser || BranchAccess::owns($user, $selected) ? [$selected] : []];
    }

    /**
     * Tanpa batas cabang sama sekali: tanpa pengguna login (antrean, perintah server) atau pengguna cabang utama.
     * Dasar aturan dokumen turunan (keputusan pemilik produk 11 Desember 2026): pengguna cabang utama boleh membuat
     * dokumen turunan dari cabang mana pun.
     */
    public function isUnrestricted(): bool {
        $user = Auth::user();
        if ($user === null) {
            return true;
        }

        return $user instanceof User && BranchAccess::isMainBranchUser($user);
    }

    /**
     * Apakah pengguna boleh MENJANGKAU `$branchId` sebagai cabang dokumen turunan, terlepas dari cabang aktifnya (keputusan
     * pemilik produk 11 Desember 2026): pengguna tanpa batas (cabang utama) ke mana pun, pengguna lain hanya ke cabang
     * yang menjadi miliknya dan masih aktif (`BranchAccess::canSwitchTo`). Berbeda dengan `canAccess()` yang mengikuti
     * cabang aktif di sesi. Cabang kosong (dokumen lama tanpa cabang) hanya dapat dijangkau pengguna tanpa batas.
     */
    public function canReach(?string $branchId): bool {
        if ($this->isUnrestricted()) {
            return true;
        }
        $user = Auth::user();

        return $user instanceof User && $branchId !== null && BranchAccess::canSwitchTo($user, $branchId);
    }

    /**
     * Cabang yang dapat dijangkau pengguna (himpunan `canReach()`): null = semua cabang (pengguna tanpa batas), selain itu
     * cabang miliknya yang masih aktif (kosong bila tidak ada). Tidak bergantung pada cabang aktif di sesi.
     *
     * @return list<string>|null
     */
    public function reachableBranchIds(): ?array {
        if ($this->isUnrestricted()) {
            return null;
        }
        $user = Auth::user();
        if (! $user instanceof User) {
            return [];
        }

        // Satu penilaian per request dan pengguna (seperti `current()`): pratinjau memanggilnya untuk tiap baris.
        $request = request();
        $known   = $this->reachable[$request] ?? [];
        $key     = (string) $user->getAuthIdentifier();
        if (! array_key_exists($key, $known)) {
            $known[$key]               = BranchAccess::ownedEnabledBranchIds($user);
            $this->reachable[$request] = $known;
        }

        return $known[$key];
    }

    /**
     * Menyaring query menurut cabang yang dapat dijangkau (bukan cabang aktif). Pemanggil juga harus melepas global scope
     * `HasBranch`, yang menyaring menurut cabang aktif di sesi. Pengguna tanpa batas tetap tidak mendapat dokumen di cabang
     * nonaktif atau terhapus (simpan menolaknya untuk semua pengguna); dokumen tanpa cabang tetap boleh baginya.
     */
    public function scopeReachable(BuilderContract|Builder|EloquentBuilder $query, string $column = 'branch_id'): void {
        $reachable = $this->reachableBranchIds();
        if ($reachable !== null) {
            $query->whereIn($column, $reachable);

            return;
        }

        $query->where(fn ($visible) => $visible->whereNull($column)->orWhereExists(fn (Builder $branch) => $branch->selectRaw('1')
            ->from('branches')
            ->whereColumn('branches.id', $column)
            ->where('branches.is_disabled', false)
            ->whereNull('branches.deleted_at')));
    }

    /**
     * Cabang dokumen tersimpan menjadi milik pengguna atau pengguna tanpa batas, walau cabangnya nonaktif: dasar pratinjau
     * form Payment Entry supaya faktur di cabang miliknya yang dinonaktifkan mendapat pesan "cabang nonaktif" dari penentu
     * cabang (sama dengan simpan) dan bukan 403. Faktur cabang yang bukan miliknya dan id yang tidak ada tetap tidak
     * dapat dibedakan (false bagi keduanya).
     *
     * @param  class-string<Model>  $class
     */
    public function ownsOrUnrestrictedDocument(string $class, mixed $id): bool {
        if ($this->isUnrestricted()) {
            return true;
        }
        $user = Auth::user();
        if (! $user instanceof User || ! is_string($id) || $id === '') {
            return false;
        }

        $branchId = DB::table((new $class)->getTable())->where('id', $id)->value($this->branchColumn($class));

        return $branchId !== null && BranchAccess::owns($user, (string) $branchId);
    }

    /**
     * Pengguna tanpa batas, atau cabang itu miliknya: dasar membedakan pesan "cabang nonaktif" (boleh diberitahu) dari
     * galat `exists` yang seragam (tidak boleh membocorkan keberadaan dokumen di cabang yang bukan miliknya).
     */
    public function ownsOrUnrestricted(string $branchId): bool {
        if ($this->isUnrestricted()) {
            return true;
        }
        $user = Auth::user();

        return $user instanceof User && BranchAccess::owns($user, $branchId);
    }

    /**
     * Setelah dokumen turunan disimpan di cabang yang tidak dapat diakses lewat cabang aktif sekarang (aturan P3 dan scope
     * `HasBranch` akan menjawab 404), cabang aktif TIDAK dipindahkan (keputusan pemilik produk 12 Desember 2026, menggantikan
     * perpindahan otomatis 11 Desember 2026): pengguna diberi pemberitahuan lewat flash `branchSwitched` ("Dokumen disimpan di
     * cabang X ..."). Halaman tujuan pengalihan (rincian dokumen) menampilkan konfirmasi pindah cabang bila pengguna boleh
     * berpindah ke cabang itu (`BranchAccess::canSwitchTo`, tombol "Pindah dan buka" lewat `branch.switch`). Dokumen yang
     * sudah dapat diakses dari cabang aktif tidak memberi pemberitahuan apa pun.
     */
    public function noticeSavedBranch(mixed $branchId): void {
        $user = Auth::user();
        if (! \is_string($branchId) || $branchId === '' || ! $user instanceof User || $this->canAccess($branchId) || ! BranchAccess::canSwitchTo($user, $branchId)) {
            return;
        }

        request()->session()->flash('branchSwitched', __('core/form.branchSwitched', ['branch' => (string) Branch::query()->withoutGlobalScope('country')->whereKey($branchId)->value('name')]));
    }

    public function canAccess(mixed $branchId): bool {
        $allowed = $this->allowedBranchIds();

        return $allowed === null || (\is_string($branchId) && \in_array($branchId, $allowed, true));
    }

    /**
     * Cabang dokumen tersimpan. Argumen boleh berasal dari input pengguna; saat dibatasi, id yang tidak ditemukan sama
     * dengan tidak boleh diakses (pesan galat tidak membedakan keduanya). Dibaca langsung dari tabel tanpa global scope,
     * jadi hasilnya tidak bergantung pada cabang yang dipilih di sesi.
     *
     * @param  class-string<Model>  $class
     */
    public function canAccessDocument(string $class, mixed $id): bool {
        $allowed = $this->allowedBranchIds();
        if ($allowed === null) {
            return true;
        }
        if (! \is_string($id) || $id === '') {
            return false;
        }

        $branchId = DB::table((new $class)->getTable())->where('id', $id)->value($this->branchColumn($class));

        return $branchId !== null && \in_array((string) $branchId, $allowed, true);
    }

    /**
     * Dokumen sebagai sumber dokumen turunan: pengguna cabang utama boleh dari cabang mana pun tanpa berpindah cabang
     * (Aturan Cabang butir 3), pengguna lain hanya dari cabang aktifnya.
     *
     * @param  class-string<Model>  $class
     */
    public function canUseAsSource(string $class, mixed $id): bool {
        return $this->isUnrestricted() || $this->canAccessDocument($class, $id);
    }

    /**
     * Jalur HTTP untuk satu dokumen: lolos bila cabangnya boleh diakses. Bila tidak, jawabannya 404 seragam (sama dengan
     * dokumen yang tidak ada). Pengecualian (keputusan pemilik produk 8 Desember 2026): pengguna yang memiliki cabang
     * dokumen tetapi belum punya cabang terpilih atau bawaan yang sah mendapat pesan yang bisa ditindaklanjuti, karena
     * keberadaan dokumen di cabangnya sendiri bukan rahasia baginya.
     *
     * @param  class-string<Model>  $class
     *
     * @throws HttpResponseException|NotFoundHttpException
     */
    public function assertDocumentAccessible(string $class, mixed $id): void {
        $this->assertDocumentsAccessible($class, [$id]);
    }

    /**
     * Seperti `assertDocumentAccessible()` untuk banyak dokumen sekaligus (satu query, bukan satu per id).
     *
     * @param  class-string<Model>  $class
     * @param  array<int|string, mixed>  $ids
     *
     * @throws HttpResponseException|NotFoundHttpException
     */
    public function assertDocumentsAccessible(string $class, array $ids): void {
        $allowed = $this->allowedBranchIds();
        // Aksi ubah: pengguna cabang utama tidak dibatasi cabang aktifnya (Aturan Cabang butir 3).
        if ($allowed === null || $this->isUnrestricted()) {
            return;
        }

        $clean = [];
        foreach ($ids as $id) {
            if (! \is_string($id) && ! \is_int($id)) {
                throw new NotFoundHttpException;
            }
            $clean[(string) $id] = true;
        }
        $clean = array_keys($clean);
        if ($clean === []) {
            return;
        }

        $table  = (new $class)->getTable();
        $column = $this->branchColumn($class);
        $reach  = DB::table($table)->whereIn('id', $clean)->whereIn($column, $allowed)->count();
        if ($reach === \count($clean)) {
            return;
        }

        $user = Auth::user();
        if ($allowed === [] && $user instanceof User) {
            $owned = DB::table($table)->whereIn('id', $clean)->pluck($column)->all();
            if (\count($owned) === \count($clean) && collect($owned)->every(fn ($branchId) => BranchAccess::owns($user, (string) $branchId))) {
                $message = __('core/form.branchChoose');
                if (request()->isMethodSafe() || request()->expectsJson()) {
                    throw new HttpResponseException(request()->expectsJson() ? response()->json(['message' => $message], 403) : response($message, 403));
                }

                throw new HttpResponseException(back()->with('alert', ['message' => $message])->withErrors(['branch_id' => $message]));
            }
        }

        throw new NotFoundHttpException;
    }

    /**
     * Langkah keputusan persetujuan: dokumen yang diajukan lewat `ApprovalInstance` diperiksa menurut cabangnya sebelum
     * langkah mana pun berubah (bukan hanya pada langkah terakhir). Jenis dokumen yang tidak berbatas cabang tidak
     * dinilai di sini.
     */
    public function assertApprovalDocumentAccessible(mixed $type, mixed $id): void {
        if (! \is_string($type) || ! is_subclass_of($type, Model::class)) {
            return;
        }
        if (! method_exists($type, 'financeBranchLimited') || ! $type::financeBranchLimited()) {
            return;
        }

        $this->assertDocumentAccessible($type, $id);
    }

    /**
     * Id dokumen yang boleh dilihat dari kumpulan referensi satu jenis (mis. dokumen terhubung di sidebar), dalam satu
     * query. Null = tidak ada pembatasan (jenis bukan dokumen finance berbatas cabang, atau pengguna tanpa batas).
     *
     * @param  list<string>  $ids
     * @return list<string>|null
     */
    public function accessibleIds(mixed $type, array $ids): ?array {
        $allowed = $this->allowedBranchIds();
        if ($allowed === null || ! \is_string($type) || ! is_subclass_of($type, Model::class)
            || ! method_exists($type, 'financeBranchLimited') || ! $type::financeBranchLimited()) {
            return null;
        }
        if ($ids === []) {
            return [];
        }

        return DB::table((new $type)->getTable())
            ->whereIn('id', $ids)
            ->whereIn($this->branchColumn($type), $allowed)
            ->pluck('id')
            ->map(fn ($id): string => (string) $id)
            ->all();
    }

    /**
     * Jenis dokumen finance berbatas cabang (`LimitsFinanceBranch`) yang dinilai pada kotak masuk persetujuan. Jenis baru
     * yang memakai trait itu perlu ditambahkan di sini.
     *
     * @var list<class-string<Model>>
     */
    private const BRANCH_LIMITED_DOCUMENTS = [SalesInvoice::class, PurchaseInvoice::class, PaymentEntry::class];

    /**
     * Saringan kotak masuk persetujuan: langkah milik dokumen finance cabang lain tidak ditampilkan kepada pengguna yang
     * dibatasi cabang. Jenis dokumen yang tidak berbatas cabang tidak disentuh.
     */
    public function scopeApprovalSteps(EloquentBuilder $query): void {
        $allowed = $this->allowedBranchIds();
        if ($allowed === null) {
            return;
        }

        foreach (self::BRANCH_LIMITED_DOCUMENTS as $type) {
            $reachable = DB::table((new $type)->getTable())->whereIn($this->branchColumn($type), $allowed)->select('id');
            // Instance yang dihapus lunak tetap dinilai, supaya langkahnya tidak lolos saringan.
            $query->whereNot(fn (EloquentBuilder $outside) => $outside->whereHas(
                'approvalInstance',
                fn (EloquentBuilder $instance) => $instance->withTrashed()->where('document_type', $type)->whereNotIn('document_id', $reachable),
            ));
        }
    }

    /**
     * Dokumen sumber yang jenisnya tersimpan sebagai teks (mis. `referenceable_type` pada status posting). Hanya jenis
     * dokumen berbatas cabang yang dinilai; jenis lain tidak punya cabang, jadi tidak dibatasi oleh aturan ini. Jenis
     * yang bukan model dinilai tidak boleh diakses saat dibatasi.
     *
     * Jenis sumber aset (aset, jadwal penyusutan, penyesuaian nilai) tidak memakai kolom cabang tabelnya (tidak pernah
     * diisi); cabangnya diturunkan dari LOKASI aset lewat penentu cabang jurnal (`SourceBranchRegistry`/`AssetBranchSource`),
     * keputusan pemilik produk 11 Desember 2026. Aset tanpa lokasi gagal-tertutup bagi pengguna berbatas.
     */
    public function canAccessSource(mixed $type, mixed $id): bool {
        if ($this->allowedBranchIds() === null) {
            return true;
        }
        if (! \is_string($type) || ! is_subclass_of($type, Model::class)) {
            return false;
        }
        if (app(AssetBranchSource::class)->handles($type)) {
            $branchId = app(SourceBranchRegistry::class)->resolve(new BranchSubject($type, \is_string($id) && $id !== '' ? $id : null, null, now()))->branchId;

            return $branchId !== null && \in_array($branchId, $this->allowedBranchIds(), true);
        }
        // Baris faktur tidak punya cabang sendiri: mengikuti cabang fakturnya.
        if (isset(self::SOURCE_PARENTS[$type])) {
            [$parent, $foreignKey] = self::SOURCE_PARENTS[$type];
            $parentId              = \is_string($id) && $id !== '' ? DB::table((new $type)->getTable())->where('id', $id)->value($foreignKey) : null;

            return $this->canAccessDocument($parent, $parentId);
        }
        if (! $this->hasBranchColumn($type)) {
            return true;
        }

        return $this->canAccessDocument($type, $id);
    }

    /**
     * Jenis sumber yang benar-benar punya kolom cabang di tabelnya. Model ber-`HasBranch` belum tentu punya kolomnya.
     * Di produksi kolom `branch_id` penerimaan pembelian, nota pengiriman, dan aset SUDAH ada (dibuat
     * `DataTable::initPermissions()` untuk model `Submitable`); jenis yang kolomnya tidak ada (hanya skema uji tertentu)
     * dinilai sebagai jenis tanpa kolom cabang. Jenis sumber aset tidak lewat sini: cabangnya dari lokasi aset.
     *
     * @param  class-string<Model>  $type
     */
    private function hasBranchColumn(string $type): bool {
        return self::sourceHasBranchColumn($type);
    }

    /**
     * Satu-satunya tempat yang menentukan apakah sebuah jenis sumber punya kolom cabang di tabelnya (dipakai penilaian
     * cabang di sini dan pemuatan sumber `GlPostingStatus`).
     *
     * @param  class-string  $type
     */
    public static function sourceHasBranchColumn(string $type): bool {
        return method_exists($type, 'getBranchColumn') && SchemaColumnCache::hasColumn((new $type)->getTable(), $type::getBranchColumn());
    }

    /**
     * Apakah dokumen sumber dimuat tanpa global scope cabang (`HasBranch`): jenis yang tabelnya tidak punya kolom cabang,
     * dan jenis sumber aset, yang cabangnya dari lokasi (kolom `assets.branch_id` tidak pernah diisi, jadi scope itu akan
     * menyembunyikan aset sendiri). Batas cabangnya dinilai terpisah oleh `canAccessSource()`/`scopeSources()`.
     *
     * @param  class-string  $type
     */
    public static function sourceLoadsWithoutBranchScope(string $type): bool {
        return ! self::sourceHasBranchColumn($type) || app(AssetBranchSource::class)->handles($type);
    }

    /**
     * Jenis sumber berupa baris anak dokumen berbatas cabang: model baris => [model induk, kolom kunci induk]. Jenis lain
     * tanpa kolom cabang yang bukan sumber aset tidak dinilai (sama dengan perilaku `canAccessSource` lama).
     *
     * @var array<class-string<Model>, array{0: class-string<Model>, 1: string}>
     */
    public const SOURCE_PARENTS = [
        SalesInvoiceItem::class    => [SalesInvoice::class, 'sales_invoice_id'],
        PurchaseInvoiceItem::class => [PurchaseInvoice::class, 'purchase_invoice_id'],
    ];

    /**
     * Pasangan SQL dari `canAccessSource()` untuk daftar yang memuat dokumen sumber lewat kolom jenis dan id (mis.
     * `referenceable_type` dan `referenceable_id` pada status posting): baris tetap hanya bila sumbernya boleh diakses.
     * Tanpa batas cabang tidak ada saringan; saat dibatasi, jenis yang bukan model disembunyikan, baris faktur mengikuti
     * cabang fakturnya, jenis sumber aset dinilai dari lokasi asetnya, jenis ber-cabang dinilai dari kolom cabangnya
     * (dokumen yang tidak ditemukan tidak tampil), dan jenis tanpa kolom cabang tetap tampil. Aturan jenis ada di `canAccessSource()`; ubah keduanya bersama.
     *
     * `$typeFilter` (kolom => nilai yang diizinkan) membatasi baris yang dipakai untuk mengenali jenis sumber, sebaiknya
     * sama dengan baris yang ditampilkan daftar, supaya jenis dari baris yang tidak tampil tidak ikut dinilai.
     *
     * @param  EloquentBuilder<Model>  $query
     *                                         `$types` (daftar jenis eksplisit) menggantikan pemindaian jenis dari tabel: jalur yang dipanggil tiap lookup memakainya
     *                                         supaya tidak ada query DISTINCT atas seluruh tabel; jenis di luar daftar tersembunyi bagi pengguna berbatas.
     * @param  array<string, list<string>>  $typeFilter
     * @param  list<string>|null  $types
     */
    public function scopeSources(EloquentBuilder $query, string $typeColumn = 'referenceable_type', string $idColumn = 'referenceable_id', array $typeFilter = [], ?array $types = null): void {
        $allowed = $this->allowedBranchIds();
        if ($allowed === null) {
            return;
        }

        $table = $query->getModel()->getTable();
        if ($types === null) {
            $typeQuery = DB::table($table)->distinct();
            foreach ($typeFilter as $column => $values) {
                $typeQuery->whereIn($column, $values);
            }
            $types = $typeQuery->pluck($typeColumn)->filter(fn ($type): bool => \is_string($type) && $type !== '')->all();
        }

        $assets = app(AssetBranchSource::class);
        $query->where(function (EloquentBuilder $visible) use ($types, $allowed, $table, $typeColumn, $idColumn, $assets): void {
            // Awal yang selalu salah: jenis yang tidak dikenali (bukan model) tetap tersembunyi.
            $visible->whereRaw('1 = 0');

            foreach ($types as $type) {
                if (! is_subclass_of($type, Model::class)) {
                    continue;
                }

                if (isset(self::SOURCE_PARENTS[$type])) {
                    [$parent, $foreignKey] = self::SOURCE_PARENTS[$type];
                    $line                  = (new $type)->getTable();
                    $header                = (new $parent)->getTable();
                    $visible->orWhere(fn (EloquentBuilder $match) => $match
                        ->where("{$table}.{$typeColumn}", $type)
                        ->whereExists(fn (Builder $exists) => $exists->selectRaw('1')
                            ->from($line)
                            ->join($header, "{$header}.id", '=', "{$line}.{$foreignKey}")
                            ->whereColumn("{$line}.id", "{$table}.{$idColumn}")
                            ->whereIn("{$header}." . $this->branchColumn($parent), $allowed)));

                    continue;
                }

                if ($assets->handles($type)) {
                    $visible->orWhere(fn (EloquentBuilder $match) => $match
                        ->where("{$table}.{$typeColumn}", $type)
                        ->whereExists(fn (Builder $exists) => $assets->constrainToBranches($exists, $type, "{$table}.{$idColumn}", $allowed)));

                    continue;
                }

                if (! $this->hasBranchColumn($type)) {
                    $visible->orWhere("{$table}.{$typeColumn}", $type);

                    continue;
                }

                $document = (new $type)->getTable();
                $visible->orWhere(fn (EloquentBuilder $match) => $match
                    ->where("{$table}.{$typeColumn}", $type)
                    ->whereExists(fn (Builder $exists) => $exists->selectRaw('1')
                        ->from($document)
                        ->whereColumn("{$document}.id", "{$table}.{$idColumn}")
                        ->whereIn("{$document}." . $type::getBranchColumn(), $allowed)));
            }
        });
    }

    /**
     * Cabang dokumen finance baru: cabang yang dipilih, atau cabang bawaan yang sah bila belum memilih (P2). Pengguna
     * berbatas yang tidak punya cabang yang boleh diakses ditolak, sama dengan Payment Entry.
     *
     * @throws ValidationException pada `$field`
     */
    public function branchForNewDocument(string $field, string $message): ?string {
        $branchId = $this->effectiveBranchId();
        if (! $this->canAccess($branchId)) {
            throw ValidationException::withMessages([$field => $message]);
        }

        return $branchId;
    }

    /**
     * Menolak aksi atas dokumen yang cabangnya tidak boleh diakses pengguna yang bertindak (galat validasi, tanpa nama
     * cabang). Tanpa pengguna login (antrean, perintah server) tidak ada pembatasan.
     *
     * @throws ValidationException pada `$field`
     */
    public function assertCanActOn(Model $document, string $field, string $message): void {
        if (! $this->isUnrestricted() && ! $this->canAccess($document->getAttribute('branch_id'))) {
            throw ValidationException::withMessages([$field => $message]);
        }
    }

    /**
     * @param  class-string<Model>  $class
     */
    private function branchColumn(string $class): string {
        return method_exists($class, 'getBranchColumn') ? $class::getBranchColumn() : 'branch_id';
    }

    /** Menyaring query menurut cabang yang boleh diakses. */
    public function scope(BuilderContract|Builder|EloquentBuilder $query, string $column = 'branch_id'): void {
        $allowed = $this->allowedBranchIds();
        if ($allowed !== null) {
            $query->whereIn($column, $allowed);
        }
    }

    /**
     * Saringan daftar alokasi (M-5): mengikuti cabang Payment Entry, atau cabang dokumen sumber bila alokasinya tanpa
     * Payment Entry (nota kredit). Faktur tujuan juga harus boleh diakses, karena baris alokasi memuat nilainya (UI-1).
     * Pengguna cabang utama melihat semua cabang apa pun cabang aktifnya (Aturan Cabang butir 1).
     */
    public function scopeAllocations(EloquentBuilder $query): void {
        $allowed = $this->isUnrestricted() ? null : $this->allowedBranchIds();
        if ($allowed === null) {
            return;
        }

        $table = $query->getModel()->getTable();
        $query->where(function (EloquentBuilder $origin) use ($table, $allowed): void {
            $origin->where(fn (EloquentBuilder $paid) => $paid
                ->whereNotNull("{$table}.payment_entry_id")
                ->whereExists(fn (Builder $entry) => $entry->selectRaw('1')
                    ->from('payment_entries')
                    ->whereColumn('payment_entries.id', "{$table}.payment_entry_id")
                    ->whereIn('payment_entries.branch_id', $allowed)))
                ->orWhere(fn (EloquentBuilder $credit) => $credit
                    ->whereNull("{$table}.payment_entry_id")
                    ->where(fn (EloquentBuilder $source) => $this->whereDocumentIn($source, $table, 'source', $allowed)));
        })->where(fn (EloquentBuilder $target) => $this->whereDocumentIn($target, $table, 'allocatable', $allowed));
    }

    /**
     * @param  list<string>  $allowed
     */
    private function whereDocumentIn(EloquentBuilder $query, string $table, string $morph, array $allowed): void {
        foreach ([new SalesInvoice, new PurchaseInvoice] as $invoice) {
            $documents = $invoice->getTable();
            $query->orWhere(fn (EloquentBuilder $match) => $match
                ->where("{$table}.{$morph}_type", $invoice->getMorphClass())
                ->whereExists(fn (Builder $document) => $document->selectRaw('1')
                    ->from($documents)
                    ->whereColumn("{$documents}.id", "{$table}.{$morph}_id")
                    ->whereIn("{$documents}.branch_id", $allowed)));
        }
    }

    private function isMainBranch(string $branchId): bool {
        return BranchAccess::isMainBranch($branchId);
    }
}
