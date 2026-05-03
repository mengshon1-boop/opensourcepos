<?php

declare(strict_types=1);

namespace Tests\Models\Reports;

use App\Models\Item;
use App\Models\Item_quantity;
use App\Models\Reports\Detailed_receivings;
use App\Models\Reports\Detailed_sales;
use App\Models\Reports\Inventory_summary;
use App\Models\Reports\Summary_items;
use App\Models\Reports\Summary_sales;
use App\Models\Stock_location;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\Database;

class StockLocationFilterTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $migrate = true;
    protected $migrateOnce = true;
    protected $refresh = true;
    protected $namespace = null;

    private int $locationAId;
    private int $locationBId;
    private int $testItemId;
    private array $saleIds = [];
    private array $receivingIds = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedTestData();
    }

    protected function tearDown(): void
    {
        $this->cleanupTestData();
        parent::tearDown();
    }

    private function seedTestData(): void
    {
        $db = Database::connect();
        $prefix = $db->DBPrefix;
        $now = date('Y-m-d H:i:s');

        $stockLocation = model(Stock_location::class);
        $stockLocation->save(['location_name' => 'Location A', 'deleted' => 0]);
        $this->locationAId = $stockLocation->getInsertID();

        $stockLocation->save(['location_name' => 'Location B', 'deleted' => 0]);
        $this->locationBId = $stockLocation->getInsertID();

        $db->table($prefix . 'permissions')->insert([
            'permission_id' => 'items_stock_' . $this->locationAId,
            'module_id' => 'items',
            'location_id' => $this->locationAId
        ]);
        $db->table($prefix . 'permissions')->insert([
            'permission_id' => 'items_stock_' . $this->locationBId,
            'module_id' => 'items',
            'location_id' => $this->locationBId
        ]);
        $db->table($prefix . 'permissions')->insert([
            'permission_id' => 'sales_stock_' . $this->locationAId,
            'module_id' => 'sales',
            'location_id' => $this->locationAId
        ]);
        $db->table($prefix . 'permissions')->insert([
            'permission_id' => 'sales_stock_' . $this->locationBId,
            'module_id' => 'sales',
            'location_id' => $this->locationBId
        ]);
        $db->table($prefix . 'permissions')->insert([
            'permission_id' => 'receivings_stock_' . $this->locationAId,
            'module_id' => 'receivings',
            'location_id' => $this->locationAId
        ]);
        $db->table($prefix . 'permissions')->insert([
            'permission_id' => 'receivings_stock_' . $this->locationBId,
            'module_id' => 'receivings',
            'location_id' => $this->locationBId
        ]);

        $db->table($prefix . 'grants')->insert([
            'permission_id' => 'items_stock_' . $this->locationAId,
            'person_id' => 1
        ]);
        $db->table($prefix . 'grants')->insert([
            'permission_id' => 'items_stock_' . $this->locationBId,
            'person_id' => 1
        ]);
        $db->table($prefix . 'grants')->insert([
            'permission_id' => 'sales_stock_' . $this->locationAId,
            'person_id' => 1
        ]);
        $db->table($prefix . 'grants')->insert([
            'permission_id' => 'sales_stock_' . $this->locationBId,
            'person_id' => 1
        ]);
        $db->table($prefix . 'grants')->insert([
            'permission_id' => 'receivings_stock_' . $this->locationAId,
            'person_id' => 1
        ]);
        $db->table($prefix . 'grants')->insert([
            'permission_id' => 'receivings_stock_' . $this->locationBId,
            'person_id' => 1
        ]);

        $itemData = [
            'name' => 'Test Product for Location Filter',
            'category' => 'Test Category',
            'supplier_id' => null,
            'item_number' => 'LOC-TEST-001',
            'description' => 'Item used to test stock location filtering in reports',
            'cost_price' => 50.00,
            'unit_price' => 100.00,
            'reorder_level' => 0,
            'receiving_quantity' => 1,
            'stock_type' => 0,
            'item_type' => 0,
            'tax_category_id' => null,
            'deleted' => 0,
            'allow_alt_description' => 0,
            'is_serialized' => 0,
            'custom1' => '',
            'custom2' => '',
            'custom3' => '',
            'custom4' => '',
            'custom5' => '',
            'custom6' => '',
            'custom7' => '',
            'custom8' => '',
            'custom9' => '',
            'custom10' => ''
        ];
        $db->table($prefix . 'items')->insert($itemData);
        $this->testItemId = $db->insertID();

        $itemQuantity = model(Item_quantity::class);
        $itemQuantity->save([
            'item_id' => $this->testItemId,
            'location_id' => $this->locationAId,
            'quantity' => 50
        ]);
        $itemQuantity->save([
            'item_id' => $this->testItemId,
            'location_id' => $this->locationBId,
            'quantity' => 30
        ]);

        $db->table($prefix . 'inventory')->insert([
            'trans_items' => $this->testItemId,
            'trans_user' => 1,
            'trans_date' => $now,
            'trans_comment' => 'Initial stock Location A',
            'trans_location' => $this->locationAId,
            'trans_inventory' => 50
        ]);
        $db->table($prefix . 'inventory')->insert([
            'trans_items' => $this->testItemId,
            'trans_user' => 1,
            'trans_date' => $now,
            'trans_comment' => 'Initial stock Location B',
            'trans_location' => $this->locationBId,
            'trans_inventory' => 30
        ]);

        $receivingData = [
            'receiving_time' => $now,
            'supplier_id' => null,
            'employee_id' => 1,
            'comment' => 'Receiving Location A',
            'payment_type' => 'Cash',
            'reference' => 'RECV-A-001'
        ];
        $db->table($prefix . 'receivings')->insert($receivingData);
        $receivingAId = $db->insertID();
        $this->receivingIds[] = $receivingAId;

        $db->table($prefix . 'receivings_items')->insert([
            'receiving_id' => $receivingAId,
            'item_id' => $this->testItemId,
            'line' => 1,
            'description' => 'Test Item',
            'serialnumber' => '',
            'quantity_purchased' => 10,
            'item_cost_price' => 50.00,
            'item_unit_price' => 100.00,
            'discount_percent' => 0,
            'item_location' => $this->locationAId,
            'receiving_quantity' => 1
        ]);

        $receivingData = [
            'receiving_time' => $now,
            'supplier_id' => null,
            'employee_id' => 1,
            'comment' => 'Receiving Location B',
            'payment_type' => 'Cash',
            'reference' => 'RECV-B-001'
        ];
        $db->table($prefix . 'receivings')->insert($receivingData);
        $receivingBId = $db->insertID();
        $this->receivingIds[] = $receivingBId;

        $db->table($prefix . 'receivings_items')->insert([
            'receiving_id' => $receivingBId,
            'item_id' => $this->testItemId,
            'line' => 1,
            'description' => 'Test Item',
            'serialnumber' => '',
            'quantity_purchased' => 5,
            'item_cost_price' => 50.00,
            'item_unit_price' => 100.00,
            'discount_percent' => 0,
            'item_location' => $this->locationBId,
            'receiving_quantity' => 1
        ]);

        $saleData = [
            'sale_time' => $now,
            'customer_id' => null,
            'employee_id' => 1,
            'comment' => 'Sale Location A',
            'invoice_number' => 'INV-A-001',
            'sale_status' => COMPLETED,
            'sale_type' => SALE_TYPE_POS
        ];
        $db->table($prefix . 'sales')->insert($saleData);
        $saleAId = $db->insertID();
        $this->saleIds[] = $saleAId;

        $db->table($prefix . 'sales_items')->insert([
            'sale_id' => $saleAId,
            'item_id' => $this->testItemId,
            'line' => 1,
            'description' => 'Test Item',
            'serialnumber' => '',
            'quantity_purchased' => 5,
            'item_cost_price' => 50.00,
            'item_unit_price' => 100.00,
            'discount_percent' => 0,
            'item_location' => $this->locationAId
        ]);

        $db->table($prefix . 'sales_payments')->insert([
            'sale_id' => $saleAId,
            'payment_type' => 'Cash',
            'payment_amount' => 500.00
        ]);

        $saleData = [
            'sale_time' => $now,
            'customer_id' => null,
            'employee_id' => 1,
            'comment' => 'Sale Location B',
            'invoice_number' => 'INV-B-001',
            'sale_status' => COMPLETED,
            'sale_type' => SALE_TYPE_POS
        ];
        $db->table($prefix . 'sales')->insert($saleData);
        $saleBId = $db->insertID();
        $this->saleIds[] = $saleBId;

        $db->table($prefix . 'sales_items')->insert([
            'sale_id' => $saleBId,
            'item_id' => $this->testItemId,
            'line' => 1,
            'description' => 'Test Item',
            'serialnumber' => '',
            'quantity_purchased' => 3,
            'item_cost_price' => 50.00,
            'item_unit_price' => 100.00,
            'discount_percent' => 0,
            'item_location' => $this->locationBId
        ]);

        $db->table($prefix . 'sales_payments')->insert([
            'sale_id' => $saleBId,
            'payment_type' => 'Cash',
            'payment_amount' => 300.00
        ]);
    }

    private function cleanupTestData(): void
    {
        $db = Database::connect();
        $prefix = $db->DBPrefix;

        if (!empty($this->saleIds)) {
            $db->table($prefix . 'sales_payments')
                ->whereIn('sale_id', $this->saleIds)
                ->delete();
            $db->table($prefix . 'sales_items')
                ->whereIn('sale_id', $this->saleIds)
                ->delete();
            $db->table($prefix . 'sales')
                ->whereIn('sale_id', $this->saleIds)
                ->delete();
        }

        if (!empty($this->receivingIds)) {
            $db->table($prefix . 'receivings_items')
                ->whereIn('receiving_id', $this->receivingIds)
                ->delete();
            $db->table($prefix . 'receivings')
                ->whereIn('receiving_id', $this->receivingIds)
                ->delete();
        }

        if ($this->testItemId) {
            $db->table($prefix . 'inventory')
                ->where('trans_items', $this->testItemId)
                ->delete();
            $db->table($prefix . 'item_quantities')
                ->where('item_id', $this->testItemId)
                ->delete();
            $db->table($prefix . 'items')
                ->where('item_id', $this->testItemId)
                ->delete();
        }

        if (isset($this->locationAId)) {
            $db->table($prefix . 'grants')
                ->like('permission_id', '_' . $this->locationAId)
                ->delete();
            $db->table($prefix . 'permissions')
                ->where('location_id', $this->locationAId)
                ->delete();
        }
        if (isset($this->locationBId)) {
            $db->table($prefix . 'grants')
                ->like('permission_id', '_' . $this->locationBId)
                ->delete();
            $db->table($prefix . 'permissions')
                ->where('location_id', $this->locationBId)
                ->delete();
        }

        if (isset($this->locationAId)) {
            $db->table($prefix . 'stock_locations')
                ->where('location_id', $this->locationAId)
                ->delete();
        }
        if (isset($this->locationBId)) {
            $db->table($prefix . 'stock_locations')
                ->where('location_id', $this->locationBId)
                ->delete();
        }
    }

    private function getTestInputs(string $locationId = 'all'): array
    {
        return [
            'start_date' => date('Y-m-d', strtotime('-1 day')),
            'end_date' => date('Y-m-d', strtotime('+1 day')),
            'sale_type' => 'complete',
            'location_id' => $locationId
        ];
    }

    private function getReceivingTestInputs(string $locationId = 'all'): array
    {
        return [
            'start_date' => date('Y-m-d', strtotime('-1 day')),
            'end_date' => date('Y-m-d', strtotime('+1 day')),
            'receiving_type' => 'receiving',
            'location_id' => $locationId,
            'definition_ids' => []
        ];
    }

    public function testSalesReportSummarySalesLocationFilter(): void
    {
        echo "\n=== Testing Summary_sales Report Location Filter ===\n";

        $model = model(Summary_sales::class);

        $inputsAll = $this->getTestInputs('all');
        $dataAll = $model->getData($inputsAll);
        $summaryAll = $model->getSummaryData($inputsAll);

        echo "Summary_sales - All locations:\n";
        echo "  Total rows: " . count($dataAll) . "\n";
        if (!empty($dataAll)) {
            foreach ($dataAll as $row) {
                echo "  Date: " . ($row['sale_date'] ?? 'N/A') . "\n";
                echo "    Sales count: " . ($row['sales'] ?? 'N/A') . "\n";
                echo "    Quantity: " . ($row['quantity_purchased'] ?? 'N/A') . "\n";
                echo "    Subtotal: " . ($row['subtotal'] ?? 'N/A') . "\n";
                echo "    Total: " . ($row['total'] ?? 'N/A') . "\n";
            }
        }
        echo "  Summary subtotal: " . ($summaryAll['subtotal'] ?? 'N/A') . "\n";
        echo "  Summary total: " . ($summaryAll['total'] ?? 'N/A') . "\n";

        $inputsA = $this->getTestInputs((string)$this->locationAId);
        $dataA = $model->getData($inputsA);
        $summaryA = $model->getSummaryData($inputsA);

        echo "\nSummary_sales - Location A only:\n";
        echo "  Total rows: " . count($dataA) . "\n";
        echo "  Summary subtotal: " . ($summaryA['subtotal'] ?? 'N/A') . "\n";
        echo "  Summary total: " . ($summaryA['total'] ?? 'N/A') . "\n";

        $inputsB = $this->getTestInputs((string)$this->locationBId);
        $dataB = $model->getData($inputsB);
        $summaryB = $model->getSummaryData($inputsB);

        echo "\nSummary_sales - Location B only:\n";
        echo "  Total rows: " . count($dataB) . "\n";
        echo "  Summary subtotal: " . ($summaryB['subtotal'] ?? 'N/A') . "\n";
        echo "  Summary total: " . ($summaryB['total'] ?? 'N/A') . "\n";

        $subtotalAll = $summaryAll['subtotal'] ?? 0;
        $subtotalA = $summaryA['subtotal'] ?? 0;
        $subtotalB = $summaryB['subtotal'] ?? 0;

        $this->assertEquals(800, $subtotalAll, 'All locations subtotal should be 800 (500+300)');
        $this->assertEquals(500, $subtotalA, 'Location A subtotal should be 500');
        $this->assertEquals(300, $subtotalB, 'Location B subtotal should be 300');

        echo "\n=== Summary_sales Location Filter Test Complete ===\n";
    }

    public function testSalesReportSummaryItemsLocationFilter(): void
    {
        echo "\n=== Testing Summary_items Report Location Filter ===\n";

        $model = model(Summary_items::class);

        $inputsAll = $this->getTestInputs('all');
        $dataAll = $model->getData($inputsAll);
        $summaryAll = $model->getSummaryData($inputsAll);

        echo "Summary_items - All locations:\n";
        echo "  Total items: " . count($dataAll) . "\n";
        foreach ($dataAll as $row) {
            echo "  Item: " . ($row['name'] ?? 'N/A') . "\n";
            echo "    Quantity purchased: " . ($row['quantity_purchased'] ?? 'N/A') . "\n";
            echo "    Subtotal: " . ($row['subtotal'] ?? 'N/A') . "\n";
            echo "    Total: " . ($row['total'] ?? 'N/A') . "\n";
            echo "    Profit: " . ($row['profit'] ?? 'N/A') . "\n";
        }
        echo "  Summary subtotal: " . ($summaryAll['subtotal'] ?? 'N/A') . "\n";
        echo "  Summary total: " . ($summaryAll['total'] ?? 'N/A') . "\n";
        echo "  Summary quantity: " . ($summaryAll['quantity'] ?? 'N/A') . "\n";

        $inputsA = $this->getTestInputs((string)$this->locationAId);
        $dataA = $model->getData($inputsA);
        $summaryA = $model->getSummaryData($inputsA);

        echo "\nSummary_items - Location A only:\n";
        echo "  Total items: " . count($dataA) . "\n";
        foreach ($dataA as $row) {
            echo "  Item: " . ($row['name'] ?? 'N/A') . "\n";
            echo "    Quantity purchased: " . ($row['quantity_purchased'] ?? 'N/A') . "\n";
        }
        echo "  Summary subtotal: " . ($summaryA['subtotal'] ?? 'N/A') . "\n";
        echo "  Summary total: " . ($summaryA['total'] ?? 'N/A') . "\n";
        echo "  Summary quantity: " . ($summaryA['quantity'] ?? 'N/A') . "\n";

        $inputsB = $this->getTestInputs((string)$this->locationBId);
        $dataB = $model->getData($inputsB);
        $summaryB = $model->getSummaryData($inputsB);

        echo "\nSummary_items - Location B only:\n";
        echo "  Total items: " . count($dataB) . "\n";
        foreach ($dataB as $row) {
            echo "  Item: " . ($row['name'] ?? 'N/A') . "\n";
            echo "    Quantity purchased: " . ($row['quantity_purchased'] ?? 'N/A') . "\n";
        }
        echo "  Summary subtotal: " . ($summaryB['subtotal'] ?? 'N/A') . "\n";
        echo "  Summary total: " . ($summaryB['total'] ?? 'N/A') . "\n";
        echo "  Summary quantity: " . ($summaryB['quantity'] ?? 'N/A') . "\n";

        $totalQtyAll = $summaryAll['quantity'] ?? 0;
        $totalQtyA = $summaryA['quantity'] ?? 0;
        $totalQtyB = $summaryB['quantity'] ?? 0;

        echo "\n=== Quantity Verification ===\n";
        echo "  Expected: Location A (5) + Location B (3) = 8\n";
        echo "  Actual: All locations = $totalQtyAll, Location A = $totalQtyA, Location B = $totalQtyB\n";

        $this->assertEquals(8, $totalQtyAll, 'All locations should have total quantity of 8 (5+3)');
        $this->assertEquals(5, $totalQtyA, 'Location A should have quantity of 5');
        $this->assertEquals(3, $totalQtyB, 'Location B should have quantity of 3');

        echo "\n=== Summary_items Location Filter Test Complete ===\n";
    }

    public function testSalesReportDetailedSalesLocationFilter(): void
    {
        echo "\n=== Testing Detailed_sales Report Location Filter ===\n";

        $model = model(Detailed_sales::class);

        $inputsAll = $this->getTestInputs('all');
        $model->create($inputsAll);
        $dataAll = $model->getData($inputsAll);
        $summaryAll = $model->getSummaryData($inputsAll);

        echo "Detailed_sales - All locations:\n";
        echo "  Summary sales count: " . count($dataAll['summary'] ?? []) . "\n";
        foreach ($dataAll['summary'] as $sale) {
            echo "  Sale ID: " . ($sale['sale_id'] ?? 'N/A') . "\n";
            echo "    Items purchased: " . ($sale['items_purchased'] ?? 'N/A') . "\n";
            echo "    Subtotal: " . ($sale['subtotal'] ?? 'N/A') . "\n";
            echo "    Total: " . ($sale['total'] ?? 'N/A') . "\n";
            echo "    Comment: " . ($sale['comment'] ?? 'N/A') . "\n";
        }
        echo "  Overall Summary:\n";
        echo "    subtotal: " . ($summaryAll['subtotal'] ?? 'N/A') . "\n";
        echo "    tax: " . ($summaryAll['tax'] ?? 'N/A') . "\n";
        echo "    total: " . ($summaryAll['total'] ?? 'N/A') . "\n";
        echo "    cost: " . ($summaryAll['cost'] ?? 'N/A') . "\n";
        echo "    profit: " . ($summaryAll['profit'] ?? 'N/A') . "\n";

        $inputsA = $this->getTestInputs((string)$this->locationAId);
        $model->create($inputsA);
        $dataA = $model->getData($inputsA);
        $summaryA = $model->getSummaryData($inputsA);

        echo "\nDetailed_sales - Location A only:\n";
        echo "  Summary sales count: " . count($dataA['summary'] ?? []) . "\n";
        foreach ($dataA['summary'] as $sale) {
            echo "  Sale ID: " . ($sale['sale_id'] ?? 'N/A') . "\n";
            echo "    Items purchased: " . ($sale['items_purchased'] ?? 'N/A') . "\n";
            echo "    Comment: " . ($sale['comment'] ?? 'N/A') . "\n";
        }
        echo "  Summary total: " . ($summaryA['total'] ?? 'N/A') . "\n";

        $inputsB = $this->getTestInputs((string)$this->locationBId);
        $model->create($inputsB);
        $dataB = $model->getData($inputsB);
        $summaryB = $model->getSummaryData($inputsB);

        echo "\nDetailed_sales - Location B only:\n";
        echo "  Summary sales count: " . count($dataB['summary'] ?? []) . "\n";
        foreach ($dataB['summary'] as $sale) {
            echo "  Sale ID: " . ($sale['sale_id'] ?? 'N/A') . "\n";
            echo "    Items purchased: " . ($sale['items_purchased'] ?? 'N/A') . "\n";
            echo "    Comment: " . ($sale['comment'] ?? 'N/A') . "\n";
        }
        echo "  Summary total: " . ($summaryB['total'] ?? 'N/A') . "\n";

        $countAll = count($dataAll['summary'] ?? []);
        $countA = count($dataA['summary'] ?? []);
        $countB = count($dataB['summary'] ?? []);

        echo "\n=== Sales Count Verification ===\n";
        echo "  Expected: All = 2, Location A = 1, Location B = 1\n";
        echo "  Actual: All = $countAll, Location A = $countA, Location B = $countB\n";

        $this->assertEquals(2, $countAll, 'All locations should have 2 sales');
        $this->assertEquals(1, $countA, 'Location A should have 1 sale');
        $this->assertEquals(1, $countB, 'Location B should have 1 sale');

        $totalAll = $summaryAll['total'] ?? 0;
        $totalA = $summaryA['total'] ?? 0;
        $totalB = $summaryB['total'] ?? 0;

        echo "\n=== Total Amount Verification ===\n";
        echo "  Expected: All = 800 (500+300), Location A = 500, Location B = 300\n";
        echo "  Actual: All = $totalAll, Location A = $totalA, Location B = $totalB\n";

        $this->assertEquals(500, $totalA, 'Location A total should be 500 (5 items * $100)');
        $this->assertEquals(300, $totalB, 'Location B total should be 300 (3 items * $100)');

        echo "\n=== Detailed_sales Location Filter Test Complete ===\n";
    }

    public function testInventorySummaryLocationFilter(): void
    {
        echo "\n=== Testing Inventory_summary Report Location Filter ===\n";

        $model = model(Inventory_summary::class);

        $inputsAll = [
            'item_count' => 'all',
            'location_id' => 'all'
        ];
        $dataAll = $model->getData($inputsAll);
        $summaryAll = $model->getSummaryData($dataAll);

        echo "Inventory_summary - All locations:\n";
        echo "  Total items rows: " . count($dataAll) . "\n";
        foreach ($dataAll as $row) {
            echo "  Item: " . ($row['item_name'] ?? 'N/A') . "\n";
            echo "    Location: " . ($row['location_name'] ?? 'N/A') . "\n";
            echo "    Quantity: " . ($row['quantity'] ?? 'N/A') . "\n";
            echo "    Cost price: " . ($row['cost_price'] ?? 'N/A') . "\n";
            echo "    Subtotal value: " . ($row['sub_total_value'] ?? 'N/A') . "\n";
        }
        echo "  Summary:\n";
        echo "    total_inventory_value: " . ($summaryAll['total_inventory_value'] ?? 'N/A') . "\n";
        echo "    total_quantity: " . ($summaryAll['total_quantity'] ?? 'N/A') . "\n";
        echo "    total_retail: " . ($summaryAll['total_retail'] ?? 'N/A') . "\n";

        $inputsA = [
            'item_count' => 'all',
            'location_id' => (string)$this->locationAId
        ];
        $dataA = $model->getData($inputsA);
        $summaryA = $model->getSummaryData($dataA);

        echo "\nInventory_summary - Location A only:\n";
        echo "  Total items rows: " . count($dataA) . "\n";
        foreach ($dataA as $row) {
            echo "  Item: " . ($row['item_name'] ?? 'N/A') . "\n";
            echo "    Location: " . ($row['location_name'] ?? 'N/A') . "\n";
            echo "    Quantity: " . ($row['quantity'] ?? 'N/A') . "\n";
        }
        echo "  Summary total_quantity: " . ($summaryA['total_quantity'] ?? 'N/A') . "\n";
        echo "  Summary total_inventory_value: " . ($summaryA['total_inventory_value'] ?? 'N/A') . "\n";

        $inputsB = [
            'item_count' => 'all',
            'location_id' => (string)$this->locationBId
        ];
        $dataB = $model->getData($inputsB);
        $summaryB = $model->getSummaryData($dataB);

        echo "\nInventory_summary - Location B only:\n";
        echo "  Total items rows: " . count($dataB) . "\n";
        foreach ($dataB as $row) {
            echo "  Item: " . ($row['item_name'] ?? 'N/A') . "\n";
            echo "    Location: " . ($row['location_name'] ?? 'N/A') . "\n";
            echo "    Quantity: " . ($row['quantity'] ?? 'N/A') . "\n";
        }
        echo "  Summary total_quantity: " . ($summaryB['total_quantity'] ?? 'N/A') . "\n";
        echo "  Summary total_inventory_value: " . ($summaryB['total_inventory_value'] ?? 'N/A') . "\n";

        $testItemQtyA = 0;
        $testItemQtyB = 0;
        foreach ($dataA as $row) {
            if (isset($row['item_name']) && $row['item_name'] === 'Test Product for Location Filter') {
                $testItemQtyA = $row['quantity'] ?? 0;
            }
        }
        foreach ($dataB as $row) {
            if (isset($row['item_name']) && $row['item_name'] === 'Test Product for Location Filter') {
                $testItemQtyB = $row['quantity'] ?? 0;
            }
        }

        echo "\n=== Quantity Verification (Test Item Only) ===\n";
        echo "  Expected: Location A = 50, Location B = 30\n";
        echo "  Actual: Location A = $testItemQtyA, Location B = $testItemQtyB\n";

        $this->assertEquals(50, $testItemQtyA, 'Test item Location A should have quantity 50');
        $this->assertEquals(30, $testItemQtyB, 'Test item Location B should have quantity 30');

        echo "\n=== Inventory_summary Location Filter Test Complete ===\n";
    }

    public function testReceivingsReportLocationFilter(): void
    {
        echo "\n=== Testing Detailed_receivings Report Location Filter ===\n";

        $model = model(Detailed_receivings::class);

        $inputsAll = $this->getReceivingTestInputs('all');
        $model->create($inputsAll);
        $dataAll = $model->getData($inputsAll);
        $summaryAll = $model->getSummaryData($inputsAll);

        echo "Detailed_receivings - All locations:\n";
        echo "  Summary receivings count: " . count($dataAll['summary'] ?? []) . "\n";
        foreach ($dataAll['summary'] as $recv) {
            echo "  Receiving ID: " . ($recv['receiving_id'] ?? 'N/A') . "\n";
            echo "    Items purchased: " . ($recv['items_purchased'] ?? 'N/A') . "\n";
            echo "    Total: " . ($recv['total'] ?? 'N/A') . "\n";
            echo "    Reference: " . ($recv['reference'] ?? 'N/A') . "\n";
            echo "    Comment: " . ($recv['comment'] ?? 'N/A') . "\n";
        }
        echo "  Summary total: " . ($summaryAll['total'] ?? 'N/A') . "\n";

        $inputsA = $this->getReceivingTestInputs((string)$this->locationAId);
        $model->create($inputsA);
        $dataA = $model->getData($inputsA);
        $summaryA = $model->getSummaryData($inputsA);

        echo "\nDetailed_receivings - Location A only:\n";
        echo "  Summary receivings count: " . count($dataA['summary'] ?? []) . "\n";
        foreach ($dataA['summary'] as $recv) {
            echo "  Receiving ID: " . ($recv['receiving_id'] ?? 'N/A') . "\n";
            echo "    Items purchased: " . ($recv['items_purchased'] ?? 'N/A') . "\n";
            echo "    Reference: " . ($recv['reference'] ?? 'N/A') . "\n";
            echo "    Comment: " . ($recv['comment'] ?? 'N/A') . "\n";
        }
        echo "  Summary total: " . ($summaryA['total'] ?? 'N/A') . "\n";

        $inputsB = $this->getReceivingTestInputs((string)$this->locationBId);
        $model->create($inputsB);
        $dataB = $model->getData($inputsB);
        $summaryB = $model->getSummaryData($inputsB);

        echo "\nDetailed_receivings - Location B only:\n";
        echo "  Summary receivings count: " . count($dataB['summary'] ?? []) . "\n";
        foreach ($dataB['summary'] as $recv) {
            echo "  Receiving ID: " . ($recv['receiving_id'] ?? 'N/A') . "\n";
            echo "    Items purchased: " . ($recv['items_purchased'] ?? 'N/A') . "\n";
            echo "    Reference: " . ($recv['reference'] ?? 'N/A') . "\n";
            echo "    Comment: " . ($recv['comment'] ?? 'N/A') . "\n";
        }
        echo "  Summary total: " . ($summaryB['total'] ?? 'N/A') . "\n";

        $countAll = count($dataAll['summary'] ?? []);
        $countA = count($dataA['summary'] ?? []);
        $countB = count($dataB['summary'] ?? []);

        echo "\n=== Receivings Count Verification ===\n";
        echo "  Expected: All = 2, Location A = 1, Location B = 1\n";
        echo "  Actual: All = $countAll, Location A = $countA, Location B = $countB\n";

        $this->assertEquals(2, $countAll, 'All locations should have 2 receivings');
        $this->assertEquals(1, $countA, 'Location A should have 1 receiving');
        $this->assertEquals(1, $countB, 'Location B should have 1 receiving');

        $totalAll = $summaryAll['total'] ?? 0;
        $totalA = $summaryA['total'] ?? 0;
        $totalB = $summaryB['total'] ?? 0;

        echo "\n=== Receivings Total Amount Verification ===\n";
        echo "  Expected: All = 1500 (1000+500), Location A = 1000, Location B = 500\n";
        echo "  Actual: All = $totalAll, Location A = $totalA, Location B = $totalB\n";

        $this->assertEquals(1500, $totalAll, 'All locations total should be 1500 (1000+500)');
        $this->assertEquals(1000, $totalA, 'Location A total should be 1000 (10 items * $100)');
        $this->assertEquals(500, $totalB, 'Location B total should be 500 (5 items * $100)');

        echo "\n=== Detailed_receivings Location Filter Test Complete ===\n";
    }
}
