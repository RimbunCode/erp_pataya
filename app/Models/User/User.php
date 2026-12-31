<?php

namespace App\Models\User;

// use Illuminate\Contracts\Auth\MustVerifyEmail;

use App\Casts\FormStatusCast;
use App\Enums\FormStatus;
use App\Models\Core\Branch;
use App\Models\Core\Dashboard;
use App\Models\Core\Desk;
use App\Models\Core\File;
use App\Notifications\UserInvitedNotification;
use App\Services\Core\Notification\NotifyUser;
use App\Traits\DataTable;
use App\Traits\LinkModel;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable {
    /** @use HasFactory<UserFactory> */
    use DataTable, HasFactory, HasUlids, LinkModel, Notifiable, SoftDeletes;

    public $translateKey         = 'user.user';
    public string $formComponent = 'Users/ManageUsers/Form';
    protected $guarded           = ['id'];
    protected $appends           = ['picture', 'has_signature'];

    protected static function extraPermissions(): array {
        return ['manage_roles', 'manage_branches'];
    }

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'signature_file_id', // NFR3: tidak bocor di response API umum (mis. daftar user)
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array {
        return [
            'email_verified_at' => 'datetime',
            'email_changed_at'  => 'datetime',
            'password'          => 'hashed',
            'status'            => FormStatusCast::class,
            'birthdate'         => 'datetime',
        ];
    }

    /** Diundang dan belum punya kredensial: hanya tautan undangan yang boleh mengaktifkannya (SEC-12). */
    public function isAwaitingActivation(): bool {
        return $this->status === FormStatus::INVITED && $this->password === null;
    }

    /** Email diganti dan alamat baru belum diverifikasi: belum boleh dipakai sebagai bukti identitas. */
    public function hasUnverifiedEmailChange(): bool {
        return $this->email_changed_at !== null && $this->email_verified_at === null;
    }

    /** Kebalikan `hasUnverifiedEmailChange()` untuk query (mis. pencarian akun penerima tautan reset). */
    public static function excludeUnverifiedEmailChange(Builder|QueryBuilder $query): void {
        $query->where(fn ($accounts) => $accounts->whereNull('email_changed_at')->orWhereNotNull('email_verified_at'));
    }

    public static function templateLink() {
        return ':name';
    }

    protected static function booted(): void {
        // Kirim UserInvitedNotification hanya saat status BARU transisi
        // MASUK ke INVITED — bukan setiap update selagi status sudah
        // INVITED (mis. user melengkapi profil sebelum setup password).
        // created/updated dipisah (bukan saved() tunggal + wasChanged()):
        // wasChanged('status') tidak reliable true untuk model yang baru
        // dibuat di project ini (kemungkinan terkait perbandingan instance
        // enum pada FormStatusCast), jadi status pada create dicek langsung.
        static::created(function (self $user) {
            if ($user->status === FormStatus::INVITED) {
                app(NotifyUser::class)->send($user, new UserInvitedNotification);
            }
        });

        static::updated(function (self $user) {
            if ($user->wasChanged('status') && $user->status === FormStatus::INVITED) {
                app(NotifyUser::class)->send($user, new UserInvitedNotification);
            }
        });
    }

    protected array $configColumns = [
        'picture' => [
            'show'      => true,
            'order'     => 1,
            'type'      => 'image',
            'width'     => 'fit',
            'dependsOn' => ['image', 'avatar_url'],
        ],
        'name' => [
            'show'   => true,
            'order'  => 0,
            'isLink' => true,
        ],
        'username' => [
            'show'  => true,
            'order' => 2,
        ],
        'email' => [
            'show'  => true,
            'order' => 3,
        ],
        'status' => [
            'show'  => true,
            'order' => 4,
        ],
        'defaultBranch' => [
            'groupable' => true,
        ],
        'image' => [
            'ignore' => true,
        ],
        'email_changed_at' => [
            'ignore' => true,
        ],
        'avatar_url' => [
            'ignore' => true,
        ],
        'signature_file_id' => [
            'ignore' => true,
        ],
        'has_signature' => [
            'ignore' => true,
            // Append bertipe atribut wajib menyebut kolom DB sumbernya,
            // supaya DataTable tahu kolom apa yang harus ikut di-select
            // (lihat DataTableConfigValidator Rule 1).
            'dependsOn' => ['signature_file_id'],
        ],
    ];

    protected function getPictureAttribute() {
        return $this->image ?: $this->avatar_url;
    }

    public function defaultBranch() {
        return $this->belongsTo(Branch::class, 'default_branch_id');
    }

    public function defaultDesk() {
        return $this->belongsTo(Desk::class, 'default_desk_id');
    }

    public function roles() {
        return $this->belongsToMany(Role::class, 'user_role', 'user_id', 'role_id');
    }

    /** Peran yang berlaku: peran nonaktif tidak memberi izin maupun hak menyetujui. */
    public function activeRoles() {
        return $this->roles()->where('roles.is_disabled', false);
    }

    public function idRoles() {
        return $this->belongsToMany(Role::class, 'user_role', 'user_id', 'role_id')
            ->select('roles.id');
    }

    public function branches() {
        return $this->belongsToMany(Branch::class, 'user_branch', 'user_id', 'branch_id');
    }

    public function dashboards() {
        return $this->belongsToMany(Dashboard::class, 'user_dashboards', 'user_id', 'dashboard_id')
            ->withPivot('order')
            ->orderByPivot('order');
    }

    public function providers() {
        return $this->hasMany(UserProvider::class, 'user_id');
    }

    public function signatureFile() {
        return $this->belongsTo(File::class, 'signature_file_id');
    }

    /**
     * Keberadaan tanda tangan sebagai boolean, untuk frontend.
     *
     * `signature_file_id` sendiri ada di `$hidden` supaya tidak ikut
     * ter-serialize di endpoint daftar user (NFR3). Halaman profil tetap
     * perlu tahu apakah tanda tangan ada untuk memilih pratinjau atau
     * placeholder, dan itu cukup dijawab boolean tanpa membocorkan id
     * berkasnya.
     */
    protected function getHasSignatureAttribute(): bool {
        return $this->signature_file_id !== null;
    }
}
