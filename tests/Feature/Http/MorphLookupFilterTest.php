<?php

namespace Tests\Feature\Http;

use App\Models\Finances\PaymentSchedule;
use App\Models\Finances\SalesInvoice;
use App\Models\Model as AppModel;
use App\Services\Core\PermissionChecker;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model as EloquentModel;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsFinanceFixtures;
use Tests\TestCase;

/**
 * Child morph BER-LinkModel: punya kolom sensitif `price` (non-linkable) yang
 * HARUS tersaring walau morph child tak bisa di-prune di SELECT.
 */
class MorphDocStub extends AppModel {
    use HasUlids;

    protected $table               = 'morph_docs';
    protected $guarded             = ['id'];
    public $timestamps             = false;
    protected array $configColumns = [
        'price'  => [], // non-linkable → tak pernah keluar
        'secret' => ['linkable' => true, 'visibleFor' => [MorphDocStub::class, 'update']], // butuh izin
        'note'   => ['linkable' => true], // linkable tanpa izin khusus: keluar bila diminta
    ];

    public static function templateLink() {
        return ':code';
    }
}

/**
 * Child morph ASING: model Eloquent biasa TANPA getColumns (bukan LinkModel).
 * Fail-closed → seluruh relasi morph harus dibuang dari response.
 */
class MorphAlienStub extends EloquentModel {
    use HasUlids;

    protected $table   = 'morph_aliens';
    protected $guarded = [];
    public $timestamps = false;
}

/**
 * Induk dengan relasi morphTo `document`.
 */
class MorphHolderStub extends AppModel {
    use HasUlids;

    protected $table               = 'morph_holders';
    protected $guarded             = ['id'];
    public $timestamps             = false;
    protected array $configColumns = [
        'document' => ['show' => true],
    ];

    public function document(): MorphTo {
        return $this->morphTo('document', 'document_type', 'document_id');
    }

    public static function templateLink() {
        return ':name';
    }
}

/**
 * Induk dengan relasi morphTo bernama camelCase dan kolom tipe berprefiks lain
 * (bentuk yang sama dengan `PaymentSchedule::referenceTo`): kunci serialisasi
 * `reference_to` tidak sama dengan prefiks kolom tipe `scheduleable_type`.
 */
class MorphScheduleStub extends AppModel {
    use HasUlids;

    protected $table               = 'morph_schedules';
    protected $guarded             = ['id'];
    public $timestamps             = false;
    protected array $configColumns = [
        'referenceTo' => ['show' => true],
    ];

    public function referenceTo(): MorphTo {
        return $this->morphTo('referenceTo', 'scheduleable_type', 'scheduleable_id');
    }

    public static function templateLink() {
        return ':name';
    }
}

/**
 * Child morph plural (morphMany) BER-LinkModel: punya kolom non-templateLink
 * `is_main` yang HARUS bisa keluar lewat `fields` dot-notation, sama spt
 * relasi biasa (HasMany) — beda dari morphTo, class child DI SINI fixed.
 */
class MorphBranchStub extends AppModel {
    use HasUlids;

    protected $table               = 'morph_branches';
    protected $guarded             = ['id'];
    public $timestamps             = false;
    protected array $configColumns = [
        'is_main' => ['linkable' => true],
        'owner'   => ['ignore' => true],
    ];

    public static function templateLink() {
        return ':name';
    }

    public function owner() {
        return $this->morphTo();
    }
}

/**
 * Induk dengan relasi morphMany `branches` (analog Customer::branches()).
 */
class MorphOwnerStub extends AppModel {
    use HasUlids;

    protected $table               = 'morph_owners';
    protected $guarded             = ['id'];
    public $timestamps             = false;
    protected array $configColumns = [
        'branches',
    ];

    public static function templateLink() {
        return ':name';
    }

    public function branches(): MorphMany {
        return $this->morphMany(MorphBranchStub::class, 'owner');
    }
}

class MorphLookupFilterTest extends TestCase {
    use BuildsFinanceFixtures;
    use RefreshDatabase;

    protected function setUp(): void {
        parent::setUp();
        $this->withoutMiddleware();

        Schema::create('morph_docs', function ($t): void {
            $t->ulid('id')->primary();
            $t->string('code')->nullable();
            $t->string('price')->nullable();
            $t->string('secret')->nullable();
            $t->string('note')->nullable();
        });
        Schema::create('morph_aliens', function ($t): void {
            $t->ulid('id')->primary();
            $t->string('secret_alien')->nullable();
        });
        Schema::create('morph_holders', function ($t): void {
            $t->ulid('id')->primary();
            $t->string('name')->nullable();
            $t->string('document_type')->nullable();
            $t->string('document_id')->nullable();
        });
        Schema::create('morph_schedules', function ($t): void {
            $t->ulid('id')->primary();
            $t->string('name')->nullable();
            $t->string('scheduleable_type')->nullable();
            $t->string('scheduleable_id')->nullable();
        });
        Schema::create('morph_owners', function ($t): void {
            $t->ulid('id')->primary();
            $t->string('name')->nullable();
        });
        Schema::create('morph_branches', function ($t): void {
            $t->ulid('id')->primary();
            $t->string('name')->nullable();
            $t->boolean('is_main')->default(false);
            $t->string('owner_type')->nullable();
            $t->string('owner_id')->nullable();
        });
    }

    private function lookup(array $body) {
        $this->app->instance(PermissionChecker::class, new PermissionChecker([]));

        return $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->postJson(route('model'), [...$body, 'model' => MorphHolderStub::class]);
    }

    private function lookupOwner(array $body) {
        $this->app->instance(PermissionChecker::class, new PermissionChecker([]));

        return $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->postJson(route('model'), [...$body, 'model' => MorphOwnerStub::class]);
    }

    public function test_morph_many_relation_column_reachable_via_with_and_fields(): void {
        $owner = MorphOwnerStub::create(['name' => 'Owner']);
        MorphBranchStub::create(['name' => 'Branch A', 'is_main' => true, 'owner_type' => MorphOwnerStub::class, 'owner_id' => $owner->id]);

        $row = $this->lookupOwner([
            'search' => 'Owner',
            'with'   => ['branches'],
            'fields' => ['branches.is_main'],
        ])->json('data.0') ?? [];

        $this->assertArrayHasKey('branches', $row);
        $this->assertIsArray($row['branches']);
        $this->assertArrayHasKey('is_main', $row['branches'][0]);
        $this->assertEquals(1, $row['branches'][0]['is_main']);
    }

    public function test_morph_many_relation_non_linkable_column_stays_filtered(): void {
        $owner = MorphOwnerStub::create(['name' => 'Owner2']);
        MorphBranchStub::create(['name' => 'Branch B', 'is_main' => false, 'owner_type' => MorphOwnerStub::class, 'owner_id' => $owner->id]);

        $row = $this->lookupOwner([
            'search' => 'Owner2',
            'with'   => ['branches'],
            'fields' => [],
        ])->json('data.0') ?? [];

        $this->assertArrayHasKey('branches', $row);
        // is_main linkable tapi tak diminta via fields → tersaring, name (templateLink) lolos.
        $this->assertArrayHasKey('name', $row['branches'][0]);
        $this->assertArrayNotHasKey('is_main', $row['branches'][0]);
    }

    public function test_morph_child_sensitive_column_filtered_from_response(): void {
        // HasUlids auto-generate id → ambil id hasil create untuk FK morph holder.
        $doc = MorphDocStub::create(['code' => 'DOC-1', 'price' => '9999']);
        MorphHolderStub::create(['name' => 'Holder', 'document_type' => MorphDocStub::class, 'document_id' => $doc->id]);

        $row = $this->lookup(['fields' => ['document', 'document.code']])->json('data.0') ?? [];

        $this->assertArrayHasKey('document', $row);
        $this->assertIsArray($row['document']);
        // Kolom aman child (code/templateLink) lolos; price (non-linkable) tersaring.
        $this->assertArrayHasKey('code', $row['document']);
        $this->assertArrayNotHasKey('price', $row['document']);
    }

    public function test_alien_morph_class_relation_dropped_fail_closed(): void {
        $alien = MorphAlienStub::create(['secret_alien' => 'TOPSECRET']);
        MorphHolderStub::create(['name' => 'Holder2', 'document_type' => MorphAlienStub::class, 'document_id' => $alien->id]);

        $row = $this->lookup(['fields' => ['document']])->json('data.0') ?? [];

        // Class morph tanpa getColumns → seluruh relasi document dibuang.
        $this->assertArrayNotHasKey('document', $row);
    }

    private function lookupSchedule(array $body) {
        $this->app->instance(PermissionChecker::class, new PermissionChecker([]));

        return $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->postJson(route('model'), [...$body, 'model' => MorphScheduleStub::class]);
    }

    public function test_morph_relation_with_other_prefixed_type_column_is_filtered(): void {
        $doc = MorphDocStub::create(['code' => 'DOC-2', 'price' => '9999']);
        MorphScheduleStub::create(['name' => 'Jadwal', 'scheduleable_type' => MorphDocStub::class, 'scheduleable_id' => $doc->id]);

        foreach ([['fields' => ['reference_to']], ['with' => ['reference_to']], ['fields' => ['reference_to', 'reference_to.code']]] as $body) {
            $row = $this->lookupSchedule($body)->json('data.0') ?? [];

            $this->assertArrayHasKey('reference_to', $row);
            $this->assertIsArray($row['reference_to']);
            $this->assertArrayHasKey('code', $row['reference_to']);
            $this->assertArrayNotHasKey('price', $row['reference_to']);
        }
    }

    public function test_morph_relation_with_other_prefixed_type_column_respects_visible_for(): void {
        $doc = MorphDocStub::create(['code' => 'DOC-3', 'price' => '9999', 'secret' => 'RAHASIA', 'note' => 'CATATAN']);
        MorphScheduleStub::create(['name' => 'Jadwal3', 'scheduleable_type' => MorphDocStub::class, 'scheduleable_id' => $doc->id]);

        $row = $this->lookupSchedule(['fields' => ['reference_to', 'reference_to.secret', 'reference_to.note']])->json('data.0') ?? [];

        $this->assertArrayHasKey('code', $row['reference_to']);
        $this->assertSame('CATATAN', $row['reference_to']['note'], 'kontrol positif: kolom linkable yang diminta keluar');
        $this->assertArrayNotHasKey('secret', $row['reference_to']);
        $this->assertArrayNotHasKey('price', $row['reference_to']);
    }

    public function test_morph_relation_with_other_prefixed_type_column_and_alien_class_is_dropped(): void {
        $alien = MorphAlienStub::create(['secret_alien' => 'TOPSECRET']);
        MorphScheduleStub::create(['name' => 'Jadwal2', 'scheduleable_type' => MorphAlienStub::class, 'scheduleable_id' => $alien->id]);

        $row = $this->lookupSchedule(['fields' => ['reference_to']])->json('data.0') ?? [];

        $this->assertArrayNotHasKey('reference_to', $row);
    }

    private function lookupReal(string $model, array $body) {
        // Jadwal pembayaran hanya keluar bagi pengguna yang boleh `select` dokumen induknya (tugas lanjutan SEC-4, 10
        // Desember 2026); yang diuji di sini penyaringan kolom, jadi izin atas Sales Invoice diberikan.
        $this->app->instance(PermissionChecker::class, new PermissionChecker([
            SalesInvoice::class => [0 => [['model' => SalesInvoice::class, 'level' => 0, 'only_creator' => false, 'permissions' => ['select' => true]]]],
        ]));

        return $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->postJson(route('model'), [...$body, 'model' => $model]);
    }

    /**
     * @return list<string>
     */
    private function sensitiveInvoiceColumns(): array {
        return ['paid_amount', 'outstanding_amount', 'tax_breakdown', 'additional_data', 'external_note', 'created_by_id', 'created_by', 'amount'];
    }

    public function test_payment_schedule_reference_to_only_returns_safe_invoice_columns(): void {
        $this->setUpFinanceFixtures([SalesInvoice::class, PaymentSchedule::class]);
        $invoice = $this->makeUnpaidSalesInvoice(1000);

        foreach ([['fields' => ['reference_to']], ['with' => ['reference_to']]] as $body) {
            $row = $this->lookupReal(PaymentSchedule::class, $body)->json('data.0') ?? [];

            $this->assertArrayHasKey('reference_to', $row);
            $this->assertSame($invoice->id, $row['reference_to']['id']);
            $this->assertArrayHasKey('code', $row['reference_to']);
            foreach ($this->sensitiveInvoiceColumns() as $column) {
                $this->assertArrayNotHasKey($column, $row['reference_to'], $column);
            }
        }
    }

    public function test_sales_invoice_nested_payment_schedule_reference_to_only_returns_safe_invoice_columns(): void {
        $this->setUpFinanceFixtures([SalesInvoice::class, PaymentSchedule::class]);
        $invoice = $this->makeUnpaidSalesInvoice(1000);

        $row = $this->lookupReal(SalesInvoice::class, [
            'search' => $invoice->code,
            'with'   => ['paymentSchedules', 'paymentSchedules.referenceTo'],
        ])->json('data.0') ?? [];

        $this->assertArrayHasKey('payment_schedules', $row);
        $child = $row['payment_schedules'][0]['reference_to'] ?? null;
        $this->assertIsArray($child);
        $this->assertArrayHasKey('code', $child);
        foreach ($this->sensitiveInvoiceColumns() as $column) {
            $this->assertArrayNotHasKey($column, $child, $column);
        }
    }
}
