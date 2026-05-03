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

    protected function setUp(): void
    {
        parent::setUp();

        $this->receiving      = model(Receiving::class);
        $this->item           = model(Item::class);
        $this->stockLocation  = model(Stock_location::class);
        $this->supplier       = model(Supplier::class);
        $this->inventory      = model(Inventory::class);
        $this->itemQuantity   = model(Item_quantity::class);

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

        $this->assertGreaterThan(0, $receivingId, 'Receiving should be saved successfully');

        $builder = $this->db->table('receivings');
        $builder->where('receiving_id', $receivingId);
        $receiving = $builder->get()->getRow();
        $this->assertNotNull($receiving, 'Receiving record should exist');

        $receivingItems = $this->getReceivingItems($receivingId);
        $this->assertCount(1, $receivingItems, 'Should have 1 receiving item');

        $inventoryRecords = $this->getInventoryRecords('RECV ' . $receivingId);
        $this->assertCount(1, $inventoryRecords, 'Should have 1 inventory record');
        $this->assertEquals(5, $inventoryRecords[0]['trans_inventory'], 'Inventory should be increased by 5');

        $itemQty = $this->itemQuantity->get_item_quantity($itemId, $locationId);
        $this->assertEquals(5, $itemQty->quantity, 'Item quantity should be 5');
    }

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

        $this->assertGreaterThan(0, $receivingId, 'Return receiving should be saved successfully');

        $inventoryRecords = $this->getInventoryRecords('RECV ' . $receivingId);
        $this->assertCount(1, $inventoryRecords, 'Should have 1 inventory record');
        $this->assertEquals(-3, $inventoryRecords[0]['trans_inventory'], 'Inventory should be decreased by 3');

        $itemQty = $this->itemQuantity->get_item_quantity($itemId, $locationId);
        $this->assertEquals(7, $itemQty->quantity, 'Item quantity should be 7 (10 - 3)');
    }

    public function testSaveValue_WithInvalidLocationId_RollsBackTransaction(): void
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

        $receivingId = $this->receiving->save_value($items, $supplierId, $employeeId, 'Test invalid location', 'INV001', 'cash');

        $this->assertEquals(-1, $receivingId, 'Should return -1 for invalid location');

        $builder = $this->db->table('receivings');
        $builder->where('reference', 'INV001');
        $receivings = $builder->get()->getResultArray();
        $this->assertCount(0, $receivings, 'No receiving should be saved');

        $inventoryBuilder = $this->db->table('inventory');
        $inventoryBuilder->like('trans_comment', 'INV001');
        $inventoryRecords = $inventoryBuilder->get()->getResultArray();
        $this->assertCount(0, $inventoryRecords, 'No inventory records should be saved');
    }

    public function testSaveValue_WithMultipleItems_OneFails_RollsBackAll(): void
    {
        $itemId1 = $this->createTestItem(['name' => 'First Item', 'item_number' => 'MULTI001']);
        $itemId2 = $this->createTestItem(['name' => 'Second Item', 'item_number' => 'MULTI002']);
        $employeeId = 1;
        $supplierId = -1;
        $validLocationId = 1;
        $invalidLocationId = 999999;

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
                'line'              => 1,
                'description'       => 'Second Item',
                'serialnumber'      => '',
                'quantity'          => 3,
                'receiving_quantity' => 1,
                'discount'          => 0,
                'discount_type'     => 0,
                'price'             => 15.00,
                'item_location'     => $invalidLocationId,
            ],
        ];

        $receivingId = $this->receiving->save_value($items, $supplierId, $employeeId, 'Multi-item test', 'MULTI001', 'cash');

        $this->assertEquals(-1, $receivingId, 'Should return -1 when second item fails');

        $builder = $this->db->table('receivings');
        $builder->where('reference', 'MULTI001');
        $receivings = $builder->get()->getResultArray();
        $this->assertCount(0, $receivings, 'No receiving should be saved');

        $itemQty1 = $this->itemQuantity->get_item_quantity($itemId1, $validLocationId);
        $this->assertEquals(0, $itemQty1->quantity, 'First item quantity should remain unchanged');

        $itemQty2 = $this->itemQuantity->get_item_quantity($itemId2, $validLocationId);
        $this->assertEquals(0, $itemQty2->quantity, 'Second item quantity should remain unchanged');
    }

    public function testSaveValue_WithEmptyItems_ReturnsNegativeOne(): void
    {
        $employeeId = 1;
        $supplierId = -1;

        $receivingId = $this->receiving->save_value([], $supplierId, $employeeId, 'Empty test', 'EMPTY001', 'cash');

        $this->assertEquals(-1, $receivingId, 'Should return -1 for empty items array');
    }

    public function testSaveValue_WithNonExistentItem_RollsBackTransaction(): void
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

        $this->assertEquals(-1, $receivingId, 'Should return -1 for non-existent item');

        $builder = $this->db->table('receivings');
        $builder->where('reference', 'NOITEM001');
        $receivings = $builder->get()->getResultArray();
        $this->assertCount(0, $receivings, 'No receiving should be saved');
    }
}
