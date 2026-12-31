<?php

namespace Tests\Feature\DataTable;

use App\Models\Scopes\DataTableScope;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/** QA RT35B-1. */
class ListingRequestShapeTest extends TestCase {
    /** @return array<string, array{array<string, mixed>}> */
    public static function invalid(): array {
        return [
            'sort objek'          => [['sort' => ['branch.shipping_street' => 'asc']]],
            'groupPath array'     => [['groupPath' => ['a']]],
            'search array'        => [['search' => ['a']]],
            'group bersarang'     => [['group' => [['column' => ['a']]]]],
            'group objek tunggal' => [['group' => ['column' => ['a']]]],
        ];
    }

    /** @param array<string, mixed> $input */
    #[DataProvider('invalid')]
    public function test_wrong_shape_is_422(array $input): void {
        try {
            DataTableScope::assertRequestShape(new Request($input));
            $this->fail('Seharusnya ditolak.');
        } catch (HttpException $e) {
            $this->assertSame(422, $e->getStatusCode());
        }
    }

    public function test_frontend_shapes_pass(): void {
        foreach ([[], ['sort' => null, 'group' => 'a,b'], ['group' => ['a']], ['group' => [['column' => 'a', 'range' => null]]]] as $input) {
            DataTableScope::assertRequestShape(new Request($input));
        }
        $this->addToAssertionCount(1);
    }
}
