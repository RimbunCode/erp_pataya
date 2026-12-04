<?php

namespace Tests\Feature\Finances\Settlement;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Finance Fase 4, Task 6 (Requirement 5.5-5.7): test arsitektur ringan yang gagal bila ada kode di `app/` selain
 * `PaymentAllocationService` yang menulis `payment_allocations`. Alokasi harus selalu berubah bersama `paid_amount`,
 * status, dan jadwal dokumen di bawah kunci, jadi hanya satu berkas yang boleh menulisnya. Pola dan batasnya meniru
 * `LedgerWriteAllowlistTest`: yang dipindai teks sumber, sehingga hanya menangkap bentuk tulis yang wajar.
 *
 * Penulis baru (mis. `finance:backfill-allocations`, Task 9) harus ditambahkan di sini secara sadar.
 */
class PaymentAllocationWriteAllowlistTest extends TestCase {
    private const WRITING_METHODS = 'create|createMany|createQuietly|forceCreate|forceCreateQuietly|insert|insertOrIgnore|insertGetId|insertUsing'
        . '|upsert|firstOrCreate|updateOrCreate|updateOrInsert|make|update|delete|forceDelete|destroy|truncate|increment|decrement|save|saveMany';

    /**
     * Bentuk yang dikenali: pemanggilan statis atau rantai builder atas model, `DB::table('payment_allocations')`, `new`,
     * relasi bernama `allocations`/`paymentAllocations`, penulisan pada variabel yang namanya berakhir `allocation`, dan SQL
     * tulis mentah. Penulisan lewat variabel bernama lain atau lewat pemanggilan dinamis tidak terdeteksi.
     */
    private const WRITE_PATTERN = '/\bPaymentAllocation::(?:(?:' . self::WRITING_METHODS . ')\b|[^;]*?->\s*(?:' . self::WRITING_METHODS . ')\s*\()'
        . '|table\(\s*[\'"]payment_allocations(?:\s+as\s+\w+)?[\'"]\s*\)[^;]*?->\s*(?:' . self::WRITING_METHODS . ')\s*\('
        . '|new\s+PaymentAllocation\b'
        . '|(?:paymentAllocations|allocations)\(\)[^;]*?->\s*(?:' . self::WRITING_METHODS . ')\s*\('
        . '|\$\w*[aA]llocation\s*->\s*(?:forceFill|fill)\b[^;]*?->\s*save(?:Quietly)?\s*\('
        . '|\$\w*[aA]llocation\s*->\s*(?:save|saveQuietly|update|updateQuietly|delete|forceDelete)\s*\('
        . '|\b(?:insert\s+into|update|delete\s+from)\s+[`"]?payment_allocations\b/is';

    /** @var list<string> */
    private const ALLOWED = [
        'Services/Finances/Settlement/PaymentAllocationService.php',
    ];

    /**
     * @return array<string, string> path relatif terhadap `app/` => isi berkas
     */
    private function sources(): array {
        $root     = realpath(__DIR__ . '/../../../../app');
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS));

        $sources = [];
        foreach ($iterator as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $relative           = str_replace('\\', '/', substr($file->getPathname(), \strlen($root) + 1));
            $sources[$relative] = (string) file_get_contents($file->getPathname());
        }

        return $sources;
    }

    public function test_only_the_allocation_service_writes_payment_allocations(): void {
        $writers = array_keys(array_filter($this->sources(), fn (string $source): bool => preg_match(self::WRITE_PATTERN, $source) === 1));
        sort($writers);

        // `assertSame`: penulis di luar allowlist gagal, dan allowlist yang tidak lagi cocok (pola rusak) juga gagal.
        $this->assertSame(self::ALLOWED, $writers, 'Hanya PaymentAllocationService yang boleh menulis payment_allocations.');
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function writeSnippets(): array {
        return [
            'static create'     => ['PaymentAllocation::create($values);'],
            'query forceCreate' => ['PaymentAllocation::query()->forceCreate($values);'],
            'static update'     => ['PaymentAllocation::where("id", $id)->update(["status" => "reversed"]);'],
            'without scopes'    => ['PaymentAllocation::query()->withoutGlobalScopes()->whereKey($id)->delete();'],
            'static destroy'    => ['PaymentAllocation::destroy($ids);'],
            'db insert'         => ["DB::table('payment_allocations')->insert(\$rows);"],
            'db update'         => ["DB::table('payment_allocations')\n    ->where('id', \$id)\n    ->update(['allocated_amount' => 0]);"],
            'db alias delete'   => ["DB::table('payment_allocations as pa')->delete();"],
            'new instance'      => ['$line = new PaymentAllocation;'],
            'relation'          => ['$invoice->allocations()->create($values);'],
            'variable fill'     => ['$allocation->forceFill(["status" => "reversed"])->save();'],
            'variable save'     => ['$allocation->save();'],
            'variable delete'   => ['$paymentAllocation->delete();'],
            'raw sql'           => ["DB::statement('update payment_allocations set status = 1');"],
        ];
    }

    #[DataProvider('writeSnippets')]
    public function test_the_pattern_detects_known_write_forms(string $snippet): void {
        $this->assertSame(1, preg_match(self::WRITE_PATTERN, $snippet), "Tidak terdeteksi: {$snippet}");
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function readSnippets(): array {
        return [
            'db read'        => ["DB::table('payment_allocations')->where('status', 'active')->lockForUpdate()->get();"],
            'model read'     => ['PaymentAllocation::query()->where("payment_entry_id", $id)->orderBy("id")->get();'],
            'constant'       => ['$kind = PaymentAllocation::KIND_INVOICE; $model->update(["kind" => $kind]);'],
            'permissions'    => ['PaymentAllocation::initPermissions();'],
            'later write'    => ["\$sum = DB::table('payment_allocations')->sum('payment_amount');\n\$invoice->update([]);"],
            'service call'   => ['app(PaymentAllocationService::class)->reverse($payment);'],
            'other relation' => ['$entry->schedules()->update(["paid_amount" => 0]);'],
        ];
    }

    #[DataProvider('readSnippets')]
    public function test_the_pattern_ignores_reads(string $snippet): void {
        $this->assertSame(0, preg_match(self::WRITE_PATTERN, $snippet), "Positif palsu: {$snippet}");
    }
}
