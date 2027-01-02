<?php

namespace Tests\Feature\Finances;

use App\Http\Requests\Finances\PaymentMethodRequest;
use App\Models\Finances\Account;
use App\Models\Finances\PaymentMethod;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Validator;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\BuildsFinanceFixtures;
use Tests\TestCase;

/**
 * Form Akun mengirim `parent_account`; controller harus menyimpannya ke kolom `parent_id` (bukan kolom yang tidak
 * ada), supaya akun baru masuk ke pohon di bawah induk yang dipilih dan tidak menjadi akun yatim.
 */
class AccountParentTest extends TestCase {
    use BuildsFinanceFixtures, RefreshDatabase;

    private Account $assetRoot;
    private Account $fixedAssetGroup;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpFinanceFixtures();
        $this->assetRoot       = $this->makeGroup('1000', 'Asset', null);
        $this->fixedAssetGroup = $this->makeGroup('1100', 'Asset Tetap', $this->assetRoot);
    }

    private function makeGroup(string $number, string $name, ?Account $parent): Account {
        return Account::create([
            'account_name'   => $name,
            'account_number' => $number,
            'is_group'       => true,
            'root_type'      => 'asset',
            'report_type'    => 'balance_sheet',
            'balance_type'   => 'debit',
            'parent_id'      => $parent?->id,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function sessionWithPermission(): array {
        return [
            'permissions' => [
                Account::class => [
                    0 => [
                        [
                            'model'        => Account::class,
                            'level'        => 0,
                            'only_creator' => false,
                            'permissions'  => ['select' => true, 'read' => true, 'create' => true, 'write' => true],
                        ],
                    ],
                ],
            ],
            'permissions_version' => '0|0|0|0',
            'currentBranch'       => null,
        ];
    }

    private function http(): static {
        return $this
            ->withSession($this->sessionWithPermission())
            ->withCookie('lang', 'en')
            ->actingAs($this->user);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(string $number, Account $parent): array {
        return [
            'account_name'   => 'Aset Tetap',
            'account_number' => $number,
            'account_type'   => 'fixed_asset',
            'balance_type'   => 'debit',
            'parent_account' => ['id' => $parent->id],
        ];
    }

    #[Test]
    public function store_saves_the_selected_parent(): void {
        $this->http()->post(route('accounts.store'), $this->payload('1110', $this->fixedAssetGroup))->assertRedirect();

        $account = Account::where('account_number', '1110')->firstOrFail();

        $this->assertSame($this->fixedAssetGroup->id, $account->parent_id);
        $this->assertSame('asset', $account->root_type);
    }

    #[Test]
    public function update_moves_the_account_to_the_new_parent(): void {
        $account = Account::create([
            'account_name'   => 'Aset Tetap',
            'account_number' => '1110',
            'is_group'       => false,
            'account_type'   => 'fixed_asset',
            'root_type'      => 'asset',
            'report_type'    => 'balance_sheet',
            'balance_type'   => 'debit',
            'parent_id'      => $this->assetRoot->id,
        ]);

        $this->http()
            ->put(route('accounts.update', $account), ['id' => $account->id, ...$this->payload('1110', $this->fixedAssetGroup)])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $this->assertSame($this->fixedAssetGroup->id, $account->fresh()->parent_id);
    }

    #[Test]
    public function the_parent_must_be_a_group_that_is_not_below_the_account(): void {
        $leaf  = $this->makeAccount('1101', 'Kendaraan');
        $child = $this->makeGroup('1110', 'Mesin', $this->fixedAssetGroup);

        $this->http()->post(route('accounts.store'), $this->payload('1102', $leaf))->assertSessionHasErrors('parent_account.id');
        $this->http()->put(route('accounts.update', $this->fixedAssetGroup), $this->payload('1100', $child))->assertSessionHasErrors('parent_account.id');
    }

    #[Test]
    public function a_root_account_can_be_saved_without_a_parent(): void {
        $payload = $this->payload('1000', $this->assetRoot);
        unset($payload['parent_account']);
        $payload['account_type'] = null;
        $payload['is_group']     = true;

        $this->http()->put(route('accounts.update', $this->assetRoot), $payload)->assertSessionHasNoErrors();

        $this->assertSame(['asset', null], [$this->assetRoot->fresh()->root_type, $this->assetRoot->fresh()->parent_id]);
    }

    #[Test]
    public function only_a_listed_account_type_can_be_saved(): void {
        $this->http()->post(route('accounts.store'), [...$this->payload('1103', $this->fixedAssetGroup), 'account_type' => 'bukan_jenis'])
            ->assertSessionHasErrors('account_type');
        $this->http()->post(route('accounts.store'), $this->payload('1104', $this->fixedAssetGroup))->assertSessionHasNoErrors();
    }

    #[Test]
    public function the_default_account_of_a_payment_method_cannot_be_disabled(): void {
        $account = Account::create([
            'account_name' => 'Kas', 'account_number' => '1120', 'parent_id' => $this->fixedAssetGroup->id,
            'root_type'    => 'asset', 'report_type' => 'balance_sheet',
        ]);
        PaymentMethod::create(['name' => 'Tunai', 'default_account_id' => $account->id]);

        $this->http()->put(route('accounts.update', $account), ['id' => $account->id, ...$this->payload('1120', $this->fixedAssetGroup), 'is_disabled' => true])
            ->assertSessionHasErrors('is_disabled');
        $this->assertFalse($account->fresh()->is_disabled);
    }

    #[Test]
    public function a_balance_sheet_root_account_keeps_its_cash_flow_category_when_updated(): void {
        $payload = $this->payload('1000', $this->assetRoot);
        unset($payload['parent_account']);

        $this->http()->put(route('accounts.update', $this->assetRoot), [...$payload, 'account_type' => null, 'is_group' => true, 'cash_flow_category' => 'operating'])
            ->assertSessionHasNoErrors();
    }

    #[Test]
    public function a_disabled_account_cannot_become_a_payment_method_default(): void {
        $account = Account::create([
            'account_name' => 'Kas Mati', 'account_number' => '1130', 'parent_id' => $this->fixedAssetGroup->id,
            'root_type'    => 'asset', 'report_type' => 'balance_sheet', 'is_disabled' => true,
        ]);
        $rules = PaymentMethodRequest::create('/', 'POST')->rules();

        $this->assertTrue(Validator::make(['name' => 'Tunai', 'default_account' => ['id' => $account->id]], $rules)->errors()->has('default_account.id'));
    }
}
