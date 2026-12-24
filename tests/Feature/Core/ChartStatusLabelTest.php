<?php

namespace Tests\Feature\Core;

use App\Services\Core\ChartService;
use PHPUnit\Framework\Attributes\Test;
use ReflectionMethod;
use Tests\TestCase;

/** Label status pada grafik dashboard tidak boleh berupa kunci mentah (T-LANG-1). */
class ChartStatusLabelTest extends TestCase {
    #[Test]
    public function value_trans_di_subfolder_lang_diterjemahkan(): void {
        app()->setLocale('id');
        $resolve = new ReflectionMethod(ChartService::class, 'resolveGroupLabels');
        $label   = fn (string $valueTrans) => $resolve->invoke(app(ChartService::class), ['["new"]'], ['type' => 'formStatus', 'valueTrans' => $valueTrans], false)[0];

        $this->assertSame('Baru', $label('helpdesk.ticket.status.options'));
        $this->assertSame('Baru', $label('status'));
    }
}
