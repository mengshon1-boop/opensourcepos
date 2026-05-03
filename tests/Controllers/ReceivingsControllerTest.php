<?php

namespace Tests\Controllers;

use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use App\Models\Receiving;
use App\Models\Item;
use App\Models\Stock_location;
use App\Models\Supplier;
use App\Models\Inventory;
use App\Models\Item_quantity;
use CodeIgniter\Config\Services;

class ReceivingsControllerTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $refresh     = true;
    protected $namespace   = null;

    protected $receiving;
    protected $item;
    protected $inventory;
    protected $itemQuantity;
    protected $db;

    protected function setUp(): void
    {
        parent::setUp();

        $this->receiving      = model(Receiving::class);
        $this->item           = model(Item::class);
        $this->inventory      = model(Inventory::class);
        $this->itemQuantity   = model(Item_quantity::class);
        $this->db             = \Config\Database::connect();

        $this->loginAsAdmin();
    }

    protected function loginAsAdmin(): void
    {
        $session = Services::session();
        $session->destroy();
        $session->set('person_id', 1);
        $session->set('menu_group', 'home');
    }

    protected function createTestItem(array $overrides = []): int
    {
        $itemData = [
            'name'                    => $overrides['name'] ?? 'Test Item',
            'category'                => $overrides['category'] ?? 'Test Category',
            'supplier_id'             => $overrides['supplier_id'] ?? null,
            'item_number'             => $overrides['item_number'] ?? 'TEST' . uniqid(),
            'description'             => $overrides['description'] ?? 'Test Description',
            'cost_price'              => $overrides['cost_price'] ?? 10.00,
            'unit_price'              => $overrides['unit_price'] ?? 20.00,
            'reorder_level'           => $overrides['reorder_level'] ?? 0,
            'receiving_quantity'      => $overrides['receiving_quantity'] ?? 1,
            'allow_alt_description'   => $overrides['allow_alt_description'] ?? 0,
            'is_serialized'           => $overrides['is_serialized'] ?? 0,
            'deleted'                 => $overrides['deleted'] ?? 0,
            'custom1'                 => '',
            'custom2'                 => '',
            'custom3'                 => '',
            'custom4'                 => '',
            'custom5'                 => '',
            'custom6'                 => '',
            'custom7'                 => '',
            'custom8'                 => '',
            'custom9'                 => '',
            'custom10'                => '',
        ];

        $builder = $this->db->table('items');
        $builder->insert($itemData);
        $itemId = $this->db->insertID();

        $locationId = $overrides['location_id'] ?? 1;
        $quantityBuilder = $this->db->table('item_quantities');
        $quantityBuilder->insert([
            'item_id'     => $itemId,
            'location_id' => $locationId,
            'quantity'    => $overrides['initial_quantity'] ?? 0,
        ]);

        return $itemId;
    }

    protected function setupCartSession(array $items, string $mode = 'receive', int $supplierId = -1, int $stockSource = 1): void
    {
        $session = Services::session();
        $session->set('recv_cart', $items);
        $session->set('recv_mode', $mode);
        $session->set('recv_supplier', $supplierId);
        $session->set('recv_stock_source', $stockSource);
        $session->set('recv_comment', '');
        $session->set('recv_reference', '');
    }

    protected function createCartItem(int $itemId, int $line, float $quantity, int $itemLocation = 1, float $price = 10.00): array
    {
        return [
            'item_id'                    => $itemId,
            'item_location'              => $itemLocation,
            'item_number'                => 'ITEM' . $itemId,
            'stock_name'                 => 'stock',
            'line'                       => $line,
            'name'                       => 'Item ' . $itemId,
            'description'                => 'Description',
            'serialnumber'               => '',
            'attribute_values'           => '',
            'attribute_dtvalues'         => '',
            'allow_alt_description'      => 0,
            'is_serialized'              => 0,
            'quantity'                   => $quantity,
            'discount'                   => 0,
            'discount_type'              => 0,
            'in_stock'                   => 0,
            'price'                      => $price,
            'receiving_quantity'         => 1,
            'receiving_quantity_choices' => [1 => 'x1'],
            'total'                      => (string)($quantity * $price),
        ];
    }

    protected function getAllReceivings(): array
    {
        $builder = $this->db->table('receivings');
        return $builder->get()->getResultArray();
    }

    protected function getAllReceivingsItems(): array
    {
        $builder = $this->db->table('receivings_items');
        return $builder->get()->getResultArray();
    }

    protected function getAllInventory(): array
    {
        $builder = $this->db->table('inventory');
        return $builder->get()->getResultArray();
    }

    protected function assertNoPartialData(string $message = ''): void
    {
        $this->assertCount(0, $this->getAllReceivings(), 'receivings 表不应该有残留数据: ' . $message);
        $this->assertCount(0, $this->getAllReceivingsItems(), 'receivings_items 表不应该有残留数据: ' . $message);
        $this->assertCount(0, $this->getAllInventory(), 'inventory 表不应该有残留数据: ' . $message);
    }

    // ========== Controller 层测试 - 正常收货 ==========

    public function testPostComplete_NormalReceiving_SavesAllData(): void
    {
        $itemId = $this->createTestItem(['name' => 'Controller Test Item']);

        $cartItem = $this->createCartItem($itemId, 0, 5, 1, 10.00);
        $this->setupCartSession([0 => $cartItem], 'receive', -1, 1);

        $response = $this->post('/receivings/complete', [
            'payment_type' => 'cash',
        ]);

        $response->assertStatus(200);

        $receivings = $this->getAllReceivings();
        $this->assertCount(1, $receivings, '应该有 1 条 receiving 记录');

        $receivingItems = $this->getAllReceivingsItems();
        $this->assertCount(1, $receivingItems, '应该有 1 条 receiving_item 记录');

        $inventoryRecords = $this->getAllInventory();
        $this->assertCount(1, $inventoryRecords, '应该有 1 条 inventory 记录');
        $this->assertEquals(5, $inventoryRecords[0]['trans_inventory']);

        $itemQty = $this->itemQuantity->get_item_quantity($itemId, 1);
        $this->assertEquals(5, $itemQty->quantity, '商品库存应该是 5');
    }

    // ========== Controller 层测试 - 供应商退货（负数数量） ==========

    public function testPostComplete_SupplierReturn_UpdatesInventoryCorrectly(): void
    {
        $itemId = $this->createTestItem([
            'name'             => 'Return Item',
            'initial_quantity' => 10,
        ]);

        $cartItem = $this->createCartItem($itemId, 0, -3, 1, 10.00);
        $this->setupCartSession([0 => $cartItem], 'return', -1, 1);

        $response = $this->post('/receivings/complete', [
            'payment_type' => 'cash',
        ]);

        $response->assertStatus(200);

        $inventoryRecords = $this->getAllInventory();
        $this->assertCount(1, $inventoryRecords, '应该有 1 条 inventory 记录');
        $this->assertEquals(-3, $inventoryRecords[0]['trans_inventory']);

        $itemQty = $this->itemQuantity->get_item_quantity($itemId, 1);
        $this->assertEquals(7, $itemQty->quantity, '商品库存应该是 7 (10 - 3)');
    }

    // ========== Controller 层测试 - 无效库存位置 ==========

    public function testPostComplete_InvalidLocation_RollsBackAllTables(): void
    {
        $itemId = $this->createTestItem(['name' => 'Invalid Location Item']);
        $invalidLocationId = 999999;

        $initialQty = $this->itemQuantity->get_item_quantity($itemId, 1);

        $cartItem = $this->createCartItem($itemId, 0, 5, $invalidLocationId, 10.00);
        $this->setupCartSession([0 => $cartItem], 'receive', -1, $invalidLocationId);

        $response = $this->post('/receivings/complete', [
            'payment_type' => 'cash',
        ]);

        $response->assertStatus(200);

        $this->assertNoPartialData('无效库存位置场景');

        $finalQty = $this->itemQuantity->get_item_quantity($itemId, 1);
        $this->assertEquals($initialQty->quantity, $finalQty->quantity, '商品库存不应该被修改');
    }

    // ========== Controller 层测试 - 空购物车 ==========

    public function testPostComplete_EmptyCart_ReturnsError(): void
    {
        $this->setupCartSession([], 'receive', -1, 1);

        $response = $this->post('/receivings/complete', [
            'payment_type' => 'cash',
        ]);

        $response->assertStatus(200);

        $this->assertNoPartialData('空购物车场景');
    }

    // ========== Controller 层测试 - 多商品正常保存 ==========

    public function testPostComplete_MultipleItems_AllValid_SavesSuccessfully(): void
    {
        $itemId1 = $this->createTestItem(['name' => 'Multi Item 1', 'item_number' => 'CTRLMULTI001']);
        $itemId2 = $this->createTestItem(['name' => 'Multi Item 2', 'item_number' => 'CTRLMULTI002']);

        $cartItem1 = $this->createCartItem($itemId1, 0, 5, 1, 10.00);
        $cartItem2 = $this->createCartItem($itemId2, 1, 3, 1, 15.00);

        $this->setupCartSession([0 => $cartItem1, 1 => $cartItem2], 'receive', -1, 1);

        $response = $this->post('/receivings/complete', [
            'payment_type' => 'cash',
        ]);

        $response->assertStatus(200);

        $receivings = $this->getAllReceivings();
        $this->assertCount(1, $receivings, '应该有 1 条 receiving 记录');

        $receivingItems = $this->getAllReceivingsItems();
        $this->assertCount(2, $receivingItems, '应该有 2 条 receiving_item 记录');

        $inventoryRecords = $this->getAllInventory();
        $this->assertCount(2, $inventoryRecords, '应该有 2 条 inventory 记录');

        $itemQty1 = $this->itemQuantity->get_item_quantity($itemId1, 1);
        $itemQty2 = $this->itemQuantity->get_item_quantity($itemId2, 1);
        $this->assertEquals(5, $itemQty1->quantity, '商品1库存应该是 5');
        $this->assertEquals(3, $itemQty2->quantity, '商品2库存应该是 3');
    }
}
