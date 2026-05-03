<?php

namespace Tests\Models;

use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use App\Models\Receiving;
use App\Models\Item;
use App\Models\Stock_location;
use App\Models\Supplier;
use App\Models\Inventory;
use App\Models\Item_quantity;
use CodeIgniter\Config\Services;
use CodeIgniter\Database\Exceptions\DatabaseException;

class ReceivingTransactionTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $refresh     = true;
    protected $namespace   = null;

    protected $receiving;
    protected $item;
    protected $stockLocation;
    protected $supplier;
    protected $inventory;
    protected $itemQuantity;
    protected $db;

    protected function setUp(): void
    {
        parent::setUp();

        $this->receiving      = model(Receiving::class);
        $this->item           = model(Item::class);
        $this->stockLocation  = model(Stock_location::class);
        $this->supplier       = model(Supplier::class);
        $this->inventory      = model(Inventory::class);
        $this->itemQuantity   = model(Item_quantity::class);
        $this->db             = \Config\Database::connect();

        $session = Services::session();
        $session->set('person_id', 1);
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

    protected function getReceivingById(int $receivingId): ?object
    {
        $builder = $this->db->table('receivings');
        $builder->where('receiving_id', $receivingId);
        $result = $builder->get()->getRow();
        return $result ?: null;
    }

    protected function getReceivingItems(int $receivingId): array
    {
        $builder = $this->db->table('receivings_items');
        $builder->where('receiving_id', $receivingId);
        return $builder->get()->getResultArray();
    }

    protected function getInventoryRecords(string $comment): array
    {
        $builder = $this->db->table('inventory');
        $builder->where('trans_comment', $comment);
        return $builder->get()->getResultArray();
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

    // ========== 正常收货场景 ==========

    public function testNormalReceiving_SavesAllDataCorrectly(): void
    {
        $itemId = $this->createTestItem(['name' => 'Normal Item']);
        $employeeId = 1;
        $supplierId = -1;
        $locationId = 1;

        $items = [
            0 => [
                'item_id'           => $itemId,
                'line'              => 0,
                'description'       => 'Test Item',
                'serialnumber'      => '',
                'quantity'          => 5,
                'receiving_quantity' => 1,
                'discount'          => 0,
                'discount_type'     => 0,
                'price'             => 10.00,
                'item_location'     => $locationId,
            ],
        ];

        $receivingId = $this->receiving->save_value($items, $supplierId, $employeeId, 'Test comment', 'REF001', 'cash');

        $this->assertGreaterThan(0, $receivingId, 'Receiving 应该保存成功');

        $receiving = $this->getReceivingById($receivingId);
        $this->assertNotNull($receiving, 'Receiving 记录应该存在');
        $this->assertEquals('REF001', $receiving->reference);

        $receivingItems = $this->getReceivingItems($receivingId);
        $this->assertCount(1, $receivingItems, '应该有 1 条 receiving_item');
        $this->assertEquals($itemId, $receivingItems[0]['item_id']);
        $this->assertEquals(5, $receivingItems[0]['quantity_purchased']);

        $inventoryRecords = $this->getInventoryRecords('RECV ' . $receivingId);
        $this->assertCount(1, $inventoryRecords, '应该有 1 条 inventory 记录');
        $this->assertEquals(5, $inventoryRecords[0]['trans_inventory']);

        $itemQty = $this->itemQuantity->get_item_quantity($itemId, $locationId);
        $this->assertEquals(5, $itemQty->quantity, '商品库存应该是 5');
    }

    // ========== 供应商退货场景 ==========

    public function testSupplierReturn_WithNegativeQuantity_UpdatesInventoryCorrectly(): void
    {
        $itemId = $this->createTestItem([
            'name'             => 'Return Item',
            'initial_quantity' => 10,
        ]);
        $employeeId = 1;
        $supplierId = -1;
        $locationId = 1;

        $items = [
            0 => [
                'item_id'           => $itemId,
                'line'              => 0,
                'description'       => 'Return Item',
                'serialnumber'      => '',
                'quantity'          => -3,
                'receiving_quantity' => 1,
                'discount'          => 0,
                'discount_type'     => 0,
                'price'             => 10.00,
                'item_location'     => $locationId,
            ],
        ];

        $receivingId = $this->receiving->save_value($items, $supplierId, $employeeId, 'Return test', 'RET001', 'cash');

        $this->assertGreaterThan(0, $receivingId, '退货 Receiving 应该保存成功');

        $inventoryRecords = $this->getInventoryRecords('RECV ' . $receivingId);
        $this->assertCount(1, $inventoryRecords, '应该有 1 条 inventory 记录');
        $this->assertEquals(-3, $inventoryRecords[0]['trans_inventory'], '库存应该减少 3');

        $itemQty = $this->itemQuantity->get_item_quantity($itemId, $locationId);
        $this->assertEquals(7, $itemQty->quantity, '商品库存应该是 7 (10 - 3)');
    }

    // ========== 无效库存位置场景 - 验证所有表都无残留 ==========

    public function testSaveValue_WithInvalidLocationId_RollsBackAllTables(): void
    {
        $itemId = $this->createTestItem(['name' => 'Invalid Location Item']);
        $employeeId = 1;
        $supplierId = -1;
        $invalidLocationId = 999999;

        $items = [
            0 => [
                'item_id'           => $itemId,
                'line'              => 0,
                'description'       => 'Invalid Location Item',
                'serialnumber'      => '',
                'quantity'          => 5,
                'receiving_quantity' => 1,
                'discount'          => 0,
                'discount_type'     => 0,
                'price'             => 10.00,
                'item_location'     => $invalidLocationId,
            ],
        ];

        $receivingId = $this->receiving->save_value($items, $supplierId, $employeeId, 'Test invalid location', 'INVLOC001', 'cash');

        $this->assertEquals(-1, $receivingId, '无效位置应该返回 -1');

        $this->assertNoPartialData('无效库存位置场景');

        $itemQty = $this->itemQuantity->get_item_quantity($itemId, 1);
        $this->assertEquals(0, $itemQty->quantity, '商品原始库存不应该被修改');
    }

    // ========== 不存在的商品场景 ==========

    public function testSaveValue_WithNonExistentItem_RollsBackAllTables(): void
    {
        $nonExistentItemId = 999999;
        $employeeId = 1;
        $supplierId = -1;
        $locationId = 1;

        $items = [
            0 => [
                'item_id'           => $nonExistentItemId,
                'line'              => 0,
                'description'       => 'Non-existent Item',
                'serialnumber'      => '',
                'quantity'          => 5,
                'receiving_quantity' => 1,
                'discount'          => 0,
                'discount_type'     => 0,
                'price'             => 10.00,
                'item_location'     => $locationId,
            ],
        ];

        $receivingId = $this->receiving->save_value($items, $supplierId, $employeeId, 'Non-existent item test', 'NOITEM001', 'cash');

        $this->assertEquals(-1, $receivingId, '不存在商品应该返回 -1');

        $this->assertNoPartialData('不存在商品场景');
    }

    // ========== 非法数量格式场景 ==========

    public function testSaveValue_WithInvalidQuantityFormat_RollsBackAllTables(): void
    {
        $itemId = $this->createTestItem(['name' => 'Invalid Quantity Item']);
        $employeeId = 1;
        $supplierId = -1;
        $locationId = 1;

        $items = [
            0 => [
                'item_id'           => $itemId,
                'line'              => 0,
                'description'       => 'Invalid Quantity Item',
                'serialnumber'      => '',
                'quantity'          => 'invalid',
                'receiving_quantity' => 1,
                'discount'          => 0,
                'discount_type'     => 0,
                'price'             => 10.00,
                'item_location'     => $locationId,
            ],
        ];

        $receivingId = $this->receiving->save_value($items, $supplierId, $employeeId, 'Invalid quantity test', 'INVQTY001', 'cash');

        $this->assertEquals(-1, $receivingId, '非法数量应该返回 -1');

        $this->assertNoPartialData('非法数量格式场景');

        $itemQty = $this->itemQuantity->get_item_quantity($itemId, $locationId);
        $this->assertEquals(0, $itemQty->quantity, '商品库存不应该被修改');
    }

    // ========== 真正的中途失败场景 - 使用相同 line 号触发主键冲突 ==========

    public function testSaveValue_MidTransactionFailure_DuplicateLine_RollsBackAllData(): void
    {
        $itemId1 = $this->createTestItem(['name' => 'First Item', 'item_number' => 'MIDFAIL001']);
        $itemId2 = $this->createTestItem(['name' => 'Second Item', 'item_number' => 'MIDFAIL002']);
        $employeeId = 1;
        $supplierId = -1;
        $validLocationId = 1;

        $initialQty1 = $this->itemQuantity->get_item_quantity($itemId1, $validLocationId);
        $initialQty2 = $this->itemQuantity->get_item_quantity($itemId2, $validLocationId);

        $items = [
            0 => [
                'item_id'           => $itemId1,
                'line'              => 0,
                'description'       => 'First Item',
                'serialnumber'      => '',
                'quantity'          => 5,
                'receiving_quantity' => 1,
                'discount'          => 0,
                'discount_type'     => 0,
                'price'             => 10.00,
                'item_location'     => $validLocationId,
            ],
            1 => [
                'item_id'           => $itemId2,
                'line'              => 0,
                'description'       => 'Second Item',
                'serialnumber'      => '',
                'quantity'          => 3,
                'receiving_quantity' => 1,
                'discount'          => 0,
                'discount_type'     => 0,
                'price'             => 15.00,
                'item_location'     => $validLocationId,
            ],
        ];

        $receivingId = $this->receiving->save_value($items, $supplierId, $employeeId, 'Mid-failure test', 'MIDFAIL001', 'cash');

        $this->assertEquals(-1, $receivingId, '重复 line 号应该导致保存失败，返回 -1');

        $this->assertNoPartialData('中途失败场景（重复 line 号）');

        $finalQty1 = $this->itemQuantity->get_item_quantity($itemId1, $validLocationId);
        $finalQty2 = $this->itemQuantity->get_item_quantity($itemId2, $validLocationId);

        $this->assertEquals($initialQty1->quantity, $finalQty1->quantity, '第一个商品的 item_quantities 不应该被修改');
        $this->assertEquals($initialQty2->quantity, $finalQty2->quantity, '第二个商品的 item_quantities 不应该被修改');
    }

    // ========== 空商品数组场景 ==========

    public function testSaveValue_WithEmptyItems_ReturnsNegativeOne(): void
    {
        $employeeId = 1;
        $supplierId = -1;

        $receivingId = $this->receiving->save_value([], $supplierId, $employeeId, 'Empty test', 'EMPTY001', 'cash');

        $this->assertEquals(-1, $receivingId, '空商品数组应该返回 -1');
        $this->assertNoPartialData('空商品数组场景');
    }

    // ========== 多商品正常保存场景 ==========

    public function testSaveValue_MultipleItems_AllValid_SavesSuccessfully(): void
    {
        $itemId1 = $this->createTestItem(['name' => 'Multi Item 1', 'item_number' => 'MULTI001']);
        $itemId2 = $this->createTestItem(['name' => 'Multi Item 2', 'item_number' => 'MULTI002']);
        $employeeId = 1;
        $supplierId = -1;
        $locationId = 1;

        $items = [
            0 => [
                'item_id'           => $itemId1,
                'line'              => 0,
                'description'       => 'Multi Item 1',
                'serialnumber'      => '',
                'quantity'          => 5,
                'receiving_quantity' => 1,
                'discount'          => 0,
                'discount_type'     => 0,
                'price'             => 10.00,
                'item_location'     => $locationId,
            ],
            1 => [
                'item_id'           => $itemId2,
                'line'              => 1,
                'description'       => 'Multi Item 2',
                'serialnumber'      => '',
                'quantity'          => 3,
                'receiving_quantity' => 1,
                'discount'          => 0,
                'discount_type'     => 0,
                'price'             => 15.00,
                'item_location'     => $locationId,
            ],
        ];

        $receivingId = $this->receiving->save_value($items, $supplierId, $employeeId, 'Multi-item test', 'MULTI001', 'cash');

        $this->assertGreaterThan(0, $receivingId, '多商品应该保存成功');

        $receivingItems = $this->getReceivingItems($receivingId);
        $this->assertCount(2, $receivingItems, '应该有 2 条 receiving_item');

        $inventoryRecords = $this->getInventoryRecords('RECV ' . $receivingId);
        $this->assertCount(2, $inventoryRecords, '应该有 2 条 inventory 记录');

        $itemQty1 = $this->itemQuantity->get_item_quantity($itemId1, $locationId);
        $itemQty2 = $this->itemQuantity->get_item_quantity($itemId2, $locationId);
        $this->assertEquals(5, $itemQty1->quantity, '商品1库存应该是 5');
        $this->assertEquals(3, $itemQty2->quantity, '商品2库存应该是 3');
    }
}
