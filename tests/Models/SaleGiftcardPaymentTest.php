<?php

namespace Tests\Models;

use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use App\Models\Giftcard;
use App\Models\Sale;
use App\Models\Item;
use App\Models\Item_quantity;
use Config\Constants;

class SaleGiftcardPaymentTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $refresh     = true;
    protected $namespace    = null;

    protected Giftcard $giftcardModel;
    protected Sale $saleModel;
    protected Item $itemModel;
    protected Item_quantity $itemQuantityModel;

    protected function setUp(): void
    {
        parent::setUp();
        $this->giftcardModel = model(Giftcard::class);
        $this->saleModel = model(Sale::class);
        $this->itemModel = model(Item::class);
        $this->itemQuantityModel = model(Item_quantity::class);
    }

    private function createGiftcard(string $number, float $value): int
    {
        $giftcardData = [
            'giftcard_number' => $number,
            'value' => $value,
            'deleted' => 0,
            'record_time' => date('Y-m-d H:i:s'),
        ];

        $this->giftcardModel->save_value($giftcardData);
        return $giftcardData['giftcard_id'];
    }

    private function createTestItem(): int
    {
        $builder = $this->db->table('items');
        $itemData = [
            'name' => 'Test Item',
            'category' => 'Test',
            'cost_price' => 10.00,
            'unit_price' => 20.00,
            'reorder_level' => 0,
            'receiving_quantity' => 1,
            'allow_alt_description' => 0,
            'is_serialized' => 0,
            'deleted' => 0,
            'custom1' => '',
            'custom2' => '',
            'custom3' => '',
            'custom4' => '',
            'custom5' => '',
            'custom6' => '',
            'custom7' => '',
            'custom8' => '',
            'custom9' => '',
            'custom10' => '',
        ];
        $builder->insert($itemData);
        $itemId = $this->db->insertID();

        $quantityBuilder = $this->db->table('item_quantities');
        $quantityBuilder->insert([
            'item_id' => $itemId,
            'location_id' => 1,
            'quantity' => 100,
        ]);

        return $itemId;
    }

    private function getGiftcardPaymentType(string $giftcardNumber): string
    {
        return 'Gift Card:' . $giftcardNumber;
    }

    public function testNormalSaleWithGiftcardPaymentDeductsBalance(): void
    {
        $giftcardNumber = '2001';
        $this->createGiftcard($giftcardNumber, 100.00);
        $itemId = $this->createTestItem();

        $saleStatus = Constants\COMPLETED;
        $items = [
            [
                'item_id' => $itemId,
                'line' => 0,
                'description' => 'Test Item',
                'serialnumber' => '',
                'quantity' => 1,
                'discount' => 0.00,
                'discount_type' => 0,
                'cost_price' => 10.00,
                'price' => 20.00,
                'item_location' => 1,
                'print_option' => 1,
                'stock_type' => Constants\HAS_STOCK,
                'item_type' => 0,
            ]
        ];
        $payments = [
            [
                'payment_type' => $this->getGiftcardPaymentType($giftcardNumber),
                'payment_amount' => 20.00,
                'cash_refund' => 0,
                'cash_adjustment' => 0,
                'employee_id' => 1,
            ]
        ];
        $salesTaxes = [[], []];

        $result = $this->saleModel->save_value(
            Constants\NEW_ENTRY,
            $saleStatus,
            $items,
            Constants\NEW_ENTRY,
            1,
            '',
            null,
            null,
            null,
            Constants\SALE_TYPE_POS,
            $payments,
            null,
            $salesTaxes
        );

        $this->assertGreaterThan(0, $result);
        $remainingBalance = $this->giftcardModel->get_giftcard_value($giftcardNumber);
        $this->assertEquals(80.00, $remainingBalance);
    }

    public function testSaleFailsWhenGiftcardHasInsufficientBalance(): void
    {
        $giftcardNumber = '2002';
        $this->createGiftcard($giftcardNumber, 10.00);
        $itemId = $this->createTestItem();

        $saleStatus = Constants\COMPLETED;
        $items = [
            [
                'item_id' => $itemId,
                'line' => 0,
                'description' => 'Test Item',
                'serialnumber' => '',
                'quantity' => 1,
                'discount' => 0.00,
                'discount_type' => 0,
                'cost_price' => 10.00,
                'price' => 20.00,
                'item_location' => 1,
                'print_option' => 1,
                'stock_type' => Constants\HAS_STOCK,
                'item_type' => 0,
            ]
        ];
        $payments = [
            [
                'payment_type' => $this->getGiftcardPaymentType($giftcardNumber),
                'payment_amount' => 20.00,
                'cash_refund' => 0,
                'cash_adjustment' => 0,
                'employee_id' => 1,
            ]
        ];
        $salesTaxes = [[], []];

        $result = $this->saleModel->save_value(
            Constants\NEW_ENTRY,
            $saleStatus,
            $items,
            Constants\NEW_ENTRY,
            1,
            '',
            null,
            null,
            null,
            Constants\SALE_TYPE_POS,
            $payments,
            null,
            $salesTaxes
        );

        $this->assertEquals(-1, $result);
        $remainingBalance = $this->giftcardModel->get_giftcard_value($giftcardNumber);
        $this->assertEquals(10.00, $remainingBalance);
    }

    public function testReturnAllowsNegativeGiftcardBalance(): void
    {
        $giftcardNumber = '2003';
        $this->createGiftcard($giftcardNumber, 10.00);
        $itemId = $this->createTestItem();

        $saleStatus = Constants\COMPLETED;
        $items = [
            [
                'item_id' => $itemId,
                'line' => 0,
                'description' => 'Test Item Return',
                'serialnumber' => '',
                'quantity' => -1,
                'discount' => 0.00,
                'discount_type' => 0,
                'cost_price' => 10.00,
                'price' => 20.00,
                'item_location' => 1,
                'print_option' => 1,
                'stock_type' => Constants\HAS_STOCK,
                'item_type' => 0,
            ]
        ];
        $payments = [
            [
                'payment_type' => $this->getGiftcardPaymentType($giftcardNumber),
                'payment_amount' => -20.00,
                'cash_refund' => 0,
                'cash_adjustment' => 0,
                'employee_id' => 1,
            ]
        ];
        $salesTaxes = [[], []];

        $result = $this->saleModel->save_value(
            Constants\NEW_ENTRY,
            $saleStatus,
            $items,
            Constants\NEW_ENTRY,
            1,
            '',
            null,
            null,
            null,
            Constants\SALE_TYPE_RETURN,
            $payments,
            null,
            $salesTaxes
        );

        $this->assertGreaterThan(0, $result);
        $newBalance = $this->giftcardModel->get_giftcard_value($giftcardNumber);
        $this->assertEquals(30.00, $newBalance);
    }

    public function testNegativePaymentAmountCreditsGiftcard(): void
    {
        $giftcardNumber = '2004';
        $this->createGiftcard($giftcardNumber, 50.00);

        $result = $this->giftcardModel->debit_giftcard($giftcardNumber, -30.00);

        $this->assertFalse($result);
        $remainingBalance = $this->giftcardModel->get_giftcard_value($giftcardNumber);
        $this->assertEquals(50.00, $remainingBalance);
    }

    public function testCreditGiftcardIncreasesBalance(): void
    {
        $giftcardNumber = '2005';
        $this->createGiftcard($giftcardNumber, 50.00);

        $result = $this->giftcardModel->credit_giftcard($giftcardNumber, 30.00);

        $this->assertTrue($result);
        $newBalance = $this->giftcardModel->get_giftcard_value($giftcardNumber);
        $this->assertEquals(80.00, $newBalance);
    }

    public function testMultipleGiftcardPaymentsInOneSale(): void
    {
        $giftcardNumber1 = '2006';
        $giftcardNumber2 = '2007';
        $this->createGiftcard($giftcardNumber1, 50.00);
        $this->createGiftcard($giftcardNumber2, 50.00);
        $itemId = $this->createTestItem();

        $saleStatus = Constants\COMPLETED;
        $items = [
            [
                'item_id' => $itemId,
                'line' => 0,
                'description' => 'Test Item',
                'serialnumber' => '',
                'quantity' => 4,
                'discount' => 0.00,
                'discount_type' => 0,
                'cost_price' => 10.00,
                'price' => 20.00,
                'item_location' => 1,
                'print_option' => 1,
                'stock_type' => Constants\HAS_STOCK,
                'item_type' => 0,
            ]
        ];
        $payments = [
            [
                'payment_type' => $this->getGiftcardPaymentType($giftcardNumber1),
                'payment_amount' => 40.00,
                'cash_refund' => 0,
                'cash_adjustment' => 0,
                'employee_id' => 1,
            ],
            [
                'payment_type' => $this->getGiftcardPaymentType($giftcardNumber2),
                'payment_amount' => 40.00,
                'cash_refund' => 0,
                'cash_adjustment' => 0,
                'employee_id' => 1,
            ]
        ];
        $salesTaxes = [[], []];

        $result = $this->saleModel->save_value(
            Constants\NEW_ENTRY,
            $saleStatus,
            $items,
            Constants\NEW_ENTRY,
            1,
            '',
            null,
            null,
            null,
            Constants\SALE_TYPE_POS,
            $payments,
            null,
            $salesTaxes
        );

        $this->assertGreaterThan(0, $result);
        $balance1 = $this->giftcardModel->get_giftcard_value($giftcardNumber1);
        $balance2 = $this->giftcardModel->get_giftcard_value($giftcardNumber2);
        $this->assertEquals(10.00, $balance1);
        $this->assertEquals(10.00, $balance2);
    }

    public function testFirstGiftcardSufficientSecondInsufficientRollsbackBoth(): void
    {
        $giftcardNumber1 = '2008';
        $giftcardNumber2 = '2009';
        $this->createGiftcard($giftcardNumber1, 100.00);
        $this->createGiftcard($giftcardNumber2, 10.00);
        $itemId = $this->createTestItem();

        $saleStatus = Constants\COMPLETED;
        $items = [
            [
                'item_id' => $itemId,
                'line' => 0,
                'description' => 'Test Item',
                'serialnumber' => '',
                'quantity' => 5,
                'discount' => 0.00,
                'discount_type' => 0,
                'cost_price' => 10.00,
                'price' => 20.00,
                'item_location' => 1,
                'print_option' => 1,
                'stock_type' => Constants\HAS_STOCK,
                'item_type' => 0,
            ]
        ];
        $payments = [
            [
                'payment_type' => $this->getGiftcardPaymentType($giftcardNumber1),
                'payment_amount' => 50.00,
                'cash_refund' => 0,
                'cash_adjustment' => 0,
                'employee_id' => 1,
            ],
            [
                'payment_type' => $this->getGiftcardPaymentType($giftcardNumber2),
                'payment_amount' => 50.00,
                'cash_refund' => 0,
                'cash_adjustment' => 0,
                'employee_id' => 1,
            ]
        ];
        $salesTaxes = [[], []];

        $result = $this->saleModel->save_value(
            Constants\NEW_ENTRY,
            $saleStatus,
            $items,
            Constants\NEW_ENTRY,
            1,
            '',
            null,
            null,
            null,
            Constants\SALE_TYPE_POS,
            $payments,
            null,
            $salesTaxes
        );

        $this->assertEquals(-1, $result);
        $balance1 = $this->giftcardModel->get_giftcard_value($giftcardNumber1);
        $balance2 = $this->giftcardModel->get_giftcard_value($giftcardNumber2);
        $this->assertEquals(100.00, $balance1);
        $this->assertEquals(10.00, $balance2);
    }

    public function testInvalidGiftcardNumberFailsSale(): void
    {
        $itemId = $this->createTestItem();

        $saleStatus = Constants\COMPLETED;
        $items = [
            [
                'item_id' => $itemId,
                'line' => 0,
                'description' => 'Test Item',
                'serialnumber' => '',
                'quantity' => 1,
                'discount' => 0.00,
                'discount_type' => 0,
                'cost_price' => 10.00,
                'price' => 20.00,
                'item_location' => 1,
                'print_option' => 1,
                'stock_type' => Constants\HAS_STOCK,
                'item_type' => 0,
            ]
        ];
        $payments = [
            [
                'payment_type' => $this->getGiftcardPaymentType('999999'),
                'payment_amount' => 20.00,
                'cash_refund' => 0,
                'cash_adjustment' => 0,
                'employee_id' => 1,
            ]
        ];
        $salesTaxes = [[], []];

        $result = $this->saleModel->save_value(
            Constants\NEW_ENTRY,
            $saleStatus,
            $items,
            Constants\NEW_ENTRY,
            1,
            '',
            null,
            null,
            null,
            Constants\SALE_TYPE_POS,
            $payments,
            null,
            $salesTaxes
        );

        $this->assertEquals(-1, $result);
    }

    public function testZeroPaymentAmountDoesNotChangeGiftcard(): void
    {
        $giftcardNumber = '2010';
        $this->createGiftcard($giftcardNumber, 100.00);

        $debitResult = $this->giftcardModel->debit_giftcard($giftcardNumber, 0.00);
        $creditResult = $this->giftcardModel->credit_giftcard($giftcardNumber, 0.00);

        $this->assertFalse($debitResult);
        $this->assertFalse($creditResult);
        $balance = $this->giftcardModel->get_giftcard_value($giftcardNumber);
        $this->assertEquals(100.00, $balance);
    }
}
