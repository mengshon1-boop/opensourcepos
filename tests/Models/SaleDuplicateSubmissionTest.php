<?php

namespace Tests\Models;

use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use App\Models\Sale;
use App\Models\Item;
use App\Models\Item_quantity;
use App\Models\Stock_location;
use App\Models\Employee;
use App\Models\Customer;
use Config\OSPOS;

class SaleDuplicateSubmissionTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $namespace   = null;

    protected function setUp(): void
    {
        parent::setUp();
        
        helper('text');
    }

    protected function createTestItem(int $itemId, float $price = 10.00, int $quantity = 100): int
    {
        $itemModel = model(Item::class);
        $itemQuantityModel = model(Item_quantity::class);
        $stockLocationModel = model(Stock_location::class);
        
        $locations = $stockLocationModel->get_all()->getResultArray();
        $locationId = $locations[0]['location_id'] ?? 1;
        
        $itemData = [
            'item_id' => $itemId,
            'name' => 'Test Item ' . $itemId,
            'category' => 'Test',
            'unit_price' => $price,
            'cost_price' => $price * 0.5,
            'stock_type' => HAS_STOCK,
            'item_type' => ITEM,
        ];
        
        $itemModel->save($itemData);
        
        $itemQuantityData = [
            'item_id' => $itemId,
            'location_id' => $locationId,
            'quantity' => $quantity,
        ];
        
        $itemQuantityModel->save_value($itemQuantityData, $itemId, $locationId);
        
        return $locationId;
    }

    protected function createTestItems(): array
    {
        $locationId = $this->createTestItem(200, 10.00, 100);
        $this->createTestItem(201, 20.00, 50);
        
        return [$locationId];
    }

    protected function createTestEmployee(): int
    {
        $employeeModel = model(Employee::class);
        
        $personData = [
            'first_name' => 'Test',
            'last_name' => 'Employee',
            'email' => 'test_employee_' . time() . '@test.com',
            'phone_number' => '555-1234',
        ];
        
        $employeeData = [
            'username' => 'testuser_' . time(),
            'password' => password_hash('password123', PASSWORD_DEFAULT),
            'hash_version' => 2,
            'language_code' => 'en',
            'language' => 'english',
        ];
        
        $grantsData = [
            ['permission_id' => 'sales', 'menu_group' => 'home'],
        ];
        
        $employeeModel->save_employee($personData, $employeeData, $grantsData, NEW_ENTRY);
        
        return $employeeModel->get_found_rows('');
    }

    protected function createTestSaleData(int $employeeId, int $locationId, string $saleStatus = COMPLETED, int $saleType = SALE_TYPE_POS): int
    {
        $saleModel = model(Sale::class);
        
        $items = [
            0 => [
                'item_id' => 200,
                'line' => 0,
                'quantity' => 2,
                'price' => 10.00,
                'cost_price' => 5.00,
                'discount' => 0.00,
                'discount_type' => PERCENT,
                'item_location' => $locationId,
                'description' => 'Test Item 200',
                'serialnumber' => '',
                'print_option' => PRINT_YES,
            ]
        ];
        
        $payments = [
            0 => [
                'payment_type' => 'Cash',
                'payment_amount' => 20.00,
                'cash_refund' => 0.00,
                'cash_adjustment' => 0,
                'employee_id' => $employeeId,
            ]
        ];
        
        $sales_taxes = [[], []];
        $customer_id = NEW_ENTRY;
        $comment = '';
        $invoice_number = null;
        $work_order_number = null;
        $quote_number = null;
        $dinner_table_id = null;
        
        return $saleModel->save_value(
            NEW_ENTRY,
            $saleStatus,
            $items,
            $customer_id,
            $employeeId,
            $comment,
            $invoice_number,
            $work_order_number,
            $quote_number,
            $saleType,
            $payments,
            $dinner_table_id,
            $sales_taxes
        );
    }

    public function testSaveValueReturnsExistingSaleIdForDuplicateNewSale(): void
    {
        $locationId = $this->createTestItem(202, 15.00, 100)[0] ?? 1;
        $employeeId = $this->createTestEmployee();
        
        $saleModel = model(Sale::class);
        $itemQuantityModel = model(Item_quantity::class);
        
        $items = [
            0 => [
                'item_id' => 202,
                'line' => 0,
                'quantity' => 1,
                'price' => 15.00,
                'cost_price' => 7.50,
                'discount' => 0.00,
                'discount_type' => PERCENT,
                'item_location' => $locationId,
                'description' => 'Test Item 202',
                'serialnumber' => '',
                'print_option' => PRINT_YES,
            ]
        ];
        
        $payments = [
            0 => [
                'payment_type' => 'Cash',
                'payment_amount' => 15.00,
                'cash_refund' => 0.00,
                'cash_adjustment' => 0,
                'employee_id' => $employeeId,
            ]
        ];
        
        $sales_taxes = [[], []];
        $customer_id = NEW_ENTRY;
        $comment = '';
        $invoice_number = null;
        $work_order_number = null;
        $quote_number = null;
        $dinner_table_id = null;
        $sale_status = COMPLETED;
        $sale_type = SALE_TYPE_POS;
        
        $firstSaleId = $saleModel->save_value(
            NEW_ENTRY,
            $sale_status,
            $items,
            $customer_id,
            $employeeId,
            $comment,
            $invoice_number,
            $work_order_number,
            $quote_number,
            $sale_type,
            $payments,
            $dinner_table_id,
            $sales_taxes
        );
        
        $this->assertNotEquals(-1, $firstSaleId);
        $this->assertGreaterThan(0, $firstSaleId);
        
        $quantityAfterFirstSale = $itemQuantityModel->get_item_quantity(202, $locationId)->quantity;
        $this->assertEquals(99, $quantityAfterFirstSale);
        
        $sales_taxes2 = [[], []];
        $secondSaleId = $saleModel->save_value(
            NEW_ENTRY,
            $sale_status,
            $items,
            $customer_id,
            $employeeId,
            $comment,
            $invoice_number,
            $work_order_number,
            $quote_number,
            $sale_type,
            $payments,
            $dinner_table_id,
            $sales_taxes2
        );
        
        $this->assertEquals($firstSaleId, $secondSaleId);
        
        $quantityAfterSecondCall = $itemQuantityModel->get_item_quantity(202, $locationId)->quantity;
        $this->assertEquals(99, $quantityAfterSecondCall);
        
        $payments = $saleModel->get_sale_payments($firstSaleId)->getResultArray();
        $this->assertCount(1, $payments);
    }

    public function testSaveValueReturnsExistingSaleIdForCompletedSuspendedSale(): void
    {
        $locationId = $this->createTestItem(203, 25.00, 100)[0] ?? 1;
        $employeeId = $this->createTestEmployee();
        
        $saleModel = model(Sale::class);
        $itemQuantityModel = model(Item_quantity::class);
        
        $items = [
            0 => [
                'item_id' => 203,
                'line' => 0,
                'quantity' => 2,
                'price' => 25.00,
                'cost_price' => 12.50,
                'discount' => 0.00,
                'discount_type' => PERCENT,
                'item_location' => $locationId,
                'description' => 'Test Item 203',
                'serialnumber' => '',
                'print_option' => PRINT_YES,
            ]
        ];
        
        $payments = [
            0 => [
                'payment_type' => 'Cash',
                'payment_amount' => 50.00,
                'cash_refund' => 0.00,
                'cash_adjustment' => 0,
                'employee_id' => $employeeId,
            ]
        ];
        
        $sales_taxes = [[], []];
        $customer_id = NEW_ENTRY;
        $comment = '';
        $invoice_number = null;
        $work_order_number = null;
        $quote_number = null;
        $dinner_table_id = null;
        
        $suspendedSaleId = $saleModel->save_value(
            NEW_ENTRY,
            SUSPENDED,
            $items,
            $customer_id,
            $employeeId,
            $comment,
            $invoice_number,
            $work_order_number,
            $quote_number,
            SALE_TYPE_POS,
            $payments,
            $dinner_table_id,
            $sales_taxes
        );
        
        $this->assertNotEquals(-1, $suspendedSaleId);
        
        $quantityAfterSuspend = $itemQuantityModel->get_item_quantity(203, $locationId)->quantity;
        $this->assertEquals(100, $quantityAfterSuspend);
        
        $sales_taxes2 = [[], []];
        $firstCompleteId = $saleModel->save_value(
            $suspendedSaleId,
            COMPLETED,
            $items,
            $customer_id,
            $employeeId,
            $comment,
            $invoice_number,
            $work_order_number,
            $quote_number,
            SALE_TYPE_POS,
            $payments,
            $dinner_table_id,
            $sales_taxes2
        );
        
        $this->assertEquals($suspendedSaleId, $firstCompleteId);
        
        $quantityAfterFirstComplete = $itemQuantityModel->get_item_quantity(203, $locationId)->quantity;
        $this->assertEquals(98, $quantityAfterFirstComplete);
        
        $sales_taxes3 = [[], []];
        $secondCompleteId = $saleModel->save_value(
            $suspendedSaleId,
            COMPLETED,
            $items,
            $customer_id,
            $employeeId,
            $comment,
            $invoice_number,
            $work_order_number,
            $quote_number,
            SALE_TYPE_POS,
            $payments,
            $dinner_table_id,
            $sales_taxes3
        );
        
        $this->assertEquals($suspendedSaleId, $secondCompleteId);
        
        $quantityAfterSecondComplete = $itemQuantityModel->get_item_quantity(203, $locationId)->quantity;
        $this->assertEquals(98, $quantityAfterSecondComplete);
        
        $payments = $saleModel->get_sale_payments($suspendedSaleId)->getResultArray();
        $this->assertCount(1, $payments);
    }

    public function testSaveValueDetectsDuplicateReturn(): void
    {
        $locationId = $this->createTestItem(204, 30.00, 100)[0] ?? 1;
        $employeeId = $this->createTestEmployee();
        
        $saleModel = model(Sale::class);
        $itemQuantityModel = model(Item_quantity::class);
        
        $items = [
            0 => [
                'item_id' => 204,
                'line' => 0,
                'quantity' => -1,
                'price' => 30.00,
                'cost_price' => 15.00,
                'discount' => 0.00,
                'discount_type' => PERCENT,
                'item_location' => $locationId,
                'description' => 'Test Item 204 Return',
                'serialnumber' => '',
                'print_option' => PRINT_YES,
            ]
        ];
        
        $payments = [
            0 => [
                'payment_type' => 'Cash',
                'payment_amount' => -30.00,
                'cash_refund' => 30.00,
                'cash_adjustment' => 0,
                'employee_id' => $employeeId,
            ]
        ];
        
        $sales_taxes = [[], []];
        $customer_id = NEW_ENTRY;
        $comment = 'Return';
        $invoice_number = null;
        $work_order_number = null;
        $quote_number = null;
        $dinner_table_id = null;
        $sale_status = COMPLETED;
        $sale_type = SALE_TYPE_RETURN;
        
        $firstReturnId = $saleModel->save_value(
            NEW_ENTRY,
            $sale_status,
            $items,
            $customer_id,
            $employeeId,
            $comment,
            $invoice_number,
            $work_order_number,
            $quote_number,
            $sale_type,
            $payments,
            $dinner_table_id,
            $sales_taxes
        );
        
        $this->assertNotEquals(-1, $firstReturnId);
        
        $quantityAfterFirstReturn = $itemQuantityModel->get_item_quantity(204, $locationId)->quantity;
        $this->assertEquals(101, $quantityAfterFirstReturn);
        
        $sales_taxes2 = [[], []];
        $secondReturnId = $saleModel->save_value(
            NEW_ENTRY,
            $sale_status,
            $items,
            $customer_id,
            $employeeId,
            $comment,
            $invoice_number,
            $work_order_number,
            $quote_number,
            $sale_type,
            $payments,
            $dinner_table_id,
            $sales_taxes2
        );
        
        $this->assertEquals($firstReturnId, $secondReturnId);
        
        $quantityAfterSecondCall = $itemQuantityModel->get_item_quantity(204, $locationId)->quantity;
        $this->assertEquals(101, $quantityAfterSecondCall);
    }

    public function testGetSaleStatusReturnsCorrectStatus(): void
    {
        $locationId = $this->createTestItem(205, 40.00, 100)[0] ?? 1;
        $employeeId = $this->createTestEmployee();
        
        $saleModel = model(Sale::class);
        
        $items = [
            0 => [
                'item_id' => 205,
                'line' => 0,
                'quantity' => 1,
                'price' => 40.00,
                'cost_price' => 20.00,
                'discount' => 0.00,
                'discount_type' => PERCENT,
                'item_location' => $locationId,
                'description' => 'Test Item 205',
                'serialnumber' => '',
                'print_option' => PRINT_YES,
            ]
        ];
        
        $payments = [
            0 => [
                'payment_type' => 'Cash',
                'payment_amount' => 40.00,
                'cash_refund' => 0.00,
                'cash_adjustment' => 0,
                'employee_id' => $employeeId,
            ]
        ];
        
        $sales_taxes = [[], []];
        $customer_id = NEW_ENTRY;
        $comment = '';
        $invoice_number = null;
        $work_order_number = null;
        $quote_number = null;
        $dinner_table_id = null;
        
        $suspendedSaleId = $saleModel->save_value(
            NEW_ENTRY,
            SUSPENDED,
            $items,
            $customer_id,
            $employeeId,
            $comment,
            $invoice_number,
            $work_order_number,
            $quote_number,
            SALE_TYPE_POS,
            $payments,
            $dinner_table_id,
            $sales_taxes
        );
        
        $this->assertEquals(SUSPENDED, $saleModel->get_sale_status($suspendedSaleId));
        
        $sales_taxes2 = [[], []];
        $saleModel->save_value(
            $suspendedSaleId,
            COMPLETED,
            $items,
            $customer_id,
            $employeeId,
            $comment,
            $invoice_number,
            $work_order_number,
            $quote_number,
            SALE_TYPE_POS,
            $payments,
            $dinner_table_id,
            $sales_taxes2
        );
        
        $this->assertEquals(COMPLETED, $saleModel->get_sale_status($suspendedSaleId));
    }

    public function testDifferentItemsAreNotConsideredDuplicates(): void
    {
        $locationId = $this->createTestItem(206, 50.00, 100)[0] ?? 1;
        $locationId = $this->createTestItem(207, 60.00, 100)[0] ?? $locationId;
        $employeeId = $this->createTestEmployee();
        
        $saleModel = model(Sale::class);
        
        $items1 = [
            0 => [
                'item_id' => 206,
                'line' => 0,
                'quantity' => 1,
                'price' => 50.00,
                'cost_price' => 25.00,
                'discount' => 0.00,
                'discount_type' => PERCENT,
                'item_location' => $locationId,
                'description' => 'Test Item 206',
                'serialnumber' => '',
                'print_option' => PRINT_YES,
            ]
        ];
        
        $items2 = [
            0 => [
                'item_id' => 207,
                'line' => 0,
                'quantity' => 1,
                'price' => 60.00,
                'cost_price' => 30.00,
                'discount' => 0.00,
                'discount_type' => PERCENT,
                'item_location' => $locationId,
                'description' => 'Test Item 207',
                'serialnumber' => '',
                'print_option' => PRINT_YES,
            ]
        ];
        
        $payments1 = [
            0 => [
                'payment_type' => 'Cash',
                'payment_amount' => 50.00,
                'cash_refund' => 0.00,
                'cash_adjustment' => 0,
                'employee_id' => $employeeId,
            ]
        ];
        
        $payments2 = [
            0 => [
                'payment_type' => 'Cash',
                'payment_amount' => 60.00,
                'cash_refund' => 0.00,
                'cash_adjustment' => 0,
                'employee_id' => $employeeId,
            ]
        ];
        
        $sales_taxes = [[], []];
        $customer_id = NEW_ENTRY;
        $comment = '';
        $invoice_number = null;
        $work_order_number = null;
        $quote_number = null;
        $dinner_table_id = null;
        $sale_status = COMPLETED;
        $sale_type = SALE_TYPE_POS;
        
        $firstSaleId = $saleModel->save_value(
            NEW_ENTRY,
            $sale_status,
            $items1,
            $customer_id,
            $employeeId,
            $comment,
            $invoice_number,
            $work_order_number,
            $quote_number,
            $sale_type,
            $payments1,
            $dinner_table_id,
            $sales_taxes
        );
        
        $sales_taxes2 = [[], []];
        $secondSaleId = $saleModel->save_value(
            NEW_ENTRY,
            $sale_status,
            $items2,
            $customer_id,
            $employeeId,
            $comment,
            $invoice_number,
            $work_order_number,
            $quote_number,
            $sale_type,
            $payments2,
            $dinner_table_id,
            $sales_taxes2
        );
        
        $this->assertNotEquals($firstSaleId, $secondSaleId);
        $this->assertGreaterThan(0, $firstSaleId);
        $this->assertGreaterThan(0, $secondSaleId);
    }
}
