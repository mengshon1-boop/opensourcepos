<?php

namespace Tests\Controllers;

use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Config\Services;
use App\Models\Employee;
use App\Models\Sale;
use App\Models\Item;
use App\Models\Item_quantity;
use App\Models\Stock_location;
use Config\OSPOS;

class SalesControllerDuplicateSubmissionTest extends CIUnitTestCase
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

    protected function loginAsAdmin(): void
    {
        $session = Services::session();
        $session->destroy();
        $session->set('person_id', 1);
        $session->set('menu_group', 'office');
    }

    protected function createTestItem(int $itemId, float $price = 10.00, int $quantity = 100): void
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
    }

    protected function setupCartWithItem(int $itemId, int $quantity = 1, float $price = 10.00): void
    {
        $session = Services::session();
        $stockLocationModel = model(Stock_location::class);
        
        $locations = $stockLocationModel->get_all()->getResultArray();
        $locationId = $locations[0]['location_id'] ?? 1;
        
        $cart = [
            $itemId => [
                'item_id' => $itemId,
                'line' => 0,
                'quantity' => $quantity,
                'price' => $price,
                'cost_price' => $price * 0.5,
                'discount' => 0.00,
                'discount_type' => PERCENT,
                'item_location' => $locationId,
                'description' => 'Test Item',
                'serialnumber' => '',
                'print_option' => PRINT_YES,
            ]
        ];
        
        $session->set('cart', $cart);
    }

    protected function setupPayment(float $amount = 10.00): void
    {
        $session = Services::session();
        
        $payments = [
            0 => [
                'payment_type' => 'Cash',
                'payment_amount' => $amount,
                'cash_refund' => 0.00,
                'cash_adjustment' => 0,
            ]
        ];
        
        $session->set('payments', $payments);
    }

    public function testPostCompleteRejectsDuplicateSubmissionWithInvalidToken(): void
    {
        $this->loginAsAdmin();
        $this->createTestItem(100, 10.00, 100);
        $this->setupCartWithItem(100, 1, 10.00);
        $this->setupPayment(10.00);
        
        $session = Services::session();
        $session->set('sale_id', NEW_ENTRY);
        $session->set('sale_complete_token', 'valid_token_123');
        
        $response = $this->post('/sales/complete', [
            'sale_complete_token' => 'invalid_token_456',
            'csrf_ospos_v4' => csrf_hash(),
        ]);
        
        $response->assertStatus(200);
        $this->assertStringContainsString('duplicate_submission', $response->getBody());
    }

    public function testPostCompleteRejectsSubmissionWithoutToken(): void
    {
        $this->loginAsAdmin();
        $this->createTestItem(101, 10.00, 100);
        $this->setupCartWithItem(101, 1, 10.00);
        $this->setupPayment(10.00);
        
        $session = Services::session();
        $session->set('sale_id', NEW_ENTRY);
        $session->set('sale_complete_token', 'valid_token_123');
        
        $response = $this->post('/sales/complete', [
            'csrf_ospos_v4' => csrf_hash(),
        ]);
        
        $response->assertStatus(200);
        $this->assertStringContainsString('duplicate_submission', $response->getBody());
    }

    public function testPostCompleteRejectsSubmissionWhenTokenNotSet(): void
    {
        $this->loginAsAdmin();
        $this->createTestItem(102, 10.00, 100);
        $this->setupCartWithItem(102, 1, 10.00);
        $this->setupPayment(10.00);
        
        $session = Services::session();
        $session->set('sale_id', NEW_ENTRY);
        $session->remove('sale_complete_token');
        
        $response = $this->post('/sales/complete', [
            'sale_complete_token' => 'some_token',
            'csrf_ospos_v4' => csrf_hash(),
        ]);
        
        $response->assertStatus(200);
        $this->assertStringContainsString('duplicate_submission', $response->getBody());
    }

    public function testTokenIsInvalidatedAfterFirstUse(): void
    {
        $this->loginAsAdmin();
        $this->createTestItem(103, 10.00, 100);
        $this->setupCartWithItem(103, 1, 10.00);
        $this->setupPayment(10.00);
        
        $session = Services::session();
        $session->set('sale_id', NEW_ENTRY);
        $session->set('sale_complete_token', 'test_token_abc');
        
        $this->post('/sales/complete', [
            'sale_complete_token' => 'test_token_abc',
            'csrf_ospos_v4' => csrf_hash(),
        ]);
        
        $this->assertNull($session->get('sale_complete_token'));
        
        $this->setupCartWithItem(103, 1, 10.00);
        $this->setupPayment(10.00);
        
        $response = $this->post('/sales/complete', [
            'sale_complete_token' => 'test_token_abc',
            'csrf_ospos_v4' => csrf_hash(),
        ]);
        
        $response->assertStatus(200);
        $this->assertStringContainsString('duplicate_submission', $response->getBody());
    }

    public function testReloadGeneratesNewToken(): void
    {
        $this->loginAsAdmin();
        
        $session = Services::session();
        $session->set('sale_id', NEW_ENTRY);
        
        $response = $this->get('/sales');
        
        $response->assertStatus(200);
        $this->assertNotNull($session->get('sale_complete_token'));
        $this->assertNotEmpty($session->get('sale_complete_token'));
    }

    public function testViewContainsSaleCompleteToken(): void
    {
        $this->loginAsAdmin();
        
        $session = Services::session();
        $session->set('sale_id', NEW_ENTRY);
        
        $response = $this->get('/sales');
        
        $response->assertStatus(200);
        $this->assertStringContainsString('sale_complete_token', $response->getBody());
    }
}
