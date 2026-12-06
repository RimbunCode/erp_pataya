<?php

namespace App\Http\Controllers\Finances;

use App\Http\Controllers\Core\ModuleSettingController;
use App\Http\Requests\Core\ModuleSettingRequest;
use App\Models\Finances\FinanceSetting;
use App\Services\Core\Setting\ModuleDefaultRulesService;
use App\Services\Core\Setting\SettingsService;
use App\Services\Finances\Ledger\FiscalPeriodService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\RedirectResponse;

class FinanceSettingController extends ModuleSettingController {
    protected function settingKey(): string {
        return 'finance';
    }

    protected function modelClass(): string {
        return FinanceSetting::class;
    }

    /**
     * Mengubah `close_sequential` (penutupan periode berurutan, D-23) atau `enforce_fiscal_period` (penegakan periode)
     * memerlukan izin `close_period` selain izin `write` pada setting (keputusan pemilik produk 6 Desember 2026).
     * Halaman setting mengirim kembali setiap kunci aturan, jadi pemeriksaan hanya berlaku bila nilainya benar-benar
     * berbeda dari yang tersimpan. Izin dibaca dari peran pengguna di database dan harus bukan izin hanya-pembuat.
     *
     * @throws AuthorizationException
     */
    public function update(ModuleSettingRequest $request, SettingsService $settings, ModuleDefaultRulesService $defaultRules): RedirectResponse {
        $data = $request->validated();

        foreach (['close_sequential', 'enforce_fiscal_period'] as $key) {
            if (array_key_exists($key, $data)) {
                $current = (bool) $settings->getForRead(FinanceSetting::class)->{$key};

                if (filter_var($data[$key], FILTER_VALIDATE_BOOLEAN) !== $current) {
                    app(FiscalPeriodService::class)->assertMayChangeClosingControl($request->user());
                }
            }
        }

        return parent::update($request, $settings, $defaultRules);
    }
}
