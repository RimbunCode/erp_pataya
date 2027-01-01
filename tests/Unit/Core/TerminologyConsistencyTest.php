<?php

namespace Tests\Unit\Core;

use App\Models\Core\ApprovalScheme;
use App\Models\Core\EmailTemplate;
use App\Models\Core\Log;
use App\Models\Core\PrintTemplate;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;

/**
 * Menjaga penyeragaman istilah UIX-12 dan UIX-19 (docs/istilah.md):
 * - Kunci `core/default_label.php` seimbang di id dan en, termasuk nama modul di /logs.
 * - Tombol dan judul dialog pembuatan memakai bentuk tunggal yang sama (`X Baru` / `New X`).
 * - Istilah inti tidak kembali campur bahasa.
 * - Kolom nama modul pada Log, PrintTemplate, EmailTemplate, ApprovalScheme memakai `defaultLabel`.
 */
class TerminologyConsistencyTest extends TestCase {
    public function test_kunci_default_label_seimbang_antara_id_dan_en(): void {
        $root = dirname(__DIR__, 3);
        $id   = require "{$root}/lang/id/core/default_label.php";
        $en   = require "{$root}/lang/en/core/default_label.php";

        $this->assertEqualsCanonicalizing(array_keys($id), array_keys($en));
        $this->assertSame('Work Order (Lama)', $id['work_order_lama']);
        $this->assertSame('Work Order (Legacy)', $en['work_order_lama']);

        // Nama modul (`Permission::name`) berbentuk jamak.
        foreach (['customers', 'suppliers', 'items', 'item_variants', 'payment_schedules', 'branches', 'warehouses', 'units', 'users', 'roles'] as $slug) {
            $this->assertArrayHasKey($slug, $id);
            $this->assertArrayHasKey($slug, $en);
        }
    }

    public function test_tombol_dan_dialog_pembuatan_mengikuti_pola_tunggal(): void {
        $root = dirname(__DIR__, 3);
        $it   = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("{$root}/lang/en"));

        $checked = 0;

        foreach ($it as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $rel = substr($file->getPathname(), strlen("{$root}/lang/en") + 1);
            $en  = require $file->getPathname();
            $id  = require "{$root}/lang/id/{$rel}";

            if (! is_array($en) || ! is_array($id)) {
                continue;
            }

            if (isset($en['add'], $en['new']) && is_string($en['add']) && is_string($en['new'])) {
                $this->assertSame($en['new'], $en['add'], "lang/en/{$rel}: add harus sama dengan new.");
                $this->assertStringStartsWith('New ', $en['add'], "lang/en/{$rel}: add harus berpola 'New X'.");
                $this->assertDoesNotMatchRegularExpression('/s$/', $en['add'], "lang/en/{$rel}: add harus bentuk tunggal.");

                $this->assertSame($id['new'], $id['add'], "lang/id/{$rel}: add harus sama dengan new.");
                $this->assertStringEndsWith(' Baru', $id['add'], "lang/id/{$rel}: add harus berpola 'X Baru'.");
                $this->assertStringStartsNotWith('Tambah ', $id['add'], "lang/id/{$rel}: add tidak boleh diawali 'Tambah '.");

                $checked++;
            }
        }

        $this->assertGreaterThan(30, $checked);
    }

    public function test_istilah_inti_dan_campur_bahasa_sudah_seragam(): void {
        $root = dirname(__DIR__, 3);

        $itemId = require "{$root}/lang/id/inventory/item.php";
        $itemEn = require "{$root}/lang/en/inventory/item.php";
        $this->assertSame('Kode Barang', $itemId['columns']['code']);
        $this->assertSame('Item Code', $itemEn['columns']['code']);
        $this->assertSame('Satuan Bawaan', $itemId['columns']['default_unit']);

        $quotId = require "{$root}/lang/id/crm/quotation.php";
        $quotEn = require "{$root}/lang/en/crm/quotation.php";
        $this->assertSame('Kode Barang', $quotId['columns']['part_no']);
        $this->assertSame('Item Code', $quotEn['columns']['part_no']);
        $this->assertSame('Pelanggan', $quotId['columns']['customer']);

        $oppId = require "{$root}/lang/id/crm/opportunity.php";
        $this->assertSame('Pelanggan', $oppId['columns']['customer']);

        $irId = require "{$root}/lang/id/purchase/itemRequest.php";
        $this->assertSame('Gudang', $irId['filters']['warehouse']);
        $this->assertSame('Cabang', $irId['filters']['branch']);
        $this->assertSame('Barang', $irId['columns']['item']);

        $reportId = require "{$root}/lang/id/report.php";
        $this->assertSame('Pemasok', $reportId['filter']['supplier']);
        $this->assertSame('Faktur', $reportId['columns']['invoice_code']);
        $this->assertSame('Kode Barang', $reportId['columns']['item_code']);
        $this->assertSame('Laporan Sales Invoice', $reportId['sales_invoice']['title']);
        $this->assertSame('Laporan Purchase Invoice', $reportId['purchase_invoice']['title']);

        $dashEn = require "{$root}/lang/en/core/dashboard.php";
        $this->assertSame('Share with Role/User', $dashEn['share_role_user']);
    }

    public function test_kolom_nama_model_memakai_default_label(): void {
        $targets = [
            Log::class            => 'loggable_type_label',
            PrintTemplate::class  => 'name_model',
            EmailTemplate::class  => 'name_model',
            ApprovalScheme::class => 'name_model',
        ];

        foreach ($targets as $modelClass => $column) {
            $props = (new ReflectionClass($modelClass))->getDefaultProperties();
            $this->assertArrayHasKey('configColumns', $props, "{$modelClass} tidak punya configColumns.");
            $this->assertTrue(
                $props['configColumns'][$column]['defaultLabel'] ?? false,
                "{$modelClass}::\$configColumns['{$column}']['defaultLabel'] harus true.",
            );
        }
    }
}
