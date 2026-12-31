<?php

namespace Tests\Feature\Http;

use App\Http\Requests\BaseFormRequest;
use App\Models\Core\Branch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Cabang sesi hanya disisipkan saat membuat: mengubah dokumen tidak memindahkan cabangnya. */
class BranchNotRetaggedOnUpdateTest extends TestCase {
    use RefreshDatabase;

    /** @return array<string, array{0: string, 1: bool}> */
    public static function methods(): array {
        return ['POST' => ['POST', true], 'PUT' => ['PUT', false], 'PATCH' => ['PATCH', false]];
    }

    #[DataProvider('methods')]
    public function test_the_session_branch_is_added_only_when_creating(string $method, bool $tagged): void {
        session(['currentBranch' => Branch::create(['name' => 'Utama', 'code' => 'UT'])->id]);
        $request = new class extends BaseFormRequest {};
        $request->setMethod($method);
        $request->setValidator(Validator::make([], []));

        $this->assertSame($tagged, array_key_exists('branch_id', $request->validated()));
    }
}
