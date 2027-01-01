<?php

namespace App\Models\Core;

use App\Models\Asset\AssetService;
use App\Models\Asset\AssetServiceActivity;
use App\Models\Model;
use App\Models\User\User;
use App\Rules\SafeUpload;
use App\Services\Core\FileAccess;
use App\Services\Core\Lookup\LookupGuard;
use App\Traits\DataTable;
use App\Traits\TreeView;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Number;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class File extends Model {
    use DataTable, HasUlids, SoftDeletes, TreeView;

    protected $guarded = ['id'];
    protected $casts   = [
        'is_public' => 'boolean',
        'is_draft'  => 'boolean',
    ];
    protected $appends                = ['fullname'];
    public $translateKey              = 'core.file';
    public static $allow_only_creator = true;
    protected array $configColumns    = [
        'fullname' => [
            'dependsOn' => ['name', 'extension'],
        ],
        'name' => [
            'show'  => true,
            'order' => 0,
        ],
        'mime_type' => [
            'show'  => true,
            'order' => 1,
        ],
        'folder',
        'user',
        'path' => [
            'ignore' => true,
        ],
    ];

    protected static function boot(): void {
        // Didaftarkan sebelum `parent::boot()`: listener hapus milik TreeView menghentikan rantai event.
        static::deleting(function (self $file): void {
            // Menghapus berkas atau foldernya tidak boleh mencabut lampiran aktivitas servis yang sudah selesai.
            $locked = Fileable::query()
                ->where('fileable_type', AssetServiceActivity::class)
                ->whereIn('file_id', static::query()->where(fn ($query) => $query->whereKey($file->getKey())->orWhereBetween('lft', [$file->lft, $file->rgt]))->select('id'))
                ->pluck('fileable_id');
            if ($locked->isEmpty()) {
                return;
            }
            $services = AssetService::withoutGlobalScope('branch')
                ->whereIn('id', AssetServiceActivity::withoutGlobalScopes()->whereIn('id', $locked)->select('asset_service_id'))
                ->get();
            if ($services->contains(fn (AssetService $service) => $service->isActivityLocked())) {
                throw ValidationException::withMessages(['delete' => __('asset/service.activity_locked_after_completed')]);
            }
        });

        parent::boot();
    }

    protected function getFullnameAttribute() {
        return "{$this->name}.{$this->extension}";
    }

    /** Lookup generik (`/model` dan sejenisnya) hanya mengeluarkan metadata folder, berkas publik, dan unggahan sendiri. */
    protected static function booted(): void {
        static::addGlobalScope('lookupOwnFiles', function (Builder $builder): void {
            if (LookupGuard::isActive()) {
                $builder->where(fn (Builder $query) => $query->where($query->qualifyColumn('created_by_id'), Auth::id())
                    ->orWhere($query->qualifyColumn('is_public'), true)
                    ->orWhere($query->qualifyColumn('mime_type'), 'folder'));
            }
        });
    }

    public static function templateLink() {
        return ':fullname';
    }

    protected static function loadRelationsOnShow() {
        return [
            'user',
            'folder',
        ];
    }

    public function user() {
        return $this->belongsTo(User::class);
    }

    public function folder() {
        return $this->belongsTo(File::class, 'folder_id');
    }

    /**
     * Summary of uploadFile
     *
     * @param  callable(File)  $onUploadedFile
     * @return void
     */
    public const IMAGE_MIME_TYPES = ['image/png', 'image/jpeg', 'image/gif', 'image/webp'];

    /** Tipe yang boleh tampil di browser; SVG, HTML, dan lainnya diunduh supaya skripnya tidak jalan di origin aplikasi. */
    private const INLINE_MIME_TYPES = [...self::IMAGE_MIME_TYPES, 'application/pdf'];

    /**
     * Kirim isi berkas. Nama unduhan selalu berakhiran ekstensi yang divalidasi saat unggah: nama tampilan berasal dari
     * klien dan tidak boleh mengubah tipe berkas (mis. "tagihan.bat" untuk berkas .txt).
     */
    public function toResponse(): StreamedResponse {
        $name      = str_replace(['/', '\\'], '-', (string) $this->name);
        $extension = (string) $this->extension;
        if ($extension === '') {
            $name = str_replace('.', '_', $name);
        } elseif (! str_ends_with(strtolower($name), '.' . strtolower($extension))) {
            $name .= '.' . $extension;
        }
        $inline = \in_array(Storage::mimeType($this->path), self::INLINE_MIME_TYPES, true);

        return Storage::response($this->path, $name, ['X-Content-Type-Options' => 'nosniff'], $inline ? 'inline' : 'attachment');
    }

    public static function uploadFile(Request $request, string $folderName, callable $onUploadedFile, array $defaultValue = [], bool $useFolder = true, bool $imageOnly = false) {
        if ($request->has('filesId')) {
            $validatedData = $request->validate([
                'filesId'   => ['required', 'array'],
                'filesId.*' => ['required', 'string', 'exists:files,id'],
            ]);
            $files = File::whereIn('id', $validatedData['filesId'])->get();
            if ($files->contains(fn (File $file): bool => $file->mime_type === 'folder')) {
                throw ValidationException::withMessages(['filesId' => __('validation.upload_folder')]);
            }
            if ($imageOnly && $files->contains(fn (File $file): bool => ! \in_array($file->mime_type, self::IMAGE_MIME_TYPES, true))) {
                throw ValidationException::withMessages(['filesId' => __('validation.upload_image')]);
            }
            // Melampirkan berkas membuka aksesnya lewat dokumen tujuan, jadi hanya berkas yang sudah boleh dibuka.
            $user   = $request->user();
            $branch = $request->hasSession() ? $request->session()->get('currentBranch') : null;
            // Satu kali per berkas per request: hook `created` mengulang `filesId` untuk tiap model, saat berkas sudah terlampir.
            $approved = $request->attributes->get('approvedFileIds', []);
            abort_if($user !== null && $files->contains(
                fn (File $file): bool => ! \in_array($file->id, $approved, true)
                    && (FileAccess::isSignature($file) || ! FileAccess::allows($file, $user, $branch)),
            ), 404);
            $request->attributes->set('approvedFileIds', [...$approved, ...$files->modelKeys()]);
            $files->each(function ($file) use ($onUploadedFile) {
                $onUploadedFile($file);
            });
        } elseif ($request->has('files')) {
            $validatedData = $request->validate([
                'files'      => ['required', 'array'],
                'files.*'    => ['required', 'file', 'max:10240', new SafeUpload, ...($imageOnly ? ['mimetypes:' . implode(',', self::IMAGE_MIME_TYPES)] : [])],
                'isPublic'   => ['required', 'array'],
                'isPublic.*' => ['required'],
                'name'       => ['required', 'array'],
                'name.*'     => ['required', 'string', 'max:255'],
            ], [
                // Berkas di atas `upload_max_filesize` PHP tidak sampai ke aplikasi; pesan bawaan "gagal diunggah" tidak menjelaskan sebabnya.
                'files.*.uploaded' => __('core/form.upload_dialog.too_large', [
                    'name' => ':attribute',
                    'max'  => Number::fileSize(min(10240 * 1024, UploadedFile::getMaxFilesize())),
                ]),
            ]);
            // `name` dan `isPublic` dibaca menurut indeks berkas; diperiksa sebelum satu berkas pun disimpan.
            foreach (array_keys($validatedData['files']) as $key) {
                if (! isset($validatedData['name'][$key], $validatedData['isPublic'][$key])) {
                    throw ValidationException::withMessages(['files' => __('validation.upload_incomplete')]);
                }
            }
            // Folder = parent nested-set. Insert ke parent ber-rgt rendah
            // meng-shift seluruh subtree kanan (O(n) update) → lambat untuk
            // tabel besar. Draft upload pakai $useFolder=false agar file
            // ditambahkan sebagai root (append ujung, tanpa shift massal).
            $parentId = null;
            if ($useFolder) {
                $folder = File::firstOrCreate([
                    'name'      => $folderName,
                    'mime_type' => 'folder',
                ]);
                $parentId = $folder->id;
            }
            foreach ($validatedData['files'] as $key => $file) {
                $extension = $file->getClientOriginalExtension();
                $file      = File::create([
                    'name'          => \strlen(trim($validatedData['name'][$key])) > 0 ? $validatedData['name'][$key] : str_replace(".$extension", '', $file->getClientOriginalName()),
                    'path'          => $file->store('files'),
                    'is_public'     => $validatedData['isPublic'][$key] == 'true',
                    'extension'     => $extension,
                    'mime_type'     => $file->getMimeType(),
                    'user_id'       => $request->user()->id,
                    'created_by_id' => $request->user()->id,
                    'parent_id'     => $parentId,
                    ...$defaultValue,
                ]);
                $onUploadedFile($file);
            }
        }
    }
}
