<?php

namespace Tests\Feature\Core;

use App\Models\User\User;
use BeyondCode\QueryDetector\QueryDetectorMiddleware;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Vite as ViteManager;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Vite;
use PHPUnit\Framework\Attributes\Test;
use ReflectionProperty;
use Tests\TestCase;

class VitePrefetchAuthTest extends TestCase {
    use RefreshDatabase;

    protected function setUp(): void {
        parent::setUp();

        $this->withoutMiddleware([QueryDetectorMiddleware::class]);
    }

    private function currentPrefetchStrategy(): ?string {
        $prop = new ReflectionProperty(ViteManager::class, 'prefetchStrategy');

        return $prop->getValue(Vite::getFacadeRoot());
    }

    private function currentPrefetchConcurrency(): int {
        $prop = new ReflectionProperty(ViteManager::class, 'prefetchConcurrently');

        return $prop->getValue(Vite::getFacadeRoot());
    }

    #[Test]
    public function application_boot_does_not_enable_vite_prefetch_globally(): void {
        $this->assertNull($this->currentPrefetchStrategy());
    }

    #[Test]
    public function guest_request_disables_vite_prefetch_and_authenticated_request_enables_it(): void {
        Route::middleware('web')->get('/_test/vite-prefetch-probe', fn () => response('ok'));

        // Permintaan tamu tidak mengaktifkan prefetch.
        $this->get('/_test/vite-prefetch-probe')->assertOk();
        $this->assertNull($this->currentPrefetchStrategy());

        // Permintaan pengguna yang sudah masuk mengaktifkan prefetch waterfall dengan concurrency 3.
        $user = User::factory()->create();
        $this->actingAs($user)->get('/_test/vite-prefetch-probe')->assertOk();
        $this->assertSame('waterfall', $this->currentPrefetchStrategy());
        $this->assertSame(3, $this->currentPrefetchConcurrency());

        // Permintaan tamu berikutnya di proses yang sama mereset strategi prefetch ke null.
        auth()->logout();
        $this->get('/_test/vite-prefetch-probe')->assertOk();
        $this->assertNull($this->currentPrefetchStrategy());
    }
}
