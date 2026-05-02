<?php

namespace Tests\Controllers;

use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Config\Services;
use App\Models\Sale;
use App\Models\Item;
use App\Models\Item_quantity;
use App\Models\Stock_location;
use App\Models\Employee;
use Config\OSPOS;

class SalesPostCompleteTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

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

    protected function createTestEmployee(): int
    {
        $employeeModel = model(Employee::class);
        
        $personData = [
            'first_name' => 'Test',
            'last_name' => 'Employee',
            'email' => 'test_employee_' . time() . '_' . rand(1000, 9999) . '@test.com',
            'phone_number' => '555-1234',
        ];
        
        $employeeData = [
            'username' => 'testuser_' . time() . '_' . rand(1000, 9999),
            'password' => password_hash('password123', PASSWORD_DEFAULT),
            'hash_version' => 2,
            'language_code' => 'en',
            'language' => 'english',
        ];
        
        $grantsData = [
            ['permission_id' => 'sales', 'menu_group' => 'home'],
        ];
        
        $employeeModel->save_employee($personData, $employeeData, $grantsData, NEW_ENTRY);
        
        $employees = $employeeModel->get_all()->getResultArray();
        $lastEmployee = end($employees);
        
        return $lastEmployee['person_id'] ?? 1;
    }

    protected function getDefaultLocationId(): int
    {
        $stockLocationModel = model(Stock_location::class);
        $locations = $stockLocationModel->get_all()->getResultArray();
        
        return $locations[0]['location_id'] ?? 1;
    }

    protected function setupSessionForSale(
        int $employeeId,
        int $locationId,
        int $itemId,
        int $quantity = 1,
        float $price = 10.00,
        string $mode = 'sale'
    ): string {
        $session = Services::session();
        
        $token = bin2hex(random_bytes(32));
        $session->set('sale_complete_token', $token);
        
        $session->set('person_id', $employeeId);
        $session->set('menu_group', 'home');
        
        $session->set('sale_id', NEW_ENTRY);
        $session->set('sales_mode', $mode);
        $session->set('sales_print_after_sale', 0);
        $session->set('cash_mode', 0);
        $session->set('cash_rounding', 0);
        $session->set('sales_comment', '');
        $session->set('sales_customer', NEW_ENTRY);
        
        $cart = [
            0 => [
                'item_id' => $itemId,
                'line' => 0,
                'quantity' => $quantity,
                'price' => $price,
                'cost_price' => $price * 0.5,
                'discount' => 0.00,
                'discount_type' => PERCENT,
                'item_location' => $locationId,
                'description' => 'Test Item ' . $itemId,
                'serialnumber' => '',
                'print_option' => PRINT_YES,
                'name' => 'Test Item ' . $itemId,
                'category' => 'Test',
                'stock_type' => HAS_STOCK,
                'item_type' => ITEM,
                'pic_filename' => '',
            ]
        ];
        
        $session->set('sales_cart', $cart);
        
        $payments = [
            'Cash' => [
                'payment_type' => 'Cash',
                'payment_amount' => (string)($price * $quantity),
                'cash_refund' => 0.00,
                'cash_adjustment' => 0,
            ]
        ];
        
        $session->set('sales_payments', $payments);
        
        return $token;
    }

    protected function countSales(): int
    {
        $saleModel = model(Sale::class);
        $builder = $saleModel->db->table('sales');
        
        return $builder->countAllResults();
    }

    protected function countSalesPayments(): int
    {
        $saleModel = model(Sale::class);
        $builder = $saleModel->db->table('sales_payments');
        
        return $builder->countAllResults();
    }

    protected function getInventoryQuantity(int $itemId, int $locationId): int
    {
        $inventoryModel = model('Inventory');
        $builder = $inventoryModel->db->table('inventory');
        $builder->selectSum('trans_inventory');
        $builder->where('trans_items', $itemId);
        $builder->where('location_id', $locationId);
        
        $result = $builder->get()->getRow();
        
        return (int)($result->trans_inventory ?? 0);
    }

    protected function getItemQuantity(int $itemId, int $locationId): int
    {
        $itemQuantityModel = model(Item_quantity::class);
        $result = $itemQuantityModel->get_item_quantity($itemId, $locationId);
        
        return $result->quantity ?? 0;
    }

    public function testFirstSaleWithValidTokenCreatesNewRecord(): void
    {
        $employeeId = $this->createTestEmployee();
        $locationId = $this->getDefaultLocationId();
        $itemId = 500;
        $this->createTestItem($itemId, 10.00, 100);
        
        $initialSalesCount = $this->countSales();
        $initialPaymentsCount = $this->countSalesPayments();
        $initialItemQuantity = $this->getItemQuantity($itemId, $locationId);
        
        $token = $this->setupSessionForSale($employeeId, $locationId, $itemId, 1, 10.00);
        
        $this->assertEquals($initialSalesCount, $this->countSales());
        $this->assertEquals($initialPaymentsCount, $this->countSalesPayments());
        
        $response = $this->call('post', 'sales/complete', [
            'sale_complete_token' => $token,
        ]);
        
        $response->assertStatus(200);
        
        $finalSalesCount = $this->countSales();
        $finalPaymentsCount = $this->countSalesPayments();
        $finalItemQuantity = $this->getItemQuantity($itemId, $locationId);
        
        $this->assertEquals($initialSalesCount + 1, $finalSalesCount);
        $this->assertEquals($initialPaymentsCount + 1, $finalPaymentsCount);
        $this->assertEquals($initialItemQuantity - 1, $finalItemQuantity);
    }

    public function testDuplicateSubmissionWithSameTokenIsRejected(): void
    {
        $employeeId = $this->createTestEmployee();
        $locationId = $this->getDefaultLocationId();
        $itemId = 501;
        $this->createTestItem($itemId, 20.00, 100);
        
        $initialSalesCount = $this->countSales();
        $initialPaymentsCount = $this->countSalesPayments();
        $initialItemQuantity = $this->getItemQuantity($itemId, $locationId);
        
        $token = $this->setupSessionForSale($employeeId, $locationId, $itemId, 1, 20.00);
        
        $response1 = $this->call('post', 'sales/complete', [
            'sale_complete_token' => $token,
        ]);
        
        $response1->assertStatus(200);
        
        $afterFirstSaleCount = $this->countSales();
        $afterFirstPaymentsCount = $this->countSalesPayments();
        $afterFirstItemQuantity = $this->getItemQuantity($itemId, $locationId);
        
        $this->assertEquals($initialSalesCount + 1, $afterFirstSaleCount);
        $this->assertEquals($initialPaymentsCount + 1, $afterFirstPaymentsCount);
        $this->assertEquals($initialItemQuantity - 1, $afterFirstItemQuantity);
        
        $session = Services::session();
        $this->setupSessionForSale($employeeId, $locationId, $itemId, 1, 20.00);
        $session->remove('sale_complete_token');
        
        $response2 = $this->call('post', 'sales/complete', [
            'sale_complete_token' => $token,
        ]);
        
        $response2->assertStatus(200);
        $this->assertStringContainsString('duplicate_submission', $response2->getBody());
        
        $afterSecondSaleCount = $this->countSales();
        $afterSecondPaymentsCount = $this->countSalesPayments();
        $afterSecondItemQuantity = $this->getItemQuantity($itemId, $locationId);
        
        $this->assertEquals($afterFirstSaleCount, $afterSecondSaleCount);
        $this->assertEquals($afterFirstPaymentsCount, $afterSecondPaymentsCount);
        $this->assertEquals($afterFirstItemQuantity, $afterSecondItemQuantity);
    }

    public function testNewSessionWithDifferentTokenCreatesSecondSale(): void
    {
        $employeeId = $this->createTestEmployee();
        $locationId = $this->getDefaultLocationId();
        $itemId = 502;
        $this->createTestItem($itemId, 30.00, 100);
        
        $initialSalesCount = $this->countSales();
        $initialPaymentsCount = $this->countSalesPayments();
        $initialItemQuantity = $this->getItemQuantity($itemId, $locationId);
        
        $token1 = $this->setupSessionForSale($employeeId, $locationId, $itemId, 1, 30.00);
        
        $response1 = $this->call('post', 'sales/complete', [
            'sale_complete_token' => $token1,
        ]);
        
        $response1->assertStatus(200);
        
        $afterFirstSaleCount = $this->countSales();
        $afterFirstPaymentsCount = $this->countSalesPayments();
        $afterFirstItemQuantity = $this->getItemQuantity($itemId, $locationId);
        
        $this->assertEquals($initialSalesCount + 1, $afterFirstSaleCount);
        $this->assertEquals($initialPaymentsCount + 1, $afterFirstPaymentsCount);
        $this->assertEquals($initialItemQuantity - 1, $afterFirstItemQuantity);
        
        $token2 = $this->setupSessionForSale($employeeId, $locationId, $itemId, 1, 30.00);
        
        $response2 = $this->call('post', 'sales/complete', [
            'sale_complete_token' => $token2,
        ]);
        
        $response2->assertStatus(200);
        $this->assertStringNotContainsString('duplicate_submission', $response2->getBody());
        
        $afterSecondSaleCount = $this->countSales();
        $afterSecondPaymentsCount = $this->countSalesPayments();
        $afterSecondItemQuantity = $this->getItemQuantity($itemId, $locationId);
        
        $this->assertEquals($afterFirstSaleCount + 1, $afterSecondSaleCount);
        $this->assertEquals($afterFirstPaymentsCount + 1, $afterSecondPaymentsCount);
        $this->assertEquals($afterFirstItemQuantity - 1, $afterSecondItemQuantity);
    }

    public function testSuspendedSaleCannotBeCompletedTwice(): void
    {
        $employeeId = $this->createTestEmployee();
        $locationId = $this->getDefaultLocationId();
        $itemId = 503;
        $this->createTestItem($itemId, 40.00, 100);
        
        $saleModel = model(Sale::class);
        
        $items = [
            0 => [
                'item_id' => $itemId,
                'line' => 0,
                'quantity' => 1,
                'price' => 40.00,
                'cost_price' => 20.00,
                'discount' => 0.00,
                'discount_type' => PERCENT,
                'item_location' => $locationId,
                'description' => 'Test Item ' . $itemId,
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
        
        $initialSalesCount = $this->countSales();
        $initialPaymentsCount = $this->countSalesPayments();
        
        $this->assertEquals(SUSPENDED, $saleModel->get_sale_status($suspendedSaleId));
        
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
        $this->assertEquals(COMPLETED, $saleModel->get_sale_status($suspendedSaleId));
        
        $afterFirstCompleteSalesCount = $this->countSales();
        $afterFirstCompletePaymentsCount = $this->countSalesPayments();
        
        $this->assertEquals($initialSalesCount, $afterFirstCompleteSalesCount);
        $this->assertEquals($initialPaymentsCount, $afterFirstCompletePaymentsCount);
        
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
        
        $afterSecondCompleteSalesCount = $this->countSales();
        $afterSecondCompletePaymentsCount = $this->countSalesPayments();
        
        $this->assertEquals($afterFirstCompleteSalesCount, $afterSecondCompleteSalesCount);
        $this->assertEquals($afterFirstCompletePaymentsCount, $afterSecondCompletePaymentsCount);
        
        $salePayments = $saleModel->get_sale_payments($suspendedSaleId)->getResultArray();
        $this->assertCount(1, $salePayments);
    }
}
